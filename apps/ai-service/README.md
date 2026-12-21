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
API. FastAPI applies local spam-phrase, multiple-link, recent-hash, and
repeated-text rules first. High-confidence spam and Vietnamese profanity or
personal-attack rules return without model inference; other comments use Ollama.
The rule-assisted Vietnamese abuse checks cover direct insults, common profanity,
separated-letter variants, and explicit family-attack patterns. This is a
conservative safety net, not a complete toxicity classifier. FastAPI warms the model
during startup with a 30-second cold-start budget and requests that Ollama keep
it loaded (`keep_alive=-1`). This uses the model's memory (about 2.2 GB for the
current `qwen2.5:3b` on the tested host) while Ollama is running. Warm inference
is expected to fit Laravel's 3-second outbound timeout; if warm-up or inference
fails, the service reports degraded health and Laravel safely holds comments
for review. The service logs inference duration and outcome without logging
comment text.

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
$env:OLLAMA_TIMEOUT_SECONDS = "30"
```

`OLLAMA_TIMEOUT_SECONDS` is the cold-start/warm-up budget inside FastAPI and is
not the Laravel request budget. Keep Laravel's `AI_SERVICE_TIMEOUT` at `3`
seconds for warmed requests. Restart FastAPI after changing these settings so
startup warm-up runs before accepting moderation traffic.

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

## Vietnamese toxicity fixture evaluation

The small synthetic evaluation set is at `datasets/vi_toxicity_fixtures.json`.
Run the real local-model evaluation after Ollama and FastAPI's model are available:

```powershell
cd apps/ai-service
.\.venv\Scripts\python.exe evaluate_vietnamese.py
```

The script reports the confusion matrix at score threshold `0.60`, FN/FP rates,
warm-up time, and warm per-comment p50/p95/mean/max latency. The ten examples are
hand-authored smoke fixtures, not a representative or production benchmark. Model
weights are not fine-tuned by this repository; any training or offline model
adaptation requires a separately reviewed, consented dataset and GPU workflow.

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

The service returns an HTTP 200 analysis response:

```json
{
  "spam_score": 0.08,
  "label": "normal",
  "reason": null
}
```

`spam_score` is between 0 and 1, `label` is `normal`, `review`, or `spam`, and
`reason` is nullable. FastAPI does not return a persisted comment `status`;
Laravel applies the room's threshold and chooses `published` or
`pending_review`. The Laravel client timeout is configured with
`AI_SERVICE_TIMEOUT` (seconds; default 3). On timeout, transport failure, or
invalid response, Laravel fails closed and records
`pending_review`/`fallback_pending`. AI never automatically sets `hidden`.

See [`../../docs/CONTRACT.md`](../../docs/CONTRACT.md) for shared table,
status, and external API contracts.
