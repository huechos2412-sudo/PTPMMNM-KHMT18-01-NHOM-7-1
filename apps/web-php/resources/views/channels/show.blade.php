@extends('layouts.app')

@section('title', $streamer->name.' · Kênh LiveGuard')

@section('content')
    <section class="channel-banner" aria-label="Ảnh bìa kênh"></section>
    <section class="channel-profile">
        <span class="channel-avatar channel-avatar-large" aria-hidden="true"
            style="background-color: {{ \App\Support\AvatarColor::for($streamer->id, $streamer->name) }}">{{ mb_strtoupper(mb_substr($streamer->name, 0, 1)) }}</span>
        <div class="channel-profile-copy">
            <h1>{{ $streamer->name }}</h1>
            <p>
                {{ number_format($streamer->subscribers_count) }} người đăng ký
                · {{ number_format($totalStreamsCount ?? $streams->total()) }} phòng
                · <span class="{{ $isLive ? 'stat-live-viewers' : '' }}">{{ $isLive ? 'Đang trực tiếp' : 'Chưa phát trực tiếp' }}</span>
            </p>
        </div>
        <div class="channel-profile-actions">
            @if ($isOwner)
                @can('create', \App\Models\Stream::class)
                    <a class="button" href="{{ route('streams.create') }}">Phát trực tiếp</a>
                @endcan
            @endif
            @can('manageBlocks', $streamer)
                <a class="button button-quiet" href="{{ route('channels.blocks.index', $streamer) }}">Người dùng đã chặn</a>
            @endcan
            @if (! $isOwner)
                @if (auth()->check())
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
            @endif
        </div>
    </section>

    <nav class="channel-tabs" aria-label="Nội dung kênh">
        <a href="{{ route('channels.show', ['streamer' => $streamer, 'tab' => 'home']) }}" @class(['active' => $tab === 'home'])>Trang chủ / Tất cả</a>
        <a href="{{ route('channels.show', ['streamer' => $streamer, 'tab' => 'live']) }}" @class(['active' => $tab === 'live'])>Trực tiếp</a>
        <a href="{{ route('channels.show', ['streamer' => $streamer, 'tab' => 'videos']) }}" @class(['active' => $tab === 'videos'])>Video</a>
        <a href="{{ route('channels.show', ['streamer' => $streamer, 'tab' => 'about']) }}" @class(['active' => $tab === 'about'])>Giới thiệu</a>
        @can('manageBlocks', $streamer)
            <a href="{{ route('channels.blocks.index', $streamer) }}">Người dùng bị chặn</a>
        @endcan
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
                    $isLiveStream = $stream->isActuallyLive();
                    $thumbnail = $stream->thumbnailUrl();
                    $fallbackThumb = $stream->fallbackThumbnailUrl();
                    $deleted = $stream->trashed();
                    $viewerCount = (int) ($activeViewersByStream[$stream->id] ?? 0);
                    $commentsCount = (int) ($stream->published_comments_count ?? 0);
                @endphp
                <article class="channel-content-card">
                    @if ($deleted)
                        <div class="channel-content-thumbnail"><img src="{{ $thumbnail }}" alt="{{ $stream->title }}" loading="lazy" onerror="this.onerror=null;this.src='{{ $fallbackThumb }}';"></div>
                    @else
                        <a class="channel-content-thumbnail" href="{{ route('streams.show', $stream) }}">
                            <img src="{{ $thumbnail }}" alt="{{ $stream->title }}" loading="lazy" onerror="this.onerror=null;this.src='{{ $fallbackThumb }}';">
                            <span class="thumb-play-overlay" aria-hidden="true">
                                <svg viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
                            </span>
                            @if ($isLiveStream && $viewerCount > 0)
                                <span class="youtube-viewers-chip">{{ number_format($viewerCount) }} đang xem</span>
                            @endif
                        </a>
                    @endif
                    <div class="channel-content-details">
                        <div class="channel-content-title">
                            @if ($deleted)
                                <strong>{{ $stream->title }}</strong>
                            @else
                                <a href="{{ route('streams.show', $stream) }}"><strong>{{ $stream->title }}</strong></a>
                            @endif
                            <span class="youtube-badge {{ $isLiveStream ? 'live' : 'offline' }}">
                                {{ $stream->statusBadgeText() }}
                            </span>
                        </div>
                        <p class="channel-content-stats">
                            @if ($isLiveStream && $viewerCount > 0)
                                <span class="stat-live-viewers">{{ number_format($viewerCount) }} đang xem</span> ·
                            @endif
                            {{ number_format($commentsCount) }} bình luận
                            @if ($stream->created_at) · {{ $stream->created_at->diffForHumans() }} @endif
                        </p>
                        <p>{{ $stream->description ?: 'Video của kênh' }}</p>
                        @if ($isOwner || $canManage || $isAdmin)
                            <div class="channel-content-actions">
                                @unless ($deleted)
                                    @if ($isOwner && in_array($stream->status, ['draft', 'live'], true))
                                        <a class="small-button" href="{{ route('streams.edit', $stream) }}">Quản lý phòng</a>
                                    @endif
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
