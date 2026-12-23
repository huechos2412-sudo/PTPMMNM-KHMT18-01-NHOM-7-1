<?php

namespace App\Jobs;

use App\Contracts\ModerationClientInterface;
use App\Models\Comment;
use App\Models\Stream;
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
    ): void {
        $comment = Comment::query()->find($this->commentId);
        $stream = Stream::query()->find($this->streamId);

        if (! $comment || ! $stream) {
            return;
        }

        $commentModeration->moderate(
            $comment,
            $stream,
            $this->authorId,
            $moderationClient,
        );
    }
}
