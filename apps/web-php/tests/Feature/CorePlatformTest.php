<?php

namespace Tests\Feature;

use App\Contracts\ModerationClientInterface;
use App\DTO\ModerationDecision;
use App\Models\ApiClient;
use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use App\Models\User;
use App\Services\MockModerationClient;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
        $this->assertDatabaseCount('comments', 4);

        foreach (['admin', 'moderator', 'streamer', 'viewer'] as $role) {
            $this->assertDatabaseHas('users', ['role' => $role]);
        }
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
    }

    public function test_authenticated_user_can_open_stream_creation_form(): void
    {
        $user = User::factory()->create(['role' => 'streamer']);

        $this->actingAs($user)
            ->get(route('streams.create'))
            ->assertOk()
            ->assertSee('Tạo & chuẩn bị Livestream')
            ->assertSee('href="'.route('streams.create').'"', false)
            ->assertSee('name="spam_threshold"', false);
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
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);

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

        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'retry-key-1')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Hello livestream'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published')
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

    public function test_spam_pattern_is_held_for_moderation(): void
    {
        $this->fakeModerationService();

        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'spam-pattern-comment')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'free money click here'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'pending_review');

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

    public function test_obvious_spam_is_held_by_ai_then_hidden_by_moderator_with_both_audit_logs(): void
    {
        $this->fakeModerationService();

        $viewer = User::factory()->create(['role' => 'viewer']);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $stream = $this->stream($viewer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'obvious-spam-human-hide')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'free money click here'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'pending_review');

        $comment = Comment::where('idempotency_key', 'obvious-spam-human-hide')->firstOrFail();
        $this->actingAs($moderator)
            ->patch(route('moderation.comments.update', [$comment, 'hide']), ['reason' => 'Confirmed spam'])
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
            ->assertSee('Đang chờ kiểm duyệt')
            ->assertDontSee('Only its author can see the review notice');

        $this->actingAs($otherViewer)
            ->patch(route('moderation.comments.update', [$comment, 'approve']))
            ->assertForbidden();

        $this->actingAs($moderator)
            ->patch(route('moderation.comments.update', [$comment, 'approve']), ['reason' => 'Reviewed'])
            ->assertRedirect();

        $this->assertDatabaseHas('comments', [
            'id' => $comment->id,
            'status' => 'published',
            'moderation_source' => 'manual',
        ]);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'actor_id' => $moderator->id,
            'action' => 'approve',
            'old_status' => 'pending_review',
            'new_status' => 'published',
            'new_reason' => 'Reviewed',
        ]);

        $this->actingAs($moderator)
            ->patch(route('moderation.comments.update', [$comment, 'hide']))
            ->assertRedirect();
        $this->assertDatabaseHas('comments', ['id' => $comment->id, 'status' => 'hidden']);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'action' => 'hide',
            'old_reason' => 'Reviewed',
        ]);

        $this->actingAs($moderator)
            ->patch(route('moderation.comments.update', [$comment, 'restore']))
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
            ->patch(route('moderation.comments.update', [$pending, 'approve']))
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
            ->patch(route('moderation.comments.update', [$published, 'hide']))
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

    public function test_moderator_poll_includes_pending_and_hidden_comments_without_removing_them(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $moderator = User::factory()->create(['role' => 'moderator']);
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

        $this->actingAs($moderator)
            ->getJson(route('streams.comments.poll', [
                'stream' => $stream,
                'after_id' => 0,
                'after_moderation_log_id' => 0,
            ]))
            ->assertOk()
            ->assertJsonPath('moderation_comments.0.id', $pending->id)
            ->assertJsonPath('moderation_comments.1.id', $hidden->id)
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
            ->getJson(route('moderation.comments.history', $comment))
            ->assertForbidden();

        $this->actingAs($moderator)
            ->getJson(route('moderation.comments.history', $comment))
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
            ->getJson(route('moderation.comments.history', $comment))
            ->assertOk()
            ->assertJsonPath('logs.0.display_reason', 'Không có lý do được ghi trong nhật ký này.');
    }

    public function test_stream_owner_can_inspect_moderation_but_only_moderators_can_act(): void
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
            ->assertDontSee(route('moderation.comments.history', $comment));

        $this->actingAs($streamer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('Hàng chờ kiểm duyệt')
            ->assertSee(route('moderation.comments.history', $comment))
            ->assertDontSee(route('moderation.comments.update', [$comment, 'approve']));

        $this->actingAs($streamer)
            ->getJson(route('moderation.comments.history', $comment))
            ->assertOk();

        $this->actingAs($otherStreamer)
            ->getJson(route('moderation.comments.history', $comment))
            ->assertForbidden();

        $this->actingAs($moderator)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('Hàng chờ kiểm duyệt')
            ->assertSee(route('moderation.comments.history', $comment))
            ->assertSee('aria-labelledby="history-title"', false)
            ->assertSee('aria-hidden="true" inert tabindex="-1"', false);
    }

    public function test_stream_owner_poll_includes_pending_and_hidden_comments_without_moderation_actions(): void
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
            ->assertJsonPath('comments.0.id', $published->id)
            ->assertJsonPath('comments.0.author_badge', 'Chủ kênh')
            ->assertJsonPath('moderation_comments.0.id', $pending->id)
            ->assertJsonPath('moderation_comments.1.id', $hidden->id)
            ->assertJsonCount(0, 'removed_ids');
    }

    public function test_stream_search_matches_public_comments_but_never_pending_comments(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);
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
            ->assertSee('A searchable public phrase')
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

        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);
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
            ->assertJsonPath('comment.status', 'pending_review')
            ->assertJsonPath('moderation_fallback', true)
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

        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'moderation-http-504')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'A harmless greeting'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'pending_review')
            ->assertJsonPath('moderation_fallback', true);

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

        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'http-moderation-published')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'A safe comment'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'published');

        Http::assertSent(fn ($request): bool => $request->url() === 'http://127.0.0.1:8001/v1/moderate'
            && $request['text'] === 'A safe comment'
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
                    'status' => 'pending_review',
                    'spam_score' => 0.05,
                    'reason' => null,
                ]),
        ]);

        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'ai-high-score')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'High score comment'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'pending_review');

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

    public function test_http_moderation_invalid_response_fails_closed(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => Http::response([
                'status' => 'not-a-status',
                'spam_score' => 2.5,
                'reason' => 'Simulated invalid response',
            ], 200),
        ]);

        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'http-moderation-invalid')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'A safe comment'])
            ->assertCreated()
            ->assertJsonPath('comment.status', 'pending_review');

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
                'status' => 'published',
                'spam_score' => 0.05,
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
                route('moderation.comments.update', [$comment, 'approve']),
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

    public function test_stream_owner_can_adjust_threshold_from_watch_page_slider(): void
    {
        $streamer = User::factory()->create(['role' => 'streamer']);
        $stream = $this->stream($streamer);

        $this->actingAs($streamer)
            ->get(route('streams.show', $stream))
            ->assertOk()
            ->assertSee('id="spam_threshold"', false)
            ->assertSee('type="range"', false);

        $this->put(route('streams.update', $stream), [
            'title' => $stream->title,
            'description' => $stream->description,
            'stream_source_url' => $stream->stream_source_url,
            'is_live' => $stream->is_live,
            'spam_threshold' => 0.72,
        ])->assertRedirect(route('streams.show', $stream));

        $this->assertDatabaseHas('streams', [
            'id' => $stream->id,
            'owner_id' => $streamer->id,
            'spam_threshold' => '0.72',
        ]);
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
                $spamScore = $isSpam ? 0.92 : 0.05;

                return Http::response([
                    'spam_score' => $spamScore,
                    'label' => $isSpam ? 'spam' : 'normal',
                    'reason' => $isSpam ? 'Mock moderation detected a spam pattern.' : null,
                ], 200);
            },
        ]);
    }
}
