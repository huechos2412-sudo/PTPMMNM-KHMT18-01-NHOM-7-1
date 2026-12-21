<?php

namespace App\Services;

use App\Contracts\ModerationClientInterface;
use App\DTO\ModerationDecision;
use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CommentModerationService
{
    private const AUTO_BLOCK_SPAM_COUNT = 3;

    public function moderate(
        Comment $comment,
        Stream $stream,
        ?int $authorId,
        ModerationClientInterface $moderationClient,
    ): void {
        try {
            $recentHashes = $stream->comments()
                ->where('id', '<', $comment->id)
                ->where('status', 'published')
                ->orderByDesc('id')
                ->limit(10)
                ->pluck('body')
                ->map(fn (string $body): string => 'sha256:'.hash('sha256', $body))
                ->values()
                ->all();

            $decision = $moderationClient->moderate([
                'comment_id' => $comment->id,
                'stream_id' => $stream->id,
                'author_id' => $authorId,
                'text' => $comment->body,
                'threshold' => (float) $stream->spam_threshold,
                'moderation_profile' => $stream->moderation_profile,
                'audience_rating' => $stream->audience_rating,
                'link_policy' => $stream->link_policy,
                'recent_hashes' => $recentHashes,
            ]);
        } catch (Throwable $exception) {
            $failureReason = $this->fallbackReason($exception);
            Log::warning('AI moderation failed; comment held for manual review.', [
                'comment_id' => $comment->id,
                'source' => 'fallback_pending',
                'failure_reason' => $failureReason,
                'exception_type' => $exception::class,
            ]);

            $this->persistDecision(
                $comment,
                status: 'pending_review',
                spamScore: null,
                source: 'fallback_pending',
                action: 'fallback_pending',
                reason: $failureReason,
            );

            return;
        }

        $this->persistDecision(
            $comment,
            status: $decision->spamScore >= (float) $stream->spam_threshold
                ? 'pending_review'
                : 'published',
            spamScore: $decision->spamScore,
            source: 'ai',
            action: 'ai_moderate',
            reason: $this->decisionReason($decision),
        );

        if (
            $authorId !== null
            && $decision->spamScore >= (float) $stream->spam_threshold
        ) {
            $this->applyAutomaticChannelBlock($comment, $stream, $authorId);
        }
    }

    private function applyAutomaticChannelBlock(
        Comment $comment,
        Stream $stream,
        int $authorId,
    ): void {
        $owner = $stream->owner()->first();
        if (! $owner || $owner->id === $authorId || $owner->hasRole('admin')) {
            return;
        }

        $spamCommentCount = Comment::query()
            ->where('user_id', $authorId)
            ->whereIn('stream_id', function ($query) use ($owner): void {
                $query->select('id')
                    ->from('streams')
                    ->where('owner_id', $owner->id);
            })
            ->where('spam_score', '>=', (float) $stream->spam_threshold)
            ->count();

        if ($spamCommentCount < self::AUTO_BLOCK_SPAM_COUNT) {
            return;
        }

        $alreadyBlocked = DB::table('channel_blocks')
            ->where('streamer_id', $owner->id)
            ->where('blocked_user_id', $authorId)
            ->exists();
        if ($alreadyBlocked) {
            return;
        }

        DB::transaction(function () use ($owner, $authorId, $comment): void {
            DB::table('channel_blocks')->insertOrIgnore([
                'streamer_id' => $owner->id,
                'blocked_user_id' => $authorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('channel_subscriptions')
                ->where('streamer_id', $owner->id)
                ->where('subscriber_id', $authorId)
                ->delete();

            ModerationLog::create([
                'comment_id' => $comment->id,
                'actor_id' => null,
                'actor_role' => 'system',
                'action' => 'auto_block',
                'old_status' => $comment->status,
                'new_status' => $comment->status,
                'old_reason' => null,
                'new_reason' => 'Tự động chặn người dùng sau 3 bình luận vi phạm.',
            ]);
        });
    }

    private function fallbackReason(Throwable $exception): string
    {
        if ($exception instanceof ConnectionException) {
            $detail = 'AI request timed out or the service could not be reached';
        } elseif (preg_match('/^AI moderation service returned HTTP ([1-5][0-9]{2})$/', $exception->getMessage(), $matches) === 1) {
            $detail = 'AI service returned HTTP '.$matches[1];
        } elseif ($exception instanceof \UnexpectedValueException) {
            $detail = 'AI response did not match the moderation contract';
        } else {
            $detail = 'AI moderation failed ('.$exception::class.')';
        }

        return 'Fallback (source: fallback_pending): '.$detail.'; manual review required.';
    }

    private function decisionReason(ModerationDecision $decision): ?string
    {
        if ($decision->label === null) {
            return $decision->reason;
        }

        return 'AI label: '.$decision->label
            .($decision->reason === null ? '' : '. '.$decision->reason);
    }

    private function persistDecision(
        Comment $comment,
        string $status,
        ?float $spamScore,
        string $source,
        string $action,
        ?string $reason,
    ): void {
        DB::transaction(function () use ($comment, $status, $spamScore, $source, $action, $reason): void {
            $lockedComment = Comment::query()->lockForUpdate()->findOrFail($comment->id);
            $oldStatus = $lockedComment->status;
            $oldReason = $lockedComment->moderationLogs()->latest('id')->value('new_reason');

            $lockedComment->forceFill([
                'status' => $status,
                'spam_score' => $spamScore,
                'moderation_source' => $source,
            ])->save();

            ModerationLog::create([
                'comment_id' => $lockedComment->id,
                'actor_id' => null,
                'action' => $action,
                'old_status' => $oldStatus,
                'new_status' => $status,
                'old_reason' => $oldReason,
                'new_reason' => $reason,
            ]);
        });

        $comment->refresh();
    }
}
