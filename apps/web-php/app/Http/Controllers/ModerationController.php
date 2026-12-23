<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use App\Services\ChatPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ModerationController extends Controller
{
    public function update(
        Request $request,
        Comment $comment,
        string $action,
        ChatPushService $chatPush,
    ): JsonResponse|RedirectResponse {
        abort_unless($request->filled('stream_id'), 403);
        $stream = Stream::query()->findOrFail($request->integer('stream_id'));
        abort_unless($stream->id === $comment->stream_id, 404);
        abort_unless(! $stream->isBlockedFor($request->user()), 403);
        $this->authorize('moderate', $comment);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $nextStatus = match ($action) {
            'approve', 'restore' => 'published',
            'hide' => 'hidden',
            default => abort(404),
        };
        $reason = $validated['reason'] ?? null;
        if ($action === 'hide' && $request->user()->hasRole('streamer') && ! $reason) {
            $reason = 'Streamer ẩn bình luận thủ công.';
        }

        [$updatedComment, $oldStatus] = DB::transaction(function () use ($comment, $request, $action, $nextStatus, $reason): array {
            $lockedComment = Comment::query()->lockForUpdate()->findOrFail($comment->id);
            $oldStatus = $lockedComment->status;
            if ($action === 'approve') {
                abort_unless($oldStatus === 'pending_review', 409, 'Bình luận không còn ở trạng thái chờ duyệt.');
            }
            if ($action === 'restore') {
                abort_unless($oldStatus === 'hidden', 409, 'Chỉ có thể khôi phục bình luận đang bị ẩn.');
            }
            $oldReason = $lockedComment->moderationLogs()->orderByDesc('id')->value('new_reason');

            $lockedComment->update([
                'status' => $nextStatus,
                'moderation_source' => 'manual',
            ]);

            ModerationLog::create([
                'comment_id' => $lockedComment->id,
                'actor_id' => $request->user()->id,
                'actor_role' => $request->user()->role,
                'action' => match ($action) {
                    'approve' => 'manual_approve',
                    'hide' => $request->user()->hasRole('streamer') ? 'manual_hide' : 'hide',
                    'restore' => 'restore',
                },
                'old_status' => $oldStatus,
                'new_status' => $nextStatus,
                'old_reason' => $oldReason,
                'new_reason' => $reason,
            ]);

            return [$lockedComment, $oldStatus];
        });
        $chatPush->publishCommentChanged($stream, $updatedComment, 'comment.updated', $oldStatus);

        return $this->mutationResponse(
            $request,
            $updatedComment,
            false,
            'Đã cập nhật trạng thái bình luận.',
        );
    }

    public function hideComment(
        Request $request,
        Stream $stream,
        Comment $comment,
        ChatPushService $chatPush,
    ): JsonResponse|RedirectResponse {
        $this->authorizeManualCommentAction($request, $stream, $comment, 'hide');
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $reason = $validated['reason'] ?? ($request->user()->hasRole('admin')
            ? 'Admin ẩn bình luận thủ công.'
            : 'Streamer ẩn bình luận thủ công.');

        [$updatedComment, $oldStatus] = DB::transaction(function () use ($comment, $request, $reason): array {
            $lockedComment = Comment::query()->lockForUpdate()->findOrFail($comment->id);
            $oldStatus = $lockedComment->status;

            $lockedComment->update([
                'status' => 'hidden',
                'moderation_source' => 'manual',
            ]);

            ModerationLog::create([
                'comment_id' => $lockedComment->id,
                'actor_id' => $request->user()->id,
                'actor_role' => $request->user()->role,
                'action' => 'manual_hide',
                'old_status' => $oldStatus,
                'new_status' => 'hidden',
                'old_reason' => $lockedComment->moderationLogs()->orderByDesc('id')->value('new_reason'),
                'new_reason' => $reason,
            ]);

            return [$lockedComment, $oldStatus];
        });
        $chatPush->publishCommentChanged($stream, $updatedComment, 'comment.updated', $oldStatus);

        return $this->mutationResponse(
            $request,
            $updatedComment,
            false,
            'Bình luận đã được ẩn và ghi nhật ký.',
        );
    }

    public function deleteComment(
        Request $request,
        Stream $stream,
        Comment $comment,
        ChatPushService $chatPush,
    ): JsonResponse|RedirectResponse {
        $this->authorizeManualCommentAction($request, $stream, $comment, 'delete');
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $reason = $validated['reason'] ?? ($request->user()->hasRole('admin')
            ? 'Admin xóa bình luận thủ công.'
            : 'Streamer xóa bình luận thủ công.');

        [$deletedComment, $oldStatus] = DB::transaction(function () use ($comment, $request, $reason): array {
            $lockedComment = Comment::query()->lockForUpdate()->findOrFail($comment->id);
            $oldStatus = $lockedComment->status;

            $lockedComment->update([
                'status' => 'hidden',
                'moderation_source' => 'manual',
            ]);

            ModerationLog::create([
                'comment_id' => $lockedComment->id,
                'actor_id' => $request->user()->id,
                'actor_role' => $request->user()->role,
                'action' => 'manual_delete',
                'old_status' => $oldStatus,
                'new_status' => 'hidden',
                'old_reason' => $lockedComment->moderationLogs()->orderByDesc('id')->value('new_reason'),
                'new_reason' => $reason,
            ]);

            $lockedComment->delete();

            return [$lockedComment, $oldStatus];
        });
        $chatPush->publishCommentChanged($stream, $deletedComment, 'comment.deleted', $oldStatus, true);

        return $this->mutationResponse(
            $request,
            $deletedComment,
            true,
            'Bình luận đã được xóa mềm và ghi nhật ký.',
        );
    }

    private function mutationResponse(
        Request $request,
        Comment $comment,
        bool $deleted,
        string $message,
    ): JsonResponse|RedirectResponse {
        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'comment_id' => $comment->id,
                'status' => $comment->status,
                'deleted' => $deleted,
                'updated_at' => $comment->updated_at?->toIso8601String(),
                'message' => $message,
            ]);
        }

        return back()->with('status', $message);
    }

    private function authorizeManualCommentAction(
        Request $request,
        Stream $stream,
        Comment $comment,
        string $ability,
    ): void {
        abort_unless($stream->id === $comment->stream_id, 404);
        abort_unless(! $stream->isBlockedFor($request->user()), 403);
        $this->authorize('manageComments', $stream);
        $this->authorize($ability, $comment);
    }
}
