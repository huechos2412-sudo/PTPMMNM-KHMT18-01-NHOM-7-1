<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use App\Models\User;
use App\Services\ChatPushService;
use App\Support\ModerationThresholdLevel;
use App\Support\StreamViewerTracker;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class StreamController extends Controller
{
    public function index(Request $request): View
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'live' => ['nullable'],
            'status' => ['nullable', 'string', 'in:all,live,ended'],
            'category' => ['nullable', 'string', 'max:50'],
            'sort' => ['nullable', 'string', 'in:newest,comments,subscribers'],
        ]);
        $search = trim($validated['q'] ?? '');
        $pattern = '%'.mb_strtolower($search).'%';
        $statusFilter = $validated['status'] ?? ($request->boolean('live') ? 'live' : 'all');
        $category = trim((string) ($validated['category'] ?? ''));
        if (! in_array($category, Stream::categories(), true)) {
            $category = '';
        }
        $sort = $validated['sort'] ?? 'newest';

        $viewer = $request->user();
        $streamsQuery = Stream::query()
            ->publiclyDiscoverable()
            ->with(['owner' => fn ($owner) => $owner->select('id', 'name', 'avatar_path')->withCount('subscribers')])
            ->withCount(['comments as published_comments_count' => fn ($comments) => $comments->where('status', 'published')])
            ->when($viewer && ! $viewer->hasRole('admin'), fn ($query) => $query
                ->whereDoesntHave('owner.blockedUsers', fn ($blockedUsers) => $blockedUsers->whereKey($viewer->id)))
            ->when($statusFilter === 'live', fn ($query) => $query->actuallyLive())
            ->when($statusFilter === 'ended', fn ($query) => $query->where(function ($sub): void {
                $sub->where('status', 'ended')->orWhere('is_live', false);
            }))
            ->when($category !== '', fn ($query) => $query->where('category', $category))
            ->when($search !== '', fn ($query) => $query->where(function ($query) use ($pattern): void {
                $query->whereRaw('LOWER(title) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(description) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(category) LIKE ?', [$pattern])
                    ->orWhereHas('owner', fn ($owner) => $owner->whereRaw('LOWER(name) LIKE ?', [$pattern]));
            }))
            ->orderByRaw('CASE WHEN status = ? AND is_live = ? THEN 0 ELSE 1 END', ['live', true]);

        match ($sort) {
            'comments' => $streamsQuery->orderByDesc('published_comments_count')->orderByDesc('created_at'),
            'subscribers' => $streamsQuery->orderByDesc(
                DB::table('channel_subscriptions')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('channel_subscriptions.streamer_id', 'streams.owner_id'),
            )->orderByDesc('created_at'),
            default => $streamsQuery->orderByDesc('created_at'),
        };

        $streams = $streamsQuery->get();
        $liveIds = $streams
            ->filter(fn (Stream $stream): bool => $stream->isActuallyLive())
            ->pluck('id')
            ->all();
        $activeViewersByStream = StreamViewerTracker::countsFor($liveIds);
        $hasActiveFilters = $search !== '' || $statusFilter !== 'all' || $category !== '' || $sort !== 'newest';

        return view('streams.index', compact(
            'streams',
            'search',
            'statusFilter',
            'category',
            'sort',
            'activeViewersByStream',
            'hasActiveFilters',
        ));
    }

    public function show(Request $request, Stream $stream, ChatPushService $chatPush): View|Response
    {
        $user = $request->user();
        if ($stream->isBlockedFor($user)) {
            return response()->view('channels.blocked', ['streamer' => $stream->owner], 403);
        }
        abort_unless($stream->isVisibleTo($user), 404);

        $canModerate = $user?->can('moderateComments', $stream) ?? false;
        $canManageComments = $user?->can('manageComments', $stream) ?? false;
        $canInspectModeration = $user?->can('inspectModeration', $stream) ?? false;
        $pushSettings = $chatPush->clientSettings($stream, $user, $canInspectModeration);
        $channelOwner = $stream->owner;
        $channelOwner->loadCount('subscribers');
        $canSubscribe = $user !== null
            && $user->id !== $channelOwner->id
            && $user->can('subscribe', $channelOwner);
        $isSubscribed = $user?->subscriptions()->whereKey($channelOwner->id)->exists() ?? false;
        $visibleStatuses = $canInspectModeration
            ? ['published', 'pending_review', 'hidden']
            : ['published'];
        $cursorQuery = $stream->comments()->whereIn('status', $visibleStatuses);
        $cursor = (int) $cursorQuery->max('id');
        $moderationCursor = (int) ModerationLog::query()
            ->whereHas('comment', fn ($query) => $query->where('stream_id', $stream->id))
            ->max('id');

        $comments = $stream->comments()
            ->with('user:id,name,role,avatar_path')
            ->where('status', 'published')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->reverse()
            ->values();

        $moderationQueue = $canInspectModeration
            ? $stream->comments()
                ->with('user:id,name,role,avatar_path')
                ->whereIn('status', ['pending_review', 'hidden'])
                ->orderBy('created_at')
                ->limit(100)
                ->get()
            : collect();
        $moderationHistory = $canInspectModeration
            ? ModerationLog::query()
                ->with(['actor:id,name', 'comment:id,stream_id,body'])
                ->whereHas('comment', fn ($query) => $query->where('stream_id', $stream->id))
                ->orderByDesc('id')
                ->limit(100)
                ->get()
            : collect();

        $activeViewersCount = StreamViewerTracker::record($stream, $request);
        $publishedCommentsCount = $stream->comments()->where('status', 'published')->count();

        return view('streams.show', compact(
            'stream',
            'comments',
            'moderationQueue',
            'moderationHistory',
            'cursor',
            'moderationCursor',
            'canModerate',
            'canManageComments',
            'canInspectModeration',
            'canSubscribe',
            'isSubscribed',
            'pushSettings',
            'activeViewersCount',
            'publishedCommentsCount',
        ));
    }

    public function pushToken(Request $request, Stream $stream, ChatPushService $chatPush): JsonResponse|Response
    {
        if ($stream->isBlockedFor($request->user())) {
            return response()->json(['message' => 'Bạn đã bị chặn khỏi kênh này.'], 403);
        }
        abort_unless($stream->isVisibleTo($request->user()), 404);
        abort_unless($chatPush->enabled(), 503, 'Kênh realtime chưa được cấu hình.');

        $canInspectModeration = $request->user()?->can('inspectModeration', $stream) ?? false;

        return response()->json(
            $chatPush->clientSettings($stream, $request->user(), $canInspectModeration),
        );
    }

    public function updateThreshold(Request $request, Stream $stream): JsonResponse
    {
        $this->authorize('update', $stream);
        $validated = $request->validate([
            'threshold_level' => ['required', 'string', 'in:low,medium,high,strict'],
        ]);
        $threshold = ModerationThresholdLevel::thresholdFor($validated['threshold_level']);

        DB::transaction(function () use ($request, $stream, $threshold): void {
            $lockedStream = Stream::query()->lockForUpdate()->findOrFail($stream->id);
            $this->authorize('update', $lockedStream);
            $lockedStream->update(['spam_threshold' => $threshold]);
        });

        $stream->refresh();

        return response()->json([
            'ok' => true,
            'stream_id' => $stream->id,
            'threshold_level' => $validated['threshold_level'],
            'spam_threshold' => (float) $stream->spam_threshold,
        ]);
    }

    public function create(Request $request): View
    {
        $this->authorize('create', Stream::class);
        $activeStream = ! $request->user()->hasRole('admin')
            ? $request->user()->streams()->whereIn('status', ['draft', 'live'])->first()
            : null;

        return view('streams.form', [
            'stream' => new Stream,
            'activeStream' => $activeStream,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Stream::class);
        if ($request->has('go_live')) {
            $request->merge(['is_live' => '1']);
        }

        try {
            if (! $request->user()->hasRole('admin')) {
                $created = $this->createForOwner($request->user(), $request);
                if (! $created['created']) {
                    return $this->activeStreamRedirect($created['stream']);
                }
                $stream = $created['stream'];
            } else {
                $attributes = $this->validatedStream($request);
                $attributes['status'] = $attributes['is_live'] ? 'live' : 'draft';
                $stream = Stream::create([
                    ...$attributes,
                    'owner_id' => $request->user()->id,
                ]);
            }
        } catch (QueryException $exception) {
            Log::error('Stream creation database insert failed.', [
                'operation' => 'stream_store',
                'actor_id' => $request->user()->id,
                'actor_role' => $request->user()->role,
                'sql_state' => $exception->errorInfo[0] ?? (string) $exception->getCode(),
                'connection' => (new Stream)->getConnectionName() ?? config('database.default'),
            ]);

            return back()
                ->withInput()
                ->with('error', 'Không thể lưu livestream lúc này. Vui lòng thử lại sau.');
        }

        $status = $stream->is_live ? 'Phòng livestream đã bắt đầu phát.' : 'Đã lưu phòng ở trạng thái chờ phát.';

        return $stream->is_live
            ? redirect()->route('streams.show', $stream)->with('status', $status)
            : redirect()->route('streams.edit', $stream)->with('status', $status);
    }

    public function edit(Stream $stream): View
    {
        $this->authorize('update', $stream);

        return view('streams.form', compact('stream'));
    }

    public function update(
        Request $request,
        Stream $stream,
        ChatPushService $chatPush,
    ): JsonResponse|RedirectResponse {
        $this->authorize('update', $stream);
        abort_if(
            $stream->status === 'ended',
            409,
            'Phiên live đã kết thúc. Hãy tạo một phiên live mới.',
        );
        $previousStatus = $stream->status;
        $previousIsLive = (bool) $stream->is_live;
        if ($request->has('go_live')) {
            $request->merge(['is_live' => '1']);
        }
        if (! $request->user()->hasRole('admin')) {
            $existing = $this->updateForOwner($request->user(), $stream, $request);
            if ($existing instanceof Stream) {
                return $this->activeStreamRedirect($existing);
            }
        } else {
            $attributes = $this->validatedStream($request, $stream);
            $attributes['status'] = $attributes['is_live']
                ? 'live'
                : (in_array($stream->status, ['live', 'ended'], true) ? 'ended' : 'draft');
            $stream->update($attributes);
        }
        $stream->refresh();
        if ($stream->status !== $previousStatus || (bool) $stream->is_live !== $previousIsLive) {
            $chatPush->publishStreamStatus($stream);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'spam_threshold' => (float) $stream->spam_threshold,
                'moderation_profile' => $stream->moderation_profile,
                'audience_rating' => $stream->audience_rating,
                'link_policy' => $stream->link_policy,
            ]);
        }

        return redirect()->route('streams.show', $stream)
            ->with('status', 'Đã cập nhật phòng livestream.');
    }

    public function end(Stream $stream, ChatPushService $chatPush): RedirectResponse
    {
        $this->authorize('end', $stream);
        $previousStatus = $stream->status;
        $previousIsLive = (bool) $stream->is_live;

        DB::transaction(function () use ($stream): void {
            User::query()->whereKey($stream->owner_id)->lockForUpdate()->firstOrFail();
            $lockedStream = Stream::query()->lockForUpdate()->findOrFail($stream->id);
            if ($lockedStream->status !== 'ended' || $lockedStream->is_live) {
                $lockedStream->update(['is_live' => false, 'status' => 'ended']);
            }
        });
        $stream->refresh();
        if ($stream->status !== $previousStatus || (bool) $stream->is_live !== $previousIsLive) {
            $chatPush->publishStreamStatus($stream);
        }

        return redirect()->route('streams.show', $stream)
            ->with('status', 'Đã kết thúc livestream.');
    }

    /**
     * The owner-row lock serializes concurrent stream creation on PostgreSQL.
     *
     * @return array{stream: Stream, created: bool}
     */
    private function createForOwner(User $owner, Request $request): array
    {
        return DB::transaction(function () use ($owner, $request): array {
            User::query()->whereKey($owner->id)->lockForUpdate()->firstOrFail();
            $active = $owner->streams()
                ->whereIn('status', ['draft', 'live'])
                ->first();

            if ($active) {
                return ['stream' => $active, 'created' => false];
            }

            $attributes = $this->validatedStream($request);
            $attributes['status'] = $attributes['is_live'] ? 'live' : 'draft';

            return ['stream' => $owner->streams()->create($attributes), 'created' => true];
        });
    }

    private function updateForOwner(User $owner, Stream $stream, Request $request): ?Stream
    {
        return DB::transaction(function () use ($owner, $stream, $request): ?Stream {
            User::query()->whereKey($owner->id)->lockForUpdate()->firstOrFail();
            $lockedStream = Stream::query()->lockForUpdate()->findOrFail($stream->id);
            abort_if(
                $lockedStream->status === 'ended',
                409,
                'Phiên live đã kết thúc. Hãy tạo một phiên live mới.',
            );
            $attributes = $this->validatedStream($request, $lockedStream);
            $attributes['status'] = $attributes['is_live']
                ? 'live'
                : (in_array($lockedStream->status, ['live', 'ended'], true) ? 'ended' : 'draft');

            if (in_array($attributes['status'], ['draft', 'live'], true)) {
                $active = $owner->streams()
                    ->whereIn('status', ['draft', 'live'])
                    ->where('id', '<>', $lockedStream->id)
                    ->first();

                if ($active) {
                    return $active;
                }
            }

            $lockedStream->update($attributes);

            return null;
        });
    }

    private function activeStreamRedirect(Stream $stream): RedirectResponse
    {
        $target = $stream->status === 'live'
            ? route('streams.show', $stream)
            : route('streams.edit', $stream);

        return redirect($target)->with(
            'error',
            'Bạn đang có một livestream chưa kết thúc. Hãy kết thúc phòng hiện tại trước khi tạo live mới.',
        );
    }

    /**
     * @return array{title: string, description: ?string, stream_source_url: string, is_live: bool, spam_threshold: float, moderation_profile: string, audience_rating: string, link_policy: string}
     */
    private function validatedStream(Request $request, ?Stream $stream = null): array
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'category' => ['nullable', 'string', 'max:50'],
            'stream_source_url' => ['nullable', 'string', 'max:2048'],
            'media_type' => ['nullable', 'in:image,video'],
            'media_url' => ['nullable', 'string', 'max:2048'],
            'media_file' => ['nullable', 'file', 'max:51200'],
            'thumbnail' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'is_live' => ['sometimes', 'boolean'],
            'threshold_level' => ['nullable', 'string', 'in:low,medium,high,strict'],
            'spam_threshold' => ['nullable', 'numeric', 'between:0,1'],
            'moderation_profile' => ['sometimes', 'in:friendly,balanced,strict'],
            'audience_rating' => ['sometimes', 'in:all,teen,18+'],
            'link_policy' => ['sometimes', 'in:allow,review,block'],
            'subscriber_only_chat' => ['sometimes', 'boolean'],
        ]);

        $mediaType = $validated['media_type'] ?? $stream?->media_type ?? 'video';
        $mediaUrl = trim((string) ($validated['media_url'] ?? $validated['stream_source_url'] ?? ''));
        if ($request->hasFile('media_file')) {
            $mediaUrl = '/storage/'.$request->file('media_file')->store('live-media', 'public');
        }
        if ($mediaUrl === '') {
            $mediaUrl = $mediaType === 'image'
                ? '/images/live-placeholder.svg'
                : 'https://interactive-examples.mdn.mozilla.net/media/cc0-videos/flower.mp4';
        }

        $thumbnailPath = $stream?->thumbnail_path;
        if ($request->hasFile('thumbnail')) {
            $thumbnailPath = $request->file('thumbnail')->store('thumbnails', 'public');
        }

        return [
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'category' => $validated['category'] ?? null,
            'stream_source_url' => $mediaUrl,
            'media_type' => $mediaType,
            'media_url' => $mediaUrl,
            'thumbnail_path' => $thumbnailPath,
            'is_live' => (bool) ($validated['is_live'] ?? false),
            'spam_threshold' => isset($validated['threshold_level'])
                ? ModerationThresholdLevel::thresholdFor($validated['threshold_level'])
                : (float) ($validated['spam_threshold'] ?? $stream?->spam_threshold ?? 0.60),
            'moderation_profile' => $validated['moderation_profile'] ?? $stream?->moderation_profile ?? 'balanced',
            'audience_rating' => $validated['audience_rating'] ?? $stream?->audience_rating ?? 'all',
            'link_policy' => $validated['link_policy'] ?? $stream?->link_policy ?? 'allow',
            'subscriber_only_chat' => $request->has('subscriber_only_chat')
                ? $request->boolean('subscriber_only_chat')
                : (bool) ($stream?->subscriber_only_chat ?? false),
        ];
    }
}
