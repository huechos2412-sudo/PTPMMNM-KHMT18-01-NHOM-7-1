# Core Platform Contracts

## Moderation service

The web application calls `POST {AI_SERVICE_URL}/v1/moderate` with JSON and a
timeout no longer than the configured `AI_SERVICE_TIMEOUT`.

Request:

```json
{
  "comment_id": 42,
  "stream_id": 12,
  "author_id": 34,
  "streamer_name": "Tên người livestream",
  "text": "Bình luận cần kiểm duyệt",
  "threshold": 0.6,
  "repeat_count": 1,
  "recent_hashes": ["sha256:4e07408562bedb8b60ce05c1decfe3ad16b72230967de01f640b7e4729b49fce"]
}
```

`comment_id` and `stream_id` are database integer IDs. `author_id` is nullable
for comments submitted by an external API client. `streamer_name` identifies
the person currently livestreaming and is optional for older clients.
`recent_hashes` contains hashes only, never raw recent comment text.
`repeat_count` is the number of previous comments by the same authenticated
author in the same stream with the exact same body. A count of one or more
forces the AI to classify the comment as repeated spam. Laravel sends the
second identical comment to review as warning 1 and automatically blocks the
viewer when the third identical comment is received.
`threshold` is included as analysis context for older service versions; the AI
service must not choose a database status.

The model receives the streamer name as untrusted identity context alongside
the comment. In addition to keyword/rule matches, it considers whether vague
or indirect hostile remarks are directed at the streamer in the live-chat
context. Constructive criticism of gameplay, ideas, or the stream itself is
not a personal attack unless the comment also insults or degrades the person.

Successful response:

```json
{
  "spam_score": 0.08,
  "label": "normal",
  "reason": null
}
```

`spam_score` is a number from 0 through 1. `label` is `normal`, `spam`, or
`review`; `reason` is a nullable human-readable explanation. These three fields
are the complete moderation response contract. The AI service never chooses a
database status.

Laravel reads the room's current `spam_threshold` from PostgreSQL and applies
`spam_score >= spam_threshold` as `pending_review`; lower scores become
`published`. The four UI levels map to `low=0.80`, `medium=0.60` (default),
`high=0.40`, and `strict=0.25`. A successful AI score at or above the separate
`MODERATION_AUTO_BAN_THRESHOLD` (default `0.92`) hides the triggering comment
and blocks that authenticated viewer from the channel. This rule only applies
to viewer authors; it never auto-blocks streamers, admins, or fallback
decisions. Fallback retains `pending_review` and never creates a channel block.

Missing or invalid contract fields, timeouts, and unavailable AI service fail
closed: the web application stores the comment as `pending_review` with
`moderation_source=fallback_pending`.

The Laravel `ModerationClientInterface` is the integration seam. Select the
local `MockModerationClient` or `HttpModerationClient` with
`MODERATION_DRIVER=mock|http`. Transport failures and invalid responses are
held for manual review with `moderation_source=fallback_pending`.

## PostgreSQL tables

| Table | Core columns |
|---|---|
| `users` | `id`, `name`, `email`, `password`, `role` (`viewer`, `streamer`, `moderator`, `admin`) |
| `streams` | `id`, `owner_id`, `title`, `description`, `stream_source_url`, `status` (`draft`, `live`, `ended`), `visibility` (`public`, `hidden`), nullable `deleted_at`, `is_live`, `spam_threshold`, `media_type` |
| `comments` | `id`, `stream_id`, nullable `user_id`, nullable `external_author_name`, `body`, `status` (`published`, `pending_review`, `hidden`), nullable `spam_score`, `moderation_source` (`ai`, `manual`, `fallback_pending`), unique `idempotency_key`, timestamps, nullable `deleted_at` |
| `moderation_logs` | `id`, `comment_id`, nullable `actor_id`, nullable `actor_role`, `action`, `old_status`, `new_status`, `old_reason`, `new_reason`, nullable JSON `metadata`, `created_at` |
| `api_clients` | `id`, `name`, unique `key_hash`, `is_active`, `created_at` |
| `channel_subscriptions` | `id`, `subscriber_id`, `streamer_id`, unique pair, timestamps |
| `channel_blocks` | `id`, `streamer_id`, `blocked_user_id`, unique pair, timestamps |
| `content_action_logs` | `id`, nullable `actor_id`, `actor_role`, `target_type`, `target_id`, `action` (`hide`, `unhide`, `delete`), `created_at` |

