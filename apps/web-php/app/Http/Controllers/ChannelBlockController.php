<?php

namespace App\Http\Controllers;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ChannelBlockController extends Controller
{
    /**
     * @var array<string, string>
     */
    public const DURATION_LABELS = [
        'permanent' => 'Vĩnh viễn',
        '1h' => '1 giờ',
        '1d' => '1 ngày',
        '7d' => '7 ngày',
        '30d' => '30 ngày',
    ];

    public function index(User $streamer): View
    {
        $this->authorizeChannelOwnerOrAdmin($streamer);
        $isAdmin = auth()->user()?->hasRole('admin') ?? false;
        $now = now();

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
            ->map(function (object $row): object {
                $row->created_at = $row->created_at ? Carbon::parse($row->created_at) : null;
                $row->expires_at = $row->expires_at ? Carbon::parse($row->expires_at) : null;

                return $row;
            });

        $durationOptions = self::DURATION_LABELS;

        return view('channels.blocked-users', compact('streamer', 'blockedUsers', 'isAdmin', 'durationOptions'));
    }

    public function store(Request $request, User $streamer): RedirectResponse
    {
        $this->authorizeChannelOwnerOrAdmin($streamer);
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255', 'exists:users,email'],
            'duration' => ['nullable', 'string', 'in:permanent,1h,1d,7d,30d'],
        ]);
        $blockedUser = User::query()->where('email', $validated['email'])->firstOrFail();

        if ($blockedUser->id === $streamer->id || $blockedUser->id === $request->user()->id || $blockedUser->hasRole('admin')) {
            throw ValidationException::withMessages([
                'email' => 'Không thể chặn chính mình, chủ kênh hoặc tài khoản quản trị hệ thống.',
            ]);
        }

        $durationKey = ($validated['duration'] ?? '') !== '' ? $validated['duration'] : 'permanent';
        $expiresAt = $this->resolveExpiresAt($durationKey);
        $actorId = $request->user()->id;

        DB::transaction(function () use ($streamer, $blockedUser, $actorId, $expiresAt): void {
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
        });

        $label = self::DURATION_LABELS[$durationKey] ?? 'Vĩnh viễn';

        return back()->with('status', "Đã chặn người dùng khỏi kênh ({$label}).");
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
            ->map(function (object $row): object {
                $row->created_at = $row->created_at ? Carbon::parse($row->created_at) : null;
                $row->expires_at = $row->expires_at ? Carbon::parse($row->expires_at) : null;

                return $row;
            });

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

    private function resolveExpiresAt(string $duration): ?Carbon
    {
        return match ($duration) {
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
            $user && ($user->hasRole('admin') || ($user->hasRole('streamer') && $user->id === $streamer->id)),
            403,
        );
        $this->authorize('manageBlocks', $streamer);
    }
}
