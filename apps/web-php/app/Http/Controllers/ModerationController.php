<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ModerationController extends Controller
{
    public function update(Request $request, Comment $comment, string $action): RedirectResponse
    {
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

        DB::transaction(function () use ($comment, $request, $action, $nextStatus, $validated): void {
            $lockedComment = Comment::query()->lockForUpdate()->findOrFail($comment->id);
            $oldStatus = $lockedComment->status;
            $oldReason = $lockedComment->moderationLogs()->orderByDesc('id')->value('new_reason');

            $lockedComment->update([
                'status' => $nextStatus,
                'moderation_source' => 'manual',
            ]);

            ModerationLog::create([
                'comment_id' => $lockedComment->id,
                'actor_id' => $request->user()->id,
                'action' => $action,
                'old_status' => $oldStatus,
                'new_status' => $nextStatus,
                'old_reason' => $oldReason,
                'new_reason' => $validated['reason'] ?? null,
            ]);
        });

        return back()->with('status', 'Đã cập nhật trạng thái bình luận.');
    }
}
