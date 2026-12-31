<?php

namespace App\Http\Controllers;

use App\Contracts\ModerationClientInterface;
use App\Jobs\ModerateComment;
use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use App\Services\ChatPushService;
use App\Services\CommentModerationService;
use App\Services\CommentPreFilterService;
use App\Support\StreamViewerTracker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CommentController extends Controller
{
    public function store(
        Request $request,
        Stream $stream,
        ModerationClientInterface $moderationClient,
        CommentModerationService $commentModeration,
        CommentPreFilterService $preFilter,
        ChatPushService $chatPush,
    ): JsonResponse {
        if ($stream->isBlockedFor($request->user())) {
            return response()->json([
                'message' => 'Bạn đã bị chặn khỏi kênh này.',
                'is_blocked' => true,
            ], 403);
        }
        abort_unless($stream->isVisibleTo($request->user()), 404);

        $user = $request->user();
        if ($stream->subscriber_only_chat && $user->id !== $stream->owner_id && ! $user->hasRole('admin')) {
            $isSubscribed = DB::table('channel_subscriptions')
                ->where('streamer_id', $stream->owner_id)
                ->where('subscriber_id', $user->id)
                ->exists();
            if (! $isSubscribed) {
                return response()->json([
                    'message' => 'Chỉ người đăng ký kênh mới có thể bình luận trong phòng này.',
                    'subscriber_only_chat' => true,
                ], 403);
            }
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000', 'regex:/\S/u'],
            'idempotency_key' => ['nullable', 'string', 'max:255'],
            'client_temp_id' => ['nullable', 'uuid'],
        ]);

        $key = $request->header('Idempotency-Key')
            ?: ($validated['idempotency_key'] ?? null);

        if (! is_string($key) || trim($key) === '' || mb_strlen($key) > 255) {
            return response()->json([
                'message' => 'Cần cung cấp Idempotency-Key hợp lệ.',
            ], 422);
        }

        $body = trim($validated['body']);
        $user = $request->user();
        $publishImmediately = $user->id === $stream->owner_id
            || $user->hasRole('admin');
        $isAsync = (bool) config('services.moderation.async', true);
        $initialStatus = 'pending_review';
        $existingIdempotency = Comment::query()->where('idempotency_key', $key)->exists();

        if (! $existingIdempotency && ! $publishImmediately && $isAsync) {
            $preFilterResult = $preFilter->inspect($stream, $user->id, $body);
            $initialStatus = $preFilterResult['flagged'] ? 'pending_review' : 'published';
        }

        $comment = Comment::firstOrCreate(
            ['idempotency_key' => $key],
            [
                'stream_id' => $stream->id,
                'user_id' => $user->id,
                'body' => $body,
                'status' => $initialStatus,
                'moderation_source' => 'fallback_pending',
            ],
        );

        if (
            $comment->stream_id !== $stream->id
            || $comment->user_id !== $user->id
            || $comment->body !== $body
        ) {
            return response()->json([
                'message' => 'Idempotency-Key đã được sử dụng cho một yêu cầu khác.',
            ], 409);
        }

        $moderationOutcome = null;
        $syncRepeatOutcome = null;
        $syncLinkBlocked = false;
        $syncSelfHarmBlocked = false;
        $syncSpoonerismOutcome = null;
        if ($comment->wasRecentlyCreated) {
            if ($publishImmediately || ! $isAsync) {
                $moderationOutcome = $commentModeration->moderate(
                    $comment,
                    $stream,
                    $user->id,
                    $moderationClient,
                    $user,
                );
            } else {
                if ($commentModeration->containsLink($body)) {
                    $syncLinkBlocked = $commentModeration->enforceLinkBanRule(
                        $comment,
                        $stream,
                        $user->id,
                    );
                    if ($syncLinkBlocked) {
                        $chatPush->publishUserBlocked(
                            $stream,
                            $user->id,
                            'Phát hiện gửi đường dẫn (link) trong bình luận; tự động xóa và cấm vĩnh viễn khỏi kênh.',
                        );
                    }
                }
                if (! $syncLinkBlocked) {
                    $syncSelfHarmBlocked = $commentModeration->enforceSelfHarmBanRule(
                        $comment,
                        $stream,
                        $user->id,
                    );
                    if ($syncSelfHarmBlocked) {
                        $chatPush->publishUserBlocked(
                            $stream,
                            $user->id,
                            'Phát hiện nội dung kích động tự hại/tự tử (bao gồm ký hiệu 44); tự động xóa và cấm vĩnh viễn khỏi kênh.',
                        );
                    }
                }
                if (! $syncLinkBlocked && ! $syncSelfHarmBlocked) {
                    $syncSpoonerismOutcome = $commentModeration->enforceSpoonerismRule(
                        $comment,
                        $stream,
                        $user->id,
                    );
                    if ($syncSpoonerismOutcome['blocked']) {
                        $chatPush->publishUserBlocked(
                            $stream,
                            $user->id,
                            $syncSpoonerismOutcome['reason'],
                        );
                    }
                }
                if (! $syncLinkBlocked && ! $syncSelfHarmBlocked && ! ($syncSpoonerismOutcome['matched'] ?? false)) {
                    $syncRepeatCount = $preFilterResult['repeat_count'] ?? 0;
                    if ($syncRepeatCount >= 1) {
                        $syncRepeatOutcome = $commentModeration->enforceRepeatSpamRule(
                            $comment,
                            $stream,
                            $user->id,
                            $syncRepeatCount,
                        );
                        if ($syncRepeatOutcome['blocked']) {
                            $chatPush->publishUserBlocked(
                                $stream,
                                $user->id,
                                $syncRepeatOutcome['reason'],
                            );
                        }
                    }
                    if (! ($syncRepeatOutcome['blocked'] ?? false)) {
                        ModerateComment::dispatch(
                            $comment->id,
                            $stream->id,
                            $user->id,
                        );
                    }
                }
            }
        }

        $wasRecentlyCreated = $comment->wasRecentlyCreated;
        $comment = Comment::withTrashed()->with('user:id,name,role')->findOrFail($comment->id);
        if ($wasRecentlyCreated && ! $comment->trashed()) {
            $chatPush->publishCommentCreated(
                $stream,
                $comment,
                $validated['client_temp_id'] ?? null,
            );
        }
        $canInspectModeration = $request->user()->can('inspectModeration', $stream);
        $commentIsVisible = ! $comment->trashed()
            && ($comment->status === 'published' || $canInspectModeration);
        $repeatSpamWarning = $moderationOutcome?->repeatSpamWarning
            ?? $syncRepeatOutcome['warning']
            ?? false;
        $repeatSpamBlocked = $moderationOutcome?->repeatSpamBlocked
            ?? $syncRepeatOutcome['blocked']
            ?? false;
        $repeatCount = $moderationOutcome?->repeatCount
            ?? $syncRepeatOutcome['total_count']
            ?? 0;
        $spoonerismMatched = $syncSpoonerismOutcome['matched'] ?? false;
        $spoonerismBlocked = $syncSpoonerismOutcome['blocked'] ?? false;
        $autoBlocked = ($moderationOutcome?->autoBlocked ?? false)
            || $repeatSpamBlocked
            || $syncLinkBlocked
            || $syncSelfHarmBlocked
            || $spoonerismBlocked;

        $awaitingAsyncModeration = $wasRecentlyCreated
            && ! $publishImmediately
            && $isAsync
            && ! $repeatSpamBlocked
            && ! $syncLinkBlocked
            && ! $syncSelfHarmBlocked
            && ! $spoonerismMatched;

        return response()->json([
            'comment' => $commentIsVisible
                ? $this->commentPayload($comment, $stream->owner_id)
                : null,
            'message' => $syncSelfHarmBlocked
                ? 'Nội dung kích động tự hại/tự tử nghiêm trọng. Bình luận đã bị xóa và tài khoản bị cấm vĩnh viễn khỏi kênh này.'
                : ($syncLinkBlocked
                    ? 'Không được phép gửi đường dẫn (link). Bình luận đã bị xóa và tài khoản bị cấm vĩnh viễn khỏi kênh này.'
                    : ($spoonerismMatched
                        ? ($syncSpoonerismOutcome['reason'] ?? 'Bình luận chứa ngôn từ nói lái khiếm nhã đã bị xóa.')
                        : ($repeatSpamBlocked
                            ? 'Bạn đã gửi lặp chính xác nội dung 3 lần trong 30 giây. Bình luận spam đã bị xóa và tài khoản bị cấm vĩnh viễn khỏi kênh này.'
                            : ($autoBlocked
                                ? 'Bình luận vi phạm nghiêm trọng tiêu chuẩn cộng đồng đã bị xóa và tài khoản bị cấm vĩnh viễn khỏi kênh này.'
                                : ($repeatSpamWarning
                                    ? 'Bạn đã gửi bình luận giống nhau 2 lần trong 30 giây. Đây là cảnh báo lần 1; lần gửi giống nhau thứ 3 sẽ xóa bình luận và cấm vĩnh viễn khỏi kênh.'
                                    : ($commentIsVisible ? null : 'Bình luận đã được tiếp nhận.')))))),
            'spam_warning' => $repeatSpamWarning,
            'repeat_count' => $repeatCount,
            'auto_blocked' => $autoBlocked,
            'duplicate' => ! $wasRecentlyCreated,
            'comment_id' => $comment->id,
            'client_temp_id' => $validated['client_temp_id'] ?? null,
            'moderation_fallback' => $commentIsVisible
                && ! $awaitingAsyncModeration
                && $comment->status === 'pending_review'
                && $comment->moderation_source === 'fallback_pending',
        ], $wasRecentlyCreated ? 201 : 200);
    }

    public function poll(Request $request, Stream $stream): JsonResponse
    {
        if ($stream->isBlockedFor($request->user())) {
            return response()->json([
                'message' => 'Bạn đã bị chặn khỏi kênh này.',
                'is_blocked' => true,
            ], 403);
        }
        abort_unless($stream->isVisibleTo($request->user()), 404);

        $user = $request->user();
        if ($stream->subscriber_only_chat && $user->id !== $stream->owner_id && ! $user->hasRole('admin')) {
            $isSubscribed = DB::table('channel_subscriptions')
                ->where('streamer_id', $stream->owner_id)
                ->where('subscriber_id', $user->id)
                ->exists();
            if (! $isSubscribed) {
                return response()->json([
                    'message' => 'Chỉ người đăng ký kênh mới có thể bình luận trong phòng này.',
                    'subscriber_only_chat' => true,
                ], 403);
            }
        }

        $validated = $request->validate([
            'after_id' => ['sometimes', 'integer', 'min:0'],
            'after_moderation_log_id' => ['sometimes', 'integer', 'min:0'],
        ]);
        $afterId = (int) ($validated['after_id'] ?? 0);
        $afterModerationLogId = (int) ($validated['after_moderation_log_id'] ?? 0);

        $published = $stream->comments()
            ->with('user:id,name,role')
            ->where('status', 'published')
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit(100)
            ->get();

        $user = $request->user();
        $canModerate = $user?->can('moderateComments', $stream) ?? false;
        $canInspectModeration = $user?->can('inspectModeration', $stream) ?? false;
        $moderationComments = $canInspectModeration
            ? $stream->comments()
                ->with('user:id,name,role')
                ->whereIn('status', ['pending_review', 'hidden'])
                ->where('id', '>', $afterId)
                ->orderBy('id')
                ->limit(100)
                ->get()
            : collect();

        $moderationLogs = ModerationLog::query()
            ->with('comment.user')
            ->where('id', '>', $afterModerationLogId)
            ->whereHas('comment', fn ($query) => $query->where('stream_id', $stream->id))
            ->orderBy('id')
            ->limit(100)
            ->get();
        $changedComments = $moderationLogs
            ->map(fn (ModerationLog $log): ?Comment => $log->comment)
            ->filter(fn (?Comment $comment): bool => $comment !== null && ! $comment->trashed())
            ->unique('id')
            ->values();
        $changedComments->loadMissing('user:id,name,role');
        $deletedIds = $moderationLogs
            ->whereIn('action', ['manual_delete', 'auto_delete', 'auto_ban_triggered'])
            ->pluck('comment_id')
            ->unique()
            ->values();

        $nextAfterId = max(
            $afterId,
            (int) ($published->max('id') ?? 0),
            (int) ($moderationComments->max('id') ?? 0),
        );

        $activeViewers = StreamViewerTracker::record($stream, $request);

        return response()->json([
            'comments' => $published->map(fn (Comment $comment): array => $this->commentPayload($comment, $stream->owner_id)),
            'comment_updates' => $changedComments
                ->where('status', 'published')
                ->map(fn (Comment $comment): array => $this->commentPayload($comment, $stream->owner_id))
                ->values(),
            'moderation_comments' => $moderationComments
                ->concat($canInspectModeration
                    ? $changedComments->whereIn('status', ['pending_review', 'hidden'])
                    : collect())
                ->unique('id')
                ->map(fn (Comment $comment): array => $this->commentPayload($comment, $stream->owner_id))
                ->values(),
            'removed_ids' => $canInspectModeration
                ? collect()
                : $changedComments->whereIn('status', ['pending_review', 'hidden'])->pluck('id')->values(),
            'deleted_ids' => $deletedIds,
            'next_after_id' => $nextAfterId,
            'next_moderation_log_id' => max(
                $afterModerationLogId,
                (int) ($moderationLogs->max('id') ?? $afterModerationLogId),
            ),
            'active_viewers' => $activeViewers,
        ]);
    }

    /**
     * @return array{id: int, author_id: ?int, author: string, body: string, status: string, created_at: ?string}
     */
    private function commentPayload(Comment $comment, int $streamOwnerId): array
    {
        $authorBadge = match (true) {
            $comment->user?->hasRole('admin') => 'Admin',
            $comment->user?->hasRole('moderator') => 'Moderator',
            $comment->user?->id === $streamOwnerId => 'Chủ kênh',
            default => null,
        };

        return [
            'id' => $comment->id,
            'author_id' => $comment->user_id,
            'author' => $comment->user?->name ?? $comment->external_author_name ?? 'Khách',
            'author_badge' => $authorBadge,
            'body' => $comment->body,
            'status' => $comment->status,
            'created_at' => $comment->created_at?->toIso8601String(),
        ];
    }
}
