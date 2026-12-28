<?php

namespace App\Support;

use App\Models\Stream;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class StreamViewerTracker
{
    private const TTL_SECONDS = 90;

    private const MAX_ENTRIES = 2000;

    /**
     * Record a viewer heartbeat for an active live stream and return current viewer count.
     */
    public static function record(Stream $stream, Request $request): int
    {
        if (! $stream->isActuallyLive()) {
            return 0;
        }

        $viewerKey = self::viewerKey($request);
        $cacheKey = self::cacheKey($stream->id);
        $now = now()->timestamp;

        try {
            $entries = Cache::get($cacheKey, []);
            if (! is_array($entries)) {
                $entries = [];
            }

            $entries = self::prune($entries, $now);
            $entries[$viewerKey] = $now;

            if (count($entries) > self::MAX_ENTRIES) {
                asort($entries);
                $entries = array_slice($entries, -self::MAX_ENTRIES, null, true);
            }

            Cache::put($cacheKey, $entries, now()->addSeconds(self::TTL_SECONDS * 2));

            return count($entries);
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Return the active viewer count for a stream without mutating presence.
     */
    public static function count(int $streamId): int
    {
        try {
            $entries = Cache::get(self::cacheKey($streamId), []);
            if (! is_array($entries)) {
                return 0;
            }

            return count(self::prune($entries, now()->timestamp));
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @param  array<int, int>  $streamIds
     * @return array<int, int>
     */
    public static function countsFor(array $streamIds): array
    {
        $counts = [];
        foreach ($streamIds as $id) {
            $counts[(int) $id] = self::count((int) $id);
        }

        return $counts;
    }

    /**
     * @param  array<string, int|float|string>  $entries
     * @return array<string, int>
     */
    private static function prune(array $entries, int $now): array
    {
        $cutoff = $now - self::TTL_SECONDS;
        $fresh = [];
        foreach ($entries as $key => $timestamp) {
            $ts = (int) $timestamp;
            if ($ts >= $cutoff) {
                $fresh[(string) $key] = $ts;
            }
        }

        return $fresh;
    }

    private static function viewerKey(Request $request): string
    {
        $user = $request->user();
        if ($user !== null) {
            return 'u:'.$user->getAuthIdentifier();
        }

        $sessionId = $request->hasSession() ? $request->session()->getId() : '';
        $fingerprint = $sessionId !== ''
            ? $sessionId
            : ((string) $request->ip().'|'.(string) $request->userAgent());

        return 'g:'.substr(hash('sha256', $fingerprint), 0, 20);
    }

    private static function cacheKey(int $streamId): string
    {
        return "stream_active_viewers:{$streamId}";
    }
}
