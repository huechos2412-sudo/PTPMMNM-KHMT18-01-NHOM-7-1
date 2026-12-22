<?php

namespace App\DTO;

final readonly class CommentModerationOutcome
{
    public function __construct(
        public bool $repeatSpamWarning,
        public bool $autoBlocked,
        public bool $repeatSpamBlocked,
        public int $repeatCount,
    ) {
    }
}
