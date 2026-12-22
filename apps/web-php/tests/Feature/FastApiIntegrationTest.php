<?php

namespace Tests\Feature;

use App\Services\HttpModerationClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FastApiIntegrationTest extends TestCase
{
    public function test_http_client_accepts_score_label_response_without_status(): void
    {
        config([
            'services.moderation.url' => 'http://127.0.0.1:8001',
            'services.moderation.timeout' => 60,
        ]);
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => Http::response([
                'spam_score' => 0.92,
                'targeted_abuse_score' => 0.0,
                'label' => 'spam',
                'reason' => 'Multiple promotional links.',
            ], 200),
        ]);

        $decision = app(HttpModerationClient::class)->moderate($this->payload());

        $this->assertSame(0.92, $decision->spamScore);
        $this->assertSame(0.0, $decision->targetedAbuseScore);
        $this->assertSame('spam', $decision->label);
        $this->assertSame('Multiple promotional links.', $decision->reason);
        Http::assertSent(fn ($request): bool => (
            $request->url() === 'http://127.0.0.1:8001/v1/moderate'
            && $request['streamer_name'] === 'Channel owner'
        ));
    }

    public function test_live_fastapi_contract_integration_when_enabled(): void
    {
        if (getenv('RUN_AI_SERVICE_INTEGRATION_TESTS') !== '1') {
            $this->markTestSkipped(
                'Set RUN_AI_SERVICE_INTEGRATION_TESTS=1 with FastAPI running to run this live integration test.'
            );
        }

        config([
            'services.moderation.url' => env('AI_SERVICE_URL', 'http://127.0.0.1:8001'),
            'services.moderation.timeout' => (int) env('AI_SERVICE_TIMEOUT', 3),
        ]);

        $startedAt = microtime(true);
        $decision = app(HttpModerationClient::class)->moderate($this->payload());
        $elapsed = microtime(true) - $startedAt;

        $this->assertSame('spam', $decision->label);
        $this->assertGreaterThanOrEqual(0.6, $decision->spamScore);
        $this->assertLessThan(3.0, $elapsed, 'The live FastAPI rule path should complete within Laravel’s timeout.');
    }

    public function test_http_client_rejects_an_invalid_targeted_abuse_score(): void
    {
        config([
            'services.moderation.url' => 'http://127.0.0.1:8001',
            'services.moderation.timeout' => 60,
        ]);
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => Http::response([
                'spam_score' => 0.1,
                'targeted_abuse_score' => 1.5,
                'label' => 'normal',
                'reason' => null,
            ], 200),
        ]);

        $this->expectException(\UnexpectedValueException::class);
        app(HttpModerationClient::class)->moderate($this->payload());
    }

    /**
     * @return array{comment_id: int, stream_id: int, author_id: ?int, streamer_name: string, text: string, threshold: float, recent_hashes: list<string>, repeat_count: int}
     */
    private function payload(): array
    {
        return [
            'comment_id' => 1,
            'stream_id' => 1,
            'author_id' => null,
            'streamer_name' => 'Channel owner',
            'text' => 'Claim your free reward at https://spam.example/a and https://spam.example/b',
            'threshold' => 0.6,
            'recent_hashes' => [],
            'repeat_count' => 0,
        ];
    }
}
