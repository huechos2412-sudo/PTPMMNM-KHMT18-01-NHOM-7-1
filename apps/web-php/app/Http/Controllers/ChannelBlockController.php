<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ChannelBlockController extends Controller
{
    public function index(User $streamer): View
    {
        $this->authorizeChannelOwner($streamer);

        $blockedUsers = $streamer->blockedUsers()->orderBy('name')->get();

        return view('channels.blocked-users', compact('streamer', 'blockedUsers'));
    }

    public function store(Request $request, User $streamer): RedirectResponse
    {
        $this->authorizeChannelOwner($streamer);
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255', 'exists:users,email'],
        ]);
        $blockedUser = User::query()->where('email', $validated['email'])->firstOrFail();

        if ($blockedUser->id === $streamer->id || $blockedUser->hasRole('admin')) {
            throw ValidationException::withMessages([
                'email' => 'Không thể chặn chính mình hoặc tài khoản quản trị hệ thống.',
            ]);
        }

        DB::transaction(function () use ($streamer, $blockedUser): void {
            DB::table('channel_blocks')->insertOrIgnore([
                'streamer_id' => $streamer->id,
                'blocked_user_id' => $blockedUser->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('channel_subscriptions')
                ->where('streamer_id', $streamer->id)
                ->where('subscriber_id', $blockedUser->id)
                ->delete();
        });

        return back()->with('status', 'Đã chặn người dùng khỏi kênh.');
    }

    public function destroy(User $streamer, User $blockedUser): RedirectResponse
    {
        $this->authorizeChannelOwner($streamer);

        DB::table('channel_blocks')
            ->where('streamer_id', $streamer->id)
            ->where('blocked_user_id', $blockedUser->id)
            ->delete();

        return back()->with('status', 'Đã bỏ chặn người dùng.');
    }

    private function authorizeChannelOwner(User $streamer): void
    {
        abort_unless(
            auth()->user()?->hasRole('streamer') && auth()->id() === $streamer->id,
            403,
        );
        $this->authorize('manageBlocks', $streamer);
    }
}
