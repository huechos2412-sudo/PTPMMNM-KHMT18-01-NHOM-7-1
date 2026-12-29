@extends('layouts.app')

@section('title', 'Người dùng đã chặn · '.$streamer->name)

@section('content')
    @include('channels.partials.header', [
        'streamer' => $streamer,
        'activeTab' => 'blocks',
        'totalStreamsCount' => $totalStreamsCount,
        'isLive' => $isLive,
        'isOwner' => $isOwner,
        'isSubscribed' => $isSubscribed,
    ])

    <section class="channel-blocks-panel">
        <div class="channel-blocks-heading">
            <div>
                <h2>Người dùng đã chặn</h2>
                <p class="muted">Người bị chặn không thể xem nội dung hoặc gửi bình luận trong kênh này cho tới khi hết hạn hoặc được bỏ chặn. Admin vẫn có quyền quản trị hệ thống.</p>
            </div>
            @if ($isAdmin)
                <a class="small-button" href="{{ route('admin.blocks.index') }}">Tất cả lượt chặn (Admin) →</a>
            @endif
        </div>

        <form class="block-user-form" id="block-user-form" method="POST" action="{{ route('channels.blocks.store', $streamer) }}">
            @csrf
            <div class="block-form-grid">
                <label class="field" for="blocked-user-email">
                    <span>Email tài khoản cần chặn</span>
                    <input id="blocked-user-email" name="email" type="email" value="{{ old('email') }}" required maxlength="255" placeholder="user@example.com">
                </label>
                <label class="field" for="blocked-user-duration">
                    <span>Thời hạn chặn</span>
                    <select id="blocked-user-duration" name="duration">
                        @foreach ($durationOptions as $value => $label)
                            <option value="{{ $value }}" @selected(old('duration', 'permanent') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="danger-button" type="submit">Chặn người dùng</button>
            </div>
        </form>

        <div class="blocklist-table-wrap">
            @if ($blockedUsers->isNotEmpty())
                <table class="blocklist-table">
                    <thead>
                        <tr>
                            <th>Người dùng</th>
                            <th>Chặn bởi ai</th>
                            <th>Lý do</th>
                            <th>Thời điểm chặn</th>
                            <th>Thời hạn / Hết hạn</th>
                            <th>Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($blockedUsers as $blockedUser)
                            <tr>
                                <td>
                                    <strong>{{ $blockedUser->name }}</strong>
                                    <div class="muted">{{ $blockedUser->email }}</div>
                                </td>
                                <td>
                                    @if ($blockedUser->blocker_name)
                                        <span>{{ $blockedUser->blocker_name }}</span>
                                        <span class="block-role-badge {{ $blockedUser->blocker_role === 'admin' ? 'is-admin' : '' }}">
                                            {{ $blockedUser->blocker_role === 'admin' ? 'Admin' : 'Streamer' }}
                                        </span>
                                    @else
                                        <span class="block-role-badge is-system">Hệ thống / AI</span>
                                    @endif
                                </td>
                                <td>{{ $blockedUser->block_reason }}</td>
                                <td>{{ $blockedUser->created_at?->format('d/m/Y H:i') ?? '—' }}</td>
                                <td>
                                    @if ($blockedUser->expires_at)
                                        <span class="block-duration-badge is-temporary">
                                            Tạm chặn · Còn ~{{ $blockedUser->remaining_minutes ?? 1 }} phút
                                        </span>
                                        <div class="muted">Hết hạn {{ $blockedUser->expires_at->format('H:i d/m') }}</div>
                                    @else
                                        <span class="block-duration-badge is-permanent">Vĩnh viễn</span>
                                    @endif
                                </td>
                                <td>
                                    <form method="POST" action="{{ route('channels.blocks.destroy', [$streamer, $blockedUser->blocked_user_id]) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button class="small-button" type="submit">Mở chặn</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @else
                <p class="empty-state">Chưa chặn người dùng nào.</p>
            @endif
        </div>
    </section>
@endsection
