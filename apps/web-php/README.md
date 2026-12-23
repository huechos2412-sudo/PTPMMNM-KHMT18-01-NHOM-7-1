# Laravel core platform

Laravel 12, PHP 8.2+, and PostgreSQL are the supported baseline. The database
connection uses PostgreSQL `sslmode=require`; use Neon/Supabase connection
credentials and keep `.env` out of source control.

## Setup on Windows PowerShell

1. Install PHP 8.2+, Composer, and PostgreSQL client tools. Ensure PHP has
   `pdo_pgsql`, `openssl`, `mbstring`, and `fileinfo` enabled. Enable
   `pdo_sqlite` as well if you plan to run the automated test suite.
2. Create a database on Neon/Supabase (or another PostgreSQL provider), then
   copy this app's environment template:

   ```powershell
   cd apps/web-php
   Copy-Item .env.example .env -Force
   ```

   For a local PostgreSQL instance, create the database before migrating:

   ```powershell
   psql -U postgres -c "CREATE DATABASE livestream_moderation;"
   ```

3. Edit `.env` with the provider's host, database, username, password, and
   `DB_SSLMODE=require`. For Neon, set `DB_URL` to the connection URL supplied
   as `DATABASE_URL` by Neon CLI. The CLI writes that value to the repository
   root's `.env.local`, while Laravel reads `apps/web-php/.env`; keep both files
   private and never commit or print the connection URL. Keep
   `AI_SERVICE_URL=http://127.0.0.1:8001` for the local FastAPI service. The
   template selects `MODERATION_DRIVER=mock`, so the core can be demonstrated
   without FastAPI; set it to `http` to use the real service.
4. Install dependencies, generate the app key, run the schema and sample data:

   ```powershell
   composer install --no-interaction
   php artisan key:generate
   ```

5. Confirm the configured database is a disposable local/dev/test database, then check and run migrations:

   ```powershell
   php artisan config:clear
   php artisan migrate:status
   php artisan migrate
   ```

   For Neon, use a **dev/test branch**, never `production` for development or test data.

6. Only after verifying the target database is local/dev/test, create sample data:

   ```powershell
   php artisan db:seed
   ```

   The seeder creates demo accounts and streams with a fixed development password. It blocks `APP_ENV=production` unless the explicit `ALLOW_DEMO_SEEDING=true` override is set; never enable that override on production. This guard does not replace checking the database target. Demo comments are intentionally not seeded by default; run `php artisan db:seed --class=Database\\Seeders\\DemoCommentSeeder` only for an explicit dev/test sample chat.

7. Start the development server:

   ```powershell
   php artisan serve
   ```

   Open `http://127.0.0.1:8000`.

The four seeded users (`admin@example.com`, `moderator@example.com`,
`streamer@example.com`, `viewer@example.com`) all use the development-only
password `Password123!`. Change these credentials or remove sample users before
deploying. Public demo media URLs are used for the seed streams.

## Included behavior

- Register/login/logout with session regeneration, CSRF, login throttling, and
  viewer-only self-registration.
- Password recovery using a six-digit email OTP, stored hashed, expiring after
  10 minutes, with a 60-second resend cooldown and limited verification attempts.
- Role policies: admins bypass policies, moderators review comments, and
  streamers create/edit their own rooms including spam threshold.
- Public room pages with MP4/HLS video sources, escaped Blade comments, private
  pending-review notices for their author, and cursor polling every 3 seconds
  in the foreground (4 seconds in the background). Polling failures use
  exponential backoff with jitter up to 30 seconds and clear after a successful
  response; cursor polling remains available when the optional push channel is
  disabled or disconnected.
- Idempotent authenticated comment submission with a generated
  `Idempotency-Key`; whitespace-only bodies are rejected.
- `ModerationClientInterface` selects `MockModerationClient` or
  `HttpModerationClient` with `MODERATION_DRIVER`; use `http` for local Ollama
  model moderation through FastAPI. Transport and invalid-response failures
  fail closed to `pending_review`/`fallback_pending`.
- Moderation is synchronous. Retrying a comment with the same idempotency key
  returns its stored status without creating another comment or resending it
  to the AI service; a timed-out decision remains for manual review.
- Filterable moderation queue at `/moderation`, with comment action history
  and audit logs for approve/hide/restore actions.
- Admin-only statistics at `/admin/statistics`.
- External comment API at `POST /api/v1/external/comments`; it authenticates
  against active `api_clients` using SHA-256 key hashes and requires an
  `Idempotency-Key` header. See [the shared contract](../../docs/CONTRACT.md)
  and [`../external-client/README.md`](../external-client/README.md).

To provision an external API client, generate a random key in a trusted
environment, insert only `hash('sha256', $rawKey)` into `api_clients.key_hash`,
and deliver the raw key to the caller once using a secret manager. Never put
the raw key in `.env`, source control, or frontend code.

For production, configure HTTPS, secure cookies, a secret application key,
managed database backups, rate limits, monitoring, and non-demo credentials.
The app's seed accounts/password and third-party media sources are for local
development only.

Run the automated feature tests with `php artisan test`.

## Gmail delivery for password recovery

The default `MAIL_MAILER=log` writes email content to the application log and
does not deliver it to Gmail. To send recovery OTPs, configure the app's private
`apps/web-php/.env` with Gmail SMTP and a Google App Password (not the Gmail
account password):

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=tls
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=your-address@gmail.com
MAIL_PASSWORD=your-google-app-password
MAIL_FROM_ADDRESS=your-address@gmail.com
MAIL_FROM_NAME=LiveGuard
```

Enable 2-Step Verification on the Google account and create an App Password.
Keep these values out of source control and clear cached Laravel configuration
after changing them with `php artisan config:clear`.
