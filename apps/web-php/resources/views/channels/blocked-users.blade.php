@extends('layouts.app')

@section('title', 'Người dùng đã chặn · '.$streamer->name)

@section('content')
    <section class="blocked-users-page">
        <a class="back-link" href="{{ route('channels.show', $streamer) }}">← Quay lại kênh</a>
        <h1>Người dùng đã chặn</h1>
        <p class="muted">Người bị chặn không thể xem nội dung hoặc gửi bình luận trong kênh của bạn. Admin vẫn có quyền quản trị hệ thống.</p>

        <form class="block-user-form" id="block-user-form" method="POST" action="{{ route('channels.blocks.store', $streamer) }}">
            @csrf
            <label for="blocked-user-email">Email tài khoản cần chặn</label>
            <div>
                <input id="blocked-user-email" name="email" type="email" value="{{ old('email') }}" required maxlength="255">
                <button class="danger-button" type="submit">Chặn người dùng</button>
            </div>
        </form>

        <div class="blocked-user-list">
            @forelse ($blockedUsers as $blockedUser)
                <article class="blocked-user-row">
                    <div>
                        <strong>{{ $blockedUser->name }}</strong>
                        <p class="muted">Đã chặn {{ $blockedUser->pivot->created_at?->format('d/m/Y H:i') }}</p>
                    </div>
                    <form method="POST" action="{{ route('channels.blocks.destroy', [$streamer, $blockedUser]) }}">
                        @csrf
                        @method('DELETE')
                        <button class="small-button" type="submit">Bỏ chặn</button>
                    </form>
                </article>
            @empty
                <p class="empty-state">Chưa chặn người dùng nào.</p>
            @endforelse
        </div>
    </section>
@endsection
