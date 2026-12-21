<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use App\Models\Stream;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ModerationQueueController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->hasRole('moderator'), 403);

        $toRules = ['nullable', 'date'];
        if ($request->filled('from')) {
            $toRules[] = 'after_or_equal:from';
        }

        $filters = $request->validate([
            'stream_id' => ['required', 'integer', 'exists:streams,id'],
            'status' => ['nullable', 'in:pending_review,hidden'],
            'from' => ['nullable', 'date'],
            'to' => $toRules,
        ]);
        $stream = Stream::query()->findOrFail($filters['stream_id']);
        abort_unless(! $stream->isBlockedFor($request->user()), 403);
        $this->authorize('inspectModeration', $stream);

        $comments = Comment::query()
            ->with(['stream:id,title', 'user:id,name', 'moderationLogs' => fn ($query) => $query
                ->with('actor:id,name')
                ->orderByDesc('id')])
            ->where('stream_id', $stream->id)
            ->whereIn('status', ['pending_review', 'hidden'])
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('created_at', '<=', $to))
            ->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString();

        return view('moderation.index', [
            'comments' => $comments,
            'streams' => Stream::query()
                ->whereDoesntHave('owner.blockedUsers', fn ($query) => $query->whereKey($request->user()->id))
                ->orderBy('title')
                ->get(['id', 'title']),
            'filters' => $filters,
            'selectedStream' => $stream,
        ]);
    }
}
