@extends('layouts.app')

@section('title', 'Quản lý danh sách chặn · Admin')

@section('content')
    <section class="blocked-users-page">
        <a class="back-link" href="{{ route('streams.index') }}">← Quay lại trang chủ</a>
        <h1>Danh sách người dùng đang bị chặn (Toàn hệ thống)</h1>
        <p class="muted">Hiển thị mọi lượt chặn đang còn hiệu lực từ Admin, các Streamer và AI tự động chặn. Quá thời hạn chặn, người dùng tự động không còn bị chặn.</p>

        <div class="blocklist-table-wrap">
            @if ($blocks->isNotEmpty())
                <table class="blocklist-table">
                    <thead>
                        <tr>
                            <th>Người bị chặn</th>
                            <th>Kênh</th>
                            <th>Chặn bởi ai</th>
                            <th>Lý do</th>
                            <th>Thời điểm chặn</th>
                            <th>Thời hạn / Hết hạn</th>
                            <th>Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($blocks as $block)
                            <tr>
                                <td>
                                    <strong>{{ $block->blocked_name }}</strong>
                                    <div class="muted">{{ $block->blocked_email }}</div>
                                </td>
                                <td>
                                    <a href="{{ route('channels.blocks.index', $block->streamer_id) }}">{{ $block->streamer_name }}</a>
                                </td>
                                <td>
                                    @if ($block->blocker_name)
                                        <span>{{ $block->blocker_name }}</span>
                                        <span class="block-role-badge {{ $block->blocker_role === 'admin' ? 'is-admin' : '' }}">
                                            {{ $block->blocker_role === 'admin' ? 'Admin' : 'Streamer' }}
                                        </span>
                                    @else
                                        <span class="block-role-badge is-system">Hệ thống / AI</span>
                                    @endif
                                </td>
                                <td>{{ $block->block_reason }}</td>
                                <td>{{ $block->created_at?->format('d/m/Y H:i') ?? '—' }}</td>
                                <td>
                                    @if ($block->expires_at)
                                        <span class="block-duration-badge is-temporary">
                                            Tạm chặn · Còn ~{{ $block->remaining_minutes ?? 1 }} phút
                                        </span>
                                        <div class="muted">Hết hạn {{ $block->expires_at->format('H:i d/m') }}</div>
                                    @else
                                        <span class="block-duration-badge is-permanent">Vĩnh viễn</span>
                                    @endif
                                </td>
                                <td>
                                    <form method="POST" action="{{ route('admin.blocks.destroy', $block->block_id) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button class="small-button" type="submit">Bỏ chặn</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @else
                <p class="empty-state">Hiện không có người dùng nào đang bị chặn.</p>
            @endif
        </div>
    </section>
@endsection
