<?php

namespace App\Services;

use App\Contracts\ModerationClientInterface;
use App\DTO\ModerationDecision;
use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CommentModerationService
{
    private const AUTO_BLOCK_TARGETED_ABUSE_THRESHOLD = 0.80;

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
                'streamer_name' => $stream->owner()->value('name'),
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

        $requiresReview = $decision->spamScore >= (float) $stream->spam_threshold
            || $decision->targetedAbuseScore >= self::AUTO_BLOCK_TARGETED_ABUSE_THRESHOLD;
        $this->persistDecision(
            $comment,
            status: $requiresReview ? 'pending_review' : 'published',
            spamScore: $decision->spamScore,
            source: 'ai',
            action: 'ai_moderate',
            reason: $this->decisionReason($decision),
        );

        if (
            $authorId !== null
            && $decision->targetedAbuseScore >= self::AUTO_BLOCK_TARGETED_ABUSE_THRESHOLD
        ) {
            $this->applyAutomaticChannelBlock(
                $comment,
                $stream,
                $authorId,
                $decision->targetedAbuseScore,
            );
        }
    }

    private function applyAutomaticChannelBlock(
        Comment $comment,
        Stream $stream,
        int $authorId,
        float $targetedAbuseScore,
    ): void {
        $owner = $stream->owner()->first();
        $author = User::query()->find($authorId);
        if (
            ! $owner
            || ! $author
            || ! $author->hasRole('viewer')
            || $owner->id === $authorId
            || $owner->hasRole('admin')
        ) {
            return;
        }

        DB::transaction(function () use ($owner, $authorId, $comment, $targetedAbuseScore): void {
            $inserted = DB::table('channel_blocks')->insertOrIgnore([
                'streamer_id' => $owner->id,
                'blocked_user_id' => $authorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                return;
            }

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
                'new_reason' => sprintf(
                    'AI phát hiện công kích cá nhân nhắm vào streamer (độ tin cậy %.2f); tự động chặn khỏi kênh.',
                    $targetedAbuseScore,
                ),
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
        $reasons = [];
        if ($decision->label !== null) {
            $reasons[] = 'AI label: '.$decision->label;
        }

        if ($decision->targetedAbuseScore >= 0.3) {
            $reasons[] = sprintf('AI targeted abuse score: %.2f', $decision->targetedAbuseScore);
        }

        if ($decision->reason !== null) {
            $reasons[] = $decision->reason;
        }

        return $reasons === [] ? null : implode('. ', $reasons);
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
