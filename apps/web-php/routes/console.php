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

    $resolveLatestRecordingUrl = static function (Stream $stream): ?string {
        $recordingsRoot = realpath(storage_path('app/public/recordings'));
        if ($recordingsRoot === false) {
            return null;
        }

        $rootNormalized = str_replace('\\', '/', $recordingsRoot);
        $minTimestamp = ($stream->created_at?->timestamp ?? 0) - 2;
        $candidateDirs = [
            $recordingsRoot.DIRECTORY_SEPARATOR.'live'.DIRECTORY_SEPARATOR.'stream-'.$stream->id,
            $recordingsRoot.DIRECTORY_SEPARATOR.'stream-'.$stream->id,
        ];

        $bestPath = null;
        $bestMtime = 0;

        foreach ($candidateDirs as $dir) {
            if (! is_dir($dir)) {
                continue;
            }
            $files = glob($dir.DIRECTORY_SEPARATOR.'*.mp4') ?: [];
            foreach ($files as $file) {
                $realFile = realpath($file);
                if ($realFile === false || ! is_file($realFile) || filesize($realFile) <= 0) {
                    continue;
                }
                $mtime = filemtime($realFile) ?: 0;
                if ($mtime < $minTimestamp) {
                    continue;
                }
                if ($mtime >= $bestMtime) {
                    $bestMtime = $mtime;
                    $bestPath = str_replace('\\', '/', $realFile);
                }
            }
        }

        if ($bestPath === null) {
            return null;
        }

        $prefix = rtrim($rootNormalized, '/').'/';
        $matchesPrefix = DIRECTORY_SEPARATOR === '\\'
            ? str_starts_with(strtolower($bestPath), strtolower($prefix))
            : str_starts_with($bestPath, $prefix);

        if (! $matchesPrefix) {
            return null;
        }

        $relative = ltrim(substr($bestPath, strlen($prefix)), '/');

        return $relative !== '' ? '/storage/recordings/'.$relative : null;
    };

    $updatedStreams = DB::transaction(function () use ($targetId, $resolveLatestRecordingUrl) {
        $query = Stream::query()
            ->where('is_live', true)
            ->when($targetId !== null, fn ($builder) => $builder->whereKey($targetId))
            ->lockForUpdate();

        $streams = $query->get();
        foreach ($streams as $stream) {
            $updates = [
                'is_live' => false,
                'status' => 'ended',
            ];

            $currentMediaPath = strtolower(parse_url($stream->media_url ?? '', PHP_URL_PATH) ?? '');
            if ($currentMediaPath === '' || str_ends_with($currentMediaPath, '.m3u8')) {
                $recordingUrl = $resolveLatestRecordingUrl($stream);
                if ($recordingUrl !== null) {
                    $updates['media_url'] = $recordingUrl;
                    $updates['media_type'] = 'video';
                }
            }

            $stream->update($updates);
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

Artisan::command('streams:attach-recording {--stream-id= : Target stream ID} {--path= : Extract stream ID from a MediaMTX path such as stream-7 or live/stream-7} {--file= : Absolute path to the completed MP4 recording inside storage/app/public/recordings}', function (): int {
    $rawStreamId = trim((string) $this->option('stream-id'));
    $rawPath = trim((string) $this->option('path'));
    $rawFile = trim((string) $this->option('file'));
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
    } else {
        $this->error('Missing --stream-id or --path option.');

        return self::INVALID;
    }

    if ($rawFile === '') {
        $this->line('No recording file provided; skipping attachment.');

        return self::SUCCESS;
    }

    $recordingsRoot = realpath(storage_path('app/public/recordings'));
    $realFile = realpath($rawFile);
    if ($recordingsRoot === false || $realFile === false || ! is_file($realFile)) {
        $this->line("Recording file not found or invalid: {$rawFile}");

        return self::SUCCESS;
    }

    if (strtolower(pathinfo($realFile, PATHINFO_EXTENSION)) !== 'mp4' || filesize($realFile) <= 0) {
        $this->line("Ignored non-MP4 or empty recording file: {$rawFile}");

        return self::SUCCESS;
    }

    $prefix = rtrim(str_replace('\\', '/', $recordingsRoot), '/').'/';
    $normalizedFile = str_replace('\\', '/', $realFile);
    $isInsideRoot = DIRECTORY_SEPARATOR === '\\'
        ? str_starts_with(strtolower($normalizedFile), strtolower($prefix))
        : str_starts_with($normalizedFile, $prefix);

    if (! $isInsideRoot) {
        $this->error('Recording file must reside inside storage/app/public/recordings.');

        return self::INVALID;
    }

    $relative = ltrim(substr($normalizedFile, strlen($prefix)), '/');
    if ($relative === '') {
        return self::SUCCESS;
    }
    $recordingUrl = '/storage/recordings/'.$relative;

    $attached = DB::transaction(function () use ($targetId, $recordingUrl): bool {
        $stream = Stream::query()->whereKey($targetId)->lockForUpdate()->first();
        if (! $stream) {
            return false;
        }

        $stream->update([
            'media_url' => $recordingUrl,
            'media_type' => 'video',
        ]);

        return true;
    });

    if (! $attached) {
        $this->line("Stream {$targetId} not found; skipped recording attachment.");

        return self::SUCCESS;
    }

    $this->info("Attached recording to stream {$targetId}: {$recordingUrl}");

    return self::SUCCESS;
})->purpose('Attach a completed MediaMTX MP4 recording to a stream as VOD media_url');
