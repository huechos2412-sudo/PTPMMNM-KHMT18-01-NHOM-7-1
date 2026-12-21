<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class StreamController extends Controller
{
    public function index(Request $request): View
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim($validated['q'] ?? '');
        $pattern = '%'.mb_strtolower($search).'%';

        $streams = Stream::query()
            ->with('owner:id,name')
            ->when($search !== '', fn ($query) => $query->where(function ($query) use ($pattern): void {
                $query->whereRaw('LOWER(title) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(description) LIKE ?', [$pattern])
                    ->orWhereHas('owner', fn ($owner) => $owner->whereRaw('LOWER(name) LIKE ?', [$pattern]));
            }))
            ->orderByDesc('is_live')
            ->orderByDesc('created_at')
            ->get();
        $commentResults = $search === ''
            ? collect()
            : Comment::query()
                ->with(['stream:id,title', 'user:id,name'])
                ->where('status', 'published')
                ->whereRaw('LOWER(body) LIKE ?', [$pattern])
                ->latest('id')
                ->limit(10)
                ->get();

        return view('streams.index', compact('streams', 'commentResults', 'search'));
    }

    public function show(Stream $stream): View
    {
        $user = auth()->user();
        $canModerate = $user?->hasRole('moderator', 'admin') ?? false;
        $canInspectModeration = $canModerate
            || ($user?->hasRole('streamer') && $stream->owner_id === $user->id);
        $visibleStatuses = $canInspectModeration
            ? ['published', 'pending_review', 'hidden']
            : ['published', 'pending_review'];
        $cursorQuery = $stream->comments()->whereIn('status', $visibleStatuses);
        if (! $canInspectModeration && auth()->check()) {
            $cursorQuery->where(fn ($query) => $query->where('status', 'published')
                ->orWhere(fn ($query) => $query->where('status', 'pending_review')->where('user_id', auth()->id())));
        } elseif (! auth()->check()) {
            $cursorQuery->where('status', 'published');
        }
        $cursor = (int) $cursorQuery->max('id');
        $moderationCursor = (int) ModerationLog::query()
            ->whereHas('comment', fn ($query) => $query->where('stream_id', $stream->id))
            ->max('id');

        $comments = $stream->comments()
            ->with('user:id,name,role')
            ->whereIn('status', $visibleStatuses)
            ->when(! $canInspectModeration, function ($query): void {
                $query->where(function ($query): void {
                    $query->where('status', 'published');
                    if (auth()->check()) {
                        $query->orWhere(fn ($query) => $query
                            ->where('status', 'pending_review')
                            ->where('user_id', auth()->id()));
                    }
                });
            })
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->reverse()
            ->values();

        $moderationQueue = $canInspectModeration
            ? $stream->comments()
                ->with('user:id,name,role')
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

        return view('streams.show', compact(
            'stream',
            'comments',
            'moderationQueue',
            'moderationHistory',
            'cursor',
            'moderationCursor',
            'canModerate',
            'canInspectModeration',
        ));
    }

    public function create(): View
    {
        $this->authorize('create', Stream::class);

        return view('streams.form', ['stream' => new Stream]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Stream::class);
        if ($request->has('go_live')) {
            $request->merge(['is_live' => '1']);
        }

        $stream = Stream::create([
            ...$this->validatedStream($request),
            'owner_id' => $request->user()->id,
        ]);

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

    public function update(Request $request, Stream $stream): JsonResponse|RedirectResponse
    {
        $this->authorize('update', $stream);
        if ($request->has('go_live')) {
            $request->merge(['is_live' => '1']);
        }
        $stream->update($this->validatedStream($request, $stream));

        if ($request->expectsJson()) {
            return response()->json([
                'spam_threshold' => (float) $stream->spam_threshold,
            ]);
        }

        return redirect()->route('streams.show', $stream)
            ->with('status', 'Đã cập nhật phòng livestream.');
    }

    public function end(Stream $stream): RedirectResponse
    {
        $this->authorize('end', $stream);

        if ($stream->is_live) {
            $stream->update(['is_live' => false]);
        }

        return redirect()->route('streams.show', $stream)
            ->with('status', 'Đã kết thúc livestream.');
    }

    /**
     * @return array{title: string, description: ?string, stream_source_url: string, is_live: bool, spam_threshold: float}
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
            'spam_threshold' => ['required', 'numeric', 'between:0,1'],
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
            'spam_threshold' => (float) $validated['spam_threshold'],
        ];
    }
}
