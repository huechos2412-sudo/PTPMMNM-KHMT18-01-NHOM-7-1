import asyncio
import base64
import hashlib
import hmac
import json
import os
import time
from collections import defaultdict
from typing import Literal

from fastapi import FastAPI, Header, HTTPException
from fastapi.middleware.cors import CORSMiddleware
from fastapi.responses import StreamingResponse
from pydantic import BaseModel, ConfigDict, Field


PUSH_SECRET = os.getenv("CHAT_PUSH_SECRET", "")
ALLOWED_ORIGINS = [
    origin.strip()
    for origin in os.getenv("CHAT_PUSH_ALLOWED_ORIGINS", "").split(",")
    if origin.strip()
]
MAX_CLIENTS_PER_ROOM = max(1, int(os.getenv("CHAT_PUSH_MAX_CLIENTS_PER_ROOM", "200")))
MAX_EVENTS_PER_CLIENT = max(8, int(os.getenv("CHAT_PUSH_MAX_EVENTS_PER_CLIENT", "256")))

EventType = Literal[
    "comment.created",
    "comment.updated",
    "comment.deleted",
    "stream.status_changed",
]
Visibility = Literal["public", "reviewers", "author", "reviewers_or_author"]

app = FastAPI(docs_url=None, redoc_url=None, openapi_url=None)
app.add_middleware(
    CORSMiddleware,
    allow_origins=ALLOWED_ORIGINS,
    allow_methods=["GET", "POST"],
    allow_headers=["Authorization", "Content-Type", "X-Chat-Push-Token"],
)


class PushEvent(BaseModel):
    model_config = ConfigDict(extra="forbid")

    event_id: str = Field(min_length=1, max_length=80)
    stream_id: int = Field(gt=0)
    event: EventType
    visibility: Visibility = "public"
    comment_id: int | None = Field(default=None, gt=0)
    status: Literal["published", "pending_review", "hidden"] | None = None
    previous_status: Literal["published", "pending_review", "hidden"] | None = None
    deleted: bool = False
    author_id: int | None = Field(default=None, gt=0)
    client_temp_id: str | None = Field(default=None, max_length=64)
    stream_status: Literal["draft", "live", "ended"] | None = None
    is_live: bool | None = None


def _b64url(data: bytes) -> str:
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode("ascii")


def sign_client_token(claims: dict, secret: str | None = None) -> str:
    key = (secret if secret is not None else PUSH_SECRET).encode("utf-8")
    encoded_claims = _b64url(json.dumps(claims, separators=(",", ":")).encode("utf-8"))
    signature = hmac.new(key, encoded_claims.encode("ascii"), hashlib.sha256).digest()
    return f"{encoded_claims}.{_b64url(signature)}"


def verify_client_token(token: str, now: int | None = None) -> dict:
    if not PUSH_SECRET or token.count(".") != 1:
        raise ValueError("Invalid push token.")

    encoded_claims, encoded_signature = token.split(".", 1)
    expected_signature = _b64url(
        hmac.new(
            PUSH_SECRET.encode("utf-8"),
            encoded_claims.encode("ascii"),
            hashlib.sha256,
        ).digest()
    )
    if not hmac.compare_digest(encoded_signature, expected_signature):
        raise ValueError("Invalid push token.")

    try:
        padded_claims = encoded_claims + "=" * (-len(encoded_claims) % 4)
        claims = json.loads(base64.urlsafe_b64decode(padded_claims.encode("ascii")))
        current_time = int(time.time()) if now is None else now
        if (
            not isinstance(claims, dict)
            or int(claims["exp"]) <= current_time
            or int(claims["stream_id"]) <= 0
        ):
            raise ValueError("Invalid push token.")
        if claims.get("user_id") is not None and int(claims["user_id"]) <= 0:
            raise ValueError("Invalid push token.")
        if not isinstance(claims.get("can_inspect"), bool):
            raise ValueError("Invalid push token.")
        return claims
    except (KeyError, TypeError, ValueError, json.JSONDecodeError) as error:
        raise ValueError("Invalid push token.") from error


def token_can_access_room(claims: dict, stream_id: int) -> bool:
    return int(claims["stream_id"]) == stream_id


