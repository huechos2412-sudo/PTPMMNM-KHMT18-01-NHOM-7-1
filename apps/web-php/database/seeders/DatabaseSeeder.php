<?php

namespace Database\Seeders;

use App\Models\Comment;
use App\Models\Stream;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production') && ! config('app.allow_demo_seeding')) {
            throw new RuntimeException(
                'Demo seeding is disabled in production. Set ALLOW_DEMO_SEEDING=true only for an explicitly approved run.'
            );
        }

        $accounts = [
            ['name' => 'Platform Admin', 'email' => 'admin@example.com', 'role' => 'admin'],
            ['name' => 'Moderator One', 'email' => 'moderator@example.com', 'role' => 'moderator'],
            ['name' => 'Streamer One', 'email' => 'streamer@example.com', 'role' => 'streamer'],
            ['name' => 'Viewer One', 'email' => 'viewer@example.com', 'role' => 'viewer'],
        ];

        foreach ($accounts as $account) {
            User::updateOrCreate(
                ['email' => $account['email']],
                [
                    ...$account,
                    'password' => Hash::make('Password123!'),
                    'email_verified_at' => now(),
                ],
            );
        }

        $streamer = User::where('email', 'streamer@example.com')->firstOrFail();
        $viewer = User::where('email', 'viewer@example.com')->firstOrFail();
        $streams = [
            [
                'title' => 'Phòng thử nghiệm MP4',
                'description' => 'Livestream mẫu chạy bằng video MP4.',
                'stream_source_url' => 'https://interactive-examples.mdn.mozilla.net/media/cc0-videos/flower.mp4',
                'is_live' => true,
                'status' => 'live',
                'spam_threshold' => 0.60,
            ],
            [
                'title' => 'Phòng thử nghiệm HLS',
                'description' => 'Nguồn mẫu HLS để kiểm tra player tương thích.',
                'stream_source_url' => 'https://test-streams.mux.dev/x36xhzz/x36xhzz.m3u8',
                'is_live' => false,
                'status' => 'ended',
                'spam_threshold' => 0.70,
            ],
        ];

        foreach ($streams as $attributes) {
            $stream = Stream::updateOrCreate(
                ['owner_id' => $streamer->id, 'title' => $attributes['title']],
                $attributes,
            );

            $samples = [
                ['body' => 'Chào mọi người, chất lượng video rất ổn!', 'status' => 'published'],
                ['body' => 'free money click here', 'status' => 'pending_review'],
            ];

            foreach ($samples as $index => $sample) {
                Comment::updateOrCreate(
                    ['idempotency_key' => "seed-stream-{$stream->id}-comment-{$index}"],
                    [
                        'stream_id' => $stream->id,
                        'user_id' => $viewer->id,
                        'body' => $sample['body'],
                        'status' => $sample['status'],
                        'spam_score' => $index === 0 ? 0.05 : 0.92,
                        'moderation_source' => 'ai',
                    ],
                );
            }
        }
    }
}
