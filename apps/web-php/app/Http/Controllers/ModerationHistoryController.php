<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use App\Models\Stream;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ModerationHistoryController extends Controller
{
    public function show(Request $request, Comment $comment): JsonResponse
    {
        abort_unless($request->filled('stream_id'), 403);
        $stream = Stream::query()->findOrFail($request->integer('stream_id'));
        abort_unless($stream->id === $comment->stream_id, 404);
        abort_unless(! $stream->isBlockedFor($request->user()), 403);
        $this->authorize('viewHistory', $comment);

        $logs = $comment->moderationLogs()
            ->with('actor:id,name')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn ($log): array => [
                'id' => $log->id,
                'action' => $log->action,
                'actor_role' => $log->actor_role,
                'old_status' => $log->old_status,
                'new_status' => $log->new_status,
                'old_reason' => $log->old_reason,
                'new_reason' => $log->new_reason,
                'metadata' => $log->metadata,
                'display_reason' => $log->new_reason ?: ($log->old_reason ?: 'Không có lý do được ghi trong nhật ký này.'),
                'actor' => $log->actor?->name ?? 'Tài khoản đã xóa',
                'created_at' => $log->created_at?->toIso8601String(),
            ]);

        return response()->json([
            'comment' => [
                'id' => $comment->id,
                'status' => $comment->status,
                'spam_score' => $comment->spam_score,
                'moderation_reason' => $comment->moderationLogs()->latest('id')->value('new_reason'),
            ],
            'logs' => $logs,
            'reason_note' => $logs->isEmpty()
                ? 'Chưa có nhật ký moderation cho bình luận này.'
                : 'Nhật ký AI chứa điểm, ngưỡng, mức lọc và nguồn quyết định trong metadata.',
        ]);
    }
}
