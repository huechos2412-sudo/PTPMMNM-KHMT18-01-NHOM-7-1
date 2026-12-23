<?php

namespace App\Services;

use App\Contracts\ModerationClientInterface;
use App\DTO\CommentModerationOutcome;
use App\DTO\ModerationDecision;
use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use App\Models\User;
use App\Support\ModerationThresholdLevel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CommentModerationService
{
    public function moderate(
        Comment $comment,
        Stream $stream,
        ?int $authorId,
        ModerationClientInterface $moderationClient,
    ): CommentModerationOutcome {
        $repeatCount = $authorId === null
            ? 0
            : $stream->comments()
                ->where('id', '<', $comment->id)
                ->where('user_id', $authorId)
                ->where('body', $comment->body)
                ->count();

        $stream->refresh();
        $appliedThreshold = (float) $stream->spam_threshold;
        $thresholdLevel = ModerationThresholdLevel::fromThreshold($appliedThreshold);
        $author = $authorId === null ? null : User::query()->find($authorId);
        $bypassAi = $authorId === $stream->owner_id
            || $author?->hasRole('admin') === true;

        if ($bypassAi) {
            $bypassReason = $authorId === $stream->owner_id
                ? 'Chủ kênh gửi bình luận trong phòng của mình; tự động công bố.'
                : 'Admin có quyền quản lý phòng; tự động công bố.';
            $this->persistDecision(
                $comment,
                status: 'published',
                spamScore: null,
                source: 'manual',
                action: $authorId === $stream->owner_id ? 'owner_published' : 'admin_published',
                reason: $bypassReason,
                metadata: [
                    'spam_score' => null,
                    'applied_threshold' => $appliedThreshold,
                    'threshold_level' => $thresholdLevel,
                    'source' => 'manual',
                ],
            );

            return new CommentModerationOutcome(
                repeatSpamWarning: false,
                autoBlocked: false,
                repeatSpamBlocked: false,
                repeatCount: $repeatCount + 1,
            );
        }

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
                'repeat_count' => $repeatCount,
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
                metadata: [
                    'spam_score' => null,
                    'applied_threshold' => $appliedThreshold,
                    'threshold_level' => $thresholdLevel,
                    'source' => 'fallback',
                ],
            );

            return new CommentModerationOutcome(
                repeatSpamWarning: false,
                autoBlocked: false,
                repeatSpamBlocked: false,
                repeatCount: $repeatCount + 1,
            );
        }

        $autoBanThreshold = $this->autoBanThreshold();
        $autoBlocked = $authorId !== null
            && $decision->spamScore >= $autoBanThreshold
            && $this->persistAutomaticChannelBlock(
                $comment,
                $stream,
                $authorId,
                $decision,
                $appliedThreshold,
                $thresholdLevel,
                $autoBanThreshold,
            );
        if ($autoBlocked) {
            return new CommentModerationOutcome(
                repeatSpamWarning: false,
                autoBlocked: true,
                repeatSpamBlocked: false,
                repeatCount: $repeatCount + 1,
            );
        }

        $requiresReview = $decision->spamScore >= $appliedThreshold
            || $repeatCount >= 1;
        $this->persistDecision(
            $comment,
            status: $requiresReview ? 'pending_review' : 'published',
            spamScore: $decision->spamScore,
            source: 'ai',
            action: 'ai_moderate',
            reason: $this->decisionReason($decision),
            metadata: [
                'spam_score' => $decision->spamScore,
                'applied_threshold' => $appliedThreshold,
                'threshold_level' => $thresholdLevel,
                'source' => 'ai',
            ],
        );

        $repeatSpamWarning = $repeatCount === 1;
        if ($repeatSpamWarning) {
            $this->persistRepeatSpamWarning($comment);
        }

        $repeatSpamBlocked = false;
        if ($authorId !== null && $repeatCount >= 2) {
            $repeatSpamBlocked = $this->applyAutomaticChannelBlock(
                $comment,
                $stream,
                $authorId,
                'AI phát hiện bình luận giống nhau được gửi 3 lần; tự động chặn khỏi kênh.',
            );
        }

        return new CommentModerationOutcome(
            repeatSpamWarning: $repeatSpamWarning,
            autoBlocked: false,
            repeatSpamBlocked: $repeatSpamBlocked,
            repeatCount: $repeatCount + 1,
        );
    }

    private function applyAutomaticChannelBlock(
        Comment $comment,
        Stream $stream,
        int $authorId,
        string $reason,
    ): bool {
        $owner = $stream->owner()->first();
        $author = User::query()->find($authorId);
        if (
            ! $owner
            || ! $author
            || ! $author->hasRole('viewer')
            || $owner->id === $authorId
            || $owner->hasRole('admin')
        ) {
            return false;
        }

        return DB::transaction(function () use ($owner, $authorId, $comment, $reason): bool {
            $inserted = DB::table('channel_blocks')->insertOrIgnore([
                'streamer_id' => $owner->id,
                'blocked_user_id' => $authorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                return false;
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
                'new_reason' => $reason,
            ]);

            return true;
        });
    }

    private function persistRepeatSpamWarning(Comment $comment): void
    {
        DB::transaction(function () use ($comment): void {
            $lockedComment = Comment::query()->lockForUpdate()->findOrFail($comment->id);
            $oldReason = $lockedComment->moderationLogs()->latest('id')->value('new_reason');

            ModerationLog::create([
                'comment_id' => $lockedComment->id,
                'actor_id' => null,
                'actor_role' => 'system',
                'action' => 'repeat_spam_warning',
                'old_status' => $lockedComment->status,
                'new_status' => $lockedComment->status,
                'old_reason' => $oldReason,
                'new_reason' => 'AI phát hiện bình luận giống nhau được gửi lần thứ 2; cảnh báo lần 1.',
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

        if ($decision->reason !== null) {
            $reasons[] = $decision->reason;
        }

        return $reasons === [] ? null : implode('. ', $reasons);
    }

    private function autoBanThreshold(): float
    {
        $threshold = (float) config('services.moderation.auto_ban_threshold', 0.92);
        if (
            ! is_finite($threshold)
            || $threshold <= ModerationThresholdLevel::maximumThreshold()
            || $threshold > 1
        ) {
            throw new \LogicException('Moderation auto-ban threshold must be above all review levels and at most 1.');
        }

        return $threshold;
    }

    private function persistAutomaticChannelBlock(
        Comment $comment,
        Stream $stream,
        int $authorId,
        ModerationDecision $decision,
        float $appliedThreshold,
        string $thresholdLevel,
        float $autoBanThreshold,
    ): bool {
        return DB::transaction(function () use (
            $comment,
            $stream,
            $authorId,
            $decision,
            $appliedThreshold,
            $thresholdLevel,
            $autoBanThreshold,
        ): bool {
            $users = User::query()
                ->whereKey([$stream->owner_id, $authorId])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $owner = $users->get($stream->owner_id);
            $author = $users->get($authorId);

            if (
                ! $owner
                || ! $author
                || $owner->id === $author->id
                || $owner->hasRole('admin')
                || ! $author->hasRole('viewer')
            ) {
                return false;
            }

            $lockedComment = Comment::query()->lockForUpdate()->findOrFail($comment->id);
            $oldStatus = $lockedComment->status;
            $oldReason = $lockedComment->moderationLogs()->latest('id')->value('new_reason');
            $reason = sprintf(
                'AI spam_score %.2f đạt ngưỡng tự động chặn %.2f.',
                $decision->spamScore,
                $autoBanThreshold,
            );
            if ($decision->reason !== null) {
                $reason .= ' '.$decision->reason;
            }

            $lockedComment->forceFill([
                'status' => 'hidden',
                'spam_score' => $decision->spamScore,
                'moderation_source' => 'ai',
            ])->save();

            DB::table('channel_blocks')->insertOrIgnore([
                'streamer_id' => $owner->id,
                'blocked_user_id' => $author->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('channel_subscriptions')
                ->where('streamer_id', $owner->id)
                ->where('subscriber_id', $author->id)
                ->delete();

            ModerationLog::create([
                'comment_id' => $lockedComment->id,
                'actor_id' => null,
                'actor_role' => 'system',
                'action' => 'auto_ban_triggered',
                'old_status' => $oldStatus,
                'new_status' => 'hidden',
                'old_reason' => $oldReason,
                'new_reason' => $reason,
                'metadata' => [
                    'spam_score' => $decision->spamScore,
                    'applied_threshold' => $appliedThreshold,
                    'threshold_level' => $thresholdLevel,
                    'source' => 'ai',
                    'auto_ban_threshold' => $autoBanThreshold,
                ],
            ]);

            return true;
        });
    }

    private function persistDecision(
        Comment $comment,
        string $status,
        ?float $spamScore,
        string $source,
        string $action,
        ?string $reason,
        array $metadata,
    ): void {
        DB::transaction(function () use ($comment, $status, $spamScore, $source, $action, $reason, $metadata): void {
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
                'metadata' => $metadata,
            ]);
        });

        $comment->refresh();
    }
}
