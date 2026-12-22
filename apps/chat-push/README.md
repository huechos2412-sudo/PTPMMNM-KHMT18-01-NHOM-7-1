# LiveGuard chat push sidecar

This optional SSE sidecar sends room-scoped change notifications. It does not
store comments, contain comment text, or replace Laravel's PostgreSQL-backed
polling endpoint. Laravel polling remains the source of truth and the fallback
when this process is unreachable.

## Run locally

Use the same random `CHAT_PUSH_SECRET` in the Laravel environment and this
process environment. Keep it private; do not put it in Blade or browser code.

```powershell
cd apps\chat-push
python -m pip install -r ..\ai-service\requirements.txt
$env:CHAT_PUSH_SECRET = '<same-long-random-secret-as-Laravel>'
$env:CHAT_PUSH_ALLOWED_ORIGINS = 'http://26.237.45.72:8000'
python -m uvicorn main:app --host 0.0.0.0 --port 8002
```

Verify readiness from another PowerShell window:

```powershell
Invoke-RestMethod http://127.0.0.1:8002/health
```

In `apps/web-php/.env`, configure `CHAT_PUSH_INTERNAL_URL` to
`http://127.0.0.1:8002`, `CHAT_PUSH_PUBLIC_URL` to
`http://26.237.45.72:8002`, and set the matching `CHAT_PUSH_SECRET`. Then run
`php artisan config:clear`. Allow inbound TCP 8002 only on the Radmin VPN
interface/network if remote browsers need SSE; do not expose port 8001 for chat.

The sidecar is intentionally single-process and in-memory for a one-host demo.
Run exactly one Uvicorn worker. Its queues are bounded; overflow emits a
`resync_required` hint, and clients reconcile from Laravel polling. For multiple
hosts/workers, replace the in-memory hub with a shared broker before scaling.

## Security and event contract

Laravel signs short-lived room tokens with HMAC-SHA256. A token contains only
the room ID, current user ID (or null), moderation visibility capability, and
expiration. The push API requires the shared secret and accepts only event
metadata: IDs, state, visibility, and client correlation ID. It never accepts
or emits comment text. The browser receives a room-scoped SSE stream with a
Bearer token and immediately calls the existing authenticated polling endpoint
to obtain authorized data.

Public events are visible to room viewers. Pending/hidden events are restricted
to room reviewers and the comment author. Viewer-visible comment bodies,
moderation queue rows, and AI fields continue to come exclusively from Laravel.
