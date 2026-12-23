<?php

namespace Database\Seeders;

use App\Models\Comment;
use App\Models\Stream;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class DemoCommentSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production') && ! config('app.allow_demo_seeding')) {
            throw new RuntimeException(
                'Demo comment seeding is disabled in production. Set ALLOW_DEMO_SEEDING=true only for an explicitly approved run.'
            );
        }

        $viewer = User::where('email', 'viewer@example.com')->firstOrFail();
        $streamer = User::where('email', 'streamer@example.com')->firstOrFail();

        foreach (Stream::query()->where('owner_id', $streamer->id)->get() as $stream) {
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
