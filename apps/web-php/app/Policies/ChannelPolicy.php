<?php

namespace App\Policies;

use App\Models\User;

class ChannelPolicy
{
    public function subscribe(User $user, User $streamer): bool
    {
        return $user->id !== $streamer->id
            && ! $streamer->blockedUsers()->whereKey($user->id)->exists();
    }

    public function manageBlocks(User $user, User $streamer): bool
    {
        return $user->hasRole('admin')
            || ($user->hasRole('streamer') && $user->id === $streamer->id);
    }
}
