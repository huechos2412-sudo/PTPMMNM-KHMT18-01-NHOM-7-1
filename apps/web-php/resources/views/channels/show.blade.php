@extends('layouts.app')

@section('title', $streamer->name.' · Kênh LiveGuard')

@section('content')
    <section class="channel-banner" aria-label="Ảnh bìa kênh"></section>
    <section class="channel-profile">
        <span class="channel-avatar channel-avatar-large" aria-hidden="true">{{ mb_strtoupper(mb_substr($streamer->name, 0, 1)) }}</span>
        <div class="channel-profile-copy">
            <h1>{{ $streamer->name }}</h1>
            <p>{{ number_format($streamer->subscribers_count) }} người đăng ký · {{ $isLive ? 'Đang trực tiếp' : 'Chưa phát trực tiếp' }}</p>
        </div>
        <div class="channel-profile-actions">
            @if ($canManage || $isAdmin)
                <a class="button button-quiet" href="{{ route('channels.blocks.index', $streamer) }}">Người dùng đã chặn</a>
            @elseif (auth()->check())
                @if ($isSubscribed)
                    <form method="POST" action="{{ route('channels.unsubscribe', $streamer) }}">
                        @csrf
                        @method('DELETE')
                        <button class="small-button" type="submit">Đã đăng ký</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('channels.subscribe', $streamer) }}">
                        @csrf
                        <button class="button" type="submit">Đăng ký</button>
                    </form>
                @endif
            @else
                <a class="button" href="{{ route('login') }}">Đăng ký</a>
            @endif
        </div>
    </section>

    <nav class="channel-tabs" aria-label="Nội dung kênh">
        <a href="{{ route('channels.show', ['streamer' => $streamer, 'tab' => 'home']) }}" @class(['active' => $tab === 'home'])>Trang chủ / Tất cả</a>
        <a href="{{ route('channels.show', ['streamer' => $streamer, 'tab' => 'live']) }}" @class(['active' => $tab === 'live'])>Trực tiếp</a>
        <a href="{{ route('channels.show', ['streamer' => $streamer, 'tab' => 'videos']) }}" @class(['active' => $tab === 'videos'])>Video</a>
        <a href="{{ route('channels.show', ['streamer' => $streamer, 'tab' => 'about']) }}" @class(['active' => $tab === 'about'])>Giới thiệu</a>
    </nav>

    @if ($canManage)
        <section class="channel-block-form">
            <p>Quản lý nội dung của kênh. Khi xóa, nội dung được xóa mềm và ghi audit log.</p>
        </section>
    @endif

    @if ($tab === 'about')
        <section class="channel-about">
            <h2>Giới thiệu</h2>
            <p>Kênh LiveGuard của {{ $streamer->name }}.</p>
            <p>Tham gia ngày {{ $streamer->created_at->format('d/m/Y') }} · {{ number_format($streamer->subscribers_count) }} người đăng ký.</p>
        </section>
    @elseif ($streams->isNotEmpty())
        <section class="channel-video-grid" aria-label="Video và livestream của kênh">
            @foreach ($streams as $stream)
                @php
                    $thumbnail = $stream->thumbnail_path
                        ? (str_starts_with($stream->thumbnail_path, 'http') ? $stream->thumbnail_path : asset('storage/'.$stream->thumbnail_path))
                        : asset('images/live-placeholder.svg');
                    $deleted = $stream->trashed();
                @endphp
                <article class="channel-content-card">
                    @if ($deleted)
                        <div class="channel-content-thumbnail"><img src="{{ $thumbnail }}" alt="" loading="lazy"></div>
                    @else
                        <a class="channel-content-thumbnail" href="{{ route('streams.show', $stream) }}">
                            <img src="{{ $thumbnail }}" alt="" loading="lazy">
                        </a>
                    @endif
                    <div class="channel-content-details">
                        <div class="channel-content-title">
                            @if ($deleted)
                                <strong>{{ $stream->title }}</strong>
                            @else
                                <a href="{{ route('streams.show', $stream) }}"><strong>{{ $stream->title }}</strong></a>
                            @endif
                            <span class="youtube-badge {{ $stream->is_live ? 'live' : 'offline' }}">
                                {{ $deleted ? 'ĐÃ XÓA' : ($stream->visibility === 'hidden' ? 'ĐÃ ẨN' : ($stream->is_live ? 'TRỰC TIẾP' : 'OFFLINE')) }}
                            </span>
                        </div>
                        <p>{{ $stream->description ?: 'Video của kênh' }}</p>
                        @if ($canManage || $isAdmin)
                            <div class="channel-content-actions">
                                @unless ($deleted)
                                    @can('hide', $stream)
                                        @if ($stream->visibility === 'hidden')
                                            <form method="POST" action="{{ route('streams.publish', $stream) }}">
                                                @csrf
                                                @method('PATCH')
                                                <button class="small-button" type="submit">Hiện lại</button>
                                            </form>
                                        @else
                                            <form method="POST" action="{{ route('streams.hide', $stream) }}">
                                                @csrf
                                                @method('PATCH')
                                                <button class="small-button" type="submit">Ẩn</button>
                                            </form>
                                        @endif
                                    @endcan
                                    @can('delete', $stream)
                                        <form method="POST" action="{{ route('streams.destroy', $stream) }}" onsubmit="return confirm('Bạn có chắc muốn xóa nội dung này?')">
                                            @csrf
                                            @method('DELETE')
                                            <button class="danger-button" type="submit">Xóa</button>
                                        </form>
                                    @endcan
                                @endunless
                            </div>
                        @endif
                    </div>
                </article>
            @endforeach
        </section>
        {{ $streams->links() }}
    @else
        <p class="empty-state">Kênh chưa có nội dung trong mục này.</p>
    @endif
@endsection
