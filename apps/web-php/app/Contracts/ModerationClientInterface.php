<?php

namespace App\Contracts;

use App\DTO\ModerationDecision;

interface ModerationClientInterface
{
    /**
     * @param  array{comment_id: int, stream_id: int, author_id: ?int, streamer_name: ?string, text: string, threshold: float, moderation_profile: string, audience_rating: string, link_policy: string, recent_hashes: list<string>, repeat_count: int}  $payload
     *
     * The AI returns analysis only. Laravel applies the stream threshold and
     * decides the persisted status.
     */
    public function moderate(array $payload): ModerationDecision;
}
