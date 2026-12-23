<?php

namespace App\Http\Controllers;

use App\Contracts\ModerationClientInterface;
use App\Jobs\ModerateComment;
use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use App\Services\ChatPushService;
use App\Services\CommentModerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CommentController extends Controller
{
    public function store(
        Request $request,
        Stream $stream,
        ModerationClientInterface $moderationClient,
        CommentModerationService $commentModeration,
        ChatPushService $chatPush,
    ): JsonResponse {
        if ($stream->isBlockedFor($request->user())) {
            return response()->json(['message' => 'Bạn đã bị chặn khỏi kênh này.'], 403);
        }
        abort_unless($stream->isVisibleTo($request->user()), 404);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000', 'regex:/\S/u'],
            'idempotency_key' => ['nullable', 'string', 'max:255'],
<<<<<<< HEAD
            'client_temp_id' => ['nullable', 'string', 'max:255'],
=======
            'client_temp_id' => ['nullable', 'uuid'],
>>>>>>> dev-test-e2e
        ]);

        $key = $request->header('Idempotency-Key')
            ?: ($validated['idempotency_key'] ?? null);

        if (! is_string($key) || trim($key) === '' || mb_strlen($key) > 255) {
            return response()->json([
                'message' => 'Cần cung cấp Idempotency-Key hợp lệ.',
            ], 422);
        }

        $body = trim($validated['body']);
        $comment = Comment::firstOrCreate(
            ['idempotency_key' => $key],
            [
                'stream_id' => $stream->id,
                'user_id' => $request->user()->id,
                'body' => $body,
                'status' => 'pending_review',
                'moderation_source' => 'fallback_pending',
            ],
        );

        if (
            $comment->stream_id !== $stream->id
            || $comment->user_id !== $request->user()->id
            || $comment->body !== $body
        ) {
            return response()->json([
                'message' => 'Idempotency-Key đã được sử dụng cho một yêu cầu khác.',
            ], 409);
        }

        $moderationOutcome = null;
        if ($comment->wasRecentlyCreated) {
            if (config('services.moderation.async', true)) {
                ModerateComment::dispatch(
                    $comment->id,
                    $stream->id,
                    $request->user()->id,
                );
            } else {
                $moderationOutcome = $commentModeration->moderate(
                    $comment,
                    $stream,
                    $request->user()->id,
                    $moderationClient,
                );
            }
        }

        $wasRecentlyCreated = $comment->wasRecentlyCreated;
        $comment = $comment->fresh('user:id,name,role');
        if ($wasRecentlyCreated) {
            $chatPush->publishCommentCreated(
                $stream,
                $comment,
                $validated['client_temp_id'] ?? null,
            );
        }
        $canInspectModeration = $request->user()->can('inspectModeration', $stream);
        $commentIsVisible = $comment->status === 'published' || $canInspectModeration;
        $repeatSpamWarning = $moderationOutcome?->repeatSpamWarning ?? false;
        $repeatSpamBlocked = $moderationOutcome?->repeatSpamBlocked ?? false;
<<<<<<< HEAD
        $moderationFallback = $moderationOutcome !== null
            && $commentIsVisible
            && $comment->moderation_source === 'fallback_pending';
=======
        $autoBlocked = ($moderationOutcome?->autoBlocked ?? false) || $repeatSpamBlocked;
>>>>>>> dev-test-e2e

        return response()->json([
            'comment' => $commentIsVisible
                ? $this->commentPayload($comment, $stream->owner_id)
                : null,
            'message' => $repeatSpamBlocked
                ? 'Bạn đã gửi bình luận giống nhau 3 lần. Bạn đã bị chặn khỏi kênh này.'
                : ($autoBlocked
                    ? 'Bình luận vi phạm nghiêm trọng tiêu chuẩn cộng đồng. Bạn đã bị chặn khỏi kênh này.'
                    : ($repeatSpamWarning
                        ? 'Bạn đã gửi bình luận giống nhau 2 lần. Đây là cảnh báo lần 1; lần gửi giống nhau thứ 3 sẽ chặn bạn khỏi kênh.'
                        : ($commentIsVisible ? null : 'Bình luận đã được tiếp nhận.'))),
            'spam_warning' => $repeatSpamWarning,
            'repeat_count' => $moderationOutcome?->repeatCount ?? 0,
            'auto_blocked' => $autoBlocked,
            'duplicate' => ! $wasRecentlyCreated,
<<<<<<< HEAD
            'moderation_fallback' => $moderationFallback,
            'client_temp_id' => $validated['client_temp_id'] ?? null,
=======
            'client_temp_id' => $validated['client_temp_id'] ?? null,
            'moderation_fallback' => $commentIsVisible && $comment->moderation_source === 'fallback_pending',
>>>>>>> dev-test-e2e
        ], $wasRecentlyCreated ? 201 : 200);
    }

    public function poll(Request $request, Stream $stream): JsonResponse
    {
        if ($stream->isBlockedFor($request->user())) {
            return response()->json(['message' => 'Bạn đã bị chặn khỏi kênh này.'], 403);
        }
        abort_unless($stream->isVisibleTo($request->user()), 404);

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
            ->filter()
            ->unique('id')
            ->values();
        $changedComments->loadMissing('user:id,name,role');
        $deletedIds = $moderationLogs
            ->where('action', 'manual_delete')
            ->pluck('comment_id')
            ->unique()
            ->values();

        $nextAfterId = max(
            $afterId,
            (int) ($published->max('id') ?? 0),
            (int) ($moderationComments->max('id') ?? 0),
        );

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
                : $changedComments->where('status', 'hidden')->pluck('id')->values(),
            'deleted_ids' => $deletedIds,
            'next_after_id' => $nextAfterId,
            'next_moderation_log_id' => max(
                $afterModerationLogId,
                (int) ($moderationLogs->max('id') ?? $afterModerationLogId),
            ),
        ]);
    }

    /**
     * @return array{id: int, author: string, body: string, status: string, created_at: ?string}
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
            'author' => $comment->user?->name ?? $comment->external_author_name ?? 'Khách',
            'author_badge' => $authorBadge,
            'body' => $comment->body,
            'status' => $comment->status,
            'created_at' => $comment->created_at?->toIso8601String(),
        ];
    }
}
