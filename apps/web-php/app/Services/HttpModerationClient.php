<?php

namespace App\Services;

use App\Contracts\ModerationClientInterface;
use App\DTO\ModerationDecision;
use Illuminate\Support\Facades\Http;

class HttpModerationClient implements ModerationClientInterface
{
    public function moderate(array $payload): ModerationDecision
    {
        $baseUrl = rtrim((string) config('services.moderation.url'), '/');
        $timeout = max(1, (int) config('services.moderation.timeout', 3));
        $connectTimeout = max(1, (int) config('services.moderation.connect_timeout', 1));

        $response = Http::timeout($timeout)
            ->connectTimeout($connectTimeout)
            ->acceptJson()
            ->post($baseUrl.'/v1/moderate', $payload);

        if (! $response->successful()) {
            throw new \RuntimeException(
                'AI moderation service returned HTTP '.$response->status()
            );
        }

        $body = $response->json();
        if (! is_array($body)) {
            throw new \UnexpectedValueException('AI moderation service returned invalid JSON.');
        }

        $spamScore = $body['spam_score'] ?? null;
        $label = $body['label'] ?? null;
        $reason = $body['reason'] ?? null;

        if (! in_array($label, ['normal', 'spam', 'review'], true)) {
            throw new \UnexpectedValueException('AI moderation service returned an invalid label.');
        }

        if (! array_key_exists('reason', $body)) {
            throw new \UnexpectedValueException('AI moderation service response is missing its reason.');
        }

        if (! is_int($spamScore) && ! is_float($spamScore)) {
            throw new \UnexpectedValueException('AI moderation service returned an invalid spam score.');
        }

        $spamScore = (float) $spamScore;
        if ($spamScore < 0 || $spamScore > 1) {
            throw new \UnexpectedValueException('AI moderation service returned an invalid spam score.');
        }

        if ($reason !== null && ! is_string($reason)) {
            throw new \UnexpectedValueException('AI moderation service returned an invalid reason.');
        }

        return new ModerationDecision(
            spamScore: $spamScore,
            label: $label,
            reason: $reason,
        );
    }
}
