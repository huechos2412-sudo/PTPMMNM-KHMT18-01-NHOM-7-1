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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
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

    public function test_viewer_cannot_open_stream_creation_form(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'viewer']))
            ->get(route('streams.create'))
            ->assertForbidden();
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

    public function test_comment_moderation_is_dispatched_without_blocking_the_post(): void
    {
        Queue::fake();
        config()->set('services.moderation.async', true);

        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'queued-moderation')
            ->postJson(route('streams.comments.store', $stream), [
                'body' => 'Queued comment',
                'client_temp_id' => 'temp-queued-moderation',
            ])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('moderation_fallback', false)
            ->assertJsonPath('client_temp_id', 'temp-queued-moderation');

        Queue::assertPushed(ModerateComment::class, function (ModerateComment $job) use ($stream): bool {
            return $job->streamId === $stream->id
                && $job->authorId !== null
                && $job->commentId > 0;
        });
        $this->assertDatabaseHas('comments', [
            'stream_id' => $stream->id,
            'body' => 'Queued comment',
            'status' => 'pending_review',
            'moderation_source' => 'fallback_pending',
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

    public function test_high_confidence_targeted_abuse_blocks_immediately_but_spam_alone_does_not(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => function ($request) {
                $isTargetedAbuse = str_starts_with($request['text'], 'Nói chuyện kiểu đó');
                $isSpam = str_contains(mb_strtolower($request['text']), 'free money');
                $spamScore = $isSpam ? 0.92 : 0.05;

                return Http::response([
                    'spam_score' => $spamScore,
                    'targeted_abuse_score' => $isTargetedAbuse ? 0.80 : 0.0,
                    'label' => $spamScore >= 0.6 ? 'spam' : 'normal',
                    'reason' => $isTargetedAbuse
                        ? 'Công kích cá nhân nhắm vào streamer.'
                        : ($isSpam ? 'Spam detected.' : null),
                ], 200);
            },
        ]);

        $streamer = User::factory()->create(['role' => 'streamer']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($streamer);
        $viewer->subscriptions()->attach($streamer->id);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'spam-does-not-auto-block')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'free money click here'])
            ->assertCreated()
            ->assertJsonPath('comment', null);

        $this->assertDatabaseMissing('channel_blocks', [
            'streamer_id' => $streamer->id,
            'blocked_user_id' => $viewer->id,
        ]);

        $this->withHeader('Idempotency-Key', 'targeted-abuse-auto-block')
            ->postJson(route('streams.comments.store', $stream), [
                'body' => 'Nói chuyện kiểu đó đúng là hết cứu',
            ])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('auto_blocked', true)
            ->assertJsonPath('message', 'AI xác định bình luận công kích người livestream. Bạn đã bị chặn khỏi kênh này.');

        $this->assertDatabaseHas('channel_blocks', [
            'streamer_id' => $streamer->id,
            'blocked_user_id' => $viewer->id,
        ]);
        $this->assertDatabaseMissing('channel_subscriptions', [
            'streamer_id' => $streamer->id,
            'subscriber_id' => $viewer->id,
        ]);
        $targetedComment = Comment::where('idempotency_key', 'targeted-abuse-auto-block')->firstOrFail();
        $this->assertSame('pending_review', $targetedComment->status);
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $targetedComment->id,
            'action' => 'auto_block',
            'new_reason' => 'AI phát hiện công kích cá nhân nhắm vào streamer (độ tin cậy 0.80); tự động chặn khỏi kênh.',
        ]);

        $this->actingAs($viewer)
            ->getJson(route('streams.comments.poll', $stream))
            ->assertForbidden()
            ->assertJsonPath('message', 'Bạn đã bị chặn khỏi kênh này.');
        $this->withHeader('Idempotency-Key', 'after-auto-block')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'Hello'])
            ->assertForbidden();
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
            ->assertJsonPath('message', 'Bạn đã gửi bình luận giống nhau 2 lần. Đây là cảnh báo lần 1; lần gửi giống nhau thứ 3 sẽ chặn bạn khỏi kênh.');

        $this->withHeader('Idempotency-Key', 'repeat-3')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'hello'])
            ->assertCreated()
            ->assertJsonPath('comment', null)
            ->assertJsonPath('spam_warning', false)
            ->assertJsonPath('repeat_count', 3)
            ->assertJsonPath('auto_blocked', true)
            ->assertJsonPath('message', 'Bạn đã gửi bình luận giống nhau 3 lần. Bạn đã bị chặn khỏi kênh này.');

        $this->assertDatabaseHas('channel_blocks', [
            'streamer_id' => $streamer->id,
            'blocked_user_id' => $viewer->id,
        ]);
        $this->assertDatabaseHas('moderation_logs', [
            'action' => 'repeat_spam_warning',
            'new_reason' => 'AI phát hiện bình luận giống nhau được gửi lần thứ 2; cảnh báo lần 1.',
        ]);
        $this->assertDatabaseHas('moderation_logs', [
            'action' => 'auto_block',
            'new_reason' => 'AI phát hiện bình luận giống nhau được gửi 3 lần; tự động chặn khỏi kênh.',
        ]);
        $this->actingAs($viewer)
            ->getJson(route('streams.comments.poll', $stream))
            ->assertForbidden();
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
            'action' => 'approve',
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
            ->assertSee(route('moderation.comments.update', ['comment' => $comment, 'action' => 'approve', 'stream_id' => $stream->id]));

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
            ->assertSee('Chặn người dùng…');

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

        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);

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

        $viewer = User::factory()->create(['role' => 'viewer', 'name' => 'Channel owner']);
        $stream = $this->stream($viewer);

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

    public function test_maximum_room_threshold_still_holds_max_score_insults_for_review(): void
    {
        Http::fake([
            'http://127.0.0.1:8001/v1/moderate' => Http::response([
                'spam_score' => 1.0,
                'label' => 'spam',
                'reason' => 'Ngôn từ xúc phạm trực tiếp.',
            ], 200),
        ]);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $stream = $this->stream($viewer);
        $stream->update(['spam_threshold' => 1.0]);

        $this->actingAs($viewer)
            ->withHeader('Idempotency-Key', 'max-score-insult')
            ->postJson(route('streams.comments.store', $stream), ['body' => 'ngu'])
            ->assertCreated()
            ->assertJsonPath('comment', null);

        $comment = Comment::where('idempotency_key', 'max-score-insult')->firstOrFail();
        $this->assertDatabaseHas('moderation_logs', [
            'comment_id' => $comment->id,
            'action' => 'ai_moderate',
            'new_status' => 'pending_review',
            'new_reason' => 'AI label: spam. Ngôn từ xúc phạm trực tiếp.',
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

    public function test_only_channel_owner_can_manage_the_channel_block_list(): void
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
        $this->actingAs($admin)
            ->get(route('channels.blocks.index', $streamer))
            ->assertForbidden();

        $this->actingAs($streamer)
            ->get(route('channels.blocks.index', $streamer))
            ->assertOk()
            ->assertSee('Người dùng đã chặn');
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
        $this->get(route('streams.show', $hidden))->assertNotFound();
        $this->get(route('streams.show', $deleted))->assertNotFound();

        $this->actingAs($owner)
            ->get(route('channels.show', $owner))
            ->assertOk()
            ->assertSee('Owner-only hidden content')
            ->assertSee('Owner-only deleted content')
            ->assertSee('ĐÃ XÓA');
        $this->actingAs($admin)
            ->get(route('channels.show', $owner))
            ->assertOk()
            ->assertSee('Owner-only hidden content')
            ->assertSee('Owner-only deleted content');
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
                $spamScore = $isSpam ? 0.92 : 0.05;

                return Http::response([
                    'spam_score' => $spamScore,
                    'targeted_abuse_score' => 0.0,
                    'label' => $isSpam ? 'spam' : 'normal',
                    'reason' => $isSpam ? 'Mock moderation detected a spam pattern.' : null,
                ], 200);
            },
        ]);
    }
}
