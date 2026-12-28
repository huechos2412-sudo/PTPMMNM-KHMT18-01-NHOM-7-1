<?php

namespace App\Http\Controllers;

use App\Models\Stream;
use App\Models\User;
use App\Support\StreamViewerTracker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ChannelController extends Controller
{
    public function show(Request $request, User $streamer): View|Response
    {
        $viewer = $request->user();
        $isAdmin = $viewer?->hasRole('admin') ?? false;
        $isOwner = $viewer?->id === $streamer->id;
        if (! $isAdmin && $viewer && $streamer->blockedUsers()->whereKey($viewer->id)->exists()) {
            return response()->view('channels.blocked', compact('streamer'), 403);
        }

        $canManage = $isOwner && ($viewer?->hasRole('streamer') ?? false);
        $canSeeRestricted = $isAdmin || $isOwner;
        $tab = $request->query('tab', 'home');
        if (! in_array($tab, ['home', 'live', 'videos', 'about'], true)) {
            $tab = 'home';
        }

        $streamQuery = Stream::query()
            ->where('owner_id', $streamer->id)
            ->when($canSeeRestricted, fn ($query) => $query->withTrashed())
            ->when(! $canSeeRestricted, fn ($query) => $query->publiclyDiscoverable());

        if ($tab === 'live') {
            $streamQuery->whereIn('status', ['live', 'ended']);
        } elseif ($tab === 'videos') {
            $streamQuery->where('media_type', 'video')->where('status', 'ended');
        } elseif ($tab === 'home' && ! $canSeeRestricted) {
            $streamQuery->limit(12);
        } elseif ($tab === 'about') {
            $streamQuery->whereRaw('1 = 0');
        }

        $streams = $streamQuery
            ->withCount(['comments as published_comments_count' => fn ($comments) => $comments->where('status', 'published')])
            ->orderByRaw('CASE WHEN status = ? AND is_live = ? THEN 0 ELSE 1 END', ['live', true])
            ->orderByDesc('created_at')
            ->paginate(12)
            ->withQueryString();

        $streamer->loadCount('subscribers');
        $isLive = $streamer->streams()
            ->actuallyLive()
            ->when(! $canSeeRestricted, fn ($query) => $query->where('visibility', 'public'))
            ->exists();
        $liveIds = $streams->getCollection()
            ->filter(fn (Stream $stream): bool => $stream->isActuallyLive())
            ->pluck('id')
            ->all();
        $activeViewersByStream = StreamViewerTracker::countsFor($liveIds);
        $totalStreamsCount = Stream::query()
            ->where('owner_id', $streamer->id)
            ->when(! $canSeeRestricted, fn ($query) => $query->publiclyDiscoverable())
            ->count();
        $isSubscribed = $viewer
            ? $viewer->subscriptions()->whereKey($streamer->id)->exists()
            : false;
        $blockedUsers = $canManage
            ? $streamer->blockedUsers()->orderBy('name')->get()
            : collect();

        return view('channels.show', compact(
            'streamer',
            'streams',
            'tab',
            'isSubscribed',
            'isOwner',
            'canManage',
            'isAdmin',
            'blockedUsers',
            'isLive',
            'activeViewersByStream',
            'totalStreamsCount',
        ));
    }

    public function subscribe(Request $request, User $streamer): RedirectResponse
    {
        $this->authorize('subscribe', $streamer);

        DB::table('channel_subscriptions')->insertOrIgnore([
            'subscriber_id' => $request->user()->id,
            'streamer_id' => $streamer->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return back()->with('status', 'Đã đăng ký kênh.');
    }

    public function unsubscribe(Request $request, User $streamer): RedirectResponse
    {
        $this->authorize('subscribe', $streamer);

        $request->user()->subscriptions()->detach($streamer->id);

        return back()->with('status', 'Đã hủy đăng ký kênh.');
    }
}
