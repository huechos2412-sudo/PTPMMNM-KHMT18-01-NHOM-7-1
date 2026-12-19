# AI moderation service contract

This folder contains the separate local Python FastAPI moderation service.
The initial integration endpoint is `POST /v1/moderate`.

## Setup

```powershell
cd apps/ai-service
python -m venv .venv
.\.venv\Scripts\Activate.ps1
pip install -r requirements.txt
uvicorn main:app --host 127.0.0.1 --port 8001 --reload
```

Health check: `GET http://127.0.0.1:8001/health`.

The local model is deterministic and runs without downloading a model or calling
an external API. It combines a small spam lexicon with link, exact-recent-comment,
and in-message repetition rules.

## Simulate failures

Set one environment variable before startup:

```powershell
$env:SIMULATE_ERROR_MODE = "timeout"       # HTTP 504 after a configurable delay
$env:SIMULATE_ERROR_MODE = "http_error"    # HTTP 503
$env:SIMULATE_ERROR_MODE = "invalid_response" # HTTP 200 with an invalid schema
```

Or override for one request:

```powershell
curl.exe -H "X-Simulate-Error: http_error" -H "Content-Type: application/json" `
  -d '{\"comment_id\":1,\"stream_id\":1,\"author_id\":1,\"text\":\"hello\",\"threshold\":0.6,\"recent_hashes\":[]}' `
  http://127.0.0.1:8001/v1/moderate
```

`SIMULATE_TIMEOUT_SECONDS` controls the timeout simulation delay (default 4).

The Laravel application sends:

```json
{
  "comment_id": 42,
  "stream_id": 12,
  "author_id": 34,
  "text": "Comment text",
  "threshold": 0.6,
  "recent_hashes": []
}
```

`author_id` may be `null` for external comments. `recent_hashes` contains
hashes only, not raw comment text.

The current service implementation returns this legacy HTTP 200 response:

```json
{
  "status": "published",
  "spam_score": 0.08,
  "reason": null
}
```

It currently includes `status` (`published` or `pending_review`), `spam_score`
between 0 and 1, and nullable `reason`. The shared target contract in
[`../../docs/CONTRACT.md`](../../docs/CONTRACT.md) has the AI return
`spam_score`, `label` (`normal`, `spam`, `review`), and `reason`; Laravel applies
the stream threshold and ignores the legacy AI `status` during transition.
The Laravel client timeout is configured with `AI_SERVICE_TIMEOUT` (seconds;
default 3). On timeout, transport failure, or invalid response, Laravel fails
closed and records `pending_review`/`fallback_pending`.

See [`../../docs/CONTRACT.md`](../../docs/CONTRACT.md) for shared table,
status, and external API contracts.
