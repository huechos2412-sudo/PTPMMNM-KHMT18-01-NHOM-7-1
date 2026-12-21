<?php

namespace App\DTO;

final readonly class ModerationDecision
{
    public function __construct(
        public float $spamScore,
        public ?string $label = null,
        public ?string $reason = null,
        public float $targetedAbuseScore = 0.0,
    ) {
        if ($spamScore < 0 || $spamScore > 1) {
            throw new \InvalidArgumentException('Spam score must be between 0 and 1.');
        }

        if ($targetedAbuseScore < 0 || $targetedAbuseScore > 1) {
            throw new \InvalidArgumentException('Targeted abuse score must be between 0 and 1.');
        }

        if ($label !== null && ! in_array($label, ['normal', 'spam', 'review'], true)) {
            throw new \InvalidArgumentException('Unsupported moderation label.');
        }
    }
}
