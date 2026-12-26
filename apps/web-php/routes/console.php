<?php

use App\Models\Stream;
use App\Services\ChatPushService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('streams:reset-live {--stream-id= : Reset only the specified stream ID} {--path= : Extract stream ID from a MediaMTX path such as stream-7 or live/stream-7}', function (ChatPushService $chatPush): int {
    $rawStreamId = trim((string) $this->option('stream-id'));
    $rawPath = trim((string) $this->option('path'));
    $targetId = null;

    if ($rawStreamId !== '') {
        if (! ctype_digit($rawStreamId) || (int) $rawStreamId <= 0) {
            $this->error('Invalid --stream-id value. Expected a positive integer.');

            return self::INVALID;
        }
        $targetId = (int) $rawStreamId;
    } elseif ($rawPath !== '') {
        if (! preg_match('/(?:^|\/)stream-([0-9]+)$/', $rawPath, $matches)) {
            $this->line("Ignored MediaMTX path without numeric stream ID: {$rawPath}");

            return self::SUCCESS;
        }
        $targetId = (int) $matches[1];
    }

    $updatedStreams = DB::transaction(function () use ($targetId) {
        $query = Stream::query()
            ->where('is_live', true)
            ->when($targetId !== null, fn ($builder) => $builder->whereKey($targetId))
            ->lockForUpdate();

        $streams = $query->get();
        foreach ($streams as $stream) {
            $stream->update([
                'is_live' => false,
                'status' => 'ended',
            ]);
        }

        return $streams;
    });

    foreach ($updatedStreams as $stream) {
        $chatPush->publishStreamStatus($stream);
    }

    $count = $updatedStreams->count();
    $this->info("Reset {$count} live stream(s) to ended/offline.");

    return self::SUCCESS;
})->purpose('Transition live streams back to offline (is_live=false, status=ended)');