def event_for_subscriber(event: dict, claims: dict) -> dict | None:
    visibility = event["visibility"]
    is_author = (
        claims.get("user_id") is not None
        and event.get("author_id") is not None
        and int(claims["user_id"]) == int(event["author_id"])
    )
    can_inspect = claims.get("can_inspect") is True

    allowed = (
        visibility == "public"
        or (visibility == "reviewers" and can_inspect)
        or (visibility == "author" and is_author)
        or (visibility == "reviewers_or_author" and (can_inspect or is_author))
    )
    if not allowed:
        return None

    packet = {
        key: value
        for key, value in event.items()
        if key not in {"visibility", "author_id", "client_temp_id"}
    }
    if is_author and event.get("client_temp_id"):
        packet["client_temp_id"] = event["client_temp_id"]
    return packet


class EventHub:
    def __init__(self) -> None:
        self._listeners: dict[int, set[asyncio.Queue]] = defaultdict(set)
        self._lock = asyncio.Lock()

    async def subscribe(self, stream_id: int) -> asyncio.Queue:
        async with self._lock:
            if len(self._listeners[stream_id]) >= MAX_CLIENTS_PER_ROOM:
                raise OverflowError("Room subscriber limit reached.")
            queue: asyncio.Queue = asyncio.Queue(maxsize=MAX_EVENTS_PER_CLIENT)
            self._listeners[stream_id].add(queue)
            return queue

    async def unsubscribe(self, stream_id: int, queue: asyncio.Queue) -> None:
        async with self._lock:
            listeners = self._listeners.get(stream_id)
            if listeners is None:
                return
            listeners.discard(queue)
            if not listeners:
                self._listeners.pop(stream_id, None)

    async def publish(self, event: dict) -> None:
        async with self._lock:
            listeners = tuple(self._listeners.get(int(event["stream_id"]), ()))
        for queue in listeners:
            try:
                queue.put_nowait(event)
            except asyncio.QueueFull:
                while not queue.empty():
                    try:
                        queue.get_nowait()
                    except asyncio.QueueEmpty:
                        break
                queue.put_nowait(
                    {
                        "event_id": event["event_id"],
                        "stream_id": event["stream_id"],
                        "event": "resync_required",
                        "visibility": "public",
                    }
                )


hub = EventHub()


def _require_push_secret(provided_secret: str | None) -> None:
    if not PUSH_SECRET or not provided_secret or not hmac.compare_digest(
        PUSH_SECRET, provided_secret
    ):
        raise HTTPException(status_code=401, detail="Invalid push credentials.")


@app.post("/internal/events", status_code=202)
async def publish_event(
    event: PushEvent,
    x_chat_push_token: str | None = Header(default=None),
) -> dict:
    _require_push_secret(x_chat_push_token)
    await hub.publish(event.model_dump())
    return {"accepted": True}


@app.get("/health")
async def health() -> dict:
    if not PUSH_SECRET:
        raise HTTPException(status_code=503, detail="Push service is not configured.")
    return {"status": "ok"}


@app.get("/streams/{stream_id}/events")
async def stream_events(
    stream_id: int,
    authorization: str | None = Header(default=None),
) -> StreamingResponse:
    if not authorization or not authorization.startswith("Bearer "):
        raise HTTPException(status_code=401, detail="Invalid push token.")
    try:
        claims = verify_client_token(authorization[7:])
    except ValueError as error:
        raise HTTPException(status_code=401, detail="Invalid push token.") from error
    if not token_can_access_room(claims, stream_id):
        raise HTTPException(status_code=403, detail="Room access denied.")

    try:
        queue = await hub.subscribe(stream_id)
    except OverflowError as error:
        raise HTTPException(status_code=429, detail="Room is at capacity.") from error

    async def event_generator():
        try:
            yield ": connected\n\n"
            while True:
                if int(claims["exp"]) <= int(time.time()):
                    break
                timeout = min(15, max(1, int(claims["exp"]) - int(time.time())))
                try:
                    event = await asyncio.wait_for(queue.get(), timeout=timeout)
                except asyncio.TimeoutError:
                    yield ": keepalive\n\n"
                    continue
                packet = event_for_subscriber(event, claims)
                if packet is None:
                    continue
                event_name = packet.pop("event", "message")
                data = json.dumps(packet, separators=(",", ":"))
                yield f"id: {packet.get('event_id', '')}\nevent: {event_name}\ndata: {data}\n\n"
        finally:
            await hub.unsubscribe(stream_id, queue)

    return StreamingResponse(
        event_generator(),
        media_type="text/event-stream",
        headers={
            "Cache-Control": "no-cache, no-transform",
            "X-Accel-Buffering": "no",
            "Connection": "keep-alive",
        },
    )
