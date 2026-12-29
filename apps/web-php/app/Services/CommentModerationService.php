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
    public const REPEAT_BLOCK_MINUTES = 10;

    public function moderate(
        Comment $comment,
        Stream $stream,
        ?int $authorId,
        ModerationClientInterface $moderationClient,
        ?User $author = null,
    ): CommentModerationOutcome {
        $preFilter = app(CommentPreFilterService::class);
        $repeatCount = $preFilter->countRecentExactRepeats(
            $stream,
            $authorId,
            $comment->body,
            beforeCommentId: $comment->id,
            referenceTime: $comment->created_at ?? now(),
        );

        $appliedThreshold = (float) $stream->spam_threshold;
        $thresholdLevel = ModerationThresholdLevel::fromThreshold($appliedThreshold);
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

        if ($this->enforceLinkBanRule($comment, $stream, $authorId)) {
            return new CommentModerationOutcome(
                repeatSpamWarning: false,
                autoBlocked: true,
                repeatSpamBlocked: false,
                repeatCount: $repeatCount + 1,
            );
        }

        if ($this->enforceSelfHarmBanRule($comment, $stream, $authorId)) {
            return new CommentModerationOutcome(
                repeatSpamWarning: false,
                autoBlocked: true,
                repeatSpamBlocked: false,
                repeatCount: $repeatCount + 1,
            );
        }

        $spoonerismOutcome = $this->enforceSpoonerismRule($comment, $stream, $authorId);
        if ($spoonerismOutcome['matched']) {
            return new CommentModerationOutcome(
                repeatSpamWarning: ! $spoonerismOutcome['blocked'],
                autoBlocked: $spoonerismOutcome['blocked'],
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

            $recentRoomComments = $stream->comments()
                ->where('id', '<', $comment->id)
                ->where('status', 'published')
                ->orderByDesc('id')
                ->limit(5)
                ->pluck('body')
                ->reverse()
                ->values()
                ->all();

            $recentUserComments = $authorId === null
                ? []
                : $stream->comments()
                    ->where('user_id', $authorId)
                    ->where('id', '<', $comment->id)
                    ->where('created_at', '>=', ($comment->created_at ?? now())->copy()->subMinutes(10))
                    ->orderByDesc('id')
                    ->limit(5)
                    ->pluck('body')
                    ->reverse()
                    ->values()
                    ->all();

            $decision = $moderationClient->moderate([
                'comment_id' => $comment->id,
                'stream_id' => $stream->id,
                'author_id' => $authorId,
                'streamer_name' => $stream->owner()->value('name'),
                'stream_title' => $stream->title,
                'text' => $comment->body,
                'threshold' => (float) $stream->spam_threshold,
                'moderation_profile' => $stream->moderation_profile,
                'audience_rating' => $stream->audience_rating,
                'link_policy' => $stream->link_policy,
                'recent_hashes' => $recentHashes,
                'recent_user_comments' => $recentUserComments,
                'recent_room_comments' => $recentRoomComments,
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

            $fallbackStatus = $comment->status === 'published' ? 'published' : 'pending_review';
            $this->persistDecision(
                $comment,
                status: $fallbackStatus,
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

        $strikeBlocked = $this->enforceStrikeEscalation($comment, $stream, $authorId, $decision);
        if ($strikeBlocked) {
            return new CommentModerationOutcome(
                repeatSpamWarning: false,
                autoBlocked: true,
                repeatSpamBlocked: false,
                repeatCount: $repeatCount + 1,
            );
        }

        $repeatOutcome = $this->enforceRepeatSpamRule($comment, $stream, $authorId, $repeatCount);

        return new CommentModerationOutcome(
            repeatSpamWarning: $repeatOutcome['warning'],
            autoBlocked: false,
            repeatSpamBlocked: $repeatOutcome['blocked'],
            repeatCount: $repeatOutcome['total_count'],
        );
    }

    /**
     * Temporarily block a viewer who accumulates repeated AI-flagged violations
     * in the same stream within the rolling strike window.
     */
    private function enforceStrikeEscalation(
        Comment $comment,
        Stream $stream,
        ?int $authorId,
        ModerationDecision $decision,
    ): bool {
        $strikeMinScore = (float) config('services.moderation.strike_min_score', 0.60);
        $strikeThreshold = max(2, (int) config('services.moderation.strike_block_threshold', 3));
        $windowMinutes = max(1, (int) config('services.moderation.strike_window_minutes', 5));
        $blockMinutes = max(1, (int) config('services.moderation.strike_block_minutes', 15));

        if ($authorId === null || $decision->spamScore < $strikeMinScore) {
            return false;
        }

        $windowStart = ($comment->created_at ?? now())->copy()->subMinutes($windowMinutes);
        $strikeCount = $stream->comments()
            ->where('user_id', $authorId)
            ->where('moderation_source', 'ai')
            ->where('spam_score', '>=', $strikeMinScore)
            ->where('created_at', '>=', $windowStart)
            ->count();

        if ($strikeCount < $strikeThreshold) {
            return false;
        }

        $reason = sprintf(
            'Tích lũy %d bình luận vi phạm (spam_score >= %.2f) trong %d phút; tự động xóa và cấm vĩnh viễn khỏi kênh.',
            $strikeCount,
            $strikeMinScore,
            $windowMinutes,
        );
        if ($decision->reason !== null) {
            $reason .= ' '.$decision->reason;
        }

        $blocked = $this->applyAutomaticChannelBlock(
            $comment,
            $stream,
            $authorId,
            $reason,
            expiresAt: null,
            metadata: [
                'source' => 'strike_rule',
                'strike_count' => $strikeCount,
                'strike_min_score' => $strikeMinScore,
                'window_minutes' => $windowMinutes,
                'permanent' => true,
                'spam_score' => $decision->spamScore,
            ],
            hideComment: true,
            deleteComment: true,
        );

        if ($blocked) {
            $this->softDeleteRecentFlaggedComments($comment, $stream, $authorId, $windowStart, $strikeMinScore);
            $comment->refresh();
        }

        return $blocked;
    }

    private function softDeleteRecentExactDuplicates(
        Comment $triggerComment,
        Stream $stream,
        int $authorId,
    ): void {
        $targetNormalized = CommentPreFilterService::normalizeBody($triggerComment->body);
        if ($targetNormalized === '') {
            return;
        }

        $windowStart = ($triggerComment->created_at ?? now())
            ->copy()
            ->subSeconds(CommentPreFilterService::REPEAT_WINDOW_SECONDS);

        $candidates = $stream->comments()
            ->where('user_id', $authorId)
            ->where('id', '<', $triggerComment->id)
            ->where('created_at', '>=', $windowStart)
            ->get();

        foreach ($candidates as $candidate) {
            if (CommentPreFilterService::normalizeBody((string) $candidate->body) !== $targetNormalized) {
                continue;
            }
            $this->softDeleteSpamComment($candidate, 'Tự động xóa bình luận spam lặp.');
        }
    }

    private function softDeleteRecentFlaggedComments(
        Comment $triggerComment,
        Stream $stream,
        int $authorId,
        \Carbon\CarbonInterface $windowStart,
        float $strikeMinScore,
    ): void {
        $flagged = $stream->comments()
            ->where('user_id', $authorId)
            ->where('id', '<', $triggerComment->id)
            ->where('moderation_source', 'ai')
            ->where('spam_score', '>=', $strikeMinScore)
            ->where('created_at', '>=', $windowStart)
            ->get();

        foreach ($flagged as $candidate) {
            $this->softDeleteSpamComment($candidate, 'Tự động xóa bình luận vi phạm tích lũy.');
        }
    }

    private function softDeleteSpamComment(Comment $comment, string $reason): void
    {
        DB::transaction(function () use ($comment, $reason): void {
            $lockedComment = Comment::query()->lockForUpdate()->find($comment->id);
            if (! $lockedComment || $lockedComment->trashed()) {
                return;
            }
            $oldStatus = $lockedComment->status;
            $lockedComment->forceFill(['status' => 'hidden'])->save();
            $lockedComment->delete();

            ModerationLog::create([
                'comment_id' => $lockedComment->id,
                'actor_id' => null,
                'actor_role' => 'system',
                'action' => 'auto_delete',
                'old_status' => $oldStatus,
                'new_status' => 'hidden',
                'old_reason' => null,
                'new_reason' => $reason,
                'metadata' => ['source' => 'auto_delete'],
            ]);
        });
    }

    public function containsLink(string $body): bool
    {
        return CommentPreFilterService::containsLink($body);
    }

    /**
     * Immediately soft-delete any comment containing a link and permanently ban
     * authenticated viewer authors from the channel.
     */
    public function enforceLinkBanRule(
        Comment $comment,
        Stream $stream,
        ?int $authorId,
    ): bool {
        if (! $this->containsLink($comment->body)) {
            return false;
        }

        $reason = 'Phát hiện gửi đường dẫn (link) trong bình luận; tự động xóa và cấm vĩnh viễn khỏi kênh.';

        if ($authorId === null) {
            $this->softDeleteSpamComment($comment, 'Tự động xóa bình luận chứa đường dẫn (link).');
            $comment->refresh();

            return true;
        }

        $blocked = $this->applyAutomaticChannelBlock(
            $comment,
            $stream,
            $authorId,
            $reason,
            expiresAt: null,
            metadata: [
                'source' => 'link_rule',
                'permanent' => true,
            ],
            hideComment: true,
            deleteComment: true,
        );

        if ($blocked) {
            $comment->refresh();
        }

        return $blocked;
    }

    /**
     * Immediately soft-delete self-harm / suicide encouragement or coded "44"
     * ("tứ tử" -> "tự tử") comments and permanently ban authenticated viewers.
     */
    public function enforceSelfHarmBanRule(
        Comment $comment,
        Stream $stream,
        ?int $authorId,
    ): bool {
        if (! CommentPreFilterService::containsSelfHarmOrThreatCode($comment->body)) {
            return false;
        }

        $reason = 'Phát hiện nội dung kích động tự hại/tự tử (bao gồm ký hiệu 44); tự động xóa và cấm vĩnh viễn khỏi kênh.';

        if ($authorId === null) {
            $this->softDeleteSpamComment($comment, 'Tự động xóa bình luận kích động tự hại/tự tử.');
            $comment->refresh();

            return true;
        }

        $blocked = $this->applyAutomaticChannelBlock(
            $comment,
            $stream,
            $authorId,
            $reason,
            expiresAt: null,
            metadata: [
                'source' => 'self_harm_rule',
                'permanent' => true,
            ],
            hideComment: true,
            deleteComment: true,
        );

        if ($blocked) {
            $comment->refresh();
        }

        return $blocked;
    }

    /**
     * Immediately soft-delete offensive Vietnamese spoonerisms ("nói lái" / đảo vần)
     * and permanently ban authenticated viewer authors once violations exceed 3
     * (default threshold: 4th offense within the rolling strike window).
     *
     * @return array{matched: bool, deleted: bool, blocked: bool, count: int, threshold: int, reason: ?string}
     */
    public function enforceSpoonerismRule(
        Comment $comment,
        Stream $stream,
        ?int $authorId,
    ): array {
        if (! CommentPreFilterService::containsSpoonerismInsult($comment->body)) {
            return [
                'matched' => false,
                'deleted' => false,
                'blocked' => false,
                'count' => 0,
                'threshold' => (int) config('services.moderation.spoonerism_block_threshold', 4),
                'reason' => null,
            ];
        }

        $threshold = max(2, (int) config('services.moderation.spoonerism_block_threshold', 4));
        $windowMinutes = max(1, (int) config('services.moderation.strike_window_minutes', 5));
        $windowStart = ($comment->created_at ?? now())->copy()->subMinutes($windowMinutes);

        $violationCount = 1;
        if ($authorId !== null) {
            $recentBodies = Comment::withTrashed()
                ->where('stream_id', $stream->id)
                ->where('user_id', $authorId)
                ->where('id', '<', $comment->id)
                ->where('created_at', '>=', $windowStart)
                ->pluck('body');

            foreach ($recentBodies as $recentBody) {
                if (CommentPreFilterService::containsSpoonerismInsult((string) $recentBody)) {
                    $violationCount++;
                }
            }
        }

        $deleteReason = 'Tự động xóa bình luận nói lái/đảo vần khiếm nhã.';
        $this->softDeleteSpamComment($comment, $deleteReason);

        $blocked = false;
        $blockReason = null;
        if ($authorId !== null && $violationCount >= $threshold) {
            $blockReason = sprintf(
                'Phát hiện ngôn từ nói lái/đảo vần khiếm nhã %d lần trong %d phút (vượt quá %d lần); tự động xóa và cấm vĩnh viễn khỏi kênh.',
                $violationCount,
                $windowMinutes,
                $threshold - 1,
            );
            $blocked = $this->applyAutomaticChannelBlock(
                $comment,
                $stream,
                $authorId,
                $blockReason,
                expiresAt: null,
                metadata: [
                    'source' => 'spoonerism_rule',
                    'violation_count' => $violationCount,
                    'threshold' => $threshold,
                    'window_minutes' => $windowMinutes,
                    'permanent' => true,
                ],
                hideComment: false,
                deleteComment: false,
            );
        }

        $comment->refresh();

        return [
            'matched' => true,
            'deleted' => $comment->trashed(),
            'blocked' => $blocked,
            'count' => $violationCount,
            'threshold' => $threshold,
            'reason' => $blockReason ?? sprintf(
                'Bình luận chứa ngôn từ nói lái khiếm nhã đã bị xóa (lần %d/%d). Vượt quá %d lần sẽ bị cấm vĩnh viễn khỏi kênh.',
                $violationCount,
                $threshold - 1,
                $threshold - 1,
            ),
        ];
    }

    /**
     * Apply the deterministic 3-in-30s repeat spam rule (idempotent across sync + async calls).
     *
     * @return array{warning: bool, blocked: bool, total_count: int, reason: ?string}
     */
    public function enforceRepeatSpamRule(
        Comment $comment,
        Stream $stream,
        ?int $authorId,
        ?int $repeatCount = null,
    ): array {
        if ($repeatCount === null) {
            $repeatCount = app(CommentPreFilterService::class)->countRecentExactRepeats(
                $stream,
                $authorId,
                $comment->body,
                beforeCommentId: $comment->id,
                referenceTime: $comment->created_at ?? now(),
            );
        }

        $totalRepeatCount = $repeatCount + 1;
        $warning = $repeatCount === 1;
        if ($warning) {
            $this->persistRepeatSpamWarning($comment, $totalRepeatCount);
        }

        $blocked = false;
        $reason = null;
        if ($authorId !== null && $repeatCount >= 2) {
            $reason = sprintf(
                'Phát hiện gửi lặp chính xác nội dung %d lần trong %d giây; tự động xóa bình luận spam và cấm vĩnh viễn khỏi kênh.',
                $totalRepeatCount,
                CommentPreFilterService::REPEAT_WINDOW_SECONDS,
            );
            $blocked = $this->applyAutomaticChannelBlock(
                $comment,
                $stream,
                $authorId,
                $reason,
                expiresAt: null,
                metadata: [
                    'source' => 'repeat_rule',
                    'repeat_count' => $totalRepeatCount,
                    'window_seconds' => CommentPreFilterService::REPEAT_WINDOW_SECONDS,
                    'permanent' => true,
                ],
                hideComment: true,
                deleteComment: true,
            );
            if ($blocked) {
                $this->softDeleteRecentExactDuplicates($comment, $stream, $authorId);
                $comment->refresh();
            }
        }

        return [
            'warning' => $warning,
            'blocked' => $blocked,
            'total_count' => $totalRepeatCount,
            'reason' => $reason,
        ];
    }

    private function applyAutomaticChannelBlock(
        Comment $comment,
        Stream $stream,
        int $authorId,
        string $reason,
        ?\Carbon\CarbonInterface $expiresAt = null,
        ?array $metadata = null,
        bool $hideComment = false,
        bool $deleteComment = false,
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

        return DB::transaction(function () use ($owner, $authorId, $comment, $reason, $expiresAt, $metadata, $hideComment, $deleteComment): bool {
            $now = now();
            $existingActive = DB::table('channel_blocks')
                ->where('streamer_id', $owner->id)
                ->where('blocked_user_id', $authorId)
                ->where(function ($query) use ($now): void {
                    $query->whereNull('expires_at')
                        ->orWhere('expires_at', '>', $now);
                })
                ->exists();
            if ($existingActive) {
                return false;
            }

            $oldStatus = $comment->status;
            $newStatus = ($hideComment || $deleteComment) ? 'hidden' : $oldStatus;
            if ($hideComment || $deleteComment) {
                $lockedComment = Comment::withTrashed()->lockForUpdate()->findOrFail($comment->id);
                $oldStatus = $lockedComment->status;
                $lockedComment->forceFill(['status' => 'hidden'])->save();
                if ($deleteComment && ! $lockedComment->trashed()) {
                    $lockedComment->delete();
                }
            }

            DB::table('channel_blocks')->updateOrInsert(
                [
                    'streamer_id' => $owner->id,
                    'blocked_user_id' => $authorId,
                ],
                [
                    'blocked_by_user_id' => null,
                    'expires_at' => $expiresAt,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );

            DB::table('channel_subscriptions')
                ->where('streamer_id', $owner->id)
                ->where('subscriber_id', $authorId)
                ->delete();

            ModerationLog::create([
                'comment_id' => $comment->id,
                'actor_id' => null,
                'actor_role' => 'system',
                'action' => 'auto_block',
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'old_reason' => null,
                'new_reason' => $reason,
                'metadata' => $metadata,
            ]);

            if ($deleteComment) {
                ModerationLog::create([
                    'comment_id' => $comment->id,
                    'actor_id' => null,
                    'actor_role' => 'system',
                    'action' => 'auto_delete',
                    'old_status' => $oldStatus,
                    'new_status' => 'hidden',
                    'old_reason' => null,
                    'new_reason' => 'Tự động xóa bình luận spam vi phạm.',
                    'metadata' => $metadata,
                ]);
            }

            return true;
        });
    }

    private function persistRepeatSpamWarning(Comment $comment, int $totalRepeatCount): void
    {
        DB::transaction(function () use ($comment, $totalRepeatCount): void {
            $lockedComment = Comment::query()->lockForUpdate()->findOrFail($comment->id);
            $alreadyLogged = ModerationLog::query()
                ->where('comment_id', $lockedComment->id)
                ->where('action', 'repeat_spam_warning')
                ->exists();
            if ($alreadyLogged) {
                return;
            }
            $oldReason = $lockedComment->moderationLogs()->latest('id')->value('new_reason');
            $reason = sprintf(
                'Phát hiện gửi lặp chính xác nội dung %d lần trong %d giây; cảnh báo lần 1.',
                $totalRepeatCount,
                CommentPreFilterService::REPEAT_WINDOW_SECONDS,
            );

            ModerationLog::create([
                'comment_id' => $lockedComment->id,
                'actor_id' => null,
                'actor_role' => 'system',
                'action' => 'repeat_spam_warning',
                'old_status' => $lockedComment->status,
                'new_status' => $lockedComment->status,
                'old_reason' => $oldReason,
                'new_reason' => $reason,
                'metadata' => [
                    'source' => 'repeat_rule',
                    'repeat_count' => $totalRepeatCount,
                    'window_seconds' => CommentPreFilterService::REPEAT_WINDOW_SECONDS,
                ],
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
            if (! $lockedComment->trashed()) {
                $lockedComment->delete();
            }

            $now = now();
            DB::table('channel_blocks')->updateOrInsert(
                [
                    'streamer_id' => $owner->id,
                    'blocked_user_id' => $author->id,
                ],
                [
                    'blocked_by_user_id' => null,
                    'expires_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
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

            $lockedComment->update([
                'status' => $status,
                'spam_score' => $spamScore,
                'moderation_source' => $source,
            ]);

            ModerationLog::create([
                'comment_id' => $lockedComment->id,
                'actor_id' => null,
                'action' => $action,
                'old_status' => $oldStatus,
                'new_status' => $status,
                'old_reason' => null,
                'new_reason' => $reason,
                'metadata' => $metadata,
            ]);
        });

        $comment->refresh();
    }
}