`GET /channels/{streamer}` renders the channel page. The current schema has no
separate VOD table: ended `streams` rows with `media_type=video` appear in the
Video tab. Hidden streams and soft-deleted rows are excluded from public
discovery, search, channel pages, and direct playback. The channel owner and
admin can inspect those rows on the channel page. Streamers may hide or
soft-delete their own content; admins may do so for any streamer. Each content
action records the actor ID, role snapshot, target type/ID, and action.

Channel subscriptions populate the sidebar. A streamer block removes the
blocked user's subscription and filters that streamer's content out of
discovery/search/sidebar; channel pages, stream details, comments, polling, and
moderation endpoints reject the blocked user. Admin access bypasses channel
blocks for system administration. Only the channel owner can manage its block
list; viewers and moderators cannot hide or delete stream content.

Stream owners and admins may manually hide or soft-delete any comment in the
scoped stream, regardless of its prior moderation status. These actions set the
comment to `hidden`/`manual` and write `manual_hide` or `manual_delete` rows to
`moderation_logs`, including `actor_role` and a short reason. Moderators retain
their existing review actions but do not receive the owner/admin delete action.
Browser action requests send `Accept: application/json` and `X-CSRF-TOKEN` to
the existing hide, delete, approve, or restore routes. Successful JSON responses
contain `ok`, `comment_id`, `status`, `deleted`, and ISO-8601 `updated_at`;
`deleted` is true only for soft deletion. Requests without JSON negotiation keep
the existing redirect behavior. Authorization and stream scoping are identical
for both response formats.
Polling returns `deleted_ids` from the stream-scoped moderation-log cursor so
clients remove soft-deleted comments without a page refresh; hidden comments
continue to use the normal hidden-status update path. AI score, applied room
threshold, selected level, and source (`ai` or `fallback`) are stored in log
metadata for comparison. An approval is recorded as `manual_approve`.

The public feed is ordered by `comments.id` and exposes only `published`
comments. Polling uses `after_id` for new comments and
`after_moderation_log_id` for status transitions, so an approved older comment
can enter an already-open feed and a hidden comment can be removed from it.
The response carries published `comments` and `comment_updates`, scoped
`moderation_comments` for authorized reviewers, `removed_ids` for hidden
comments viewers cannot access, `deleted_ids` for soft-deleted comments, and
the next values for both cursors.
The chat displays these as two live streams: approved comments and updates go
to the public chat, while pending or hidden comments go only to the separate
moderation queue. Once approved, a pending comment appears in public chat.
Viewers do not receive pending or hidden comment data, including their own
pending comments, through the page, comment-write response, or polling API.

### Optional SSE push

The optional `apps/chat-push/` sidecar is a low-latency notification transport;
Laravel/PostgreSQL remains the durable source of truth. If it is unavailable or
not configured, the browser continues using the same two-cursor polling
endpoint. When push is connected, polling still runs periodically to reconcile
missed notifications.

The SSE endpoint is
`GET {CHAT_PUSH_PUBLIC_URL}/streams/{stream_id}/events` with a signed, short-lived
`Authorization: Bearer <room-token>`. Laravel issues tokens only after the
stream page or token-refresh endpoint applies the existing visibility, block,
and `inspectModeration` checks. The token scopes one `stream_id` and carries
only `user_id`, `can_inspect`, and expiry. The sidecar verifies the HMAC and
rejects a token used for another room.

Laravel posts change notifications to
`POST {CHAT_PUSH_INTERNAL_URL}/internal/events` with the shared
`X-Chat-Push-Token` secret. That secret must be identical in both processes,
must not be sent to a browser, and must not be logged. The event payload is
metadata only; it never includes comment text, author names, AI reasons, or
moderation bodies:

```json
{
  "event_id": "uuid",
  "stream_id": 12,
  "event": "comment.created",
  "visibility": "public",
  "comment_id": 84,
  "status": "published",
  "author_id": 34,
  "client_temp_id": "client-generated-uuid"
}
```

