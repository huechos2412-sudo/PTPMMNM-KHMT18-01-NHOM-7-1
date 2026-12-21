# P1 Day 2: Laravel–FastAPI–Neon E2E smoke run

This procedure uses the Neon **`dev-test-e2e` branch only**. Never run it against
production. Before starting, verify the local Laravel `.env` points to that
dev/test branch, `DB_CONNECTION=pgsql`, `DB_SSLMODE=require`, and
`MODERATION_DRIVER=http`. Do not paste `DB_URL`, API keys, or passwords into
source control, chat, or logs. Do not run seeders as part of this procedure.

## 1. Start services and check health

From `apps/web-php`, confirm Laravel's configured moderation endpoint and DB
branch privately, then clear cached config:

```powershell
php artisan config:clear
php artisan migrate:status
```

Start FastAPI from `apps/ai-service` in another terminal, using the project's
documented local command, then check:

```powershell
Invoke-RestMethod http://127.0.0.1:8001/health
```

The health response must contain `"status": "ok"`. Start Laravel with
`php artisan serve` from `apps/web-php`.

## 2. Create a temporary API client without displaying its key

In the Laravel PowerShell terminal, generate a one-run key in memory and store
only its SHA-256 hash in the dev/test database. The Tinker command does not
print the raw key:

```powershell
$bytes = New-Object byte[] 32
$rng = [Security.Cryptography.RandomNumberGenerator]::Create()
$rng.GetBytes($bytes)
$rng.Dispose()
$env:EXTERNAL_TEST_API_KEY = -join ($bytes | ForEach-Object { $_.ToString('x2') })
$env:EXTERNAL_TEST_CLIENT_NAME = 'p1-e2e-' + [guid]::NewGuid().ToString('N')
php artisan tinker --execute='App\Models\ApiClient::create(["name" => getenv("EXTERNAL_TEST_CLIENT_NAME"), "key_hash" => hash("sha256", getenv("EXTERNAL_TEST_API_KEY")), "is_active" => true]);'
```

Set `EXTERNAL_TEST_STREAM_ID` to an existing stream ID in the dev/test database.
If there is no stream, stop and confirm before creating or seeding data. Use a
unique idempotency key for each new test comment:

```powershell
$env:EXTERNAL_TEST_STREAM_ID = 'REPLACE_WITH_DEV_TEST_STREAM_ID'
$key = 'p1-e2e-' + [guid]::NewGuid().ToString('N')
$headers = @{
    'X-API-Key' = $env:EXTERNAL_TEST_API_KEY
    'Idempotency-Key' = $key
}
$body = @{
    stream_id = [int]$env:EXTERNAL_TEST_STREAM_ID
    author_name = 'P1 E2E'
    body = 'Please review these links https://first.example/test https://second.example/test'
} | ConvertTo-Json
$response = Invoke-RestMethod -Method Post `
    -Uri http://127.0.0.1:8000/api/v1/external/comments `
    -Headers $headers -ContentType 'application/json' -Body $body
$response.comment.status
```

The FastAPI multiple-link rule returns a high score without waiting for Ollama;
Laravel should save this comment as `pending_review`, with
`moderation_source=ai` and a single `ai_moderate` log. FastAPI returns only
`spam_score`, `targeted_abuse_score`, `label`, and `reason`; Laravel applies
the room threshold and never lets the AI set `hidden`. Send the exact same request again with the same
`$key`; it should return `duplicate: true`. Reuse the key with a different body
and expect HTTP 409. These retries must not add another comment or moderation
log.

## 3. Verify database persistence without printing secrets

Use the idempotency key from the current PowerShell session to query only the
comment fields and count its audit logs:

```powershell
$env:EXTERNAL_TEST_IDEMPOTENCY_KEY = $key
php artisan tinker --execute='$comment = App\Models\Comment::where("idempotency_key", getenv("EXTERNAL_TEST_IDEMPOTENCY_KEY"))->firstOrFail(); echo json_encode(["id" => $comment->id, "status" => $comment->status, "spam_score" => $comment->spam_score, "moderation_source" => $comment->moderation_source, "log_count" => $comment->moderationLogs()->count()]);'
```

Expected: one comment, a numeric `spam_score`, `moderation_source=ai`, and
exactly one `ai_moderate` log. Leave this uniquely keyed test comment in the
dev/test database as E2E evidence. Disable the temporary API client after the
run; never print or persist its raw key.

## 4. Verify AI outage fallback

For a reproducible timeout, start a second FastAPI process on port `8002`:

```powershell
$env:SIMULATE_ERROR_MODE = 'timeout'
$env:SIMULATE_TIMEOUT_SECONDS = '4'
uvicorn main:app --host 127.0.0.1 --port 8002
```

In a second Laravel terminal (from `apps/web-php`), temporarily set the AI URL
and start another server:

```powershell
$env:AI_SERVICE_URL = 'http://127.0.0.1:8002'
$env:AI_SERVICE_TIMEOUT = '3'
php artisan serve --host 127.0.0.1 --port 8011
```

Submit a new comment to port `8011` with a fresh `Idempotency-Key`. Laravel's outbound AI request must
stop waiting at its configured timeout even if the simulation is still
running; the endpoint must then persist `pending_review`,
`moderation_source=fallback_pending`, and exactly one `fallback_pending`
moderation log. `AI_SERVICE_TIMEOUT` bounds only the outbound AI request; the
complete Laravel response also includes Neon writes and can take longer,
especially after a free-tier compute wake-up. Record the total duration
separately rather than treating the AI timeout as an end-to-end SLO. Stop the
simulation and clear the temporary environment variables after the test.

## 5. Automated regression suite

From `apps/web-php`, run the feature suite. It uses an isolated SQLite test
database and fakes the HTTP transport, so it does not write to Neon:

```powershell
php artisan test
```

The focused tests cover threshold-based publication/review, the score/label/
reason response contract, bounded inference timeout, AI failure fallback,
persisted audit logs, idempotent retries (including unique-key collision
recovery), API-key non-disclosure, and refusal to seed demo accounts in
production.
