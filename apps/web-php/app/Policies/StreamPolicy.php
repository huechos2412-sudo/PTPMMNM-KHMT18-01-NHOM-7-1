<?php

namespace App\Policies;

use App\Models\Stream;
use App\Models\User;

class StreamPolicy
{
    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Stream $stream): bool
    {
        return $stream->owner_id === $user->id;
    }

    public function end(User $user, Stream $stream): bool
    {
        return $user->hasRole('moderator') || $stream->owner_id === $user->id;
    }
}
