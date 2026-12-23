import asyncio
import unittest
from unittest.mock import patch

from pydantic import ValidationError

from main import (
    EventHub,
    PushEvent,
    event_for_subscriber,
    sign_client_token,
    token_can_access_room,
    verify_client_token,
)


class PushAuthorizationTests(unittest.TestCase):
    def test_signed_room_token_rejects_tampering_and_expiration(self):
        with patch("main.PUSH_SECRET", "test-secret"):
            token = sign_client_token(
                {
                    "stream_id": 41,
                    "user_id": 7,
                    "can_inspect": False,
                    "exp": 120,
                }
            )
            claims = verify_client_token(token, now=100)
            self.assertEqual(claims["stream_id"], 41)
            self.assertTrue(token_can_access_room(claims, 41))
            self.assertFalse(token_can_access_room(claims, 42))
            with self.assertRaises(ValueError):
                verify_client_token(token + "x", now=100)
            with self.assertRaises(ValueError):
                verify_client_token(token, now=120)

    def test_pending_event_is_visible_only_to_author_or_room_moderator(self):
        event = {
            "event_id": "evt-1",
            "stream_id": 41,
            "event": "comment.created",
            "visibility": "reviewers_or_author",
            "comment_id": 9,
            "status": "pending_review",
            "author_id": 7,
            "client_temp_id": "temp-1",
        }
        outsider = event_for_subscriber(
            event,
            {"stream_id": 41, "user_id": 8, "can_inspect": False},
        )
        author = event_for_subscriber(
            event,
            {"stream_id": 41, "user_id": 7, "can_inspect": False},
        )
        moderator = event_for_subscriber(
            event,
            {"stream_id": 41, "user_id": 8, "can_inspect": True},
        )

        self.assertIsNone(outsider)
        self.assertEqual(author["client_temp_id"], "temp-1")
        self.assertNotIn("author_id", author)
        self.assertNotIn("client_temp_id", moderator)
        self.assertEqual(moderator["comment_id"], 9)

    def test_public_event_does_not_expose_author_or_client_temp_id(self):
        packet = event_for_subscriber(
            {
                "event_id": "evt-2",
                "stream_id": 41,
                "event": "comment.created",
                "visibility": "public",
                "comment_id": 10,
                "author_id": 7,
                "client_temp_id": "temp-2",
            },
            {"stream_id": 41, "user_id": 8, "can_inspect": False},
        )

        self.assertNotIn("author_id", packet)
        self.assertNotIn("client_temp_id", packet)

    def test_push_contract_rejects_comment_text_and_invalid_states(self):
        payload = {
            "event_id": "evt-4",
            "stream_id": 41,
            "event": "comment.created",
            "visibility": "public",
            "body": "must never enter push",
        }

        with self.assertRaises(ValidationError):
            PushEvent(**payload)

        with self.assertRaises(ValidationError):
            PushEvent(
                event_id="evt-5",
                stream_id=41,
                event="comment.updated",
                status="not-a-comment-state",
            )


class EventHubTests(unittest.IsolatedAsyncioTestCase):
    async def test_publish_is_room_scoped_and_overflow_requests_poll_resync(self):
        with patch("main.MAX_EVENTS_PER_CLIENT", 8):
            hub = EventHub()
            room_queue = await hub.subscribe(41)
            other_room_queue = await hub.subscribe(42)
            event = {
                "event_id": "evt-3",
                "stream_id": 41,
                "event": "comment.updated",
                "visibility": "public",
            }

            await hub.publish(event)

            self.assertEqual((await room_queue.get())["event_id"], "evt-3")
            self.assertTrue(other_room_queue.empty())

            for index in range(10):
                await hub.publish({**event, "event_id": f"evt-{index}"})

            self.assertEqual((await room_queue.get())["event"], "resync_required")
            await hub.unsubscribe(41, room_queue)
            await hub.unsubscribe(42, other_room_queue)


if __name__ == "__main__":
    unittest.main()
