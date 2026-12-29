<?php

namespace App\Http\Controllers;

use App\Models\ContentActionLog;
use App\Models\Stream;
use App\Services\ChatPushService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class StreamContentController extends Controller
{
    public function hide(Stream $stream): RedirectResponse
    {
        $this->authorize('hide', $stream);

        DB::transaction(function () use ($stream): void {
            $lockedStream = Stream::query()->lockForUpdate()->findOrFail($stream->id);
            if ($lockedStream->visibility === 'hidden') {
                return;
            }

            $lockedStream->update(['visibility' => 'hidden']);
            $this->writeAudit($lockedStream, 'hide');
        });

        return back()->with('status', 'Nội dung đã được ẩn khỏi kênh công khai.');
    }

    public function restore(Stream $stream): RedirectResponse
    {
        $this->authorize('hide', $stream);

        DB::transaction(function () use ($stream): void {
            $lockedStream = Stream::query()->lockForUpdate()->findOrFail($stream->id);
            if ($lockedStream->visibility === 'public') {
                return;
            }

            $lockedStream->update(['visibility' => 'public']);
            $this->writeAudit($lockedStream, 'unhide');
        });

        return back()->with('status', 'Nội dung đã được hiển thị công khai.');
    }

    public function destroy(Stream $stream, ChatPushService $chatPush): RedirectResponse
    {
        $this->authorize('delete', $stream);

        $endedStream = DB::transaction(function () use ($stream): ?Stream {
            $lockedStream = Stream::query()->lockForUpdate()->findOrFail($stream->id);
            $wasLive = $lockedStream->status === 'live' || (bool) $lockedStream->is_live;
            $lockedStream->update(['is_live' => false, 'status' => 'ended']);
            $this->writeAudit($lockedStream, 'delete');
            $lockedStream->delete();

            return $wasLive ? $lockedStream : null;
        });

        if ($endedStream !== null) {
            $chatPush->publishStreamStatus($endedStream);
        }

        return redirect()->route('channels.show', $stream->owner_id)
            ->with('status', 'Đã xóa video/livestream khỏi kênh.');
    }

    private function writeAudit(Stream $stream, string $action): void
    {
        ContentActionLog::create([
            'actor_id' => auth()->id(),
            'actor_role' => auth()->user()->role,
            'target_type' => 'stream',
            'target_id' => $stream->id,
            'action' => $action,
        ]);
    }
}