Allowed event names are `comment.created`, `comment.updated`,
`comment.deleted`, and `stream.status_changed`. Visibility is `public`,
`reviewers`, `author`, or `reviewers_or_author`. The sidecar filters
pending/hidden notifications to room reviewers and/or the comment author;
client correlation IDs are returned only to that author. After any accepted
notification the browser immediately calls Laravel polling, which continues
to enforce RBAC and returns authorized data. `resync_required` is a sidecar
queue-overflow signal and makes clients poll immediately.

The SSE process is intentionally single-worker and in-memory for a one-host
demo. It is not a durable event bus; bounded queues, periodic cursor
reconciliation, and polling fallback cover disconnects and dropped events.
For multi-worker or multi-host deployment, replace the in-memory fanout with a
shared broker before scaling. Keep media/video delivery separate from both
chat persistence and push.

Moderation queues, actions, and history are scoped to a `stream_id`. A
streamer can inspect and moderate comments only on their own stream page.
Admins can inspect and act on a room queue only through that room's page;
the general `/moderation` listing is not available to admins. Moderators must
select one stream for `/moderation?stream_id=...`, and every action/history
request must carry the same `stream_id` as the comment. The current schema has
no per-stream moderator assignment table, so the moderator role remains
global; explicit stream scoping prevents mixed-room queue responses but does
not implement assignment-based authorization.

Stream lifecycle uses `draft`, `live`, and `ended`; `is_live` remains the
playback/listing flag. Streamers may have at most one `draft` or `live` stream.
Creation, activation, and ending serialize on the owner row in a database
transaction. The previous schema only stored `is_live`; during the lifecycle
migration, legacy offline videos are treated as ended VODs and other offline
media as drafts. This preserves existing video visibility but cannot determine
whether an old offline video was an unstarted draft.

## External comment API

First-party chat writes use the authenticated
`POST /streams/{stream}/comments` route with `X-CSRF-TOKEN`,
`Idempotency-Key`, and JSON `{ "body": "...", "client_temp_id": "<uuid>" }`.
The response echoes `client_temp_id`; it contains a comment only when the
current user is allowed to see it. The client uses that correlation ID to
replace its optimistic bubble when polling or the write response arrives.
Comment writes are limited per authenticated user, with a higher aggregate IP
ceiling for shared Radmin VPN addresses.

`POST /api/v1/external/comments` accepts JSON:

```json
{
  "stream_id": 12,
  "author_name": "External viewer",
  "body": "Hello from an external integration"
}
```

External integrations authenticate with `X-API-Key`. The SHA-256 hash of the
supplied key must match an active `api_clients.key_hash` record. Each comment
write must include a unique `Idempotency-Key` header; retries with the same key
and content return the original comment rather than creating a duplicate.
Reusing a key with different content returns HTTP 409. Successful responses
contain `comment` (`id`, `stream_id`, `author_name`, `body`, `status`,
`created_at`) and a `duplicate` boolean. Invalid authentication returns 401,
validation errors return 422, and AI outages fail closed to
`pending_review`/`fallback_pending`. Never store or log the raw API key.

Generate a random API key outside the application and store only its hash:

```php
$rawKey = bin2hex(random_bytes(32));
App\Models\ApiClient::create([
    'name' => 'Integration name',
    'key_hash' => hash('sha256', $rawKey),
    'is_active' => true,
]);
```

Deliver `$rawKey` to the integration through a secret manager; it cannot be
retrieved from the database later.

## Moderation and audit

The authenticated moderation queue is `/moderation`. Filters are
`stream_id`, `status`, `from`, and `to`; pagination preserves the active
filters. Approve, hide, and restore actions append `moderation_logs` records,
including the previous and new statuses and reasons. Admin-only statistics
are available at `/admin/statistics`.

An authenticated viewer is automatically blocked only when a successful AI
decision reaches `MODERATION_AUTO_BAN_THRESHOLD`. The triggering comment is
hidden, the subscription is removed, and an `auto_ban_triggered` log records
the score, applied threshold, level, source, and configured auto-ban threshold.
The streamer can review and remove that block from the channel block list.
