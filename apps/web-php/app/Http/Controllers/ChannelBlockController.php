<?php

namespace App\Http\Controllers;

use App\Models\Comment;
use App\Models\ModerationLog;
use App\Models\Stream;
use App\Models\User;
use App\Services\ChatPushService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ChannelBlockController extends Controller
{
    /**
     * @var array<string, string>
     */
    public const DURATION_LABELS = [
        '10m' => '10 phút',
        '30m' => '30 phút',
        '1h' => '1 giờ',
        '1d' => '1 ngày',
        '7d' => '7 ngày',
        '30d' => '30 ngày',
        'permanent' => 'Vĩnh viễn',
    ];

    public function index(Request $request, User $streamer): View
    {
        $this->authorizeChannelOwnerOrAdmin($streamer);
        $viewer = $request->user();
        $isAdmin = $viewer?->hasRole('admin') ?? false;
        $isOwner = $viewer?->id === $streamer->id;
        $canSeeRestricted = $isAdmin || $isOwner;
        $now = now();

        $streamer->loadCount('subscribers');
        $isLive = $streamer->streams()
            ->actuallyLive()
            ->when(! $canSeeRestricted, fn ($query) => $query->where('visibility', 'public'))
            ->exists();
        $totalStreamsCount = Stream::query()
            ->where('owner_id', $streamer->id)
            ->when(! $canSeeRestricted, fn ($query) => $query->publiclyDiscoverable())
            ->count();
        $isSubscribed = $viewer
            ? $viewer->subscriptions()->whereKey($streamer->id)->exists()
            : false;

        $blockedUsers = DB::table('channel_blocks')
            ->join('users as blocked_user', 'channel_blocks.blocked_user_id', '=', 'blocked_user.id')
            ->join('users as streamer_user', 'channel_blocks.streamer_id', '=', 'streamer_user.id')
            ->leftJoin('users as blocker_user', 'channel_blocks.blocked_by_user_id', '=', 'blocker_user.id')
            ->where('channel_blocks.streamer_id', $streamer->id)
            ->where(function ($query) use ($now): void {
                $query->whereNull('channel_blocks.expires_at')
                    ->orWhere('channel_blocks.expires_at', '>', $now);
            })
            ->orderBy('blocked_user.name')
            ->get([
                'channel_blocks.id as block_id',
                'channel_blocks.streamer_id',
                'channel_blocks.blocked_user_id',
                'channel_blocks.blocked_by_user_id',
                'channel_blocks.created_at',
                'channel_blocks.expires_at',
                'blocked_user.name',
                'blocked_user.email',
                'streamer_user.name as streamer_name',
                'blocker_user.name as blocker_name',
                'blocker_user.role as blocker_role',
            ])
            ->map(fn (object $row): object => $this->enrichBlockRow($row, $streamer->id, $now));

        $durationOptions = self::DURATION_LABELS;

        return view('channels.blocked-users', compact(
            'streamer',
            'blockedUsers',
            'isAdmin',
            'isOwner',
            'isLive',
            'totalStreamsCount',
            'isSubscribed',
            'durationOptions',
        ));
    }

    public function store(Request $request, User $streamer, ChatPushService $chatPush): JsonResponse|RedirectResponse
    {
        $this->authorizeChannelOwnerOrAdmin($streamer);
        $validated = $request->validate([
            'email' => ['nullable', 'required_without:blocked_user_id', 'email', 'max:255', 'exists:users,email'],
            'blocked_user_id' => ['nullable', 'required_without:email', 'integer', 'exists:users,id'],
            'duration' => ['nullable', 'string', Rule::in(array_keys(self::DURATION_LABELS))],
        ]);
        $blockedUser = ! empty($validated['blocked_user_id'])
            ? User::query()->findOrFail((int) $validated['blocked_user_id'])
            : User::query()->where('email', $validated['email'])->firstOrFail();

        if ($blockedUser->id === $streamer->id || $blockedUser->id === $request->user()->id || $blockedUser->hasRole('admin')) {
            throw ValidationException::withMessages([
                'email' => 'Không thể chặn chính mình, chủ kênh hoặc tài khoản quản trị hệ thống.',
            ]);
        }

        $durationKey = ($validated['duration'] ?? '') !== '' ? $validated['duration'] : 'permanent';
        $expiresAt = $this->resolveExpiresAt($durationKey);
        $actorId = $request->user()->id;

        $deletedComments = [];
        DB::transaction(function () use ($streamer, $blockedUser, $actorId, $expiresAt, &$deletedComments): void {
            $now = now();
            DB::table('channel_blocks')->updateOrInsert(
                [
                    'streamer_id' => $streamer->id,
                    'blocked_user_id' => $blockedUser->id,
                ],
                [
                    'blocked_by_user_id' => $actorId,
                    'expires_at' => $expiresAt,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
            DB::table('channel_subscriptions')
                ->where('streamer_id', $streamer->id)
                ->where('subscriber_id', $blockedUser->id)
                ->delete();

            $streamIds = Stream::query()
                ->where('owner_id', $streamer->id)
                ->pluck('id');

            if ($streamIds->isNotEmpty()) {
                $commentsToDelete = Comment::query()
                    ->with('stream')
                    ->whereIn('stream_id', $streamIds)
                    ->where('user_id', $blockedUser->id)
                    ->lockForUpdate()
                    ->get();

                $actorRole = User::query()->whereKey($actorId)->value('role') ?? 'streamer';
                foreach ($commentsToDelete as $comment) {
                    $oldStatus = $comment->status;
                    $comment->update([
                        'status' => 'hidden',
                        'moderation_source' => 'manual',
                    ]);

                    ModerationLog::create([
                        'comment_id' => $comment->id,
                        'actor_id' => $actorId,
                        'actor_role' => $actorRole,
                        'action' => 'manual_delete',
                        'old_status' => $oldStatus,
                        'new_status' => 'hidden',
                        'old_reason' => $comment->moderationLogs()->orderByDesc('id')->value('new_reason'),
                        'new_reason' => 'Tự động xóa bình luận khi chặn người dùng khỏi kênh.',
                    ]);

                    $comment->delete();
                    $deletedComments[] = [$comment->stream, $comment, $oldStatus];
                }
            }
        });

        foreach ($deletedComments as [$commentStream, $deletedComment, $oldStatus]) {
            if ($commentStream) {
                $chatPush->publishCommentChanged($commentStream, $deletedComment, 'comment.deleted', $oldStatus, true);
            }
        }

        $deletedCommentsCount = count($deletedComments);
        $label = self::DURATION_LABELS[$durationKey] ?? 'Vĩnh viễn';
        $liveStreams = Stream::query()
            ->where('owner_id', $streamer->id)
            ->where('is_live', true)
            ->get();
        foreach ($liveStreams as $liveStream) {
            $chatPush->publishUserBlocked(
                $liveStream,
                $blockedUser->id,
                'Bạn đã bị chặn bình luận trên kênh này.',
            );
        }

        $statusMessage = $deletedCommentsCount > 0
            ? "Đã chặn {$blockedUser->name} khỏi kênh ({$label}) và xóa {$deletedCommentsCount} bình luận."
            : "Đã chặn {$blockedUser->name} khỏi kênh ({$label}).";

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'blocked_user_id' => $blockedUser->id,
                'blocked_user_name' => $blockedUser->name,
                'duration' => $durationKey,
                'deleted_comments_count' => $deletedCommentsCount,
                'message' => $statusMessage,
            ]);
        }

        return back()->with('status', $statusMessage);
    }

    public function destroy(User $streamer, User $blockedUser): RedirectResponse
    {
        $this->authorizeChannelOwnerOrAdmin($streamer);

        DB::table('channel_blocks')
            ->where('streamer_id', $streamer->id)
            ->where('blocked_user_id', $blockedUser->id)
            ->delete();

        return back()->with('status', 'Đã bỏ chặn người dùng.');
    }

    public function adminIndex(Request $request): View
    {
        abort_unless($request->user()?->hasRole('admin'), 403);
        $now = now();

        $blocks = DB::table('channel_blocks')
            ->join('users as blocked_user', 'channel_blocks.blocked_user_id', '=', 'blocked_user.id')
            ->join('users as streamer_user', 'channel_blocks.streamer_id', '=', 'streamer_user.id')
            ->leftJoin('users as blocker_user', 'channel_blocks.blocked_by_user_id', '=', 'blocker_user.id')
            ->where(function ($query) use ($now): void {
                $query->whereNull('channel_blocks.expires_at')
                    ->orWhere('channel_blocks.expires_at', '>', $now);
            })
            ->orderByDesc('channel_blocks.created_at')
            ->get([
                'channel_blocks.id as block_id',
                'channel_blocks.streamer_id',
                'channel_blocks.blocked_user_id',
                'channel_blocks.blocked_by_user_id',
                'channel_blocks.created_at',
                'channel_blocks.expires_at',
                'blocked_user.name as blocked_name',
                'blocked_user.email as blocked_email',
                'blocked_user.role as blocked_role',
                'streamer_user.name as streamer_name',
                'blocker_user.name as blocker_name',
                'blocker_user.role as blocker_role',
            ])
            ->map(fn (object $row): object => $this->enrichBlockRow($row, (int) $row->streamer_id, $now));

        $streamers = User::query()
            ->where('role', 'streamer')
            ->orderBy('name')
            ->get(['id', 'name']);

        $durationOptions = self::DURATION_LABELS;

        return view('admin.blocked-users', compact('blocks', 'streamers', 'durationOptions'));
    }

    public function adminDestroy(Request $request, int $block): RedirectResponse
    {
        abort_unless($request->user()?->hasRole('admin'), 403);

        DB::table('channel_blocks')->where('id', $block)->delete();

        return back()->with('status', 'Đã bỏ chặn người dùng.');
    }

    private function enrichBlockRow(object $row, int $streamerId, Carbon $nowUtc): object
    {
        $displayTz = (string) config('app.display_timezone', 'Asia/Ho_Chi_Minh');
        $storageTz = (string) config('app.timezone', 'UTC');

        $createdUtc = $row->created_at ? Carbon::parse($row->created_at, $storageTz) : null;
        $expiresUtc = $row->expires_at ? Carbon::parse($row->expires_at, $storageTz) : null;

        $row->created_at = $createdUtc?->copy()->setTimezone($displayTz);
        $row->expires_at = $expiresUtc?->copy()->setTimezone($displayTz);
        $row->remaining_minutes = ($expiresUtc && $expiresUtc->gt($nowUtc))
            ? max(1, (int) ceil($nowUtc->diffInSeconds($expiresUtc, false) / 60))
            : null;

        if ($row->blocker_name) {
            $row->block_reason = $row->blocker_role === 'admin'
                ? 'Chặn thủ công bởi Admin'
                : 'Chặn thủ công bởi chủ kênh';
        } else {
            $autoReason = DB::table('moderation_logs')
                ->join('comments', 'moderation_logs.comment_id', '=', 'comments.id')
                ->join('streams', 'comments.stream_id', '=', 'streams.id')
                ->where('streams.owner_id', $streamerId)
                ->where('comments.user_id', $row->blocked_user_id)
                ->whereIn('moderation_logs.action', ['auto_ban_triggered', 'auto_block'])
                ->orderByDesc('moderation_logs.id')
                ->value('moderation_logs.new_reason');
            $row->block_reason = $autoReason ?: 'Tự động chặn bởi hệ thống / AI';
        }

        return $row;
    }

    private function resolveExpiresAt(string $duration): ?Carbon
    {
        return match ($duration) {
            '10m' => now()->addMinutes(10),
            '30m' => now()->addMinutes(30),
            '1h' => now()->addHour(),
            '1d' => now()->addDay(),
            '7d' => now()->addDays(7),
            '30d' => now()->addDays(30),
            default => null,
        };
    }

    private function authorizeChannelOwnerOrAdmin(User $streamer): void
    {
        $user = auth()->user();
        abort_unless(
            $user && ($user->hasRole('admin') || $user->id === $streamer->id),
            403,
        );
        $this->authorize('manageBlocks', $streamer);
    }
}
