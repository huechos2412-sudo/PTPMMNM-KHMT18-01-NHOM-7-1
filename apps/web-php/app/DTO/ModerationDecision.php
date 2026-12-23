<?php

namespace App\DTO;

final readonly class ModerationDecision
{
    public function __construct(
        public float $spamScore,
        public string $label,
        public ?string $reason,
    ) {
        if ($spamScore < 0 || $spamScore > 1) {
            throw new \InvalidArgumentException('Spam score must be between 0 and 1.');
        }

        if ($label !== null && ! in_array($label, ['normal', 'spam', 'review'], true)) {
            throw new \InvalidArgumentException('Unsupported moderation label.');
        }
    }
}
