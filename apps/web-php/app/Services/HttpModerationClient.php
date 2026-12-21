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

        $response = Http::timeout($timeout)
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
        $targetedAbuseScore = $body['targeted_abuse_score'] ?? 0;
        $label = $body['label'] ?? null;
        $reason = $body['reason'] ?? null;

        if (array_key_exists('status', $body)
            && ! in_array($body['status'], ['published', 'pending_review'], true)) {
            throw new \UnexpectedValueException('AI moderation service returned an invalid legacy status.');
        }

        if ($label !== null && ! in_array($label, ['normal', 'spam', 'review'], true)) {
            throw new \UnexpectedValueException('AI moderation service returned an invalid label.');
        }

        if ($label === null && ! array_key_exists('status', $body)) {
            throw new \UnexpectedValueException('AI moderation service response is missing its label.');
        }

        if (! is_int($spamScore) && ! is_float($spamScore)) {
            throw new \UnexpectedValueException('AI moderation service returned an invalid spam score.');
        }

        $spamScore = (float) $spamScore;
        if ($spamScore < 0 || $spamScore > 1) {
            throw new \UnexpectedValueException('AI moderation service returned an invalid spam score.');
        }

        if (! is_int($targetedAbuseScore) && ! is_float($targetedAbuseScore)) {
            throw new \UnexpectedValueException('AI moderation service returned an invalid targeted abuse score.');
        }

        $targetedAbuseScore = (float) $targetedAbuseScore;
        if ($targetedAbuseScore < 0 || $targetedAbuseScore > 1) {
            throw new \UnexpectedValueException('AI moderation service returned an invalid targeted abuse score.');
        }

        if ($reason !== null && ! is_string($reason)) {
            throw new \UnexpectedValueException('AI moderation service returned an invalid reason.');
        }

        return new ModerationDecision(
            spamScore: $spamScore,
            label: $label,
            reason: $reason,
            targetedAbuseScore: $targetedAbuseScore,
        );
    }
}
