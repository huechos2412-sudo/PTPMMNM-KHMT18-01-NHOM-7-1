<?php

namespace Tests\Feature;

use App\Contracts\ModerationClientInterface;
use App\DTO\ModerationDecision;
use App\Jobs\ModerateComment;
use App\Models\ApiClient;
use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use App\Models\User;
use App\Services\MockModerationClient;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoCommentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CorePlatformTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_creates_four_roles_and_is_repeatable(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('users', 4);
        $this->assertDatabaseCount('streams', 2);
        $this->assertDatabaseCount('comments', 0);

        foreach (['admin', 'moderator', 'streamer', 'viewer'] as $role) {
            $this->assertDatabaseHas('users', ['role' => $role]);
        }
    }

    public function test_demo_comment_seeder_is_explicit_and_repeatable(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoCommentSeeder::class);
        $this->seed(DemoCommentSeeder::class);

        $this->assertDatabaseCount('comments', 4);
        $this->assertDatabaseHas('comments', [
            'idempotency_key' => 'seed-stream-1-comment-0',
            'body' => 'Chào mọi người, chất lượng video rất ổn!',
            'status' => 'published',
        ]);
    }

    public function test_database_seeder_refuses_to_create_demo_accounts_in_production(): void
    {
        $this->app['env'] = 'production';

        try {
            app(DatabaseSeeder::class)->run();
            $this->fail('Production demo seeding should be blocked by default.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Demo seeding is disabled in production', $exception->getMessage());
        }

        $this->assertDatabaseCount('users', 0);
    }

    public function test_database_seeder_allows_an_explicit_production_override(): void
    {
        $this->app['env'] = 'production';
        config(['app.allow_demo_seeding' => true]);

        app(DatabaseSeeder::class)->run();

        $this->assertDatabaseCount('users', 4);
    }

    public function test_mock_moderation_client_can_run_without_fastapi(): void
    {
        config(['services.moderation.driver' => 'mock']);

        $client = app(ModerationClientInterface::class);
        $this->assertInstanceOf(MockModerationClient::class, $client);

        $decision = $client->moderate([
            'text' => 'free money click here',
            'threshold' => 0.60,
        ]);

        $this->assertSame(0.92, $decision->spamScore);
        $this->assertSame('spam', $decision->label);
    }

    public function test_self_registration_always_assigns_viewer_role(): void
    {
        $usersBeforeRegistration = DB::table('users')->count();

        $this->post(route('register'), [
            'name' => 'New Member',
            'email' => 'new-member@example.com',
            'password' => 'SecurePassword123!',
            'password_confirmation' => 'SecurePassword123!',
            'role' => 'admin',
        ])->assertRedirect(route('streams.index'));

        $this->assertDatabaseHas('users', [
            'email' => 'new-member@example.com',
            'role' => 'viewer',
        ]);
        $this->assertSame($usersBeforeRegistration + 1, DB::table('users')->count());
    }

    public function test_login_throttle_is_scoped_by_normalized_email_and_ip_with_friendly_feedback(): void
    {
        config([
            'auth.login_rate_limit' => 1,
            'auth.login_ip_rate_limit' => 100,
        ]);
        $email = 'Viewer.Test@example.com';

        $this->withServerVariables(['REMOTE_ADDR' => '26.237.45.10'])
            ->post(route('login'), ['email' => $email, 'password' => 'wrong-password'])
            ->assertRedirect()
            ->assertSessionHasErrors(['email' => 'Thông tin đăng nhập không chính xác.']);

        $this->withServerVariables(['REMOTE_ADDR' => '26.237.45.10'])
            ->post(route('login'), ['email' => 'another@example.com', 'password' => 'wrong-password'])
            ->assertRedirect()
            ->assertSessionHasErrors(['email' => 'Thông tin đăng nhập không chính xác.']);

        $this->withServerVariables(['REMOTE_ADDR' => '26.237.45.11'])
            ->post(route('login'), ['email' => strtolower($email), 'password' => 'wrong-password'])
            ->assertRedirect()
            ->assertSessionHasErrors(['email' => 'Thông tin đăng nhập không chính xác.']);

        $this->withServerVariables(['REMOTE_ADDR' => '26.237.45.10'])
            ->post(route('login'), ['email' => strtolower($email), 'password' => 'wrong-password'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email')
            ->assertHeader('Retry-After');

        $this->withServerVariables(['REMOTE_ADDR' => '26.237.45.10'])
            ->get(route('login'))
            ->assertOk()
            ->assertSee('Bạn thao tác đăng nhập quá nhanh, vui lòng thử lại sau')
            ->assertSee('giây.');
    }

    public function test_viewer_can_log_in_again_from_the_same_radmin_ip_after_logout(): void
    {
        config([
            'auth.login_rate_limit' => 40,
            'auth.login_ip_rate_limit' => 120,
        ]);
        $viewer = User::factory()->create(['role' => 'viewer']);

        foreach (range(1, 2) as $attempt) {
            $this->withServerVariables(['REMOTE_ADDR' => '26.237.45.12'])
                ->post(route('login'), [
                    'email' => $viewer->email,
                    'password' => 'password',
                ])
                ->assertRedirect(route('streams.index'));
            $this->assertAuthenticatedAs($viewer);

            $this->post(route('logout'))
                ->assertRedirect(route('streams.index'));
        }
    }

    public function test_authenticated_user_can_open_stream_creation_form(): void
    {
        $user = User::factory()->create(['role' => 'streamer']);

        $this->actingAs($user)
            ->get(route('streams.create'))
            ->assertOk()
            ->assertSee('Tạo & chuẩn bị Livestream')
            ->assertSee('href="'.route('streams.create').'"', false)
            ->assertSee('name="threshold_level"', false)
            ->assertSee('value="medium"', false)
            ->assertSee('type="range"', false)
            ->assertSee('Nhẹ')
            ->assertSee('Trung bình')
            ->assertSee('Rất cao');
    }

    public function test_viewer_can_create_and_manage_own_stream_but_cannot_modify_others(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);
        $otherStreamer = User::factory()->create(['role' => 'streamer']);
        $otherStream = $this->stream($otherStreamer);

        // Viewer sees the creation form and can save a draft room.
        $this->actingAs($viewer)
            ->get(route('streams.create'))
            ->assertOk()
            ->assertSee('Tạo & chuẩn bị Livestream');

        $this->actingAs($viewer)
            ->post(route('streams.store'), [
                'title' => 'Viewer draft room',
                'description' => 'Prepared by viewer',
                'media_type' => 'image',
                'media_url' => '/images/live-placeholder.svg',
                'save_draft' => '1',
            ])
            ->assertRedirect();

        $ownStream = Stream::query()->where('owner_id', $viewer->id)->firstOrFail();
        $this->assertSame('draft', $ownStream->status);
        $this->assertFalse($ownStream->is_live);

        // Viewer can edit, go live, update threshold, and end their own stream.
        $this->actingAs($viewer)
            ->get(route('streams.edit', $ownStream))
            ->assertOk();

        $this->actingAs($viewer)
            ->put(route('streams.update', $ownStream), [
                'title' => 'Viewer live room',
                'description' => 'Now live',
                'media_type' => 'image',
                'media_url' => '/images/live-placeholder.svg',
                'go_live' => '1',
            ])
            ->assertRedirect(route('streams.show', $ownStream));

        $this->assertSame('live', $ownStream->fresh()->status);
        $this->assertTrue($ownStream->fresh()->is_live);

        // Header switches to active-room link for non-admin owner.
        $this->actingAs($viewer)
            ->get(route('streams.index'))
            ->assertOk()
            ->assertSee('Đang phát')
            ->assertSee(route('streams.show', $ownStream), false);

        // Single active room constraint applies to viewer as well.
        $this->actingAs($viewer)
            ->post(route('streams.store'), [
                'title' => 'Second room should redirect',
                'save_draft' => '1',
            ])
            ->assertRedirect(route('streams.show', $ownStream));
        $this->assertSame(1, Stream::query()->where('owner_id', $viewer->id)->count());

        $this->actingAs($viewer)
            ->patchJson(route('streams.threshold.update', $ownStream), ['threshold_level' => 'high'])
            ->assertOk();

        $this->actingAs($viewer)
            ->patch(route('streams.end', $ownStream))
            ->assertRedirect(route('streams.show', $ownStream));
        $this->assertSame('ended', $ownStream->fresh()->status);
        $this->assertFalse($ownStream->fresh()->is_live);

        // Viewer still gets 403 when trying to modify or end another user's stream.
        $this->actingAs($viewer)
            ->get(route('streams.edit', $otherStream))
            ->assertForbidden();
        $this->actingAs($viewer)
            ->put(route('streams.update', $otherStream), ['title' => 'Hijacked'])
            ->assertForbidden();
        $this->actingAs($viewer)
            ->patchJson(route('streams.threshold.update', $otherStream), ['threshold_level' => 'low'])
            ->assertForbidden();
        $this->actingAs($viewer)
            ->patch(route('streams.end', $otherStream))
            ->assertForbidden();
        $this->assertTrue($otherStream->fresh()->is_live);
    }

    public function test_streamer_cannot_create_second_live_until_current_live_is_ended(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $current = $this->stream($streamer);
        $current->forceFill(['created_at' => now()->subMinute()])->save();
        $current->refresh();
        $oldComment = Comment::create([
            'stream_id' => $current->id,
            'user_id' => User::factory()->create(['role' => 'viewer'])->id,
            'body' => 'Comment from the first session',
            'status' => 'published',
            'moderation_source' => 'manual',
            'idempotency_key' => 'first-session-comment',
        ]);
        $firstStreamCreatedAt = $current->created_at;
        $payload = [
            'title' => 'Second live',
            'description' => 'Second stream attempt',
            'stream_source_url' => 'https://example.com/second.mp4',
            'is_live' => '0',
            'spam_threshold' => '0.60',
            'go_live' => '1',
        ];

        $this->actingAs($streamer)
            ->get(route('streams.create'))
            ->assertOk()
            ->assertSee('Bạn đang có một livestream chưa kết thúc. Hãy kết thúc phòng hiện tại trước khi tạo live mới.')
            ->assertSee(route('streams.show', $current), false)
            ->assertDontSee('data-live-studio', false);

        $this->post(route('streams.store'), $payload)
            ->assertRedirect(route('streams.show', $current))
            ->assertSessionHas('error');
        $this->assertDatabaseCount('streams', 1);

        $this->patch(route('streams.end', $current))
            ->assertRedirect(route('streams.show', $current));
        $this->assertDatabaseHas('streams', [
            'id' => $current->id,
            'is_live' => false,
            'status' => 'ended',
        ]);
        $this->get(route('streams.show', $current))
            ->assertOk()
            ->assertSee('Phiên live đã kết thúc.')
            ->assertSee(route('streams.create'), false);

        $this->post(route('streams.store'), $payload)
            ->assertRedirect();
        $second = Stream::query()
            ->where('owner_id', $streamer->id)
            ->where('title', 'Second live')
            ->sole();
        $this->assertNotSame($current->id, $second->id);
        $this->assertNotSame($firstStreamCreatedAt->toDateTimeString(), $second->created_at->toDateTimeString());
        $this->assertSame('live', $second->status);
        $this->assertDatabaseCount('streams', 2);
        $this->assertDatabaseHas('streams', [
            'id' => $current->id,
            'owner_id' => $streamer->id,
            'status' => 'ended',
        ]);
        $this->assertDatabaseHas('comments', [
            'id' => $oldComment->id,
            'stream_id' => $current->id,
            'body' => 'Comment from the first session',
        ]);
    }

    public function test_ended_stream_cannot_be_edited_or_reactivated(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $ended = $this->stream($streamer);
        $ended->update(['status' => 'ended', 'is_live' => false]);
        $originalTitle = $ended->title;

        $this->actingAs($streamer)
            ->put(route('streams.update', $ended), [
                'title' => 'Attempted overwrite',
                'description' => $ended->description,
                'stream_source_url' => $ended->stream_source_url,
                'is_live' => '1',
                'go_live' => '1',
                'spam_threshold' => '0.60',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('streams', [
            'id' => $ended->id,
            'title' => $originalTitle,
            'status' => 'ended',
            'is_live' => false,
        ]);
    }

    public function test_streamer_can_start_a_draft_once_and_new_session_gets_a_new_id(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $this->actingAs($streamer)
            ->post(route('streams.store'), [
                'title' => 'Session A',
                'description' => 'First session',
                'stream_source_url' => 'https://example.com/session-a.mp4',
                'media_type' => 'video',
                'is_live' => '0',
                'spam_threshold' => '0.60',
                'save_draft' => '1',
            ])
            ->assertRedirect();

        $sessionA = Stream::query()->where('title', 'Session A')->sole();
        $this->assertSame('draft', $sessionA->status);

        $this->put(route('streams.update', $sessionA), [
            'title' => $sessionA->title,
            'description' => $sessionA->description,
            'stream_source_url' => $sessionA->stream_source_url,
            'is_live' => '1',
            'go_live' => '1',
            'spam_threshold' => '0.60',
        ])->assertRedirect(route('streams.show', $sessionA));

        $this->assertDatabaseHas('streams', ['id' => $sessionA->id, 'status' => 'live', 'is_live' => true]);
        $this->patch(route('streams.end', $sessionA))->assertRedirect(route('streams.show', $sessionA));

        $this->post(route('streams.store'), [
            'title' => 'Session B',
            'description' => 'Second session',
            'stream_source_url' => 'https://example.com/session-b.mp4',
            'media_type' => 'video',
            'is_live' => '1',
            'go_live' => '1',
            'spam_threshold' => '0.60',
        ])->assertRedirect();

        $sessionB = Stream::query()->where('title', 'Session B')->sole();
        $this->assertNotSame($sessionA->id, $sessionB->id);
        $this->assertDatabaseHas('streams', ['id' => $sessionA->id, 'status' => 'ended', 'is_live' => false]);
        $this->assertDatabaseHas('streams', ['id' => $sessionB->id, 'status' => 'live', 'is_live' => true]);
    }

    public function test_draft_stream_blocks_second_room_until_draft_is_ended(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $draftPayload = [
            'title' => 'Prepared room',
            'description' => null,
            'stream_source_url' => 'https://example.com/prepared.mp4',
            'is_live' => '0',
            'spam_threshold' => '0.60',
            'save_draft' => '1',
        ];

        $this->actingAs($streamer)
            ->post(route('streams.store'), $draftPayload)
            ->assertRedirect();
        $draft = Stream::where('owner_id', $streamer->id)->firstOrFail();
        $this->assertSame('draft', $draft->status);

        $this->get(route('streams.edit', $draft))
            ->assertOk()
            ->assertSee('Hủy phòng chờ phát');

        $this->post(route('streams.store'), [...$draftPayload, 'title' => 'Blocked room'])
            ->assertRedirect(route('streams.edit', $draft))
            ->assertSessionHas('error');
        $this->assertDatabaseCount('streams', 1);

        $this->patch(route('streams.end', $draft))
            ->assertRedirect(route('streams.show', $draft));
        $this->post(route('streams.store'), [...$draftPayload, 'title' => 'Next draft'])
            ->assertRedirect();
        $this->assertDatabaseHas('streams', [
            'owner_id' => $streamer->id,
            'title' => 'Next draft',
            'status' => 'draft',
        ]);
    }

    public function test_guest_is_redirected_from_stream_creation_form_to_login(): void
    {
        $this->get(route('streams.create'))
            ->assertRedirect(route('login'));
    }

    public function test_account_menu_posts_logout_and_clears_the_authenticated_session(): void
    {
        $user = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($user)
            ->get(route('streams.index'))
            ->assertOk()
            ->assertSee('account-toggle', false)
            ->assertSee('aria-controls="account-dropdown"', false)
            ->assertSee('action="'.route('logout').'"', false)
            ->assertSee('name="_token"', false)
            ->assertSee('Đăng xuất');

        $this->post(route('logout'))
            ->assertRedirect(route('streams.index'));

        $this->assertGuest();
    }

    public function test_whitespace_only_comments_are_rejected(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'whitespace-only')
            ->postJson(route('streams.comments.store', $stream), ['body' => " \n\t"])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body');

        $this->assertDatabaseCount('comments', 0);
    }

    public function test_comment_retries_are_idempotent(): void
    {
        $this->fakeModerationService();

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'retry-key-1')
            ->postJson(route('streams.comments.store', $stream), [
                'body' => 'Hello livestream',
                'client_temp_id' => 'temp-retry-key-1',
            ])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published')
            ->assertJsonPath('client_temp_id', 'temp-retry-key-1')
            ->assertJsonPath('duplicate', false);

        $this->withHeader('Idempotency-Key', 'retry-key-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Hello livestream'])
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $this->withHeader('Idempotency-Key', 'retry-key-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Changed content'])
            ->assertConflict();

        Http::assertSentCount(1);
        $this->assertDatabaseCount('comments', 1);
        $this->assertDatabaseCount('moderation_logs', 1);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => Comment::query()->value('id'),
            'action' => 'ai_moderate',
            'old_status' => 'pending_review',
            'new_status' => 'published',
            'actor_id' => null,
        ]);
    }

    public function test_viewer_moderation_uses_hybrid_prefilter_and_dispatches_async_job(): void
    {
        Queue::fake();
        config(['services.moderation.async' => true]);

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);
        $stream->update(['link_policy' => 'review']);

        // Clean comment publishes immediately and still dispatches async AI post-check.
        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'hybrid-clean-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'xin chào'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published')
            ->assertJsonPath('moderation_fallback', false);

        $cleanComment = Comment::where('idempotency_key', 'hybrid-clean-1')->firstOrFail();
        $this->assertSame('published', $cleanComment->status);
        Queue::assertPushed(ModerateComment::class, fn (ModerateComment $job): bool =>
            $job->commentId === $cleanComment->id
            && $job->streamId === $stream->id
            && $job->authorId === $viewer->id
        );

        // Normal Vietnamese words similar to profanity roots must not false-positive.
        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'hybrid-clean-vi')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'cho bạn chọn cách lớn lên'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published')
            ->assertJsonPath('moderation_fallback', false);

        // Suspicious spam/link comment is held in pending_review immediately and queued for AI.
        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'hybrid-flagged-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'free money click here https://spam.example'])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('moderation_fallback', false);

        $flaggedComment = Comment::where('idempotency_key', 'hybrid-flagged-1')->firstOrFail();
        $this->assertSame('pending_review', $flaggedComment->status);
        Queue::assertPushed(ModerateComment::class, fn (ModerateComment $job): bool =>
            $job->commentId === $flaggedComment->id
            && $job->streamId === $stream->id
            && $job->authorId === $viewer->id
        );

        // Duplicate comment from same author is also held in pending_review.
        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'hybrid-repeat-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'xin chào'])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('moderation_fallback', false);

        $this->assertSame('pending_review', Comment::where('idempotency_key', 'hybrid-repeat-1')->firstOrFail()->status);
    }

    public function test_hybrid_background_moderation_revokes_flagged_comment_and_keeps_published_on_timeout(): void
    {
        config([
            'services.moderation.async' => true,
            'services.chat_push.internal_url' => 'http://127.0.0.1:8002',
            'services.chat_push.public_url' => 'http://26.237.45.72:8002',
            'services.chat_push.secret' => 'test-only-push-secret',
        ]);
        Http::fake([
            'http://127.0.0.1:8002/internal/events' => Http::response(['ok' => true], 200),
            'http://127.0.0.1:8001/v1/moderate' => Http::sequence()
                ->push(['spam_score' => 0.85, 'label' => 'spam', 'reason' => 'Indirect harassment detected.'], 200)
                ->push(['detail' => 'Local AI model timed out.'], 504)
                ->push(['detail' => 'Local AI model timed out.'], 504),
        ]);

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $otherViewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);

        // 1. Clean comment starts published, then background AI flags it -> pending_review + push + removed_ids.
        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'hybrid-revoke-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Mình nghĩ bạn nên xem lại'])
            ->assertCreated();

        $revoked = Comment::where('idempotency_key', 'hybrid-revoke-1')->firstOrFail();
        $this->assertSame('pending_review', $revoked->status);
        $this->assertSame('ai', $revoked->moderation_source);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $revoked->id,
            'action' => 'ai_moderate',
            'old_status' => 'published',
            'new_status' => 'pending_review',
        ]);

        Http::assertSent(fn (Request $request): bool =>
            $request->url() === 'http://127.0.0.1:8002/internal/events'
            && $request['event'] === 'comment.updated'
            && $request['comment_id'] === $revoked->id
            && $request['previous_status'] === 'published'
            && $request['status'] === 'pending_review'
        );

        $this->actingAs($otherViewer)
            ->getJson(route('streams.comments.poll', ['stream' => $stream, 'after_id' => $revoked->id, 'after_moderation_log_id' => 0]))
            ->assertOk()
            ->assertJsonFragment(['removed_ids' => [$revoked->id]]);

        // 2. Clean comment starts published, AI times out -> stays published + logs fallback_pending.
        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'hybrid-timeout-clean')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Buổi live hôm nay tuyệt vời'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published')
            ->assertJsonPath('moderation_fallback', false);

        $kept = Comment::where('idempotency_key', 'hybrid-timeout-clean')->firstOrFail();
        $this->assertSame('published', $kept->status);
        $this->assertSame('fallback_pending', $kept->moderation_source);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $kept->id,
            'action' => 'fallback_pending',
            'old_status' => 'published',
            'new_status' => 'published',
        ]);

        // 3. Flagged comment starts pending_review, AI times out -> stays pending_review.
        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'hybrid-timeout-flagged')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'free money click here'])
            ->assertCreated()
            ->assertJsonPath('comment', null);

        $held = Comment::where('idempotency_key', 'hybrid-timeout-flagged')->firstOrFail();
        $this->assertSame('pending_review', $held->status);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $held->id,
            'action' => 'fallback_pending',
            'old_status' => 'pending_review',
            'new_status' => 'pending_review',
        ]);
    }

    public function test_comment_push_publishes_metadata_and_echoes_optimistic_correlation_id(): void
    {
        config([
            'services.moderation.driver' => 'mock',
            'services.chat_push.internal_url' => 'http://127.0.0.1:8002',
            'services.chat_push.public_url' => 'http://26.237.45.72:8002',
            'services.chat_push.secret' => 'test-only-push-secret',
        ]);
        Http::fake();

        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream(User::factory()->create(['role' => 'streamer']));
        $tempId = 'c0a80123-4567-4abc-8def-123456789abc';

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'push-comment-1')
            ->postJson(route('streams.comments.store', $stream), [
                'body' => 'A safe comment',
                'client_temp_id' => $tempId,
            ])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published')
            ->assertJsonPath('client_temp_id', $tempId);

        Http::assertSent(function (Request $request) use ($stream): bool {
            return $request->url() === 'http://127.0.0.1:8002/internal/events'
                && $request->hasHeader('X-Chat-Push-Token', 'test-only-push-secret')
                && $request['event'] === 'comment.created'
                && $request['stream_id'] === $stream->id
                && $request['visibility'] === 'public'
                && ! array_key_exists('body', $request->data());
        });
        Http::assertSentCount(1);
    }

    public function test_chat_push_is_disabled_by_default_and_page_token_is_room_scoped(): void
    {
        config([
            'services.chat_push.internal_url' => null,
            'services.chat_push.public_url' => null,
            'services.chat_push.secret' => null,
        ]);
        Http::fake();
        $owner = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($owner);

        $this->actingAs($viewer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('data-push-url=""', false)
            ->assertSee('data-push-token=""', false);
        Http::assertNothingSent();

        config([
            'services.chat_push.internal_url' => 'http://127.0.0.1:8002',
            'services.chat_push.public_url' => 'http://26.237.45.72:8002',
            'services.chat_push.secret' => 'test-only-push-secret',
        ]);
        $response = $this->getJson(route('streams.comments.push-token', $stream))->assertOk();
        $token = $response->json('token');
        [$encodedClaims] = explode('.', $token);
        $claims = json_decode(base64_decode(strtr($encodedClaims, '-_', '+/')), true);

        $this->assertSame($stream->id, $claims['stream_id']);
        $this->assertSame($viewer->id, $claims['user_id']);
        $this->assertFalse($claims['can_inspect']);
        $this->assertStringStartsWith('http://26.237.45.72:8002/streams/', $response->json('url'));
        $this->assertStringNotContainsString('test-only-push-secret', $response->getContent());

        $ownerResponse = $this->actingAs($owner)
            ->getJson(route('streams.comments.push-token', $stream))
            ->assertOk();
        [$ownerEncodedClaims] = explode('.', $ownerResponse->json('token'));
        $ownerClaims = json_decode(base64_decode(strtr($ownerEncodedClaims, '-_', '+/')), true);
        $this->assertSame($stream->id, $ownerClaims['stream_id']);
        $this->assertTrue($ownerClaims['can_inspect']);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)
            ->getJson(route('streams.comments.push-token', $stream))
            ->assertOk()
            ->assertJsonPath('url', $response->json('url'));

        DB::table('channel_blocks')->insert([
            'streamer_id' => $owner->id,
            'blocked_user_id' => $viewer->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($viewer)
            ->getJson(route('streams.comments.push-token', $stream))
            ->assertForbidden();
    }

    public function test_hide_delete_and_end_publish_room_scoped_change_notifications(): void
    {
        config([
            'services.chat_push.internal_url' => 'http://127.0.0.1:8002',
            'services.chat_push.public_url' => 'http://26.237.45.72:8002',
            'services.chat_push.secret' => 'test-only-push-secret',
        ]);
        Http::fake();

        $owner = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($owner);
        $comment = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => User::factory()->create(['role' => 'viewer'])->id,
            'body' => 'Public comment',
            'status' => 'published',
            'moderation_source' => 'manual',
            'idempotency_key' => 'push-mutation-comment',
        ]);

        $this->actingAs($owner)
            ->patchJson(route('streams.comments.hide', [$stream, $comment]))
            ->assertOk()
            ->assertJsonPath('status', 'hidden');
        $this->deleteJson(route('streams.comments.destroy', [$stream, $comment]))
            ->assertOk()
            ->assertJsonPath('deleted', true);
        $this->patch(route('streams.end', $stream))->assertRedirect();

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => (
            $request['event'] === 'comment.updated'
            && $request['stream_id'] === $stream->id
            && $request['previous_status'] === 'published'
            && $request['status'] === 'hidden'
            && $request['visibility'] === 'public'
        ));
        Http::assertSent(fn (Request $request): bool => (
            $request['event'] === 'comment.deleted'
            && $request['stream_id'] === $stream->id
            && $request['deleted'] === true
        ));
        Http::assertSent(fn (Request $request): bool => (
            $request['event'] === 'stream.status_changed'
            && $request['stream_id'] === $stream->id
            && $request['stream_status'] === 'ended'
            && $request['is_live'] === false
        ));
    }

    public function test_comment_rate_limit_is_per_user_with_a_separate_shared_ip_ceiling(): void
    {
        config([
            'services.moderation.driver' => 'mock',
            'services.chat.comment_rate_limit' => 1,
            'services.chat.comment_ip_rate_limit' => 100,
        ]);
        $stream = $this->stream(User::factory()->create(['role' => 'streamer']));
        $firstViewer = User::factory()->create(['role' => 'viewer']);
        $secondViewer = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($firstViewer)
            ->withHeader('Idempotency-Key', 'viewer-a-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'First comment'])
            ->assertCreated();
        $this->withHeader('Idempotency-Key', 'viewer-a-2')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Second comment'])
            ->assertTooManyRequests()
            ->assertJsonPath('retry_after', 60);
        $this->actingAs($secondViewer)
            ->withHeader('Idempotency-Key', 'viewer-b-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Another viewer'])
            ->assertCreated();
    }

    public function test_spam_pattern_is_held_for_moderation(): void
    {
        $this->fakeModerationService();

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'spam-pattern-comment')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'free money click here'])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('message', 'Bình luận đã được tiếp nhận.');

        $this->assertDatabaseHas('comments', [
            'idempotency_key' => 'spam-pattern-comment',
            'status' => 'pending_review',
            'moderation_source' => 'ai',
        ]);
        $comment = Comment::where('idempotency_key', 'spam-pattern-comment')->firstOrFail();
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'action' => 'ai_moderate',
            'old_status' => 'pending_review',
            'new_status' => 'pending_review',
            'new_reason' => 'AI label: spam. Mock moderation detected a spam pattern.',
        ]);
    }

    public function test_ai_score_at_auto_ban_threshold_hides_comment_and_blocks_viewer_but_fallback_does_not(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => function ($request) {
                $isSevereSpam = str_contains($request['text'], 'severe');
                $spamScore = $isSevereSpam ? 0.92 : 0.05;

                return Http::response([
                    'spam_score' => $spamScore,
                    'label' => $spamScore >= 0.6 ? 'spam' : 'normal',
                    'reason' => $isSevereSpam ? 'High-confidence spam.' : null,
                ], 200);
            },
        ]);

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);
        $viewer->subscriptions()->attach($streamer->id);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'auto-ban-severe')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'severe spam'])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('auto_blocked', true)
            ->assertJsonPath('message', 'Bình luận vi phạm nghiêm trọng tiêu chuẩn cộng đồng đã bị xóa và tài khoản bị cấm vĩnh viễn khỏi kênh này.');

        $this->assertDatabaseHas('channel_blocks', [
            'streamer_id' => $streamer->id,
            'blocked_user_id' => $viewer->id,
            'expires_at' => null,
        ]);
        $this->assertDatabaseMissing('channel_subscriptions', [
            'streamer_id' => $streamer->id,
            'subscriber_id' => $viewer->id,
        ]);
        $blockedComment = Comment::withTrashed()->where('idempotency_key', 'auto-ban-severe')->firstOrFail();
        $this->assertSame('hidden', $blockedComment->status);
        $this->assertTrue($blockedComment->trashed());
        $this->assertSame('ai', $blockedComment->moderation_source);
        $autoBanLog = $blockedComment->moderationLogs()->firstOrFail();
        $this->assertSame('auto_ban_triggered', $autoBanLog->action);
        $this->assertSame([
            'spam_score' => 0.92,
            'applied_threshold' => 0.6,
            'threshold_level' => 'medium',
            'source' => 'ai',
            'auto_ban_threshold' => 0.92,
        ], $autoBanLog->metadata);

        $this->actingAs($viewer)
            ->get(route('streams.show', $stream))
            ->assertForbidden();
        $this->actingAs($viewer)
            ->getJson(route('streams.comments.poll', $stream))
            ->assertForbidden()
            ->assertJsonPath('message', 'Bạn đã bị chặn khỏi kênh này.');
        $this->withHeader('Idempotency-Key', 'after-auto-block')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Hello'])
            ->assertForbidden();

        $this->actingAs($streamer)
            ->get(route('channels.blocks.index', $streamer))
            ->assertOk()
            ->assertSee($viewer->name);
        $this->actingAs($streamer)
            ->delete(route('channels.blocks.destroy', [$streamer, $viewer]))
            ->assertRedirect();
        $this->actingAs($viewer)
            ->get(route('streams.show', $stream))
            ->assertOk();

        $fallbackOwner = User::factory()->create(['role' => 'streamer']);
        $fallbackViewer = User::factory()->create(['role' => 'viewer']);
        $fallbackStream = $this->stream($fallbackOwner);
        $this->app->instance(ModerationClientInterface::class, new class implements ModerationClientInterface
        {
            public function moderate(array $payload): ModerationDecision
            {
                throw new \RuntimeException('simulated AI outage');
            }
        });

        $this->actingAs($fallbackViewer)
            ->withHeader('Idempotency-Key', 'fallback-never-auto-bans')
            ->postJson(route('streams.comments.store', $fallbackStream), ['body' => 'severe fallback input'])
            ->assertCreated()
            ->assertJsonPath('auto_blocked', false)
            ->assertJsonPath('comment', null);

        $fallbackComment = Comment::where('idempotency_key', 'fallback-never-auto-bans')->firstOrFail();
        $this->assertSame('pending_review', $fallbackComment->status);
        $this->assertSame('fallback_pending', $fallbackComment->moderation_source);
        $this->assertDatabaseMissing('channel_blocks', [
            'streamer_id' => $fallbackOwner->id,
            'blocked_user_id' => $fallbackViewer->id,
        ]);
        $fallbackLog = $fallbackComment->moderationLogs()->firstOrFail();
        $this->assertSame('fallback', $fallbackLog->metadata['source']);
        $this->assertNull($fallbackLog->metadata['spam_score']);
    }

    public function test_streamer_owner_and_admin_comments_publish_without_ai_moderation_or_auto_ban(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => Http::response([
                'spam_score' => 0.99,
                'label' => 'spam',
                'reason' => 'High-confidence spam.',
            ], 200),
        ]);

        $streamer = User::factory()->create(['role' => 'streamer']);
        $admin = User::factory()->create(['role' => 'admin']);
        $stream = $this->stream($streamer);

        $this->actingAs($streamer)
            ->withHeader('Idempotency-Key', 'streamer-not-auto-banned')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'xin chào'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published')
            ->assertJsonPath('auto_blocked', false);

        $this->actingAs($admin)
            ->withHeader('Idempotency-Key', 'admin-not-auto-banned')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'mọi người thế nào'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published')
            ->assertJsonPath('auto_blocked', false);

        foreach ([$streamer, $admin] as $author) {
            $comment = Comment::where('idempotency_key', $author->hasRole('admin')
                ? 'admin-not-auto-banned'
                : 'streamer-not-auto-banned')->firstOrFail();
            $this->assertSame('published', $comment->status);
            $this->assertSame('manual', $comment->moderation_source);
            $this->assertDatabaseMissing('channel_blocks', [
                'streamer_id' => $streamer->id,
                'blocked_user_id' => $author->id,
            ]);
        }

        Http::assertNothingSent();
    }

    public function test_repeated_identical_comment_warns_once_then_blocks_on_third_send(): void
    {
        $expectedRepeatCounts = [0, 1, 2];
        $requestIndex = 0;
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => function ($request) use (&$requestIndex, $expectedRepeatCounts) {
                $this->assertSame($expectedRepeatCounts[$requestIndex], $request['repeat_count']);
                $requestIndex++;

                return Http::response([
                    'spam_score' => $request['repeat_count'] >= 1 ? 0.90 : 0.05,
                    'targeted_abuse_score' => 0.0,
                    'label' => $request['repeat_count'] >= 1 ? 'spam' : 'normal',
                    'reason' => $request['repeat_count'] >= 1
                        ? 'Repeated identical comment detected.'
                        : null,
                ], 200);
            },
        ]);

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'repeat-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'hello'])
            ->assertCreated()
            ->assertJsonPath('comment.body', 'hello')
            ->assertJsonPath('spam_warning', false)
            ->assertJsonPath('auto_blocked', false);

        $this->withHeader('Idempotency-Key', 'repeat-2')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'hello'])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('spam_warning', true)
            ->assertJsonPath('repeat_count', 2)
            ->assertJsonPath('auto_blocked', false)
            ->assertJsonPath('message', 'Bạn đã gửi bình luận giống nhau 2 lần trong 30 giây. Đây là cảnh báo lần 1; lần gửi giống nhau thứ 3 sẽ xóa bình luận và cấm vĩnh viễn khỏi kênh.');

        $this->withHeader('Idempotency-Key', 'repeat-3')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'hello'])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('spam_warning', false)
            ->assertJsonPath('repeat_count', 3)
            ->assertJsonPath('auto_blocked', true)
            ->assertJsonPath('message', 'Bạn đã gửi lặp chính xác nội dung 3 lần trong 30 giây. Bình luận spam đã bị xóa và tài khoản bị cấm vĩnh viễn khỏi kênh này.');

        $block = DB::table('channel_blocks')
            ->where('streamer_id', $streamer->id)
            ->where('blocked_user_id', $viewer->id)
            ->first();
        $this->assertNotNull($block);
        $this->assertNull($block->expires_at);

        foreach (['repeat-1', 'repeat-2', 'repeat-3'] as $repeatKey) {
            $this->assertTrue(Comment::withTrashed()->where('idempotency_key', $repeatKey)->firstOrFail()->trashed());
        }

        $this->assertDatabaseHas('moderation_logs', [
            'action' => 'repeat_spam_warning',
            'new_reason' => 'Phát hiện gửi lặp chính xác nội dung 2 lần trong 30 giây; cảnh báo lần 1.',
        ]);
        $this->assertDatabaseHas('moderation_logs', [
            'action' => 'auto_block',
            'new_reason' => 'Phát hiện gửi lặp chính xác nội dung 3 lần trong 30 giây; tự động xóa bình luận spam và cấm vĩnh viễn khỏi kênh.',
        ]);

        // Blocked user is rejected while permanently banned.
        $this->actingAs($viewer)
            ->getJson(route('streams.comments.poll', $stream))
            ->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($streamer)
            ->get(route('channels.blocks.index', $streamer))
            ->assertOk()
            ->assertSee('is-permanent', false)
            ->assertSee('Phát hiện gửi lặp chính xác nội dung 3 lần trong 30 giây; tự động xóa bình luận spam và cấm vĩnh viễn khỏi kênh.');

        $this->actingAs($admin)
            ->get(route('admin.blocks.index'))
            ->assertOk()
            ->assertSee('is-permanent', false)
            ->assertSee('Phát hiện gửi lặp chính xác nội dung 3 lần trong 30 giây; tự động xóa bình luận spam và cấm vĩnh viễn khỏi kênh.');

        // Still blocked after 11 minutes because ban is permanent.
        $this->travel(11)->minutes();
        $this->actingAs($viewer)
            ->getJson(route('streams.comments.poll', $stream))
            ->assertForbidden();
    }

    public function test_repeat_detection_respects_time_window_user_scope_and_exact_matching(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => function ($request) {
                $this->assertSame(0, $request['repeat_count']);

                return Http::response([
                    'spam_score' => 0.05,
                    'targeted_abuse_score' => 0.0,
                    'label' => 'normal',
                    'reason' => null,
                ], 200);
            },
        ]);

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewerA = User::factory()->create(['role' => 'viewer']);
        $viewerB = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);
        $stream->update(['spam_threshold' => 0.80]);

        // Historical "ngon" comments sent outside the 30s window must not count as active repeats.
        foreach ([1200, 600, 45] as $index => $secondsAgo) {
            $old = Comment::create([
                'stream_id' => $stream->id,
                'user_id' => $viewerA->id,
                'body' => 'ngon',
                'status' => 'published',
                'moderation_source' => 'ai',
                'idempotency_key' => 'old-ngon-'.$index,
            ]);
            $old->forceFill(['created_at' => now()->subSeconds($secondsAgo)])->save();
        }

        // Another user posting "không ngon" and "ngon" right now must not affect viewerA.
        $this->actingAs($viewerB)
            ->withHeader('Idempotency-Key', 'viewer-b-khong-ngon')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'không ngon'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published');

        $this->actingAs($viewerB)
            ->withHeader('Idempotency-Key', 'viewer-b-ngon')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'ngon'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published');

        // ViewerA posting "không ngon" then "ngon" must not trigger substring or stale repeat block.
        $this->actingAs($viewerA)
            ->withHeader('Idempotency-Key', 'viewer-a-khong-ngon')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'không ngon'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published');

        $this->actingAs($viewerA)
            ->withHeader('Idempotency-Key', 'viewer-a-ngon-fresh')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'ngon'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published')
            ->assertJsonPath('spam_warning', false)
            ->assertJsonPath('auto_blocked', false);

        $this->assertDatabaseMissing('channel_blocks', [
            'streamer_id' => $streamer->id,
            'blocked_user_id' => $viewerA->id,
        ]);
    }

    public function test_async_mode_blocks_three_identical_comments_in_30s_even_without_queue_worker_and_renders_consistent_avatar(): void
    {
        Queue::fake();
        config(['services.moderation.async' => true]);

        $streamer = User::factory()->create(['role' => 'streamer', 'name' => 'Host User']);
        $viewer = User::factory()->create(['role' => 'viewer', 'name' => 'Viewer Match']);
        $stream = $this->stream($streamer);

        // Watch page exposes current user name and deterministic avatar color matching JS helper.
        $expectedColor = \App\Support\AvatarColor::for($viewer->id, $viewer->name);
        $this->assertSame(
            'hsl('.((($viewer->id * 137) + 41) % 360).' 42% 38%)',
            $expectedColor,
        );
        $this->actingAs($viewer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('data-current-user-name="Viewer Match"', false)
            ->assertSee('background-color: '.$expectedColor, false);

        // 1st send: published immediately, queued for AI check.
        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'sync-repeat-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'ngon'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published')
            ->assertJsonPath('spam_warning', false)
            ->assertJsonPath('auto_blocked', false);

        // 2nd send within 30s: held pending_review + immediate warning.
        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'sync-repeat-2')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'ngon'])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('spam_warning', true)
            ->assertJsonPath('repeat_count', 2)
            ->assertJsonPath('auto_blocked', false);

        // 3rd send within 30s: immediate 10-minute temp block even though queue worker never ran.
        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'sync-repeat-3')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'ngon'])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('auto_blocked', true)
            ->assertJsonPath('repeat_count', 3);

        $block = DB::table('channel_blocks')
            ->where('streamer_id', $streamer->id)
            ->where('blocked_user_id', $viewer->id)
            ->first();
        $this->assertNotNull($block);
        $this->assertNull($block->expires_at);

        // Visible in owner's blocked-users list with permanent badge.
        $this->actingAs($streamer)
            ->get(route('channels.blocks.index', $streamer))
            ->assertOk()
            ->assertSee('Viewer Match')
            ->assertSee('is-permanent', false);

        // 4th send is rejected immediately with 403 + is_blocked.
        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'sync-repeat-4')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'ngon'])
            ->assertForbidden()
            ->assertJsonPath('is_blocked', true);

        // Still blocked after 11 minutes because ban is permanent.
        $this->travel(11)->minutes();
        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'sync-repeat-after-expiry')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'ngon'])
            ->assertForbidden()
            ->assertJsonPath('is_blocked', true);
    }

    public function test_obvious_spam_is_held_by_ai_then_hidden_by_moderator_with_both_audit_logs(): void
    {
        $this->fakeModerationService();

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $stream = $this->stream($streamer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'obvious-spam-human-hide')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'free money click here'])
            ->assertCreated()
            ->assertJsonPath('comment', null);

        $comment = Comment::where('idempotency_key', 'obvious-spam-human-hide')->firstOrFail();
        $this->actingAs($moderator)
            ->patch($this->moderationUrl($comment, 'hide'), ['reason' => 'Confirmed spam'])
            ->assertRedirect();

        $this->assertDatabaseHas('comments', [
            'id' => $comment->id,
            'status' => 'hidden',
            'moderation_source' => 'manual',
        ]);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'action' => 'ai_moderate',
            'new_status' => 'pending_review',
        ]);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'actor_id' => $moderator->id,
            'action' => 'hide',
            'old_status' => 'pending_review',
            'new_status' => 'hidden',
            'new_reason' => 'Confirmed spam',
        ]);
        $this->assertDatabaseCount('moderation_logs', 2);
    }

    public function test_pending_comments_are_private_and_can_be_moderated(): void
    {
        $author = User::factory()->create(['role' => 'viewer']);
        $otherViewer = User::factory()->create(['role' => 'viewer']);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $stream = $this->stream($author);
        $comment = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $author->id,
            'body' => 'Only its author can see the review notice',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'private-pending-comment',
        ]);

        $this->actingAs($otherViewer)
            ->get(route('streams.show', $stream))
            ->assertDontSee('Only its author can see the review notice')
            ->assertDontSee('Đang chờ kiểm duyệt');

        $this->actingAs($author)
            ->get(route('streams.show', $stream))
            ->assertDontSee('Đang chờ kiểm duyệt')
            ->assertDontSee('Only its author can see the review notice');

        $this->actingAs($author)
            ->getJson(route('streams.comments.poll', ['stream' => $stream, 'after_id' => 0]))
            ->assertOk()
            ->assertJsonCount(0, 'comments')
            ->assertJsonCount(0, 'moderation_comments')
            ->assertJsonMissingPath('own_statuses');

        $this->actingAs($otherViewer)
            ->patch($this->moderationUrl($comment, 'approve'))
            ->assertForbidden();

        $this->actingAs($moderator)
            ->patch($this->moderationUrl($comment, 'approve'), ['reason' => 'Reviewed'])
            ->assertRedirect();

        $this->assertDatabaseHas('comments', [
            'id' => $comment->id,
            'status' => 'published',
            'moderation_source' => 'manual',
        ]);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'actor_id' => $moderator->id,
            'action' => 'manual_approve',
            'old_status' => 'pending_review',
            'new_status' => 'published',
            'new_reason' => 'Reviewed',
        ]);

        $this->actingAs($moderator)
            ->patch($this->moderationUrl($comment, 'hide'))
            ->assertRedirect();
        $this->assertDatabaseHas('comments', ['id' => $comment->id, 'status' => 'hidden']);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'action' => 'hide',
            'old_reason' => 'Reviewed',
        ]);

        $this->actingAs($moderator)
            ->patch($this->moderationUrl($comment, 'restore'))
            ->assertRedirect();
        $this->assertDatabaseHas('comments', ['id' => $comment->id, 'status' => 'published']);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'action' => 'restore',
            'old_status' => 'hidden',
            'new_status' => 'published',
        ]);
        $this->assertDatabaseCount('moderation_logs', 3);
    }

    public function test_streamer_and_admin_can_approve_pending_comments_and_polling_delivers_the_update(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $otherStreamer = User::factory()->create(['role' => 'streamer']);
        $admin = User::factory()->create(['role' => 'admin']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);
        $pending = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $viewer->id,
            'body' => 'A pending comment to approve',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'streamer-approve-pending',
        ]);

        $this->actingAs($streamer)
            ->patchJson($this->moderationUrl($pending, 'approve'), ['reason' => 'Checked'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('comment_id', $pending->id)
            ->assertJsonPath('status', 'published')
            ->assertJsonPath('deleted', false);

        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $pending->id,
            'actor_id' => $streamer->id,
            'action' => 'manual_approve',
            'old_status' => 'pending_review',
            'new_status' => 'published',
            'new_reason' => 'Checked',
        ]);

        $this->actingAs($viewer)
            ->getJson(route('streams.comments.poll', [
                'stream' => $stream,
                'after_id' => $pending->id,
                'after_moderation_log_id' => 0,
            ]))
            ->assertOk()
            ->assertJsonPath('comment_updates.0.id', $pending->id)
            ->assertJsonPath('comment_updates.0.status', 'published');

        $otherPending = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $viewer->id,
            'body' => 'Another pending comment',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'other-streamer-approve-pending',
        ]);
        $this->actingAs($otherStreamer)
            ->patchJson($this->moderationUrl($otherPending, 'approve'))
            ->assertForbidden();

        $adminPending = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $viewer->id,
            'body' => 'Admin scoped pending comment',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'admin-approve-pending',
        ]);
        $this->actingAs($admin)
            ->patchJson($this->moderationUrl($adminPending, 'approve'))
            ->assertOk()
            ->assertJsonPath('status', 'published');

        $this->actingAs($admin)
            ->patchJson(route('moderation.comments.update', [
                'comment' => $otherPending,
                'action' => 'approve',
                'stream_id' => $otherStreamer->id,
            ]))
            ->assertNotFound();
    }

    public function test_poll_delivers_approved_older_comments_and_removes_hidden_comments(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $stream = $this->stream($streamer);
        $pending = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $viewer->id,
            'body' => 'Waiting for review',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'poll-pending-comment',
        ]);
        $published = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $viewer->id,
            'body' => 'Already published',
            'status' => 'published',
            'moderation_source' => 'ai',
            'idempotency_key' => 'poll-published-comment',
        ]);

        $this->actingAs($viewer)
            ->getJson(route('streams.comments.poll', [
                'stream' => $stream,
                'after_id' => $published->id,
                'after_moderation_log_id' => 0,
            ]))
            ->assertOk()
            ->assertJsonCount(0, 'comments')
            ->assertJsonPath('next_after_id', $published->id);

        $this->actingAs($moderator)
            ->patch($this->moderationUrl($pending, 'approve'))
            ->assertRedirect();

        $approvalLogId = ModerationLog::query()->max('id');
        $this->actingAs($viewer)
            ->getJson(route('streams.comments.poll', [
                'stream' => $stream,
                'after_id' => $published->id,
                'after_moderation_log_id' => 0,
            ]))
            ->assertOk()
            ->assertJsonPath('comment_updates.0.id', $pending->id)
            ->assertJsonPath('comment_updates.0.status', 'published')
            ->assertJsonPath('next_moderation_log_id', $approvalLogId);

        $this->actingAs($moderator)
            ->patch($this->moderationUrl($published, 'hide'))
            ->assertRedirect();

        $this->actingAs($viewer)
            ->getJson(route('streams.comments.poll', [
                'stream' => $stream,
                'after_id' => $published->id,
                'after_moderation_log_id' => $approvalLogId,
            ]))
            ->assertOk()
            ->assertJsonPath('removed_ids.0', $published->id)
            ->assertJsonCount(0, 'comment_updates');
    }

    public function test_streamer_can_manually_hide_and_soft_delete_comments_in_every_status(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($streamer);

        foreach (['published', 'pending_review', 'hidden'] as $status) {
            $hideComment = Comment::create([
                'stream_id' => $stream->id,
                'body' => "Manual hide from {$status}",
                'status' => $status,
                'moderation_source' => $status === 'pending_review' ? 'fallback_pending' : 'ai',
                'idempotency_key' => "manual-hide-{$status}",
            ]);

            $this->actingAs($streamer)
                ->patch(route('streams.comments.hide', [$stream, $hideComment]))
                ->assertRedirect();

            $this->assertDatabaseHas('comments', [
                'id' => $hideComment->id,
                'status' => 'hidden',
                'moderation_source' => 'manual',
            ]);
            $this->assertDatabaseHas('moderation_logs', [
                'comment_id' => $hideComment->id,
                'actor_id' => $streamer->id,
                'actor_role' => 'streamer',
                'action' => 'manual_hide',
                'old_status' => $status,
                'new_status' => 'hidden',
                'new_reason' => 'Streamer ẩn bình luận thủ công.',
            ]);

            $deleteComment = Comment::create([
                'stream_id' => $stream->id,
                'body' => "Manual delete from {$status}",
                'status' => $status,
                'moderation_source' => $status === 'pending_review' ? 'fallback_pending' : 'ai',
                'idempotency_key' => "manual-delete-{$status}",
            ]);

            $this->delete(route('streams.comments.destroy', [$stream, $deleteComment]))
                ->assertRedirect();

            $this->assertSoftDeleted('comments', ['id' => $deleteComment->id]);
            $this->assertDatabaseHas('moderation_logs', [
                'comment_id' => $deleteComment->id,
                'actor_id' => $streamer->id,
                'actor_role' => 'streamer',
                'action' => 'manual_delete',
                'old_status' => $status,
                'new_status' => 'hidden',
                'new_reason' => 'Streamer xóa bình luận thủ công.',
            ]);
        }
    }

    public function test_manual_comment_hide_and_delete_are_limited_to_stream_owner_and_admin(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $otherOwner = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($owner);
        $otherStream = $this->stream($otherOwner);
        $comment = Comment::create([
            'stream_id' => $stream->id,
            'body' => 'Owner scoped comment',
            'status' => 'published',
            'moderation_source' => 'ai',
            'idempotency_key' => 'owner-scoped-comment',
        ]);
        $wrongStreamComment = Comment::create([
            'stream_id' => $otherStream->id,
            'body' => 'Different stream comment',
            'status' => 'published',
            'moderation_source' => 'ai',
            'idempotency_key' => 'wrong-stream-comment',
        ]);

        foreach ([
            User::factory()->create(['role' => 'viewer']),
            User::factory()->create(['role' => 'moderator']),
            $otherOwner,
        ] as $unauthorizedUser) {
            $this->actingAs($unauthorizedUser)
                ->patch(route('streams.comments.hide', [$stream, $comment]))
                ->assertForbidden();
            $this->delete(route('streams.comments.destroy', [$stream, $comment]))
                ->assertForbidden();
        }

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)
            ->patch(route('streams.comments.hide', [$stream, $wrongStreamComment]))
            ->assertNotFound();

        $this->actingAs($admin)
            ->delete(route('streams.comments.destroy', [$stream, $comment]))
            ->assertRedirect();
        $this->assertSoftDeleted('comments', ['id' => $comment->id]);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'actor_id' => $admin->id,
            'actor_role' => 'admin',
            'action' => 'manual_delete',
        ]);
    }

    public function test_comment_mutations_return_json_and_poll_status_and_delete_deltas(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $otherOwner = User::factory()->create(['role' => 'streamer']);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($owner);

        $hidden = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $viewer->id,
            'body' => 'Hide without a page reload',
            'status' => 'published',
            'moderation_source' => 'ai',
            'idempotency_key' => 'json-manual-hide',
        ]);
        $deleted = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $viewer->id,
            'body' => 'Delete without a page reload',
            'status' => 'published',
            'moderation_source' => 'ai',
            'idempotency_key' => 'json-manual-delete',
        ]);
        $approved = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $viewer->id,
            'body' => 'Approve through JSON',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'json-moderator-approve',
        ]);

        $hideResponse = $this->actingAs($owner)
            ->patchJson(route('streams.comments.hide', [$stream, $hidden]))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('comment_id', $hidden->id)
            ->assertJsonPath('status', 'hidden')
            ->assertJsonPath('deleted', false)
            ->assertJsonStructure(['updated_at']);
        $this->assertNotNull($hideResponse->json('updated_at'));

        $deleteResponse = $this->deleteJson(route('streams.comments.destroy', [$stream, $deleted]))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('comment_id', $deleted->id)
            ->assertJsonPath('status', 'hidden')
            ->assertJsonPath('deleted', true)
            ->assertJsonStructure(['updated_at']);
        $this->assertNotNull($deleteResponse->json('updated_at'));
        $this->assertSoftDeleted('comments', ['id' => $deleted->id]);

        $this->actingAs($moderator)
            ->patchJson($this->moderationUrl($approved, 'approve'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('comment_id', $approved->id)
            ->assertJsonPath('status', 'published')
            ->assertJsonPath('deleted', false);

        $this->actingAs($otherOwner)
            ->patchJson(route('streams.comments.hide', [$stream, $hidden]))
            ->assertForbidden();
        $this->actingAs($viewer)
            ->deleteJson(route('streams.comments.destroy', [$stream, $hidden]))
            ->assertForbidden();

        $this->actingAs($viewer)
            ->getJson(route('streams.comments.poll', [
                'stream' => $stream,
                'after_id' => 0,
                'after_moderation_log_id' => 0,
            ]))
            ->assertOk()
            ->assertJsonPath('removed_ids', [$hidden->id, $deleted->id])
            ->assertJsonPath('deleted_ids', [$deleted->id])
            ->assertJsonPath('comment_updates.0.id', $approved->id)
            ->assertJsonPath('comment_updates.0.status', 'published');

        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $hidden->id,
            'actor_id' => $owner->id,
            'actor_role' => 'streamer',
            'action' => 'manual_hide',
        ]);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $deleted->id,
            'actor_id' => $owner->id,
            'actor_role' => 'streamer',
            'action' => 'manual_delete',
        ]);
    }

    public function test_soft_deleted_comment_is_removed_by_cursor_polling_for_other_devices(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);
        $comment = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $viewer->id,
            'body' => 'Remove this from every open chat',
            'status' => 'published',
            'moderation_source' => 'ai',
            'idempotency_key' => 'poll-manual-delete',
        ]);

        $this->actingAs($streamer)
            ->delete(route('streams.comments.destroy', [$stream, $comment]))
            ->assertRedirect();

        $this->actingAs($viewer)
            ->getJson(route('streams.comments.poll', [
                'stream' => $stream,
                'after_id' => $comment->id,
                'after_moderation_log_id' => 0,
            ]))
            ->assertOk()
            ->assertJsonPath('deleted_ids.0', $comment->id)
            ->assertJsonPath('removed_ids.0', $comment->id)
            ->assertJsonCount(0, 'comments');

        $this->get(route('streams.show', $stream))
            ->assertOk()
            ->assertDontSee('Remove this from every open chat');
    }

    public function test_moderator_poll_includes_pending_and_hidden_comments_without_removing_them(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $otherStream = $this->stream(User::factory()->create(['role' => 'streamer']));
        $stream = $this->stream($streamer);
        $pending = Comment::create([
            'stream_id' => $stream->id,
            'body' => 'Pending for moderator',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'moderator-poll-pending',
        ]);
        $hidden = Comment::create([
            'stream_id' => $stream->id,
            'body' => 'Hidden for moderator',
            'status' => 'hidden',
            'moderation_source' => 'manual',
            'idempotency_key' => 'moderator-poll-hidden',
        ]);
        Comment::create([
            'stream_id' => $otherStream->id,
            'body' => 'Pending in a different room',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'moderator-poll-other-room',
        ]);

        $this->actingAs($moderator)
            ->getJson(route('streams.comments.poll', [
                'stream' => $stream,
                'after_id' => 0,
                'after_moderation_log_id' => 0,
            ]))
            ->assertOk()
            ->assertJsonPath('moderation_comments.0.id', $pending->id)
            ->assertJsonPath('moderation_comments.1.id', $hidden->id)
            ->assertJsonCount(2, 'moderation_comments')
            ->assertJsonCount(0, 'removed_ids');
    }

    public function test_moderation_history_is_role_restricted_and_returns_audit_fields(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);
        $comment = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $viewer->id,
            'body' => 'History target',
            'status' => 'published',
            'moderation_source' => 'manual',
            'idempotency_key' => 'history-target',
        ]);
        ModerationLog::create([
            'comment_id' => $comment->id,
            'actor_id' => $moderator->id,
            'action' => 'approve',
            'old_status' => 'pending_review',
            'new_status' => 'published',
            'new_reason' => 'Reviewed by a moderator',
            'created_at' => now(),
        ]);

        $this->actingAs($viewer)
            ->getJson($this->moderationHistoryUrl($comment))
            ->assertForbidden();

        $this->actingAs($moderator)
            ->getJson($this->moderationHistoryUrl($comment))
            ->assertOk()
            ->assertJsonPath('comment.status', 'published')
            ->assertJsonPath('logs.0.action', 'approve')
            ->assertJsonPath('logs.0.new_reason', 'Reviewed by a moderator')
            ->assertJsonPath('logs.0.display_reason', 'Reviewed by a moderator');
    }

    public function test_moderation_history_has_an_explicit_fallback_when_a_log_has_no_reason(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $stream = $this->stream($streamer);
        $comment = Comment::create([
            'stream_id' => $stream->id,
            'body' => 'History without a reason',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'history-without-reason',
        ]);
        ModerationLog::create([
            'comment_id' => $comment->id,
            'actor_id' => $moderator->id,
            'action' => 'fallback_pending',
            'old_status' => 'pending_review',
            'new_status' => 'pending_review',
            'created_at' => now(),
        ]);

        $this->actingAs($moderator)
            ->getJson($this->moderationHistoryUrl($comment))
            ->assertOk()
            ->assertJsonPath('logs.0.display_reason', 'Không có lý do được ghi trong nhật ký này.');
    }

    public function test_stream_owner_can_inspect_and_moderate_only_their_own_room(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $otherStreamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($streamer);
        $comment = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $viewer->id,
            'body' => 'A pending comment for role checks',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'role-check-pending',
        ]);

        $this->actingAs($viewer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertDontSee('Hàng chờ kiểm duyệt')
            ->assertDontSee($this->moderationHistoryUrl($comment));

        $this->actingAs($streamer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('Hàng chờ kiểm duyệt')
            ->assertSee($this->moderationHistoryUrl($comment))
            ->assertSee(route('moderation.comments.update', ['comment' => $comment, 'action' => 'approve', 'stream_id' => $stream->id]))
            ->assertSee('data-mutation-comment-id="'.$comment->id.'"', false)
            ->assertSee('id="comment-feedback"', false)
            ->assertSee('id="chat-poll-feedback"', false);

        $this->actingAs($streamer)
            ->getJson($this->moderationHistoryUrl($comment))
            ->assertOk();

        $this->actingAs($otherStreamer)
            ->getJson($this->moderationHistoryUrl($comment))
            ->assertForbidden();

        $this->actingAs($streamer)
            ->patch($this->moderationUrl($comment, 'approve'), ['reason' => 'Owner reviewed'])
            ->assertRedirect();
        $this->assertDatabaseHas('comments', ['id' => $comment->id, 'status' => 'published']);

        $this->actingAs($moderator)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('Hàng chờ kiểm duyệt')
            ->assertSee($this->moderationHistoryUrl($comment))
            ->assertSee('aria-labelledby="history-title"', false)
            ->assertSee('aria-hidden="true" inert tabindex="-1"', false);
    }

    public function test_live_chat_action_menu_and_delete_dialog_follow_existing_permissions(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $admin = User::factory()->create(['role' => 'admin']);
        $stream = $this->stream($owner);
        Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $viewer->id,
            'body' => 'Action menu permission check',
            'status' => 'published',
            'moderation_source' => 'ai',
            'idempotency_key' => 'action-menu-permission-check',
        ]);

        $this->get(route('streams.show', $stream))
            ->assertOk()
            ->assertDontSee('data-comment-menu-trigger', false)
            ->assertDontSee('comment-delete-dialog', false);

        $this->actingAs($viewer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertDontSee('data-comment-menu-trigger', false)
            ->assertDontSee('comment-delete-dialog', false);

        $this->actingAs($owner)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('data-comment-menu-trigger', false)
            ->assertSee('role="menu"', false)
            ->assertSee('data-confirm-delete', false)
            ->assertSee('comment-delete-dialog', false)
            ->assertSee('Chặn người dùng này trên kênh');

        $this->actingAs($admin)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('data-comment-menu-trigger', false)
            ->assertSee('data-confirm-delete', false)
            ->assertDontSee('Chặn người dùng…');
    }

    public function test_other_streamer_cannot_inspect_or_moderate_another_rooms_queue(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $otherStreamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($owner);
        $comment = Comment::create([
            'stream_id' => $stream->id,
            'body' => 'Private pending comment in the owner room',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'other-streamer-scope',
        ]);

        $this->actingAs($otherStreamer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertDontSee('Hàng chờ kiểm duyệt')
            ->assertDontSee('Private pending comment in the owner room');

        $this->actingAs($otherStreamer)
            ->getJson(route('streams.comments.poll', ['stream' => $stream, 'after_id' => 0]))
            ->assertOk()
            ->assertJsonCount(0, 'moderation_comments');

        $this->actingAs($otherStreamer)
            ->patch($this->moderationUrl($comment, 'approve'))
            ->assertForbidden();
    }

    public function test_admin_moderation_queue_requires_a_room_page_scope(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $admin = User::factory()->create(['role' => 'admin']);
        $stream = $this->stream($owner);
        $otherStream = $this->stream(User::factory()->create(['role' => 'streamer']));
        $comment = Comment::create([
            'stream_id' => $stream->id,
            'body' => 'Room-scoped admin queue item',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'admin-queue-room-scope',
        ]);

        $this->actingAs($admin)
            ->get(route('moderation.index', ['stream_id' => $stream->id]))
            ->assertForbidden();

        $this->actingAs($admin)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('Room-scoped admin queue item');

        $this->actingAs($admin)
            ->getJson(route('moderation.comments.history', ['comment' => $comment]))
            ->assertForbidden();

        $this->actingAs($admin)
            ->getJson(route('moderation.comments.history', [
                'comment' => $comment,
                'stream_id' => $otherStream->id,
            ]))
            ->assertNotFound();

        $this->actingAs($admin)
            ->patch(route('moderation.comments.update', ['comment' => $comment, 'action' => 'approve']))
            ->assertForbidden();

        $this->actingAs($admin)
            ->patch($this->moderationUrl($comment, 'approve'))
            ->assertRedirect();
        $this->assertDatabaseHas('comments', ['id' => $comment->id, 'status' => 'published']);
    }

    public function test_stream_owner_poll_includes_only_their_room_moderation_items(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($streamer);
        $published = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $streamer->id,
            'body' => 'Published by the channel owner',
            'status' => 'published',
            'moderation_source' => 'manual',
            'idempotency_key' => 'stream-owner-poll-published',
        ]);
        $pending = Comment::create([
            'stream_id' => $stream->id,
            'body' => 'Pending visible to room owner',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'stream-owner-poll-pending',
        ]);
        $hidden = Comment::create([
            'stream_id' => $stream->id,
            'body' => 'Hidden visible to room owner',
            'status' => 'hidden',
            'moderation_source' => 'manual',
            'idempotency_key' => 'stream-owner-poll-hidden',
        ]);

        $this->actingAs($streamer)
            ->getJson(route('streams.comments.poll', [
                'stream' => $stream,
                'after_id' => 0,
                'after_moderation_log_id' => 0,
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'comments')
            ->assertJsonPath('comments.0.id', $published->id)
            ->assertJsonPath('comments.0.author_badge', 'Chủ kênh')
            ->assertJsonPath('moderation_comments.0.id', $pending->id)
            ->assertJsonPath('moderation_comments.1.id', $hidden->id)
            ->assertJsonCount(0, 'removed_ids');
    }

    public function test_owner_page_keeps_pending_comments_out_of_the_public_chat_list(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);
        Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $viewer->id,
            'body' => 'This message belongs only in review',
            'status' => 'pending_review',
            'moderation_source' => 'ai',
            'idempotency_key' => 'separate-review-stream',
        ]);

        $page = $this->actingAs($streamer)->get(route('streams.show', $stream))->assertOk()->getContent();
        $chatStart = strpos($page, 'id="comment-list"');
        $chatEnd = strpos($page, 'id="new-messages-button"', $chatStart);
        $queueStart = strpos($page, 'id="moderation-realtime-list"');

        $this->assertNotFalse($chatStart);
        $this->assertNotFalse($chatEnd);
        $this->assertNotFalse($queueStart);
        $this->assertStringNotContainsString(
            'This message belongs only in review',
            substr($page, $chatStart, $chatEnd - $chatStart),
        );
        $this->assertStringNotContainsString(
            '<time',
            substr($page, $chatStart, $chatEnd - $chatStart),
        );
        $this->assertGreaterThan($queueStart, strpos($page, 'This message belongs only in review'));
    }

    public function test_stream_search_returns_streams_only_and_never_comments(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);
        $stream->update(['title' => 'Searchable live room', 'category' => 'Công nghệ']);
        foreach ([
            ['body' => 'A searchable public phrase', 'status' => 'published', 'key' => 'search-published'],
            ['body' => 'A searchable private phrase', 'status' => 'pending_review', 'key' => 'search-pending'],
        ] as $fixture) {
            Comment::create([
                'stream_id' => $stream->id,
                'user_id' => $viewer->id,
                'body' => $fixture['body'],
                'status' => $fixture['status'],
                'moderation_source' => 'manual',
                'idempotency_key' => $fixture['key'],
            ]);
        }

        $this->get(route('streams.index', ['q' => 'searchable']))
            ->assertOk()
            ->assertSee('Searchable live room')
            ->assertSee('youtube-search-card', false)
            ->assertDontSee('A searchable public phrase')
            ->assertDontSee('A searchable private phrase');
    }

    public function test_stream_list_does_not_show_a_live_status_for_the_last_loop_item(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $this->stream($streamer);
        $offlineStream = $this->stream($streamer);
        $offlineStream->forceFill(['is_live' => false])->save();

        $this->get(route('streams.index'))
            ->assertOk()
            ->assertDontSee('id="global-live-connection"', false);
    }

    public function test_moderation_health_badge_reports_mock_driver_without_calling_fastapi(): void
    {
        config(['services.moderation.driver' => 'mock']);

        $this->getJson(route('moderation.health'))
            ->assertOk()
            ->assertJsonPath('state', 'mock')
            ->assertJsonPath('label', 'AI · Mock');
    }

    public function test_moderation_client_failures_leave_comments_pending(): void
    {
        Log::spy();

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);
        $this->app->instance(ModerationClientInterface::class, new class implements ModerationClientInterface
        {
            public function moderate(array $payload): ModerationDecision
            {
                throw new \RuntimeException('private-provider-token-must-not-be-logged');
            }
        });

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'moderation-timeout')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'A safe comment'])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('moderation_fallback', false)
            ->assertDontSee('private-provider-token-must-not-be-logged');

        $this->assertDatabaseHas('comments', [
            'idempotency_key' => 'moderation-timeout',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
        ]);
        $comment = Comment::where('idempotency_key', 'moderation-timeout')->firstOrFail();
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'action' => 'fallback_pending',
            'old_status' => 'pending_review',
            'new_status' => 'pending_review',
            'new_reason' => 'Fallback (source: fallback_pending): AI moderation failed (RuntimeException); manual review required.',
        ]);
        Log::shouldHaveReceived('warning')
            ->once()
            ->with('AI moderation failed; comment held for manual review.', [
                'comment_id' => $comment->id,
                'source' => 'fallback_pending',
                'failure_reason' => 'Fallback (source: fallback_pending): AI moderation failed (RuntimeException); manual review required.',
                'exception_type' => \RuntimeException::class,
            ]);
    }

    public function test_http_504_fallback_records_safe_source_and_reason(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => Http::response([
                'detail' => 'Local AI model timed out.',
            ], 504),
        ]);

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'moderation-http-504')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'A harmless greeting'])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('moderation_fallback', false);

        $comment = Comment::where('idempotency_key', 'moderation-http-504')->firstOrFail();
        $this->assertDatabaseHas('comments', [
            'id' => $comment->id,
            'moderation_source' => 'fallback_pending',
            'spam_score' => null,
        ]);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'action' => 'fallback_pending',
            'new_reason' => 'Fallback (source: fallback_pending): AI service returned HTTP 504; manual review required.',
        ]);
    }

    public function test_http_moderation_client_publishes_a_valid_decision(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => Http::response([
                'spam_score' => 0.08,
                'label' => 'normal',
                'reason' => null,
            ], 200),
        ]);

        $streamer = User::factory()->create(['role' => 'streamer', 'name' => 'Channel owner']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'http-moderation-published')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'A safe comment'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published');

        Http::assertSent(fn ($request): bool => $request->url() === 'http://127.0.0.1:8001/v1/moderate'
            && $request['text'] === 'A safe comment'
            && $request['streamer_name'] === 'Channel owner'
            && $request['threshold'] === (float) $stream->spam_threshold);

        $this->assertDatabaseHas('comments', [
            'idempotency_key' => 'http-moderation-published',
            'status' => 'published',
            'moderation_source' => 'ai',
        ]);
        $comment = Comment::where('idempotency_key', 'http-moderation-published')->firstOrFail();
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'action' => 'ai_moderate',
            'old_status' => 'pending_review',
            'new_status' => 'published',
            'new_reason' => 'AI label: normal',
        ]);
    }

    public function test_low_threshold_publishes_a_normal_greeting_with_its_ai_audit_metadata(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => Http::response([
                'spam_score' => 0.05,
                'label' => 'normal',
                'reason' => null,
            ]),
        ]);

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);
        $stream->update(['spam_threshold' => 0.80]);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'low-threshold-greeting')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'xin chào'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published');

        $comment = Comment::where('idempotency_key', 'low-threshold-greeting')->firstOrFail();
        $log = $comment->moderationLogs()->latest('id')->firstOrFail();
        $this->assertSame('ai', $comment->moderation_source);
        $this->assertSame('ai_moderate', $log->action);
        $this->assertSame('published', $log->new_status);
        $this->assertEquals(0.05, $log->metadata['spam_score']);
        $this->assertEquals(0.80, $log->metadata['applied_threshold']);
        $this->assertSame('low', $log->metadata['threshold_level']);
        $this->assertSame('ai', $log->metadata['source']);
    }

    public function test_laravel_applies_the_threshold_and_never_uses_ai_status_to_hide_comments(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => Http::sequence()
                ->push([
                    'status' => 'published',
                    'spam_score' => 0.90,
                    'label' => 'spam',
                    'reason' => 'High spam likelihood.',
                ])
                ->push([
                    'spam_score' => 0.05,
                    'label' => 'normal',
                    'reason' => null,
                ]),
        ]);

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'ai-high-score')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'High score comment'])
            ->assertCreated()
            ->assertJsonPath('comment', null);

        $this->withHeader('Idempotency-Key', 'ai-low-score')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Low score comment'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published');

        $this->assertDatabaseHas('comments', [
            'idempotency_key' => 'ai-high-score',
            'status' => 'pending_review',
            'moderation_source' => 'ai',
        ]);
        $this->assertDatabaseHas('comments', [
            'idempotency_key' => 'ai-low-score',
            'status' => 'published',
            'moderation_source' => 'ai',
        ]);
        $this->assertDatabaseMissing('comments', [
            'idempotency_key' => 'ai-high-score',
            'status' => 'hidden',
        ]);
    }

    public function test_maximum_room_threshold_at_auto_ban_score_hides_comment(): void
    {
        config(['services.moderation.auto_ban_threshold' => 1.0]);
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => Http::response([
                'spam_score' => 1.0,
                'label' => 'spam',
                'reason' => 'Ngôn từ xúc phạm trực tiếp.',
            ], 200),
        ]);
        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);
        $stream->update(['spam_threshold' => 1.0]);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'max-score-insult')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'ngu'])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('auto_blocked', true);

        $comment = Comment::where('idempotency_key', 'max-score-insult')->firstOrFail();
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'action' => 'auto_ban_triggered',
            'new_status' => 'hidden',
            'new_reason' => 'AI spam_score 1.00 đạt ngưỡng tự động chặn 1.00. Ngôn từ xúc phạm trực tiếp.',
        ]);
    }

    public function test_http_moderation_invalid_response_fails_closed(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => Http::response([
                'status' => 'not-a-status',
                'spam_score' => 2.5,
                'reason' => 'Simulated invalid response',
            ], 200),
        ]);

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'http-moderation-invalid')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'A safe comment'])
            ->assertCreated()
            ->assertJsonPath('comment', null);

        $this->assertDatabaseHas('comments', [
            'idempotency_key' => 'http-moderation-invalid',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
        ]);
    }

    public function test_external_api_authenticates_moderates_and_returns_idempotent_retries(): void
    {
        ApiClient::create([
            'name' => 'Partner',
            'key_hash' => hash('sha256', 'secret-external-key'),
            'is_active' => true,
        ]);
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => Http::response([
                'spam_score' => 0.05,
                'label' => 'normal',
                'reason' => null,
            ]),
        ]);
        $streamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($streamer);
        $payload = [
            'stream_id' => $stream->id,
            'author_name' => 'Partner site',
            'body' => 'A comment from an external site',
        ];

        $this->withHeader('X-API-Key', 'secret-external-key')
            ->withHeader('Idempotency-Key', 'external-key-1')
            ->postJson(route('api.v1.external.comments.store'), $payload)
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published')
            ->assertJsonPath('duplicate', false);

        $this->withHeader('X-API-Key', 'secret-external-key')
            ->withHeader('Idempotency-Key', 'external-key-1')
            ->postJson(route('api.v1.external.comments.store'), $payload)
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $this->withHeader('X-API-Key', 'secret-external-key')
            ->withHeader('Idempotency-Key', 'external-key-1')
            ->postJson(route('api.v1.external.comments.store'), [...$payload, 'body' => 'Changed content'])
            ->assertConflict();

        Http::assertSentCount(1);
        $this->assertDatabaseCount('comments', 1);
        $this->assertDatabaseHas('comments', [
            'idempotency_key' => 'external-key-1',
            'user_id' => null,
            'external_author_name' => 'Partner site',
            'moderation_source' => 'ai',
        ]);
        $comment = Comment::where('idempotency_key', 'external-key-1')->firstOrFail();
        $this->assertDatabaseCount('moderation_logs', 1);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'action' => 'ai_moderate',
        ]);
    }

    public function test_external_api_rejects_missing_or_inactive_api_keys(): void
    {
        ApiClient::create([
            'name' => 'Inactive partner',
            'key_hash' => hash('sha256', 'inactive-key'),
            'is_active' => false,
        ]);

        $this->postJson(route('api.v1.external.comments.store'), [])
            ->assertUnauthorized();

        $this->withHeader('X-API-Key', 'inactive-key')
            ->postJson(route('api.v1.external.comments.store'), [])
            ->assertUnauthorized();

        $this->assertDatabaseCount('comments', 0);
    }

    public function test_external_api_key_is_not_exposed_in_auth_failure_or_logs(): void
    {
        $rawApiKey = 'raw-api-key-must-never-be-logged';
        Log::spy();

        $this->withHeader('X-API-Key', $rawApiKey)
            ->postJson(route('api.v1.external.comments.store'), [])
            ->assertUnauthorized()
            ->assertDontSee($rawApiKey);

        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
    }

    public function test_external_api_fails_closed_on_ai_timeout_and_retry_does_not_duplicate(): void
    {
        ApiClient::create([
            'name' => 'Timeout partner',
            'key_hash' => hash('sha256', 'timeout-external-key'),
            'is_active' => true,
        ]);
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => Http::failedConnection('Simulated AI timeout'),
        ]);
        $streamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($streamer);
        $payload = [
            'stream_id' => $stream->id,
            'author_name' => 'Timeout partner',
            'body' => 'A comment kept for manual review',
        ];

        $this->withHeader('X-API-Key', 'timeout-external-key')
            ->withHeader('Idempotency-Key', 'external-timeout-retry')
            ->postJson(route('api.v1.external.comments.store'), $payload)
            ->assertCreated()
            ->assertJsonPath('comment.status', 'pending_review')
            ->assertJsonPath('duplicate', false);

        $this->withHeader('X-API-Key', 'timeout-external-key')
            ->withHeader('Idempotency-Key', 'external-timeout-retry')
            ->postJson(route('api.v1.external.comments.store'), $payload)
            ->assertOk()
            ->assertJsonPath('comment.status', 'pending_review')
            ->assertJsonPath('duplicate', true);

        Http::assertSentCount(1);
        $this->assertDatabaseCount('comments', 1);
        $this->assertDatabaseHas('comments', [
            'idempotency_key' => 'external-timeout-retry',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
        ]);
        $comment = Comment::where('idempotency_key', 'external-timeout-retry')->firstOrFail();
        $this->assertDatabaseCount('moderation_logs', 1);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'action' => 'fallback_pending',
        ]);
    }

    public function test_moderation_queue_filters_comments_and_is_role_restricted(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($streamer);
        $otherStream = $this->stream($streamer);
        $oldComment = Comment::create([
            'stream_id' => $stream->id,
            'body' => 'Old pending comment',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'old-pending',
        ]);
        $oldComment->forceFill(['created_at' => now()->subDay()])->save();
        Comment::create([
            'stream_id' => $stream->id,
            'body' => 'Filtered pending comment',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'filtered-pending',
        ]);
        Comment::create([
            'stream_id' => $otherStream->id,
            'body' => 'Comment outside filter',
            'status' => 'hidden',
            'moderation_source' => 'manual',
            'idempotency_key' => 'filtered-hidden',
        ]);

        $this->actingAs(User::factory()->create(['role' => 'viewer']))
            ->get(route('moderation.index'))
            ->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'moderator']))
            ->get(route('moderation.index', [
                'stream_id' => $stream->id,
                'status' => 'pending_review',
                'from' => today()->toDateString(),
                'to' => today()->toDateString(),
            ]))
            ->assertOk()
            ->assertSee('Filtered pending comment')
            ->assertDontSee('Old pending comment')
            ->assertDontSee('Comment outside filter');
    }

    public function test_moderation_action_returns_to_the_queue_with_active_filters(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $stream = $this->stream($streamer);
        $comment = Comment::create([
            'stream_id' => $stream->id,
            'body' => 'A pending comment to approve',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
            'idempotency_key' => 'filtered-action-pending',
        ]);
        $queueUrl = route('moderation.index', [
            'stream_id' => $stream->id,
            'status' => 'pending_review',
            'from' => today()->toDateString(),
            'to' => today()->toDateString(),
        ]);

        $this->actingAs($moderator)
            ->patch(
                $this->moderationUrl($comment, 'approve'),
                ['reason' => 'Verified'],
                ['Referer' => $queueUrl],
            )
            ->assertRedirect($queueUrl);

        $this->assertDatabaseHas('comments', [
            'id' => $comment->id,
            'status' => 'published',
        ]);
    }

    public function test_admin_statistics_are_not_available_to_moderators(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'moderator']))
            ->get(route('admin.statistics'))
            ->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.statistics'))
            ->assertOk()
            ->assertSee('Thống kê kiểm duyệt');
    }

    public function test_published_comment_text_is_escaped_in_the_blade_feed(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);
        Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $viewer->id,
            'body' => '<script>alert("xss")</script>',
            'status' => 'published',
            'moderation_source' => 'manual',
            'idempotency_key' => 'xss-safe-comment',
        ]);

        $this->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert("xss")</script>', false);
    }

    public function test_stream_owner_can_end_live_stream_and_listing_shows_offline(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($owner);

        $this->actingAs($owner)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('Kết thúc livestream')
            ->assertSee(route('streams.end', $stream), false);

        $this->patch(route('streams.end', $stream))
            ->assertRedirect(route('streams.show', $stream));

        $this->assertDatabaseHas('streams', ['id' => $stream->id, 'is_live' => false]);

        $this->get(route('streams.index'))
            ->assertOk()
            ->assertSee('OFFLINE');
    }

    public function test_moderator_can_end_a_live_stream(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $stream = $this->stream($owner);

        $this->actingAs($moderator)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('Kết thúc livestream');

        $this->patch(route('streams.end', $stream))
            ->assertRedirect(route('streams.show', $stream));

        $this->assertDatabaseHas('streams', ['id' => $stream->id, 'is_live' => false]);
    }

    public function test_admin_can_end_any_live_stream(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $admin = User::factory()->create(['role' => 'admin']);
        $stream = $this->stream($owner);

        $this->actingAs($admin)
            ->patch(route('streams.end', $stream))
            ->assertRedirect(route('streams.show', $stream));

        $this->assertDatabaseHas('streams', ['id' => $stream->id, 'is_live' => false]);
    }

    public function test_viewer_and_non_owner_streamer_cannot_end_a_live_stream(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($owner);

        foreach ([
            User::factory()->create(['role' => 'viewer']),
            User::factory()->create(['role' => 'streamer']),
        ] as $unauthorizedUser) {
            $this->actingAs($unauthorizedUser)
                ->patch(route('streams.end', $stream))
                ->assertForbidden();
        }

        $this->assertDatabaseHas('streams', ['id' => $stream->id, 'is_live' => true]);
    }

    public function test_guest_is_redirected_before_ending_a_live_stream(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($owner);

        $this->patch(route('streams.end', $stream))
            ->assertRedirect(route('login'));

        $this->assertDatabaseHas('streams', ['id' => $stream->id, 'is_live' => true]);
    }

    public function test_streamer_cannot_edit_another_stream(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $otherStreamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($owner);

        $this->actingAs($otherStreamer)
            ->put(route('streams.update', $stream), [
                'title' => 'Unauthorized update',
                'stream_source_url' => 'https://example.com/video.mp4',
                'is_live' => '1',
                'spam_threshold' => '0.60',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('streams', ['id' => $stream->id, 'title' => $stream->title]);
    }

    public function test_stream_owner_can_adjust_threshold_from_watch_page_four_level_selector(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($streamer);

        $this->actingAs($streamer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('type="range"', false)
            ->assertSee('min="0"', false)
            ->assertSee('max="3"', false)
            ->assertSee('data-threshold-control', false)
            ->assertDontSee('type="radio" name="threshold_level"', false)
            ->assertSee('data-threshold-level="low"', false)
            ->assertSee('data-threshold-value="0.80"', false)
            ->assertSee('data-threshold-level="medium"', false)
            ->assertSee('data-threshold-value="0.60"', false)
            ->assertSee('data-threshold-level="high"', false)
            ->assertSee('data-threshold-value="0.40"', false)
            ->assertSee('data-threshold-level="strict"', false)
            ->assertSee('data-threshold-value="0.25"', false)
            ->assertSee('Nhẹ')
            ->assertSee('Trung bình')
            ->assertSee('Cao')
            ->assertSee('Rất cao');

        $this->actingAs($streamer)
            ->patchJson(route('streams.threshold.update', $stream), ['threshold_level' => 'strict'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('threshold_level', 'strict')
            ->assertJsonPath('spam_threshold', 0.25);

        $this->assertDatabaseHas('streams', [
            'id' => $stream->id,
            'owner_id' => $streamer->id,
            'spam_threshold' => '0.25',
        ]);
    }

    public function test_each_saved_threshold_level_is_used_for_the_next_ai_decision(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => function (Request $request) {
                $threshold = (float) $request['threshold'];
                $score = str_contains($request['text'], 'exact')
                    ? $threshold
                    : max(0, $threshold - 0.01);

                return Http::response([
                    'spam_score' => $score,
                    'label' => $score >= 0.6 ? 'spam' : 'normal',
                    'reason' => null,
                ], 200);
            },
        ]);

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);
        $levels = [
            'low' => 0.80,
            'medium' => 0.60,
            'high' => 0.40,
            'strict' => 0.25,
        ];

        foreach ($levels as $level => $threshold) {
            $this->actingAs($streamer)
                ->patchJson(route('streams.threshold.update', $stream), ['threshold_level' => $level])
                ->assertOk()
                ->assertJsonPath('spam_threshold', $threshold);

            foreach (['below', 'exact'] as $comparison) {
                $key = $level.'-'.$comparison;
                $this->actingAs($viewer)
                    ->withHeader('Idempotency-Key', $key)
                    ->postJson(route('streams.comments.store', $stream), [
                        'body' => $comparison.'-'.$level,
                    ])
                    ->assertCreated();

                $comment = Comment::where('idempotency_key', $key)->firstOrFail();
                $expectedStatus = $comparison === 'exact' ? 'pending_review' : 'published';
                $this->assertSame($expectedStatus, $comment->status);

                $log = $comment->moderationLogs()->firstOrFail();
                $this->assertSame($threshold, $log->metadata['applied_threshold']);
                $this->assertSame($level, $log->metadata['threshold_level']);
                $this->assertSame('ai', $log->metadata['source']);
                $this->assertSame($comparison === 'exact' ? $threshold : $threshold - 0.01, $log->metadata['spam_score']);
            }
        }

    }

    public function test_threshold_update_is_scoped_to_the_owner_or_admin(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $otherStreamer = User::factory()->create(['role' => 'streamer']);
        $admin = User::factory()->create(['role' => 'admin']);
        $stream = $this->stream($streamer);

        $this->actingAs($otherStreamer)
            ->patchJson(route('streams.threshold.update', $stream), ['threshold_level' => 'high'])
            ->assertForbidden();

        $this->actingAs($admin)
            ->patchJson(route('streams.threshold.update', $stream), ['threshold_level' => 'low'])
            ->assertOk()
            ->assertJsonPath('spam_threshold', 0.8);

        $this->assertDatabaseHas('streams', ['id' => $stream->id, 'spam_threshold' => '0.80']);
    }

    public function test_stream_owner_can_save_threshold_as_json_from_watch_page(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($streamer);

        $this->actingAs($streamer)
            ->post(route('streams.update', $stream), [
                '_method' => 'PUT',
                'title' => $stream->title,
                'description' => $stream->description,
                'stream_source_url' => $stream->stream_source_url,
                'is_live' => $stream->is_live,
                'spam_threshold' => 0.74,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('spam_threshold', 0.74);

        $this->assertDatabaseHas('streams', [
            'id' => $stream->id,
            'owner_id' => $streamer->id,
            'spam_threshold' => '0.74',
        ]);
    }

    public function test_hls_stream_renders_the_client_source_for_native_or_hls_js_playback(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($streamer);
        $stream->update(['stream_source_url' => 'https://example.com/live.m3u8']);

        $this->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('data-hls-url="https://example.com/live.m3u8"', false)
            ->assertSee('data-player-status', false);
    }

    public function test_subscribed_channel_page_links_from_sidebar_and_separates_live_from_vod(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer', 'name' => 'Channel Owner']);
        $live = $this->stream($streamer);
        $live->update(['title' => 'Channel live room']);
        $vod = $this->stream($streamer);
        $vod->update([
            'title' => 'Channel VOD',
            'is_live' => false,
            'status' => 'ended',
        ]);
        $subscriber = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($subscriber)
            ->post(route('channels.subscribe', $streamer))
            ->assertRedirect();

        $this->get(route('streams.index'))
            ->assertOk()
            ->assertSee('href="'.route('channels.show', $streamer).'"', false)
            ->assertSee('Channel Owner');

        $this->get(route('channels.show', $streamer))
            ->assertOk()
            ->assertSee('Channel live room')
            ->assertSee('Channel VOD')
            ->assertSee('Trang chủ / Tất cả')
            ->assertSee('Trực tiếp')
            ->assertSee('Video')
            ->assertSee('Giới thiệu');

        $this->get(route('channels.show', ['streamer' => $streamer, 'tab' => 'videos']))
            ->assertOk()
            ->assertSee('Channel VOD')
            ->assertDontSee('Channel live room');

        $this->get(route('channels.show', ['streamer' => $streamer, 'tab' => 'live']))
            ->assertOk()
            ->assertSee('TRỰC TIẾP')
            ->assertSee('OFFLINE');
    }

    public function test_all_users_have_accessible_channels_and_my_channel_links(): void
    {
        $viewerOwner = User::factory()->create(['role' => 'viewer', 'name' => 'Viewer Creator']);
        $otherViewer = User::factory()->create(['role' => 'viewer', 'name' => 'Other Viewer']);
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Admin Channel']);

        // Own channel with zero streams returns 200 (never 404) and shows My Channel & blocked-users tab.
        $this->actingAs($viewerOwner)
            ->get(route('channels.show', $viewerOwner))
            ->assertOk()
            ->assertSee('Viewer Creator')
            ->assertSee('Kênh của tôi')
            ->assertSee('href="'.route('channels.show', $viewerOwner).'"', false)
            ->assertSee('Kênh chưa có nội dung trong mục này.')
            ->assertSee('Người dùng bị chặn');

        // Create draft, live, ended VOD, and hidden stream owned by viewerOwner.
        $draft = Stream::create([
            'owner_id' => $viewerOwner->id,
            'title' => 'Viewer Draft Session',
            'stream_source_url' => '/images/live-placeholder.svg',
            'media_type' => 'image',
            'media_url' => '/images/live-placeholder.svg',
            'is_live' => false,
            'status' => 'draft',
            'visibility' => 'public',
            'spam_threshold' => 0.60,
        ]);
        $live = Stream::create([
            'owner_id' => $viewerOwner->id,
            'title' => 'Viewer Live Session',
            'stream_source_url' => '/images/live-placeholder.svg',
            'media_type' => 'image',
            'media_url' => '/images/live-placeholder.svg',
            'is_live' => true,
            'status' => 'live',
            'visibility' => 'public',
            'spam_threshold' => 0.60,
        ]);
        $vod = Stream::create([
            'owner_id' => $viewerOwner->id,
            'title' => 'Viewer Recorded VOD',
            'stream_source_url' => 'http://127.0.0.1:8888/live/stream-999/index.m3u8',
            'media_type' => 'video',
            'media_url' => '/storage/recordings/live/stream-999/replay.mp4',
            'is_live' => false,
            'status' => 'ended',
            'visibility' => 'public',
            'spam_threshold' => 0.60,
        ]);
        $hidden = Stream::create([
            'owner_id' => $viewerOwner->id,
            'title' => 'Viewer Hidden Room',
            'stream_source_url' => '/images/live-placeholder.svg',
            'media_type' => 'image',
            'media_url' => '/images/live-placeholder.svg',
            'is_live' => false,
            'status' => 'ended',
            'visibility' => 'hidden',
            'spam_threshold' => 0.60,
        ]);

        // Owner sees draft, live, VOD, hidden, and manage links.
        $this->actingAs($viewerOwner)
            ->get(route('channels.show', $viewerOwner))
            ->assertOk()
            ->assertSee('Viewer Draft Session')
            ->assertSee('Viewer Live Session')
            ->assertSee('Viewer Recorded VOD')
            ->assertSee('Viewer Hidden Room')
            ->assertSee('NHÁP')
            ->assertSee(route('streams.edit', $draft), false)
            ->assertSee(route('channels.blocks.index', $viewerOwner), false);

        // Other user can view viewerOwner's channel: sees public live & VOD, not draft/hidden or block tab.
        $this->actingAs($otherViewer)
            ->get(route('channels.show', $viewerOwner))
            ->assertOk()
            ->assertSee('Viewer Live Session')
            ->assertSee('Viewer Recorded VOD')
            ->assertDontSee('Viewer Draft Session')
            ->assertDontSee('Viewer Hidden Room')
            ->assertDontSee(route('channels.blocks.index', $viewerOwner), false);

        // Videos tab shows ended VOD for public viewer.
        $this->actingAs($otherViewer)
            ->get(route('channels.show', ['streamer' => $viewerOwner, 'tab' => 'videos']))
            ->assertOk()
            ->assertSee('Viewer Recorded VOD')
            ->assertDontSee('Viewer Live Session');

        // Watch page links cleanly to the owner's channel via avatar and name (without redundant "Xem kênh" button).
        $this->actingAs($otherViewer)
            ->get(route('streams.show', $live))
            ->assertOk()
            ->assertDontSee('Xem kênh')
            ->assertSee('aria-label="Kênh '.$viewerOwner->name.'"', false)
            ->assertSee('href="'.route('channels.show', $viewerOwner).'"', false);

        // Admin user channel is also accessible (not 404).
        $this->actingAs($otherViewer)
            ->get(route('channels.show', $admin))
            ->assertOk()
            ->assertSee('Admin Channel');

        // Non-existent user ID still returns 404.
        $this->actingAs($otherViewer)
            ->get('/channels/999999')
            ->assertNotFound();

        // Keep unused variable check clean.
        $this->assertNotNull($vod->id);
        $this->assertNotNull($hidden->id);
    }

    public function test_viewer_can_subscribe_and_unsubscribe_directly_from_a_live_room(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($streamer);
        $viewer = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($viewer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee(route('channels.subscribe', $streamer), false)
            ->assertSee('Đăng ký kênh')
            ->assertSee('0 người đăng ký');

        $this->actingAs($viewer)
            ->post(route('channels.subscribe', $streamer))
            ->assertRedirect();

        $this->actingAs($viewer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee(route('channels.unsubscribe', $streamer), false)
            ->assertSee('Đã đăng ký')
            ->assertSee('1 người đăng ký');

        $this->actingAs($viewer)
            ->delete(route('channels.unsubscribe', $streamer))
            ->assertRedirect();

        $this->actingAs($viewer)
            ->get(route('streams.show', $stream))
            ->assertSee(route('channels.subscribe', $streamer), false)
            ->assertSee('0 người đăng ký');
    }

    public function test_subscriber_mode_notice_is_hidden_from_subscribers_stream_owner_and_admin(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($streamer);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('Chế độ chỉ dành cho người đăng ký kênh')
            ->assertDontSee('Chỉ quản trị viên mới có thể thay đổi chế độ này.');

        $this->actingAs($viewer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('Chế độ chỉ dành cho người đăng ký kênh');

        $viewer->subscriptions()->attach($streamer->id);
        $this->actingAs($viewer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertDontSee('Chế độ chỉ dành cho người đăng ký kênh');

        $this->actingAs($streamer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertDontSee('Chế độ chỉ dành cho người đăng ký kênh');

        $this->actingAs($admin)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertDontSee('Chế độ chỉ dành cho người đăng ký kênh');
    }

    public function test_streamer_can_hide_and_soft_delete_owned_content_but_not_another_channels(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $otherOwner = User::factory()->create(['role' => 'streamer']);
        $owned = $this->stream($owner);
        $other = $this->stream($otherOwner);
        $ownedVod = $this->stream($owner);
        $ownedVod->update(['title' => 'Owned VOD', 'is_live' => false, 'status' => 'ended', 'media_type' => 'video']);
        $otherVod = $this->stream($otherOwner);
        $otherVod->update(['title' => 'Other VOD', 'is_live' => false, 'status' => 'ended', 'media_type' => 'video']);

        $this->actingAs($owner)
            ->get(route('channels.show', $owner))
            ->assertOk()
            ->assertSee(route('streams.hide', $ownedVod), false)
            ->assertSee(route('streams.destroy', $ownedVod), false);

        $this->actingAs($owner)
            ->patch(route('streams.hide', $owned))
            ->assertRedirect();

        $this->assertDatabaseHas('streams', ['id' => $owned->id, 'visibility' => 'hidden']);
        $this->assertDatabaseHas('content_action_logs', [
            'actor_id' => $owner->id,
            'actor_role' => 'streamer',
            'target_type' => 'stream',
            'target_id' => $owned->id,
            'action' => 'hide',
        ]);

        $this->patch(route('streams.hide', $other))->assertForbidden();
        $this->delete(route('streams.destroy', $other))->assertForbidden();
        $this->patch(route('streams.hide', $otherVod))->assertForbidden();
        $this->delete(route('streams.destroy', $otherVod))->assertForbidden();
        $this->delete(route('streams.destroy', $owned))
            ->assertRedirect(route('channels.show', $owner));
        $this->delete(route('streams.destroy', $ownedVod))
            ->assertRedirect(route('channels.show', $owner));

        $this->assertNotNull($owned->fresh()->deleted_at);
        $this->assertNotNull($ownedVod->fresh()->deleted_at);
        $this->assertDatabaseHas('content_action_logs', [
            'actor_id' => $owner->id,
            'actor_role' => 'streamer',
            'target_id' => $owned->id,
            'action' => 'delete',
        ]);
    }

    public function test_admin_can_hide_and_soft_delete_content_owned_by_any_streamer(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $admin = User::factory()->create(['role' => 'admin']);
        $hidden = $this->stream($owner);
        $deleted = $this->stream($owner);
        $deleted->update(['is_live' => false, 'status' => 'ended', 'media_type' => 'video']);

        $this->actingAs($admin)
            ->patch(route('streams.hide', $hidden))
            ->assertRedirect();
        $this->delete(route('streams.destroy', $deleted))
            ->assertRedirect(route('channels.show', $owner));

        $this->assertDatabaseHas('streams', ['id' => $hidden->id, 'visibility' => 'hidden']);
        $this->assertNotNull($deleted->fresh()->deleted_at);
        $this->assertDatabaseHas('content_action_logs', [
            'actor_id' => $admin->id,
            'actor_role' => 'admin',
            'target_id' => $deleted->id,
            'action' => 'delete',
        ]);
    }

    public function test_viewer_and_moderator_cannot_hide_or_delete_stream_content(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($owner);

        foreach ([
            User::factory()->create(['role' => 'viewer']),
            User::factory()->create(['role' => 'moderator']),
        ] as $unauthorizedUser) {
            $this->actingAs($unauthorizedUser)
                ->patch(route('streams.hide', $stream))
                ->assertForbidden();
            $this->delete(route('streams.destroy', $stream))->assertForbidden();
        }

        $this->assertDatabaseHas('streams', ['id' => $stream->id, 'visibility' => 'public']);
        $this->assertDatabaseCount('content_action_logs', 0);
    }

    public function test_channel_block_hides_content_from_discovery_and_direct_urls_until_unblocked(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer', 'name' => 'Blocking Streamer']);
        $live = $this->stream($streamer);
        $live->update(['title' => 'Blocked live']);
        $vod = $this->stream($streamer);
        $vod->update(['title' => 'Blocked VOD', 'is_live' => false, 'status' => 'ended']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $viewer->subscriptions()->attach($streamer->id);

        $this->actingAs($streamer)
            ->post(route('channels.blocks.store', $streamer), ['email' => $viewer->email])
            ->assertRedirect();

        $this->assertDatabaseHas('channel_blocks', [
            'streamer_id' => $streamer->id,
            'blocked_user_id' => $viewer->id,
        ]);
        $this->assertDatabaseMissing('channel_subscriptions', [
            'streamer_id' => $streamer->id,
            'subscriber_id' => $viewer->id,
        ]);

        $this->actingAs($viewer)
            ->get(route('streams.index'))
            ->assertOk()
            ->assertDontSee('Blocked live')
            ->assertDontSee('Blocked VOD')
            ->assertDontSee(route('channels.show', $streamer), false);
        $this->get(route('channels.show', $streamer))
            ->assertForbidden()
            ->assertSee('Bạn đã bị chặn khỏi kênh này');
        $this->get(route('streams.show', $live))
            ->assertForbidden()
            ->assertSee('Bạn đã bị chặn khỏi kênh này');
        $this->getJson(route('streams.comments.poll', $live))
            ->assertForbidden()
            ->assertJsonPath('message', 'Bạn đã bị chặn khỏi kênh này.');
        $this->withHeader('Idempotency-Key', 'blocked-comment')
            ->postJson(route('streams.comments.store', $live), ['body' => 'Blocked'])
            ->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('streams.show', $live))
            ->assertOk();

        $this->actingAs($streamer)
            ->delete(route('channels.blocks.destroy', [$streamer, $viewer]))
            ->assertRedirect();

        $this->actingAs($viewer)
            ->get(route('streams.index'))
            ->assertOk()
            ->assertSee('Blocked live')
            ->assertSee('Blocked VOD');
        $this->get(route('channels.show', $streamer))->assertOk()->assertSee('Blocked live');
        $this->get(route('streams.show', $live))->assertOk();
    }

    public function test_only_channel_owner_and_admin_can_manage_the_channel_block_list(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $otherStreamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($otherStreamer)
            ->get(route('channels.blocks.index', $streamer))
            ->assertForbidden();
        $this->actingAs($viewer)
            ->post(route('channels.blocks.store', $streamer), ['email' => $viewer->email])
            ->assertForbidden();
        $this->actingAs($streamer)
            ->get(route('admin.blocks.index'))
            ->assertForbidden();
        $this->actingAs($admin)
            ->get(route('channels.blocks.index', $streamer))
            ->assertOk()
            ->assertSee('Người dùng đã chặn');

        $this->actingAs($streamer)
            ->get(route('channels.blocks.index', $streamer))
            ->assertOk()
            ->assertSee('Người dùng đã chặn')
            ->assertSee('value="10m"', false)
            ->assertSee('10 phút')
            ->assertSee('value="30m"', false)
            ->assertSee('30 phút');

        $tenMinViewer = User::factory()->create(['role' => 'viewer', 'name' => 'Ten Min Viewer']);
        $thirtyMinViewer = User::factory()->create(['role' => 'viewer', 'name' => 'Thirty Min Viewer']);

        $this->actingAs($streamer)
            ->post(route('channels.blocks.store', $streamer), [
                'email' => $tenMinViewer->email,
                'duration' => '10m',
            ])
            ->assertRedirect();

        $tenMinBlock = DB::table('channel_blocks')
            ->where('streamer_id', $streamer->id)
            ->where('blocked_user_id', $tenMinViewer->id)
            ->first();
        $this->assertNotNull($tenMinBlock?->expires_at);
        $tenMinDiff = now()->diffInSeconds(\Carbon\Carbon::parse($tenMinBlock->expires_at, 'UTC'), false) / 60;
        $this->assertGreaterThan(8.5, $tenMinDiff);
        $this->assertLessThanOrEqual(10.5, $tenMinDiff);

        $this->actingAs($streamer)
            ->post(route('channels.blocks.store', $streamer), [
                'email' => $thirtyMinViewer->email,
                'duration' => '30m',
            ])
            ->assertRedirect();

        $thirtyMinBlock = DB::table('channel_blocks')
            ->where('streamer_id', $streamer->id)
            ->where('blocked_user_id', $thirtyMinViewer->id)
            ->first();
        $this->assertNotNull($thirtyMinBlock?->expires_at);
        $thirtyMinDiff = now()->diffInSeconds(\Carbon\Carbon::parse($thirtyMinBlock->expires_at, 'UTC'), false) / 60;
        $this->assertGreaterThan(28.5, $thirtyMinDiff);
        $this->assertLessThanOrEqual(30.5, $thirtyMinDiff);

        $this->actingAs($streamer)
            ->get(route('channels.blocks.index', $streamer))
            ->assertOk()
            ->assertSee('Ten Min Viewer')
            ->assertSee('Thirty Min Viewer')
            ->assertSee('Tạm chặn · Còn ~')
            ->assertDontSee('is-permanent', false);
    }

    public function test_auto_banned_user_gets_realtime_block_signal_and_owner_can_block_unblock_from_ui(): void
    {
        config([
            'services.moderation.async' => true,
            'services.moderation.auto_ban_threshold' => 0.92,
            'services.chat_push.internal_url' => 'http://127.0.0.1:8002',
            'services.chat_push.public_url' => 'http://26.237.45.72:8002',
            'services.chat_push.secret' => 'test-only-push-secret',
        ]);
        Http::fake([
            'http://127.0.0.1:8002/internal/events' => Http::response(['ok' => true], 200),
            'http://127.0.0.1:8001/v1/moderate' => Http::response([
                'spam_score' => 0.97,
                'label' => 'spam',
                'reason' => 'Severe abuse detected.',
            ], 200),
        ]);

        $owner = User::factory()->create(['role' => 'streamer', 'name' => 'Room Owner']);
        $offender = User::factory()->create(['role' => 'viewer', 'name' => 'Abusive Viewer']);
        $otherViewer = User::factory()->create(['role' => 'viewer', 'name' => 'Normal Viewer']);
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'System Admin']);
        $stream = $this->stream($owner);

        // 1. AI auto-bans offender in background -> emits user.blocked push event.
        $this->actingAs($offender)
            ->withHeader('Idempotency-Key', 'autoban-realtime-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Severely toxic comment'])
            ->assertCreated();

        Http::assertSent(fn (Request $request): bool =>
            $request->url() === 'http://127.0.0.1:8002/internal/events'
            && $request['event'] === 'user.blocked'
            && $request['author_id'] === $offender->id
            && $request['is_blocked'] === true
        );

        // 2. Subsequent comment store & poll immediately return 403 + is_blocked: true.
        $this->actingAs($offender)
            ->withHeader('Idempotency-Key', 'autoban-realtime-2')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Trying again'])
            ->assertForbidden()
            ->assertJsonPath('is_blocked', true);

        $this->actingAs($offender)
            ->getJson(route('streams.comments.poll', $stream))
            ->assertForbidden()
            ->assertJsonPath('is_blocked', true);

        // 3. Regular viewer cannot view blocklist, block, or unblock another user.
        $this->actingAs($otherViewer)
            ->get(route('channels.blocks.index', $owner))
            ->assertForbidden();
        $this->actingAs($otherViewer)
            ->postJson(route('channels.blocks.store', $owner), ['blocked_user_id' => $offender->id])
            ->assertForbidden();
        $this->actingAs($otherViewer)
            ->delete(route('channels.blocks.destroy', [$owner, $offender]))
            ->assertForbidden();

        // 4. Channel owner sees blocked user with AI reason and can unblock.
        $this->actingAs($owner)
            ->get(route('channels.blocks.index', $owner))
            ->assertOk()
            ->assertSee('Abusive Viewer')
            ->assertSee('Severe abuse detected.')
            ->assertSee('Mở chặn');

        $this->actingAs($owner)
            ->delete(route('channels.blocks.destroy', [$owner, $offender]))
            ->assertRedirect();

        $this->assertDatabaseMissing('channel_blocks', [
            'streamer_id' => $owner->id,
            'blocked_user_id' => $offender->id,
        ]);

        // 5. Watch page exposes quick-block button for owner (on viewer, never on self/admin) and not for viewers.
        Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $otherViewer->id,
            'body' => 'Hello from viewer',
            'status' => 'published',
            'moderation_source' => 'ai',
            'idempotency_key' => 'watch-block-viewer-comment',
        ]);
        Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $admin->id,
            'body' => 'Hello from admin',
            'status' => 'published',
            'moderation_source' => 'manual',
            'idempotency_key' => 'watch-block-admin-comment',
        ]);

        $this->actingAs($owner)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('data-can-block-users="true"', false)
            ->assertSee('data-block-user-id="'.$otherViewer->id.'"', false)
            ->assertDontSee('data-block-user-id="'.$admin->id.'"', false)
            ->assertDontSee('data-block-user-id="'.$owner->id.'"', false);

        $this->actingAs($otherViewer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('data-can-block-users="false"', false)
            ->assertDontSee('Chặn người dùng này trên kênh');

        // 6. Owner can quick-block a viewer via JSON blocked_user_id, but not admin or self.
        $this->actingAs($owner)
            ->postJson(route('channels.blocks.store', $owner), [
                'blocked_user_id' => $otherViewer->id,
                'duration' => 'permanent',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('blocked_user_id', $otherViewer->id);

        $this->actingAs($owner)
            ->postJson(route('channels.blocks.store', $owner), ['blocked_user_id' => $admin->id])
            ->assertUnprocessable();
        $this->actingAs($owner)
            ->postJson(route('channels.blocks.store', $owner), ['blocked_user_id' => $owner->id])
            ->assertUnprocessable();
    }

    public function test_viewer_can_report_comment_to_admin_and_cannot_self_report(): void
    {
        $owner = User::factory()->create(['role' => 'streamer', 'name' => 'Stream Owner']);
        $reporter = User::factory()->create(['role' => 'viewer', 'name' => 'Reporter Viewer']);
        $target = User::factory()->create(['role' => 'viewer', 'name' => 'Target Viewer']);
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'Platform Admin']);
        $stream = $this->stream($owner);
        $stream->update(['title' => 'Reported Live Room']);

        $otherComment = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $target->id,
            'body' => 'Suspicious scam link comment',
            'status' => 'published',
            'moderation_source' => 'ai',
            'idempotency_key' => 'report-target-comment',
        ]);
        $ownComment = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $reporter->id,
            'body' => 'My own comment',
            'status' => 'published',
            'moderation_source' => 'ai',
            'idempotency_key' => 'report-own-comment',
        ]);

        // Reporter sees "Báo vi phạm" on target comment, not "Chặn", and no report button on own comment.
        $this->actingAs($reporter)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('data-report-comment-id="'.$otherComment->id.'"', false)
            ->assertSee('Báo vi phạm')
            ->assertDontSee('data-report-comment-id="'.$ownComment->id.'"', false)
            ->assertDontSee('Chặn người dùng này trên kênh');

        // Cannot self-report own comment.
        $this->actingAs($reporter)
            ->postJson(route('streams.comments.report', [$stream, $ownComment]), ['reason' => 'Self test'])
            ->assertUnprocessable();

        // Valid report succeeds (201), records moderation_logs user_report without altering comment status.
        $this->actingAs($reporter)
            ->postJson(route('streams.comments.report', [$stream, $otherComment]), ['reason' => 'Lừa đảo trong chat'])
            ->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('duplicate', false);

        $this->assertSame('published', $otherComment->fresh()->status);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $otherComment->id,
            'actor_id' => $reporter->id,
            'action' => 'user_report',
            'old_status' => 'published',
            'new_status' => 'published',
            'new_reason' => 'Lừa đảo trong chat',
        ]);

        // Duplicate report from same user returns 200 duplicate without adding a second log.
        $this->actingAs($reporter)
            ->postJson(route('streams.comments.report', [$stream, $otherComment]), ['reason' => 'Spam report'])
            ->assertOk()
            ->assertJsonPath('duplicate', true);
        $this->assertSame(
            1,
            ModerationLog::query()
                ->where('comment_id', $otherComment->id)
                ->where('action', 'user_report')
                ->count(),
        );

        // Viewer and streamer cannot access admin reports endpoint.
        $this->actingAs($reporter)->getJson(route('admin.reports.index'))->assertForbidden();
        $this->actingAs($owner)->getJson(route('admin.reports.index'))->assertForbidden();

        // Admin sees the report in JSON endpoint, header bell dropdown, and statistics page.
        $this->actingAs($admin)
            ->getJson(route('admin.reports.index'))
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('reports.0.comment_id', $otherComment->id)
            ->assertJsonPath('reports.0.reporter_name', 'Reporter Viewer')
            ->assertJsonPath('reports.0.reason', 'Lừa đảo trong chat')
            ->assertJsonPath('reports.0.stream_url', route('streams.show', $stream));

        $this->actingAs($admin)
            ->get(route('admin.statistics'))
            ->assertOk()
            ->assertSee('notification-badge', false)
            ->assertSee('Báo cáo vi phạm từ người dùng (1)')
            ->assertSee('Reporter Viewer')
            ->assertSee('Suspicious scam link comment')
            ->assertSee('Lừa đảo trong chat')
            ->assertSee(route('streams.show', $stream), false);
    }

    public function test_block_expiration_and_admin_global_blocklist_with_null_blocker(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer', 'name' => 'Channel Owner']);
        $live = $this->stream($streamer);
        $permanentViewer = User::factory()->create(['role' => 'viewer', 'name' => 'Perm Viewer']);
        $timedViewer = User::factory()->create(['role' => 'viewer', 'name' => 'Timed Viewer']);
        $aiViewer = User::factory()->create(['role' => 'viewer', 'name' => 'AI Blocked Viewer']);
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'System Admin']);

        // Default block without duration => permanent (expires_at = null)
        $this->actingAs($streamer)
            ->post(route('channels.blocks.store', $streamer), ['email' => $permanentViewer->email])
            ->assertRedirect();
        $this->assertDatabaseHas('channel_blocks', [
            'streamer_id' => $streamer->id,
            'blocked_user_id' => $permanentViewer->id,
            'blocked_by_user_id' => $streamer->id,
            'expires_at' => null,
        ]);

        // Timed block => expires_at set; once expired it no longer blocks
        $this->actingAs($streamer)
            ->post(route('channels.blocks.store', $streamer), [
                'email' => $timedViewer->email,
                'duration' => '1h',
            ])
            ->assertRedirect();
        $this->actingAs($timedViewer)
            ->get(route('streams.show', $live))
            ->assertForbidden();
        DB::table('channel_blocks')
            ->where('streamer_id', $streamer->id)
            ->where('blocked_user_id', $timedViewer->id)
            ->update(['expires_at' => now()->subMinute()]);
        $this->actingAs($timedViewer)
            ->get(route('streams.show', $live))
            ->assertOk();

        // Legacy/AI auto-ban row with blocked_by_user_id = null
        DB::table('channel_blocks')->insert([
            'streamer_id' => $streamer->id,
            'blocked_user_id' => $aiViewer->id,
            'blocked_by_user_id' => null,
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $adminPage = $this->actingAs($admin)
            ->get(route('admin.blocks.index'))
            ->assertOk()
            ->assertSee('Perm Viewer')
            ->assertSee('Channel Owner')
            ->assertSee('AI Blocked Viewer')
            ->assertSee('Hệ thống / AI')
            ->assertSee('Vĩnh viễn')
            ->assertDontSee('Timed Viewer');

        $aiBlockId = DB::table('channel_blocks')
            ->where('blocked_user_id', $aiViewer->id)
            ->value('id');
        $this->actingAs($admin)
            ->delete(route('admin.blocks.destroy', $aiBlockId))
            ->assertRedirect();
        $this->assertDatabaseMissing('channel_blocks', ['id' => $aiBlockId]);
    }

    public function test_draft_stream_edit_page_shows_stream_id_and_obs_copy_controls(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $this->actingAs($streamer)
            ->post(route('streams.store'), [
                'title' => 'OBS Draft Room',
                'save_draft' => '1',
                'is_live' => '0',
            ])
            ->assertRedirect();

        $draft = Stream::query()->where('owner_id', $streamer->id)->firstOrFail();

        $this->actingAs($streamer)
            ->get(route('streams.edit', $draft))
            ->assertOk()
            ->assertSee('Thông tin phát OBS')
            ->assertSee('stream-'.$draft->id)
            ->assertSee('data-copy-text="'.$draft->id.'"', false)
            ->assertSee('Sao chép');
    }

    public function test_hidden_and_deleted_content_is_visible_only_to_owner_and_admin_on_channel_page(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $admin = User::factory()->create(['role' => 'admin']);
        $hidden = $this->stream($owner);
        $hidden->update(['title' => 'Owner-only hidden content', 'visibility' => 'hidden']);
        $deleted = $this->stream($owner);
        $deleted->update(['title' => 'Owner-only deleted content', 'is_live' => false, 'status' => 'ended']);
        $deleted->delete();

        $this->actingAs($viewer)
            ->get(route('channels.show', $owner))
            ->assertOk()
            ->assertDontSee('Owner-only hidden content')
            ->assertDontSee('Owner-only deleted content');
        $this->get(route('streams.index'))
            ->assertOk()
            ->assertDontSee('Owner-only hidden content')
            ->assertDontSee('Owner-only deleted content');
        $this->get(route('streams.show', $hidden))->assertNotFound();
        $this->get(route('streams.show', $deleted))->assertNotFound();

        $this->actingAs($owner)
            ->get(route('channels.show', $owner))
            ->assertOk()
            ->assertSee('Owner-only hidden content')
            ->assertSee('ĐÃ ẨN')
            ->assertSee('Hiện lại')
            ->assertDontSee('Owner-only deleted content')
            ->assertDontSee('ĐÃ XÓA');
        $this->actingAs($admin)
            ->get(route('channels.show', $owner))
            ->assertOk()
            ->assertSee('Owner-only hidden content')
            ->assertSee('ĐÃ ẨN')
            ->assertSee('Hiện lại')
            ->assertDontSee('Owner-only deleted content')
            ->assertDontSee('ĐÃ XÓA');
    }

    public function test_non_streamer_owner_can_hide_restore_and_delete_own_stream_but_not_others(): void
    {
        foreach (['viewer', 'moderator'] as $ownerRole) {
            $owner = User::factory()->create(['role' => $ownerRole]);
            $otherUser = User::factory()->create(['role' => 'viewer']);
            $otherStreamer = User::factory()->create(['role' => 'streamer']);
            $ownStream = $this->stream($owner);
            $ownStream->update(['title' => "Owned by {$ownerRole}"]);
            $foreignStream = $this->stream($otherStreamer);

            // Owner sees Hide/Delete controls on their channel page.
            $this->actingAs($owner)
                ->get(route('channels.show', $owner))
                ->assertOk()
                ->assertSee("Owned by {$ownerRole}")
                ->assertSee(route('streams.hide', $ownStream), false)
                ->assertSee(route('streams.destroy', $ownStream), false);

            // Hide own stream -> hidden from others & public discovery, visible to owner with badge + restore button.
            $this->patch(route('streams.hide', $ownStream))->assertRedirect();
            $this->assertDatabaseHas('streams', ['id' => $ownStream->id, 'visibility' => 'hidden']);
            $this->actingAs($owner)
                ->get(route('channels.show', $owner))
                ->assertOk()
                ->assertSee("Owned by {$ownerRole}")
                ->assertSee('ĐÃ ẨN')
                ->assertSee('Hiện lại');
            $this->actingAs($otherUser)
                ->get(route('channels.show', $owner))
                ->assertOk()
                ->assertDontSee("Owned by {$ownerRole}");
            $this->get(route('streams.show', $ownStream))->assertNotFound();

            // Other users cannot hide, restore, or delete someone else's stream.
            $this->patch(route('streams.publish', $ownStream))->assertForbidden();
            $this->delete(route('streams.destroy', $ownStream))->assertForbidden();
            $this->actingAs($owner)->patch(route('streams.hide', $foreignStream))->assertForbidden();
            $this->actingAs($owner)->delete(route('streams.destroy', $foreignStream))->assertForbidden();

            // Owner restores own stream -> visible publicly again.
            $this->actingAs($owner)->patch(route('streams.publish', $ownStream))->assertRedirect();
            $this->assertDatabaseHas('streams', ['id' => $ownStream->id, 'visibility' => 'public']);
            $this->actingAs($otherUser)
                ->get(route('streams.index'))
                ->assertOk()
                ->assertSee("Owned by {$ownerRole}");

            // Owner deletes own live stream -> ends stream, soft-deletes, removes from owner channel & public pages.
            $this->actingAs($owner)
                ->delete(route('streams.destroy', $ownStream))
                ->assertRedirect(route('channels.show', $owner));
            $fresh = Stream::withTrashed()->findOrFail($ownStream->id);
            $this->assertNotNull($fresh->deleted_at);
            $this->assertFalse($fresh->is_live);
            $this->assertSame('ended', $fresh->status);
            $this->actingAs($owner)
                ->get(route('channels.show', $owner))
                ->assertOk()
                ->assertDontSee("Owned by {$ownerRole}");
            $this->actingAs($otherUser)
                ->get(route('streams.index'))
                ->assertOk()
                ->assertDontSee("Owned by {$ownerRole}");
        }
    }

    private function moderationUrl(Comment $comment, string $action): string
    {
        return route('moderation.comments.update', [
            'comment' => $comment,
            'action' => $action,
            'stream_id' => $comment->stream_id,
        ]);
    }

    private function moderationHistoryUrl(Comment $comment): string
    {
        return route('moderation.comments.history', [
            'comment' => $comment,
            'stream_id' => $comment->stream_id,
        ]);
    }

    private function stream(User $owner): Stream
    {
        return Stream::create([
            'owner_id' => $owner->id,
            'title' => 'Test stream',
            'stream_source_url' => 'https://example.com/video.mp4',
            'is_live' => true,
            'spam_threshold' => 0.60,
        ]);
    }

    private function fakeModerationService(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => function ($request) {
                $text = mb_strtolower($request['text']);
                $isSpam = str_contains($text, 'free money')
                    || str_contains($text, 'crypto giveaway')
                    || str_contains($text, 'click here')
                    || preg_match('/(?:https?:\/\/\S+\s*){2,}/u', $text) === 1;
                $spamScore = $isSpam ? 0.90 : 0.05;

                return Http::response([
                    'spam_score' => $spamScore,
                    'label' => $isSpam ? 'spam' : 'normal',
                    'reason' => $isSpam ? 'Mock moderation detected a spam pattern.' : null,
                ], 200);
            },
        ]);
    }

    public function test_ai_strike_escalation_blocks_viewer_after_three_flagged_comments_and_sends_context(): void
    {
        $capturedPayloads = [];
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => function ($request) use (&$capturedPayloads) {
                $capturedPayloads[] = $request->data();

                return Http::response([
                    'spam_score' => 0.75,
                    'label' => 'spam',
                    'reason' => 'Ngôn từ công kích.',
                ], 200);
            },
        ]);

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'strike-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'dốt'])
            ->assertCreated()
            ->assertJsonPath('auto_blocked', false);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'strike-2')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'phế vật'])
            ->assertCreated()
            ->assertJsonPath('auto_blocked', false);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'strike-3')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'đầu trâu'])
            ->assertCreated()
            ->assertJsonPath('auto_blocked', true);

        $this->assertSame('Test stream', $capturedPayloads[2]['stream_title']);
        $this->assertSame(['dốt', 'phế vật'], $capturedPayloads[2]['recent_user_comments']);

        $this->assertDatabaseHas('channel_blocks', [
            'streamer_id' => $streamer->id,
            'blocked_user_id' => $viewer->id,
            'expires_at' => null,
        ]);
        foreach (['strike-1', 'strike-2', 'strike-3'] as $strikeKey) {
            $comment = Comment::withTrashed()->where('idempotency_key', $strikeKey)->firstOrFail();
            $this->assertTrue($comment->trashed());
            $this->assertSame('hidden', $comment->status);
        }
        $thirdComment = Comment::withTrashed()->where('idempotency_key', 'strike-3')->firstOrFail();
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $thirdComment->id,
            'action' => 'auto_block',
            'new_status' => 'hidden',
        ]);
    }

    public function test_viewer_comment_with_link_is_auto_deleted_and_permanently_banned(): void
    {
        config(['services.moderation.async' => true]);
        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'link-auto-ban-1')
            ->postJson(route('streams.comments.store', $stream), [
                'body' => 'https://ttsinhvien.dainam.edu.vn/TraCuuLichHoc/Index',
            ])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('auto_blocked', true);

        $comment = Comment::withTrashed()->where('idempotency_key', 'link-auto-ban-1')->firstOrFail();
        $this->assertTrue($comment->trashed());
        $this->assertSame('hidden', $comment->status);

        $this->assertDatabaseHas('channel_blocks', [
            'streamer_id' => $streamer->id,
            'blocked_user_id' => $viewer->id,
            'expires_at' => null,
        ]);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'action' => 'auto_block',
            'new_status' => 'hidden',
        ]);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'action' => 'auto_delete',
            'new_status' => 'hidden',
        ]);

        $viewer2 = User::factory()->create(['role' => 'viewer']);
        $this->actingAs($viewer2)
            ->withHeader('Idempotency-Key', 'bare-link-auto-ban-1')
            ->postJson(route('streams.comments.store', $stream), [
                'body' => 'bet88.ph/',
            ])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('auto_blocked', true);

        $this->assertTrue(Comment::withTrashed()->where('idempotency_key', 'bare-link-auto-ban-1')->firstOrFail()->trashed());
        $this->assertDatabaseHas('channel_blocks', [
            'streamer_id' => $streamer->id,
            'blocked_user_id' => $viewer2->id,
            'expires_at' => null,
        ]);
    }

    public function test_watch_page_hides_sidebar_and_channel_removes_management_banner(): void
    {
        $owner = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($owner);

        $this->actingAs($owner)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('class="is-watch-page"', false)
            ->assertSee(route('profile.edit'), false)
            ->assertSee('Cài đặt');

        $this->actingAs($owner)
            ->get(route('channels.show', $owner))
            ->assertOk()
            ->assertDontSee('Quản lý nội dung của kênh.');
    }

    public function test_user_can_upload_replace_and_remove_avatar_and_banner_safely(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['role' => 'streamer', 'name' => 'Media Streamer']);
        $stream = $this->stream($user);

        // Reject non-image uploads with 422.
        $this->actingAs($user)
            ->put(route('profile.update'), [
                'avatar' => UploadedFile::fake()->create('script.txt', 10, 'text/plain'),
            ])
            ->assertSessionHasErrors('avatar');

        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        // Upload valid avatar and banner (use real 1x1 PNG bytes so test works without GD extension).
        $this->actingAs($user)
            ->put(route('profile.update'), [
                'avatar' => UploadedFile::fake()->createWithContent('avatar-1.png', $tinyPng),
                'banner' => UploadedFile::fake()->createWithContent('banner-1.png', $tinyPng),
            ])
            ->assertRedirect(route('channels.show', $user))
            ->assertSessionHas('status', 'Đã cập nhật hồ sơ kênh.');

        $user->refresh();
        $firstAvatar = $user->avatar_path;
        $firstBanner = $user->banner_path;
        $this->assertNotNull($firstAvatar);
        $this->assertNotNull($firstBanner);
        Storage::disk('public')->assertExists($firstAvatar);
        Storage::disk('public')->assertExists($firstBanner);

        // Rendered on header, channel page, and watch page.
        $this->actingAs($user)
            ->get(route('channels.show', $user))
            ->assertOk()
            ->assertSee($user->avatarUrl(), false)
            ->assertSee($user->bannerUrl(), false);
        $this->actingAs($user)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee($user->avatarUrl(), false);

        // Replacing removes old files.
        $this->actingAs($user)
            ->put(route('profile.update'), [
                'avatar' => UploadedFile::fake()->createWithContent('avatar-2.png', $tinyPng),
                'banner' => UploadedFile::fake()->createWithContent('banner-2.png', $tinyPng),
            ])
            ->assertRedirect(route('channels.show', $user))
            ->assertSessionHas('status', 'Đã cập nhật hồ sơ kênh.');

        $user->refresh();
        Storage::disk('public')->assertMissing($firstAvatar);
        Storage::disk('public')->assertMissing($firstBanner);
        Storage::disk('public')->assertExists($user->avatar_path);
        Storage::disk('public')->assertExists($user->banner_path);

        // Removing clears DB columns and deletes files.
        $secondAvatar = $user->avatar_path;
        $secondBanner = $user->banner_path;
        $this->actingAs($user)
            ->put(route('profile.update'), [
                'remove_avatar' => '1',
                'remove_banner' => '1',
            ])
            ->assertRedirect(route('channels.show', $user))
            ->assertSessionHas('status', 'Đã cập nhật hồ sơ kênh.');

        $user->refresh();
        $this->assertNull($user->avatar_path);
        $this->assertNull($user->banner_path);
        Storage::disk('public')->assertMissing($secondAvatar);
        Storage::disk('public')->assertMissing($secondBanner);
    }

    public function test_profile_bio_and_channel_blocklist_layout_match_channel_header(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer', 'name' => 'Bio Streamer']);

        // Default About tab falls back when bio is null.
        $this->actingAs($streamer)
            ->get(route('channels.show', ['streamer' => $streamer, 'tab' => 'about']))
            ->assertOk()
            ->assertSee('Kênh LiveGuard của Bio Streamer.');

        // Profile settings uses channel header preview layout and saves bio.
        $this->actingAs($streamer)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('profile-channel-preview', false)
            ->assertSee('channel-banner', false)
            ->assertSee('channel-profile', false);

        $this->actingAs($streamer)
            ->put(route('profile.update'), [
                'bio' => "Lịch phát sóng: 20h mỗi tối\nChơi game và giao lưu.",
            ])
            ->assertRedirect(route('channels.show', $streamer))
            ->assertSessionHas('status', 'Đã cập nhật hồ sơ kênh.');

        $this->assertSame("Lịch phát sóng: 20h mỗi tối\nChơi game và giao lưu.", $streamer->fresh()->bio);

        $this->actingAs($streamer)
            ->get(route('channels.show', ['streamer' => $streamer, 'tab' => 'about']))
            ->assertOk()
            ->assertSee('Lịch phát sóng: 20h mỗi tối')
            ->assertDontSee('Kênh LiveGuard của Bio Streamer.');

        // Clearing bio restores default About text.
        $this->actingAs($streamer)
            ->put(route('profile.update'), ['bio' => '   '])
            ->assertRedirect(route('channels.show', $streamer))
            ->assertSessionHas('status', 'Đã cập nhật hồ sơ kênh.');
        $this->assertNull($streamer->fresh()->bio);

        // Channel blocked-users page shares channel header and marks "Người dùng bị chặn" tab active.
        $this->actingAs($streamer)
            ->get(route('channels.blocks.index', $streamer))
            ->assertOk()
            ->assertSee('channel-banner', false)
            ->assertSee('channel-tabs', false)
            ->assertSee('class="active">Người dùng bị chặn</a>', false);
    }

    public function test_profile_settings_tabs_and_password_change_flow(): void
    {
        $user = User::factory()->create([
            'role' => 'streamer',
            'password' => 'OldSecurePass123!',
        ]);

        // Profile tab renders both tabs with profile active by default.
        $this->actingAs($user)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('settings-tabs', false)
            ->assertSee('Hồ sơ &amp; Ảnh nền', false)
            ->assertSee('Bảo mật', false)
            ->assertSee(route('profile.edit', ['tab' => 'security']), false);

        // Security tab renders password change form.
        $this->actingAs($user)
            ->get(route('profile.edit', ['tab' => 'security']))
            ->assertOk()
            ->assertSee('Đổi mật khẩu')
            ->assertSee(route('profile.password.update'), false);

        // Wrong current password is rejected and redirects back to security tab.
        $this->actingAs($user)
            ->put(route('profile.password.update'), [
                'current_password' => 'WrongPassword123!',
                'password' => 'NewSecurePass123!',
                'password_confirmation' => 'NewSecurePass123!',
            ])
            ->assertRedirect(route('profile.edit', ['tab' => 'security']))
            ->assertSessionHasErrors('current_password');

        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('OldSecurePass123!', $user->fresh()->password));

        // Valid current password updates password and flashes success on security tab.
        $this->actingAs($user)
            ->put(route('profile.password.update'), [
                'current_password' => 'OldSecurePass123!',
                'password' => 'NewSecurePass123!',
                'password_confirmation' => 'NewSecurePass123!',
            ])
            ->assertRedirect(route('profile.edit', ['tab' => 'security']))
            ->assertSessionHas('status', 'Đã cập nhật mật khẩu tài khoản.');

        $freshUser = $user->fresh();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('NewSecurePass123!', $freshUser->password));
        $this->assertFalse(\Illuminate\Support\Facades\Hash::check('OldSecurePass123!', $freshUser->password));
    }

    public function test_stream_owner_can_delete_any_comment_and_blocking_user_purges_their_comments(): void
    {
        $owner = User::factory()->create(['role' => 'viewer']);
        $target = User::factory()->create(['role' => 'viewer', 'name' => 'Spammer']);
        $otherStreamOwner = User::factory()->create(['role' => 'streamer']);

        $stream = $this->stream($owner);
        $otherStream = $this->stream($otherStreamOwner);

        $ownerComment = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $owner->id,
            'body' => 'Bình luận của chủ kênh',
            'status' => 'published',
            'idempotency_key' => 'test-owner-comment-1',
        ]);
        $targetComment = Comment::create([
            'stream_id' => $stream->id,
            'user_id' => $target->id,
            'body' => 'Bình luận bị xóa khi chặn',
            'status' => 'published',
            'idempotency_key' => 'test-target-comment-1',
        ]);
        $unrelatedComment = Comment::create([
            'stream_id' => $otherStream->id,
            'user_id' => $target->id,
            'body' => 'Bình luận ở kênh khác giữ nguyên',
            'status' => 'published',
            'idempotency_key' => 'test-unrelated-comment-1',
        ]);

        // Stream owner (even with role=viewer) can delete their own comment.
        $this->actingAs($owner)
            ->deleteJson(route('streams.comments.destroy', ['stream' => $stream, 'comment' => $ownerComment]))
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertSoftDeleted('comments', ['id' => $ownerComment->id]);

        // Blocking target user deletes their comments on owner's streams in same transaction,
        // without touching comments on other channels.
        $this->actingAs($owner)
            ->postJson(route('channels.blocks.store', $owner), [
                'blocked_user_id' => $target->id,
                'duration' => 'permanent',
            ])
            ->assertOk()
            ->assertJsonPath('deleted_comments_count', 1);

        $this->assertSoftDeleted('comments', ['id' => $targetComment->id]);
        $this->assertSame('hidden', Comment::withTrashed()->findOrFail($targetComment->id)->status);
        $this->assertDatabaseHas('channel_blocks', [
            'streamer_id' => $owner->id,
            'blocked_user_id' => $target->id,
        ]);
        $this->assertNull($unrelatedComment->fresh()->deleted_at);
    }

    public function test_stream_settings_overview_and_subscriber_only_chat_enforcement(): void
    {
        $owner = User::factory()->create(['role' => 'viewer']);
        $unsubscribedViewer = User::factory()->create(['role' => 'viewer']);
        $subscribedViewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($owner, [
            'title' => 'Live ban đầu',
            'description' => 'Mô tả ban đầu',
            'is_live' => true,
            'status' => 'live',
            'subscriber_only_chat' => false,
        ]);

        // Overview tab is read-only (no inline edit form); owner edits via Room Settings.
        $this->actingAs($owner)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertDontSee('Chỉnh sửa tổng quan')
            ->assertSee(route('streams.edit', $stream), false);

        $this->actingAs($owner)
            ->get(route('streams.edit', $stream))
            ->assertOk()
            ->assertSee('Chỉ người đăng ký kênh mới được bình luận')
            ->assertSee('Lưu cài đặt phòng');

        // Other viewer cannot update room settings (403).
        $this->actingAs($unsubscribedViewer)
            ->put(route('streams.update', $stream), [
                'title' => 'Hack title',
            ])
            ->assertForbidden();

        // Owner updates title, category, description, and enables subscriber-only chat while live.
        $this->actingAs($owner)
            ->put(route('streams.update', $stream), [
                'title' => 'Live đã cập nhật',
                'category' => 'Công nghệ',
                'description' => 'Mô tả mới từ Cài đặt phòng.',
                'subscriber_only_chat' => '1',
                'go_live' => '1',
            ])
            ->assertRedirect(route('streams.show', $stream))
            ->assertSessionHas('status', 'Đã cập nhật phòng livestream.');

        $stream->refresh();
        $this->assertSame('Live đã cập nhật', $stream->title);
        $this->assertSame('Công nghệ', $stream->category);
        $this->assertSame('Mô tả mới từ Cài đặt phòng.', $stream->description);
        $this->assertTrue((bool) $stream->is_live);
        $this->assertTrue((bool) $stream->subscriber_only_chat);

        // Unsubscribed viewer sees disabled comment input and is rejected with 403 on POST.
        $this->actingAs($unsubscribedViewer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('Chế độ chỉ dành cho người đăng ký kênh')
            ->assertSee('Đăng ký kênh để mở khóa khung bình luận.');

        $this->actingAs($unsubscribedViewer)
            ->withHeader('Idempotency-Key', 'sub-only-blocked-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Chưa đăng ký nhưng thử gửi'])
            ->assertForbidden()
            ->assertJsonPath('subscriber_only_chat', true);

        // Subscribed viewer can comment.
        $this->actingAs($subscribedViewer)
            ->post(route('channels.subscribe', $owner))
            ->assertRedirect();

        $this->actingAs($subscribedViewer)
            ->withHeader('Idempotency-Key', 'sub-only-allowed-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Đã đăng ký kênh nên gửi được'])
            ->assertCreated();

        // Channel owner can always comment even when subscriber_only_chat is enabled.
        $this->actingAs($owner)
            ->withHeader('Idempotency-Key', 'sub-only-owner-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Chủ kênh bình luận'])
            ->assertCreated();
    }

    public function test_spoonerism_insults_are_deleted_immediately_and_banned_after_three_offenses(): void
    {
        config(['services.moderation.async' => true]);
        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);

        foreach ([1, 2, 3] as $attempt) {
            $this->actingAs($viewer)
                ->withHeader('Idempotency-Key', 'spoonerism-'.$attempt)
                ->postJson(route('streams.comments.store', $stream), ['body' => 'ngôn lù'])
                ->assertCreated()
                ->assertJsonPath('comment', null)
                ->assertJsonPath('auto_blocked', false);

            $deleted = Comment::withTrashed()->where('idempotency_key', 'spoonerism-'.$attempt)->firstOrFail();
            $this->assertTrue($deleted->trashed());
            $this->assertSame('hidden', $deleted->status);
        }

        $this->assertDatabaseMissing('channel_blocks', [
            'streamer_id' => $streamer->id,
            'blocked_user_id' => $viewer->id,
        ]);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'spoonerism-4')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'bầu đuồi'])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('auto_blocked', true);

        $this->assertTrue(Comment::withTrashed()->where('idempotency_key', 'spoonerism-4')->firstOrFail()->trashed());
        $this->assertDatabaseHas('channel_blocks', [
            'streamer_id' => $streamer->id,
            'blocked_user_id' => $viewer->id,
            'expires_at' => null,
        ]);
    }

    public function test_self_harm_code_44_is_auto_deleted_and_permanently_banned(): void
    {
        config(['services.moderation.async' => true]);
        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'self-harm-44')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'đi 44 đi'])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('auto_blocked', true);

        $deleted = Comment::withTrashed()->where('idempotency_key', 'self-harm-44')->firstOrFail();
        $this->assertTrue($deleted->trashed());
        $this->assertSame('hidden', $deleted->status);
        $this->assertDatabaseHas('channel_blocks', [
            'streamer_id' => $streamer->id,
            'blocked_user_id' => $viewer->id,
            'expires_at' => null,
        ]);
    }
}
