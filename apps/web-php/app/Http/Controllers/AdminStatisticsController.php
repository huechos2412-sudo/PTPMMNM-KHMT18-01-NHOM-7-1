<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminStatisticsController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($request->user()->hasRole('admin'), 403);

        $statusCounts = Comment::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $sourceCounts = Comment::query()
            ->select('moderation_source', DB::raw('COUNT(*) as total'))
            ->groupBy('moderation_source')
            ->pluck('total', 'moderation_source');

        $streams = Stream::query()
            ->withCount('comments')
            ->withCount([
                'comments as pending_comments_count' => fn ($query) => $query->where('status', 'pending_review'),
                'comments as published_comments_count' => fn ($query) => $query->where('status', 'published'),
                'comments as hidden_comments_count' => fn ($query) => $query->where('status', 'hidden'),
            ])
            ->orderByDesc('comments_count')
            ->get();

        return view('admin.statistics', [
            'totalComments' => Comment::count(),
            'statusCounts' => $statusCounts,
            'sourceCounts' => $sourceCounts,
            'streams' => $streams,
            'recentLogs' => ModerationLog::query()
                ->with(['comment:id,stream_id,body', 'comment.stream:id,title', 'actor:id,name'])
                ->latest('created_at')
                ->orderByDesc('id')
                ->limit(20)
                ->get(),
            'userReports' => ModerationLog::query()
                ->with(['comment:id,stream_id,body,user_id', 'comment.stream:id,title', 'comment.user:id,name', 'actor:id,name'])
                ->where('action', 'user_report')
                ->orderByDesc('id')
                ->limit(30)
                ->get(),
        ]);
    }
}
