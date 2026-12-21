<?php

namespace App\Policies;

use App\Models\Comment;
use App\Models\User;

class CommentPolicy
{
    public function viewHistory(User $user, Comment $comment): bool
    {
        return $user->hasRole('admin', 'moderator')
            || ($user->hasRole('streamer') && $comment->stream?->owner_id === $user->id);
    }

    public function moderate(User $user, Comment $comment): bool
    {
        return $user->hasRole('admin', 'moderator')
            || ($user->hasRole('streamer') && $comment->stream?->owner_id === $user->id);
    }
}
