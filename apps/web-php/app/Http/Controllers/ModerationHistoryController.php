<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use Illuminate\Http\JsonResponse;

class ModerationHistoryController extends Controller
{
    public function show(Comment $comment): JsonResponse
    {
        $this->authorize('viewHistory', $comment);

        $logs = $comment->moderationLogs()
            ->with('actor:id,name')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn ($log): array => [
                'id' => $log->id,
                'action' => $log->action,
                'old_status' => $log->old_status,
                'new_status' => $log->new_status,
                'old_reason' => $log->old_reason,
                'new_reason' => $log->new_reason,
                'display_reason' => $log->new_reason ?: ($log->old_reason ?: 'Không có lý do được ghi trong nhật ký này.'),
                'actor' => $log->actor?->name ?? 'Tài khoản đã xóa',
                'created_at' => $log->created_at?->toIso8601String(),
            ]);

        return response()->json([
            'comment' => [
                'id' => $comment->id,
                'status' => $comment->status,
                'spam_score' => $comment->spam_score,
                'moderation_reason' => null,
            ],
            'logs' => $logs,
            'reason_note' => $logs->isEmpty()
                ? 'Chưa có nhật ký moderation; AI reason không được lưu trong schema hiện tại.'
                : 'Schema hiện tại lưu lý do thao tác trong moderation_logs, chưa có cột riêng cho AI reason.',
        ]);
    }
}
