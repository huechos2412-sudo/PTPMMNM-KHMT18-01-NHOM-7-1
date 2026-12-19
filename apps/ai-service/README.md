# AI moderation service contract

This folder contains a local Python FastAPI moderation service that uses an
Ollama-hosted language model and local repetition/link rules.

## Setup

```powershell
# Install Ollama from https://ollama.com/download/windows, then open a new PowerShell.
ollama pull qwen2.5:3b

cd apps/ai-service
python -m venv .venv
.\.venv\Scripts\Activate.ps1
pip install -r requirements.txt
uvicorn main:app --host 127.0.0.1 --port 8001 --reload
```

Health check: `GET http://127.0.0.1:8001/health`.

The moderation model is `qwen2.5:3b` by default. It runs on the local Ollama
server at `http://127.0.0.1:11434`; prompts and comments are not sent to a cloud
API. The first model response may be slower while Ollama loads the model. The
FastAPI service combines the model score with local spam-phrase, multiple-link,
recent-hash, and repeated-text rules. If Ollama is stopped or its model is
missing, moderation returns an error so Laravel can fail closed to
`pending_review`.

The API returns analysis only. `label` is `normal` below score `0.30`,
`review` from `0.30` to below `0.60`, and `spam` at `0.60` or higher. These
labels are independent of each room's threshold; Laravel applies that threshold
to `spam_score` and chooses the persisted comment status. The legacy request
field `threshold` is accepted for compatibility but does not affect the AI
response.

Optional environment variables:

```powershell
$env:OLLAMA_URL = "http://127.0.0.1:11434"
$env:OLLAMA_MODEL = "qwen2.5:3b"
$env:OLLAMA_TIMEOUT_SECONDS = "45"
```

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
Failure simulation runs before model inference, so it does not require Ollama.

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
  "spam_score": 0.08,
  "label": "normal",
  "reason": null
}
```

`status` must be `published` or `pending_review`, `spam_score` must be between
0 and 1, and `reason` is nullable. The Laravel client timeout is configured
with `AI_SERVICE_TIMEOUT` (seconds; default 3). On timeout, transport failure,
or invalid response, Laravel fails closed and records
`pending_review`/`fallback_pending`.

See [`../../docs/CONTRACT.md`](../../docs/CONTRACT.md) for shared table,
status, and external API contracts.
