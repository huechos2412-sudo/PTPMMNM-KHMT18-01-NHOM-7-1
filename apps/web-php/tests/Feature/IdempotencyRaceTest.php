<?php

namespace Tests\Feature;

use App\Models\ApiClient;
use App\Models\Comment;
use App\Models\Stream;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IdempotencyRaceTest extends TestCase
{
    use DatabaseMigrations;

    public function test_web_comment_returns_the_record_created_by_a_competing_request(): void
    {
        Http::fake();
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);
        $key = 'web-race-key';
        $body = 'A concurrent retry';

        Comment::creating(function (Comment $comment) use ($key, $body, $stream, $viewer): void {
            if ($comment->idempotency_key !== $key) {
                return;
            }

            DB::table('comments')->insert([
                'stream_id' => $stream->id,
                'user_id' => $viewer->id,
                'body' => $body,
                'status' => 'pending_review',
                'moderation_source' => 'fallback_pending',
                'idempotency_key' => $key,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', $key)
            ->postJson(route('streams.comments.store', $stream), ['body' => $body])
            ->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('comment.status', 'pending_review');

        $this->assertDatabaseCount('comments', 1);
        $this->assertDatabaseCount('moderation_logs', 0);
        Http::assertNothingSent();
    }

    public function test_external_comment_returns_the_record_created_by_a_competing_request(): void
    {
        Http::fake();
        $apiKey = 'external-race-api-key';
        $key = 'external-race-idempotency-key';
        $streamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($streamer);
        ApiClient::create([
            'name' => 'Race test client',
            'key_hash' => hash('sha256', $apiKey),
            'is_active' => true,
        ]);
        $body = 'A concurrent external retry';
        $authorName = 'Partner race test';

        Comment::creating(function (Comment $comment) use ($key, $body, $authorName, $stream): void {
            if ($comment->idempotency_key !== $key) {
                return;
            }

            DB::table('comments')->insert([
                'stream_id' => $stream->id,
                'external_author_name' => $authorName,
                'body' => $body,
                'status' => 'pending_review',
                'moderation_source' => 'fallback_pending',
                'idempotency_key' => $key,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->withHeader('X-API-Key', $apiKey)
            ->withHeader('Idempotency-Key', $key)
            ->postJson(route('api.v1.external.comments.store'), [
                'stream_id' => $stream->id,
                'author_name' => $authorName,
                'body' => $body,
            ])
            ->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('comment.status', 'pending_review');

        $this->assertDatabaseCount('comments', 1);
        $this->assertDatabaseCount('moderation_logs', 0);
        Http::assertNothingSent();
    }

    private function stream(User $owner): Stream
    {
        return Stream::create([
            'owner_id' => $owner->id,
            'title' => 'Idempotency race stream',
            'stream_source_url' => 'https://example.com/video.mp4',
            'is_live' => true,
            'spam_threshold' => 0.60,
        ]);
    }
}
