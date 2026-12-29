@extends('layouts.app')

@section('title', $streamer->name.' · Kênh LiveGuard')

@section('content')
    @include('channels.partials.header', [
        'streamer' => $streamer,
        'activeTab' => $tab,
        'totalStreamsCount' => $totalStreamsCount ?? $streams->total(),
        'isLive' => $isLive,
        'isOwner' => $isOwner,
        'isSubscribed' => $isSubscribed,
    ])

    @if ($tab === 'about')
        <section class="channel-about">
            <div class="channel-about-header">
                <h2>Giới thiệu</h2>
                @if ($isOwner)
                    <a class="small-button" href="{{ route('profile.edit') }}">Chỉnh sửa giới thiệu</a>
                @endif
            </div>
            @if (filled($streamer->bio))
                <p class="channel-about-bio">{{ $streamer->bio }}</p>
            @else
                <p>Kênh LiveGuard của {{ $streamer->name }}.</p>
            @endif
            <p class="muted">Tham gia ngày {{ $streamer->created_at->format('d/m/Y') }} · {{ number_format($streamer->subscribers_count) }} người đăng ký.</p>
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
                                        @php
                                            $deleteConfirmMessage = $isLiveStream
                                                ? 'Phiên livestream này đang phát trực tiếp. Xóa sẽ kết thúc và gỡ video khỏi kênh. Bạn có chắc muốn xóa?'
                                                : 'Bạn có chắc muốn xóa video/livestream này khỏi kênh?';
                                        @endphp
                                        <form method="POST" action="{{ route('streams.destroy', $stream) }}" onsubmit="return confirm('{{ $deleteConfirmMessage }}')">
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
