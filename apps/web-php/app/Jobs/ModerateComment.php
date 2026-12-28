<?php

namespace App\Jobs;

use App\Contracts\ModerationClientInterface;
use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use App\Services\ChatPushService;
use App\Services\CommentModerationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ModerateComment implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $commentId,
        public int $streamId,
        public ?int $authorId,
    ) {
    }

    public function handle(
        CommentModerationService $commentModeration,
        ModerationClientInterface $moderationClient,
        ChatPushService $chatPush,
    ): void {
        $comment = Comment::query()->find($this->commentId);
        $stream = Stream::query()->find($this->streamId);

        if (! $comment || ! $stream) {
            return;
        }

        $previousStatus = $comment->status;

        $outcome = $commentModeration->moderate(
            $comment,
            $stream,
            $this->authorId,
            $moderationClient,
        );

        $comment->refresh();
        if ($comment->trashed()) {
            $chatPush->publishCommentChanged(
                $stream,
                $comment,
                'comment.deleted',
                $previousStatus,
            );
        } elseif ($comment->status !== $previousStatus) {
            $chatPush->publishCommentChanged(
                $stream,
                $comment,
                'comment.updated',
                $previousStatus,
            );
        }

        if ($this->authorId !== null && ($outcome->autoBlocked || $outcome->repeatSpamBlocked)) {
            $reason = ModerationLog::query()
                ->where('comment_id', $comment->id)
                ->whereIn('action', ['auto_ban_triggered', 'auto_block'])
                ->latest('id')
                ->value('new_reason');
            $chatPush->publishUserBlocked($stream, $this->authorId, $reason);
        }
    }
}
