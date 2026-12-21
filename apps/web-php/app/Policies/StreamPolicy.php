<?php

namespace App\Policies;

use App\Models\Stream;
use App\Models\User;

class StreamPolicy
{
    public function create(User $user): bool
    {
        return $user->hasRole('streamer');
    }

    public function update(User $user, Stream $stream): bool
    {
        return $stream->owner_id === $user->id
            && in_array($stream->status, ['draft', 'live'], true);
    }

    public function hide(User $user, Stream $stream): bool
    {
        return $user->hasRole('admin')
            || ($user->hasRole('streamer') && $stream->owner_id === $user->id);
    }

    public function delete(User $user, Stream $stream): bool
    {
        return $user->hasRole('admin')
            || ($user->hasRole('streamer') && $stream->owner_id === $user->id);
    }

    public function inspectModeration(User $user, Stream $stream): bool
    {
        return $user->hasRole('admin', 'moderator')
            || ($user->hasRole('streamer') && $stream->owner_id === $user->id);
    }

    public function moderateComments(User $user, Stream $stream): bool
    {
        return $user->hasRole('admin', 'moderator')
            || ($user->hasRole('streamer') && $stream->owner_id === $user->id);
    }

    public function manageComments(User $user, Stream $stream): bool
    {
        return $user->hasRole('admin')
            || ($user->hasRole('streamer') && $stream->owner_id === $user->id);
    }

    public function end(User $user, Stream $stream): bool
    {
        return $user->hasRole('moderator', 'admin') || $stream->owner_id === $user->id;
    }
}
