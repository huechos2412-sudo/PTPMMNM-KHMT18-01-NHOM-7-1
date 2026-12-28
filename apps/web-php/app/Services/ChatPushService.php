<?php

namespace App\Services;

use App\Models\Comment;
use App\Models\Stream;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ChatPushService
{
    public function clientSettings(Stream $stream, ?User $user, bool $canInspect): array
    {
        if (! $this->enabled()) {
            return ['url' => '', 'token' => ''];
        }

        $expiresAt = now()->addMinutes(15)->timestamp;

        return [
            'url' => rtrim((string) config('services.chat_push.public_url'), '/')
                .'/streams/'.$stream->id.'/events',
            'token' => $this->signClientToken([
                'stream_id' => (int) $stream->id,
                'user_id' => $user ? (int) $user->id : null,
                'can_inspect' => $canInspect,
                'exp' => $expiresAt,
            ]),
        ];
    }

    public function publishCommentCreated(
        Stream $stream,
        Comment $comment,
        ?string $clientTempId = null,
    ): void {
        $this->publish([
            'event_id' => (string) Str::uuid(),
            'stream_id' => (int) $stream->id,
            'event' => 'comment.created',
            'visibility' => $comment->status === 'published' ? 'public' : 'reviewers_or_author',
            'comment_id' => (int) $comment->id,
            'status' => $comment->status,
            'author_id' => $comment->user_id ? (int) $comment->user_id : null,
            'client_temp_id' => $clientTempId,
        ]);
    }

    public function publishCommentChanged(
        Stream $stream,
        Comment $comment,
        string $event,
        string $previousStatus,
        bool $deleted = false,
    ): void {
        $isPublicChange = $previousStatus === 'published' || $comment->status === 'published';

        $this->publish([
            'event_id' => (string) Str::uuid(),
            'stream_id' => (int) $stream->id,
            'event' => $event,
            'visibility' => $isPublicChange ? 'public' : 'reviewers_or_author',
            'comment_id' => (int) $comment->id,
            'status' => $comment->status,
            'previous_status' => $previousStatus,
            'deleted' => $deleted,
            'author_id' => $comment->user_id ? (int) $comment->user_id : null,
        ]);
    }

    public function publishStreamStatus(Stream $stream): void
    {
        $this->publish([
            'event_id' => (string) Str::uuid(),
            'stream_id' => (int) $stream->id,
            'event' => 'stream.status_changed',
            'visibility' => 'public',
            'stream_status' => $stream->status,
            'is_live' => (bool) $stream->is_live,
        ]);
    }

    public function publishUserBlocked(Stream $stream, int $userId, ?string $reason = null): void
    {
        $this->publish([
            'event_id' => (string) Str::uuid(),
            'stream_id' => (int) $stream->id,
            'event' => 'user.blocked',
            'visibility' => 'reviewers_or_author',
            'author_id' => $userId,
            'is_blocked' => true,
            'reason' => $reason ?: 'Bạn đã bị chặn bình luận trên kênh này.',
        ]);
    }

    public function enabled(): bool
    {
        return filled(config('services.chat_push.internal_url'))
            && filled(config('services.chat_push.public_url'))
            && filled(config('services.chat_push.secret'));
    }

    private function publish(array $event): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            $response = Http::timeout(0.5)
                ->connectTimeout(0.2)
                ->withHeaders([
                    'X-Chat-Push-Token' => (string) config('services.chat_push.secret'),
                ])
                ->post(rtrim((string) config('services.chat_push.internal_url'), '/').'/internal/events', $event);
        } catch (ConnectionException $exception) {
            Log::warning('Chat push sidecar is unavailable; cursor polling remains active.', [
                'event' => $event['event'],
                'stream_id' => $event['stream_id'],
            ]);

            return;
        }

        if ($response->failed()) {
            Log::warning('Chat push sidecar rejected an event; cursor polling remains active.', [
                'event' => $event['event'],
                'stream_id' => $event['stream_id'],
                'http_status' => $response->status(),
            ]);
        }
    }

    private function signClientToken(array $claims): string
    {
        $encodedClaims = rtrim(strtr(base64_encode(json_encode(
            $claims,
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        )), '+/', '-_'), '=');
        $signature = hash_hmac(
            'sha256',
            $encodedClaims,
            (string) config('services.chat_push.secret'),
            true,
        );

        return $encodedClaims.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }
}
