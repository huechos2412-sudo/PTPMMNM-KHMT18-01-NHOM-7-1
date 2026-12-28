<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CommentReportController extends Controller
{
    public function store(Request $request, Stream $stream, Comment $comment): JsonResponse
    {
        $user = $request->user();
        if ($stream->isBlockedFor($user)) {
            return response()->json([
                'message' => 'Bạn đã bị chặn khỏi kênh này.',
                'is_blocked' => true,
            ], 403);
        }

        abort_unless($stream->isVisibleTo($user), 404);
        abort_unless($comment->stream_id === $stream->id, 404);

        if ($comment->user_id !== null && $comment->user_id === $user->id) {
            return response()->json([
                'message' => 'Bạn không thể tự báo vi phạm bình luận của chính mình.',
            ], 422);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $reason = trim((string) ($validated['reason'] ?? ''));
        if ($reason === '') {
            $reason = 'Người xem báo vi phạm bình luận.';
        }

        $alreadyReported = ModerationLog::query()
            ->where('comment_id', $comment->id)
            ->where('actor_id', $user->id)
            ->where('action', 'user_report')
            ->exists();

        if ($alreadyReported) {
            return response()->json([
                'ok' => true,
                'duplicate' => true,
                'message' => 'Bạn đã báo vi phạm bình luận này trước đó.',
            ]);
        }

        $log = ModerationLog::create([
            'comment_id' => $comment->id,
            'actor_id' => $user->id,
            'actor_role' => $user->role,
            'action' => 'user_report',
            'old_status' => $comment->status,
            'new_status' => $comment->status,
            'old_reason' => null,
            'new_reason' => $reason,
            'metadata' => [
                'stream_id' => $stream->id,
                'reported_user_id' => $comment->user_id,
                'source' => 'user_report',
            ],
        ]);

        return response()->json([
            'ok' => true,
            'duplicate' => false,
            'report_id' => $log->id,
            'message' => 'Đã gửi báo cáo vi phạm tới Admin.',
        ], 201);
    }

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()?->hasRole('admin'), 403);

        $reports = ModerationLog::query()
            ->with([
                'actor:id,name,role',
                'comment:id,stream_id,user_id,body,status',
                'comment.stream:id,title',
                'comment.user:id,name',
            ])
            ->where('action', 'user_report')
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(function (ModerationLog $log): array {
                $stream = $log->comment?->stream;

                return [
                    'id' => $log->id,
                    'comment_id' => $log->comment_id,
                    'comment_body' => $log->comment?->body,
                    'comment_author' => $log->comment?->user?->name ?? 'Khách',
                    'reporter_name' => $log->actor?->name ?? 'Người dùng đã xóa',
                    'reason' => $log->new_reason ?: 'Người xem báo vi phạm bình luận.',
                    'stream_id' => $stream?->id,
                    'stream_title' => $stream?->title ?? 'Phòng đã xóa',
                    'stream_url' => $stream ? route('streams.show', $stream) : null,
                    'created_at' => $log->created_at?->toIso8601String(),
                ];
            })
            ->values();

        return response()->json([
            'count' => ModerationLog::query()->where('action', 'user_report')->count(),
            'reports' => $reports,
        ]);
    }
}
