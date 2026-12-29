@extends('layouts.app')

@section('title', $stream->title.' · LiveGuard')
@section('body_class', 'is-watch-page')

@section('content')
    @php
        $isLiveNow = $stream->isActuallyLive();
        $isEnded = ! $isLiveNow;
        $liveSourceUrl = $stream->stream_source_url ?: $stream->media_url;
        $liveSourcePath = strtolower(parse_url($liveSourceUrl ?? '', PHP_URL_PATH) ?? '');
        $sourceUrl = (! $isEnded && str_ends_with($liveSourcePath, '.m3u8'))
            ? $liveSourceUrl
            : ($stream->media_url ?: $stream->stream_source_url);
        $sourcePath = parse_url($sourceUrl ?? '', PHP_URL_PATH) ?? '';
        $isImage = ($stream->media_type ?? 'video') === 'image';
        $isHls = ! $isImage && $sourceUrl !== '' && str_ends_with(strtolower($sourcePath), '.m3u8');
        $isLiveHls = $isHls && ! $isEnded;
        $displaySource = str_starts_with($sourceUrl ?? '', '/') ? asset(ltrim($sourceUrl, '/')) : $sourceUrl;
        $isLocalStorageRecording = str_starts_with($sourcePath, '/storage/recordings/')
            && ! str_contains($sourcePath, '..');
        $recordingDiskPath = $isLocalStorageRecording
            ? storage_path('app/public/'.ltrim(substr($sourcePath, strlen('/storage/')), '/'))
            : null;
        $recordingExists = ! $isLocalStorageRecording
            || ($recordingDiskPath !== null && is_file($recordingDiskPath) && filesize($recordingDiskPath) > 0);
        $hasVodVideo = ! $isImage && ! empty($sourceUrl) && ! $isHls && $recordingExists;
        $isRecordedReplay = $isEnded && $hasVodVideo && $isLocalStorageRecording;
        $sourceTypeLabel = match (true) {
            $isLiveHls => 'HLS',
            $isRecordedReplay => 'Bản ghi (MP4)',
            $isEnded && ! $hasVodVideo && ! $isImage => 'Không có bản ghi',
            $isImage => 'Ảnh',
            default => 'Video mẫu',
        };
        $hasCustomThumbnail = ! empty($stream->thumbnail_path);
        $fallbackThumbUrl = $stream->fallbackThumbnailUrl();
        $posterUrl = $hasCustomThumbnail
            ? $stream->thumbnailUrl()
            : $fallbackThumbUrl;
        $videoPosterAttr = $hasCustomThumbnail ? $posterUrl : null;
        $thresholdLevel = \App\Support\ModerationThresholdLevel::fromThreshold((float) $stream->spam_threshold);
        $statusLabels = [
            'published' => 'Đã duyệt',
            'pending_review' => 'Chờ duyệt',
            'hidden' => 'Đã ẩn',
        ];
        $commentsJsPath = public_path('js/comments.js');
        $chatEngagementJsPath = public_path('js/chat-engagement.js');
        $ytPlayerJsPath = public_path('js/yt-player.js');
        $commentsJsVersion = file_exists($commentsJsPath) ? filemtime($commentsJsPath) : null;
        $chatEngagementJsVersion = file_exists($chatEngagementJsPath) ? filemtime($chatEngagementJsPath) : null;
        $ytPlayerJsVersion = file_exists($ytPlayerJsPath) ? filemtime($ytPlayerJsPath) : null;
        $viewer = auth()->user();
        $canBlockUsers = $viewer?->can('manageBlocks', $stream->owner) ?? false;
        $showSubscriberNotice = ! $viewer
            || (! $viewer->hasRole('admin')
                && $viewer->id !== $stream->owner_id
                && ! $isSubscribed);
    @endphp

    <a class="back-link" href="{{ route('streams.index') }}">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
        <span>Tất cả phòng</span>
    </a>
    <div class="stream-layout" id="stream-app"
        data-poll-url="{{ route('streams.comments.poll', $stream) }}"
        data-store-url="{{ route('streams.comments.store', $stream) }}"
        data-after-id="{{ $cursor }}"
        data-moderation-cursor="{{ $moderationCursor }}"
        data-can-moderate="{{ $canModerate ? 'true' : 'false' }}"
        data-can-manage-comments="{{ $canManageComments ? 'true' : 'false' }}"
        data-can-inspect="{{ $canInspectModeration ? 'true' : 'false' }}"
        data-can-block-users="{{ $canBlockUsers ? 'true' : 'false' }}"
        data-current-user-id="{{ auth()->id() }}"
        data-current-user-name="{{ auth()->user()?->name }}"
        data-block-users-url="{{ $canBlockUsers ? route('channels.blocks.index', $stream->owner) : '' }}"
        data-block-store-url="{{ $canBlockUsers ? route('channels.blocks.store', $stream->owner) : '' }}"
        data-report-base="{{ url('/streams/'.$stream->id.'/comments') }}"
        data-streamer-id="{{ $stream->owner_id }}"
        data-stream-id="{{ $stream->id }}"
        data-moderation-base="{{ url('/moderation/comments') }}"
        data-push-url="{{ $pushSettings['url'] }}"
        data-push-token="{{ $pushSettings['token'] }}"
        data-push-token-url="{{ route('streams.comments.push-token', $stream) }}">
        <div class="watch-column">
            <section class="watch-player" aria-label="Trình phát livestream">
                @if ($isImage)
                    <img class="image-player" src="{{ $displaySource ?: $fallbackThumbUrl }}" alt="{{ $stream->title }}"
                        onerror="this.onerror=null;this.src='{{ $fallbackThumbUrl }}';">
                @elseif ($isLiveHls || $hasVodVideo)
                    <div class="yt-player {{ $isLiveHls ? 'is-live-stream' : 'is-vod' }} is-paused is-controls-visible"
                        data-yt-player
                        data-is-live="{{ $isLiveHls ? '1' : '0' }}"
                        data-has-poster="{{ $hasCustomThumbnail ? '1' : '0' }}"
                        tabindex="0"
                        role="region"
                        aria-label="Trình phát video: {{ $stream->title }}">
                        @if ($isLiveHls)
                            <video class="video-player" controls playsinline preload="metadata"
                                @if ($videoPosterAttr) poster="{{ $videoPosterAttr }}" @endif
                                data-hls-url="{{ $sourceUrl }}"
                                data-stream-live="1"
                                data-fallback-url="{{ $posterUrl }}">
                                Trình phát không hỗ trợ video.
                            </video>
                        @else
                            <video class="video-player" controls playsinline preload="metadata"
                                @if ($videoPosterAttr) poster="{{ $videoPosterAttr }}" @endif>
                                <source src="{{ $displaySource }}" type="video/mp4">
                                Trình phát không hỗ trợ video.
                            </video>
                        @endif

                        <div class="yt-player-backdrop" aria-hidden="true"></div>
                        <div class="yt-top-bar">
                            <span class="yt-top-title">{{ $stream->title }}</span>
                            @if ($isLiveHls)
                                <button class="live-edge-button is-at-live" type="button" data-live-edge-button data-at-live="true" aria-label="Đang xem trực tiếp">
                                    <span class="live-edge-dot" aria-hidden="true"></span>
                                    <span data-live-edge-label>Trực tiếp</span>
                                </button>
                            @endif
                        </div>

                        @if ($isLiveHls)
                            <p class="player-status is-connecting" data-player-status role="status" aria-live="polite">Đang kết nối luồng HLS…</p>
                            <button class="unmute-button" type="button" data-unmute-button hidden aria-label="Bật âm thanh">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M11 5L6 9H2v6h4l5 4V5z"/><path d="M23 9l-6 6M17 9l6 6"/></svg>
                                <span>Bật tiếng</span>
                            </button>
                        @endif

                        <div class="yt-spinner" data-yt-spinner hidden aria-hidden="true"></div>
                        <div class="yt-flash" data-yt-flash hidden aria-hidden="true"></div>
                        <div class="yt-error-overlay" data-yt-error hidden role="alert">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v4m0 4h.01"/></svg>
                            <p data-yt-error-text>Không thể phát video này.</p>
                        </div>

                        <button class="yt-big-play" type="button" data-yt-big-play aria-label="Phát video">
                            <svg viewBox="0 0 68 48" aria-hidden="true">
                                <path class="yt-big-play-bg" d="M66.52 7.74c-.78-2.93-2.49-5.41-5.42-6.19C55.79.13 34 0 34 0S12.21.13 6.9 1.55c-2.93.78-4.63 3.26-5.42 6.19C.06 13.05 0 24 0 24s.06 10.95 1.48 16.26c.78 2.93 2.49 5.41 5.42 6.19C12.21 47.87 34 48 34 48s21.79-.13 27.1-1.55c2.93-.78 4.64-3.26 5.42-6.19C67.94 34.95 68 24 68 24s-.06-10.95-1.48-16.26z"/>
                                <path class="yt-big-play-icon" d="M45 24L27 14v20"/>
                            </svg>
                        </button>

                        <div class="yt-controls" data-yt-controls>
                            <div class="yt-progress-wrap" data-yt-progress role="slider" tabindex="0"
                                aria-label="Thanh tiến trình video" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-valuetext="0:00">
                                <div class="yt-progress-tooltip" data-yt-tooltip hidden>0:00</div>
                                <div class="yt-progress-track">
                                    <div class="yt-progress-buffer" data-yt-buffer></div>
                                    <div class="yt-progress-hover" data-yt-hover></div>
                                    <div class="yt-progress-played" data-yt-played>
                                        <span class="yt-progress-thumb" aria-hidden="true"></span>
                                    </div>
                                </div>
                            </div>

                            <div class="yt-controls-row">
                                <div class="yt-controls-left">
                                    <button class="yt-btn yt-btn-play" type="button" data-yt-play aria-label="Phát (k)" title="Phát (k)">
                                        <svg class="icon-play" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 5v14l12-7z"/></svg>
                                        <svg class="icon-pause" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 5h4v14H6zM14 5h4v14h-4z"/></svg>
                                        <svg class="icon-replay" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5V2L7 6l5 4V7a5 5 0 1 1-4.9 6H5.08A7 7 0 1 0 12 5z"/></svg>
                                    </button>

                                    <div class="yt-volume-group">
                                        <button class="yt-btn yt-btn-mute" type="button" data-yt-mute aria-label="Tắt tiếng (m)" title="Tắt tiếng (m)">
                                            <svg class="icon-vol-high" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 5L6 9H2v6h4l5 4V5z"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07M19.07 4.93a10 10 0 0 1 0 14.14"/></svg>
                                            <svg class="icon-vol-low" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 5L6 9H2v6h4l5 4V5z"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/></svg>
                                            <svg class="icon-vol-mute" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 5L6 9H2v6h4l5 4V5z"/><path d="M22 9l-6 6M16 9l6 6"/></svg>
                                        </button>
                                        <div class="yt-volume-slider-wrap">
                                            <input class="yt-volume-slider" type="range" data-yt-volume min="0" max="1" step="0.02" value="1" aria-label="Âm lượng">
                                        </div>
                                    </div>

                                    @if ($isLiveHls)
                                        <button class="yt-live-indicator is-at-live" type="button" data-yt-live-btn aria-label="Đang xem trực tiếp">
                                            <span class="yt-live-dot" aria-hidden="true"></span>
                                            <span data-yt-live-text>TRỰC TIẾP</span>
                                        </button>
                                    @else
                                        <div class="yt-time" aria-label="Thời gian video">
                                            <span data-yt-current>0:00</span>
                                            <span class="yt-time-sep" aria-hidden="true">/</span>
                                            <span data-yt-duration>0:00</span>
                                        </div>
                                    @endif
                                </div>

                                <div class="yt-controls-right">
                                    <div class="yt-settings-wrap">
                                        <button class="yt-btn yt-btn-settings" type="button" data-yt-settings-toggle aria-label="Cài đặt" title="Cài đặt" aria-haspopup="true" aria-expanded="false" aria-controls="yt-settings-menu">
                                            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.604.852.997 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                                        </button>
                                        <div class="yt-settings-menu" id="yt-settings-menu" data-yt-settings-menu role="menu" hidden>
                                            @if (! $isLiveHls)
                                                <div class="yt-menu-section">
                                                    <div class="yt-menu-label">Tốc độ phát</div>
                                                    <div class="yt-speed-grid" role="group" aria-label="Tốc độ phát">
                                                        @foreach ([0.5, 0.75, 1, 1.25, 1.5, 2] as $rate)
                                                            <button class="yt-speed-option {{ $rate === 1 ? 'is-active' : '' }}" type="button" role="menuitemradio" aria-checked="{{ $rate === 1 ? 'true' : 'false' }}" data-yt-speed="{{ $rate }}">
                                                                {{ $rate === 1 ? 'Chuẩn' : $rate.'×' }}
                                                            </button>
                                                        @endforeach
                                                    </div>
                                                </div>
                                                <button class="yt-menu-row" type="button" role="menuitemcheckbox" aria-checked="false" data-yt-loop>
                                                    <span>Lặp lại video</span>
                                                    <span class="yt-toggle-pill" aria-hidden="true"></span>
                                                </button>
                                            @else
                                                <div class="yt-menu-section">
                                                    <div class="yt-menu-label">Chất lượng nguồn</div>
                                                    <div class="yt-menu-static">Tự động (HLS)</div>
                                                </div>
                                            @endif
                                        </div>
                                    </div>

                                    <button class="yt-btn yt-btn-pip" type="button" data-yt-pip aria-label="Hình trong hình" title="Hình trong hình (i)" hidden>
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><rect x="11" y="11" width="8" height="6" rx="1" class="icon-fill"/></svg>
                                    </button>

                                    <button class="yt-btn yt-btn-theater" type="button" data-yt-theater aria-label="Chế độ rạp chiếu phim (t)" title="Chế độ rạp chiếu phim (t)" aria-pressed="false">
                                        <svg class="icon-theater-enter" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="6" width="18" height="12" rx="2"/></svg>
                                        <svg class="icon-theater-exit" viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="6" width="14" height="12" rx="2"/></svg>
                                    </button>

                                    <button class="yt-btn yt-btn-fullscreen" type="button" data-yt-fullscreen aria-label="Toàn màn hình (f)" title="Toàn màn hình (f)">
                                        <svg class="icon-fs-enter" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg>
                                        <svg class="icon-fs-exit" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5"/></svg>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                @else
                    <div class="yt-player is-ended-empty">
                        <img class="image-player" src="{{ $posterUrl }}" alt="{{ $stream->title }}">
                        <div class="yt-ended-scrim">
                            <p class="player-status is-ended" role="status" aria-live="polite">Phiên live đã kết thúc (không có bản ghi xem lại)</p>
                        </div>
                    </div>
                @endif
            </section>

            <section class="player-meta">
                <div>
                    <div class="stream-title-row">
                        <h1>{{ $stream->title }}</h1>
                        <span class="live-pill {{ $isLiveNow ? 'is-live' : '' }}">
                            {{ $stream->statusBadgeText(true) }}
                        </span>
                        @if ($stream->category)
                            <span class="card-category-pill">{{ $stream->category }}</span>
                        @endif
                    </div>
                    <div class="channel-line">
                        @php $ownerAvatarUrl = $stream->owner->avatarUrl(); @endphp
                        <a class="channel-avatar" href="{{ route('channels.show', $stream->owner) }}"
                            aria-label="Kênh {{ $stream->owner->name }}"
                            style="background-color: {{ \App\Support\AvatarColor::for($stream->owner_id, $stream->owner->name) }}">
                            @if ($ownerAvatarUrl)
                                <img class="avatar-img" src="{{ $ownerAvatarUrl }}" alt="">
                            @else
                                {{ mb_strtoupper(mb_substr($stream->owner->name, 0, 1)) }}
                            @endif
                        </a>
                        <a class="channel-name-link" href="{{ route('channels.show', $stream->owner) }}"><strong>{{ $stream->owner->name }}</strong></a>
                        <span class="channel-subscriber-count">{{ number_format($stream->owner->subscribers_count) }} người đăng ký</span>
                        @if ($canSubscribe)
                            @if ($isSubscribed)
                                <form class="inline-form" method="POST" action="{{ route('channels.unsubscribe', $stream->owner) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button class="channel-subscribe-cta is-subscribed" type="submit" aria-pressed="true">Đã đăng ký</button>
                                </form>
                            @else
                                <form class="inline-form" method="POST" action="{{ route('channels.subscribe', $stream->owner) }}">
                                    @csrf
                                    <button class="channel-subscribe-cta" type="submit">Đăng ký kênh</button>
                                </form>
                            @endif
                        @elseif (! auth()->check() && $stream->owner_id !== auth()->id())
                            <a class="channel-subscribe-cta" href="{{ route('login') }}">Đăng nhập để đăng ký</a>
                        @endif
                        <span aria-hidden="true">·</span>
                        <span class="viewer-count" data-viewer-count data-is-live="{{ $isLiveNow ? '1' : '0' }}">
                            @if ($isLiveNow)
                                {{ ($activeViewersCount ?? 0) > 0 ? number_format($activeViewersCount).' đang xem' : 'Đang phát trực tiếp' }}
                            @else
                                {{ $isRecordedReplay ? 'Xem lại bản ghi' : 'Phòng đã kết thúc' }}
                            @endif
                        </span>
                        <span aria-hidden="true">·</span>
                        <span>{{ number_format($publishedCommentsCount ?? $comments->count()) }} bình luận</span>
                        <span aria-hidden="true">·</span>
                        <span>{{ $sourceTypeLabel }}</span>
                    </div>
                    @if ($stream->status === 'ended')
                        <div class="ended-session-notice" role="status">
                            <strong>{{ $isRecordedReplay ? 'Phiên live đã kết thúc — đang xem lại bản ghi video.' : ($hasVodVideo ? 'Phiên live đã kết thúc.' : 'Phiên live đã kết thúc (không có bản ghi xem lại).') }}</strong>
                            @can('create', \App\Models\Stream::class)
                                <a class="button" href="{{ route('streams.create') }}">Tạo phiên live mới</a>
                            @endcan
                        </div>
                    @endif
                    @if ($stream->description)
                        <details class="stream-description">
                            <summary>Hiện thêm</summary>
                            <p>{{ $stream->description }}</p>
                        </details>
                    @endif
                </div>
                @auth
                    @canany(['update', 'end'], $stream)
                        <div class="watch-actions">
                            @can('update', $stream)
                            <a class="button button-quiet" href="{{ route('streams.edit', $stream) }}">Cài đặt phòng</a>
                            @endcan
                            @can('end', $stream)
                                @if ($isLiveNow)
                                    <form method="POST" action="{{ route('streams.end', $stream) }}" data-confirm-end-stream>
                                        @csrf
                                        @method('PATCH')
                                        <button class="danger-button end-stream-button" type="submit">Kết thúc livestream</button>
                                    </form>
                                @endif
                            @endcan
                        </div>
                    @endcanany
                    @canany(['hide', 'delete'], $stream)
                        <div class="watch-actions content-actions">
                            @can('hide', $stream)
                                @if ($stream->visibility === 'hidden')
                                    <form method="POST" action="{{ route('streams.publish', $stream) }}">
                                        @csrf
                                        @method('PATCH')
                                        <button class="small-button" type="submit">Hiện nội dung</button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route('streams.hide', $stream) }}">
                                        @csrf
                                        @method('PATCH')
                                        <button class="small-button" type="submit">Ẩn nội dung</button>
                                    </form>
                                @endif
                            @endcan
                            @can('delete', $stream)
                                @php
                                    $deleteConfirmMessage = $stream->isActuallyLive()
                                        ? 'Phiên livestream này đang phát trực tiếp. Xóa sẽ kết thúc và gỡ video khỏi kênh. Bạn có chắc muốn xóa?'
                                        : 'Bạn có chắc muốn xóa video/livestream này khỏi kênh?';
                                @endphp
                                <form method="POST" action="{{ route('streams.destroy', $stream) }}" onsubmit="return confirm('{{ $deleteConfirmMessage }}')">
                                    @csrf
                                    @method('DELETE')
                                    <button class="danger-button" type="submit">Xóa nội dung</button>
                                </form>
                            @endcan
                        </div>
                    @endcanany
                @endauth
            </section>

            @auth
                @can('update', $stream)
                    <section class="threshold-panel" aria-labelledby="spam-threshold-heading">
                        <div class="threshold-heading">
                            <div>
                                <h2 id="spam-threshold-heading">Ngưỡng lọc comment khiếm nhã</h2>
                                <p class="muted">Áp dụng ngay cho bình luận mới.</p>
                            </div>
                        </div>
                        <form class="threshold-control" method="POST" action="{{ route('streams.threshold.update', $stream) }}" data-threshold-control>
                            @csrf
                            @include('streams.partials.threshold-picker', [
                                'selectedThresholdLevel' => $thresholdLevel,
                                'ariaLabel' => 'Mức lọc comment khiếm nhã',
                            ])
                            <p class="threshold-hint" data-threshold-feedback role="status" aria-live="polite">
                                {{ \App\Support\ModerationThresholdLevel::all()[$thresholdLevel]['label'] }} đang áp dụng.
                            </p>
                        </form>
                    </section>
                @endcan
            @endauth

            <nav class="watch-tabs" role="tablist" aria-label="Nội dung phòng livestream" data-watch-tabs>
                <button class="watch-tab" type="button" role="tab" id="tab-overview" aria-controls="panel-overview" aria-selected="true" data-tab="overview">Tổng quan</button>
                @if ($canInspectModeration)
                    <button class="watch-tab" type="button" role="tab" id="tab-queue" aria-controls="panel-queue" aria-selected="false" data-tab="queue">
                        Hàng chờ <span class="tab-count" data-moderation-count>{{ $moderationQueue->where('status', 'pending_review')->count() ?: '' }}</span>
                    </button>
                    <button class="watch-tab" type="button" role="tab" id="tab-logs" aria-controls="panel-logs" aria-selected="false" data-tab="logs">Nhật ký xử lý</button>
                @endif
            </nav>

            <section class="watch-tab-panel overview-card" role="tabpanel" id="panel-overview" aria-labelledby="tab-overview" data-panel="overview">
                <p>{{ $stream->description ?: 'Chào mừng bạn đến với buổi livestream.' }}</p>
                <p>Nguồn phát: {{ $sourceTypeLabel }} · Bình luận tự cập nhật gần như tức thì.</p>
            </section>

            @if ($canInspectModeration)
                <section class="watch-tab-panel moderation-panel" role="tabpanel" id="panel-queue" aria-labelledby="tab-queue" data-panel="queue" hidden>
                    <div class="moderation-panel-heading">
                        <div>
                            <h2>Hàng chờ kiểm duyệt</h2>
                            <p class="muted">Bình luận chờ duyệt và bình luận đã ẩn trong phòng này.</p>
                        </div>
                        @if (auth()->user()?->hasRole('moderator'))
                            <a class="button-link secondary" href="{{ route('moderation.index', ['stream_id' => $stream->id]) }}">Mở bộ lọc hàng chờ</a>
                        @endif
                    </div>
                    <p class="empty-state" id="moderation-queue-empty" @if ($moderationQueue->isNotEmpty()) hidden @endif>
                        Không có bình luận trong hàng chờ.
                    </p>
                    <div id="moderation-realtime-list" aria-live="polite" aria-relevant="additions text">
                    @foreach ($moderationQueue as $comment)
                        <article class="moderation-item" data-comment-id="{{ $comment->id }}" data-status="{{ $comment->status }}">
                            <div>
                                <div class="comment-head">
                                    <strong>{{ $comment->user?->name ?? $comment->external_author_name ?? 'Khách' }}</strong>
                                    <span class="status-chip" data-status="{{ $comment->status }}">{{ $statusLabels[$comment->status] ?? $comment->status }}</span>
                                    @include('streams.partials.comment-actions', [
                                        'comment' => $comment,
                                        'stream' => $stream,
                                        'canModerate' => $canModerate,
                                        'canManageComments' => $canManageComments,
                                        'canInspectModeration' => $canInspectModeration,
                                        'context' => 'queue',
                                    ])
                                </div>
                                <p>{{ $comment->body }}</p>
                                <span class="muted">{{ $comment->created_at->format('d/m/Y H:i') }}
                                    @if ($comment->spam_score !== null) · Spam score {{ number_format($comment->spam_score, 2) }} @endif
                                </span>
                            </div>
                        </article>
                    @endforeach
                    </div>
                </section>

                <section class="watch-tab-panel moderation-panel" role="tabpanel" id="panel-logs" aria-labelledby="tab-logs" data-panel="logs" hidden>
                    <h2>Nhật ký xử lý gần đây</h2>
                    @forelse ($moderationHistory as $log)
                        <article class="moderation-item">
                            <div>
                                <div class="comment-head">
                                    <strong>{{ $log->actor?->name ?? 'Tài khoản đã xóa' }}</strong>
                                    <span class="muted">{{ $log->action }}@if ($log->actor_role) · {{ $log->actor_role }}@endif</span>
                                </div>
                                <p>{{ $log->comment?->body ?? 'Bình luận không còn khả dụng.' }}</p>
                                <span class="muted">
                                    {{ $log->old_status ?? '—' }} → {{ $log->new_status ?? '—' }} ·
                                    {{ $log->created_at?->format('d/m/Y H:i') }}
                                    · {{ $log->new_reason ?: ($log->old_reason ?: 'Không có lý do được ghi trong nhật ký này.') }}
                                </span>
                                @if (isset($log->metadata['applied_threshold']))
                                    <span class="muted">
                                        Score {{ isset($log->metadata['spam_score']) ? number_format((float) $log->metadata['spam_score'], 2) : '—' }}
                                        · Ngưỡng {{ number_format((float) $log->metadata['applied_threshold'], 2) }}
                                        · {{ $log->metadata['threshold_level'] ?? '—' }}
                                        · {{ $log->metadata['source'] ?? '—' }}
                                    </span>
                                @endif
                            </div>
                            @if ($log->comment)
                                <button class="quick-action" type="button" data-history-url="{{ route('moderation.comments.history', ['comment' => $log->comment, 'stream_id' => $stream->id]) }}">Chi tiết</button>
                            @endif
                        </article>
                    @empty
                        <p class="empty-state">Chưa có nhật ký moderation cho phòng này.</p>
                    @endforelse
                </section>
            @endif
        </div>

        <section class="chat-panel" id="chat" aria-label="Live chat">
            <header class="chat-heading">
                <div>
                    <h2>Trò chuyện trực tiếp</h2>
                </div>
                <div class="chat-heading-right">
                    <span class="connection-badge is-live" id="live-connection" data-state="{{ $isLiveNow ? 'connecting' : 'disconnected' }}">
                        <span class="status-dot"></span><span id="live-connection-label">Kết nối</span>
                    </span>
                    @if ($canInspectModeration)
                        <button class="quick-action" type="button" data-tab-trigger="queue" aria-label="Mở hàng chờ kiểm duyệt">Kiểm duyệt</button>
                    @endif
                    @can('update', $stream)
                        <a class="quick-action" href="#spam-threshold-heading">Ngưỡng</a>
                    @endcan
                </div>
            </header>
            <div class="chat-tools">
                <div class="chat-tools-row">
                    <label class="sr-only" for="comment-search">Tìm trong bình luận</label>
                    <input class="chat-search" id="comment-search" type="search" placeholder="Tìm trong chat...">
                    <button class="scroll-toggle" id="scroll-toggle" type="button" aria-pressed="false">Tạm dừng cuộn</button>
                </div>
            </div>

            <div class="comment-list" id="comment-list" aria-live="polite" aria-relevant="additions text">
                @forelse ($comments as $comment)
                    @php
                        $commentAuthor = $comment->user?->name ?? $comment->external_author_name ?? 'Khách';
                        $authorBadge = $comment->user?->hasRole('admin')
                            ? 'Admin'
                            : ($comment->user?->hasRole('moderator')
                                ? 'Moderator'
                                : ($comment->user?->id === $stream->owner_id ? 'Chủ kênh' : null));
                        $authorCanBeBlocked = $canBlockUsers
                            && $comment->user
                            && $comment->user->id !== $stream->owner_id
                            && $comment->user->id !== auth()->id()
                            && ! $comment->user->hasRole('admin');
                    @endphp
                    <article class="comment {{ $comment->status === 'pending_review' ? 'pending-comment' : '' }}"
                        data-comment-id="{{ $comment->id }}" data-status="{{ $comment->status }}">
                        <div class="comment-head">
                            @php $commentAvatarUrl = $comment->user?->avatarUrl(); @endphp
                            <span class="comment-avatar" aria-hidden="true" style="background-color: {{ \App\Support\AvatarColor::for($comment->user_id, $commentAuthor) }}">
                                @if ($commentAvatarUrl)
                                    <img class="avatar-img" src="{{ $commentAvatarUrl }}" alt="">
                                @else
                                    {{ mb_strtoupper(mb_substr($commentAuthor, 0, 1)) }}
                                @endif
                            </span>
                            @if ($authorCanBeBlocked)
                                <button class="comment-author comment-author-button" type="button"
                                    data-open-comment-menu
                                    title="Mở thao tác cho {{ $commentAuthor }}">{{ $commentAuthor }}</button>
                            @else
                                <strong class="comment-author">{{ $commentAuthor }}</strong>
                            @endif
                            @if ($authorBadge)
                                <span class="author-badge">{{ $authorBadge }}</span>
                            @endif
                            @if ($canInspectModeration && $comment->status !== 'published')
                                <span class="status-chip" data-status="{{ $comment->status }}">{{ $statusLabels[$comment->status] ?? $comment->status }}</span>
                            @endif
                            <p class="comment-body">{{ $comment->body }}</p>
                            @include('streams.partials.comment-actions', [
                                'comment' => $comment,
                                'stream' => $stream,
                                'canModerate' => $canModerate,
                                'canManageComments' => $canManageComments,
                                'canInspectModeration' => $canInspectModeration,
                                'context' => 'chat',
                            ])
                        </div>
                        <p>{{ $comment->body }}</p>
                        <time datetime="{{ $comment->created_at->toIso8601String() }}">{{ $comment->created_at->format('H:i') }}</time>
                    </article>
                @empty
                    <p class="empty-chat" id="empty-chat">Chưa có bình luận. Hãy bắt đầu cuộc trò chuyện.</p>
                @endforelse
            </div>
            <button class="new-messages-button" id="new-messages-button" type="button" hidden>
                Tin nhắn mới bên dưới
            </button>

            <section class="chat-engagement" aria-label="Tương tác với buổi phát trực tiếp">
                @if ($showSubscriberNotice)
                    <div class="subscriber-mode" role="status">
                        <span class="subscriber-mode-icon" aria-hidden="true">ⓘ</span>
                        <div class="subscriber-mode-copy">
                            <strong>Chế độ chỉ dành cho người đăng ký kênh</strong>
                        </div>
                    </div>
                @endif
                <div class="engagement-actions" role="group" aria-label="Quà tặng, ủng hộ và cảm xúc">
                    <button class="engagement-button" type="button" data-engagement-open="gifts" aria-label="Mở quà tặng" title="Quà tặng">
                        <span aria-hidden="true">🎁</span><span class="engagement-button-label">Quà tặng</span>
                    </button>
                    <button class="engagement-button" type="button" data-engagement-open="support" aria-label="Ủng hộ chủ livestream" title="Ủng hộ">
                        <span aria-hidden="true">💝</span><span class="engagement-button-label">Ủng hộ</span>
                    </button>
                    <span class="engagement-divider" aria-hidden="true"></span>
                    <button class="reaction-button" type="button" data-reaction="❤️" aria-label="Thả tim" title="Thả tim">❤️</button>
                    <button class="reaction-button" type="button" data-reaction="👏" aria-label="Vỗ tay" title="Vỗ tay">👏</button>
                    <button class="reaction-button" type="button" data-reaction="🔥" aria-label="Thả lửa" title="Thả lửa">🔥</button>
                </div>
                <span class="sr-only" data-reaction-feedback aria-live="polite"></span>
            </section>

            @auth
                <form id="comment-form" class="comment-form">
                    @csrf
                    <div class="comment-compose">
                        @php $composeAvatarUrl = auth()->user()->avatarUrl(); @endphp
                        <span class="comment-avatar compose-avatar" aria-hidden="true" style="background-color: {{ \App\Support\AvatarColor::for(auth()->id(), auth()->user()->name) }}">
                            @if ($composeAvatarUrl)
                                <img class="avatar-img" src="{{ $composeAvatarUrl }}" alt="">
                            @else
                                {{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}
                            @endif
                        </span>
                        <div class="comment-compose-fields">
                            <label class="sr-only" for="comment-body">Nội dung bình luận</label>
                            <div class="comment-input-row">
                                <textarea id="comment-body" name="body" rows="2" maxlength="2000" placeholder="Viết bình luận..." required></textarea>
                                <button class="comment-submit" type="submit">Gửi</button>
                            </div>
                            <div class="comment-form-footer">
                                <span id="comment-feedback" class="muted" role="status"></span>
                                <span id="chat-poll-feedback" class="chat-poll-feedback" role="status" aria-live="polite" hidden></span>
                            </div>
                        </div>
                    </div>
                </form>
            @else
                <p class="login-prompt"><a href="{{ route('login') }}">Đăng nhập</a> để tham gia trò chuyện.</p>
            @endauth

            <dialog class="engagement-dialog" aria-labelledby="engagement-dialog-title" data-engagement-dialog>
                <header class="engagement-dialog-header">
                    <div>
                        <p class="eyebrow">LIVEGUARD · BẢN XEM TRƯỚC</p>
                        <h2 id="engagement-dialog-title" data-engagement-title>Quà tặng</h2>
                    </div>
                    <button class="icon-button" type="button" aria-label="Đóng" data-engagement-close>×</button>
                </header>
                <div class="engagement-dialog-content">
                    <p class="engagement-demo-note">Các lựa chọn bên dưới chỉ minh họa giao diện. Chưa có thanh toán hoặc gửi quà thật.</p>
                    <div class="gift-grid" data-engagement-panel="gifts">
                        <button class="gift-card" type="button" data-gift-name="Trái tim" data-gift-price="20"><span aria-hidden="true">💖</span><strong>Trái tim</strong><small>20 điểm demo</small></button>
                        <button class="gift-card" type="button" data-gift-name="Bông hoa" data-gift-price="50"><span aria-hidden="true">🌷</span><strong>Bông hoa</strong><small>50 điểm demo</small></button>
                        <button class="gift-card" type="button" data-gift-name="Pháo hoa" data-gift-price="100"><span aria-hidden="true">🎆</span><strong>Pháo hoa</strong><small>100 điểm demo</small></button>
                        <button class="gift-card" type="button" data-gift-name="Cúp vàng" data-gift-price="250"><span aria-hidden="true">🏆</span><strong>Cúp vàng</strong><small>250 điểm demo</small></button>
                        <button class="gift-card" type="button" data-gift-name="Tên lửa" data-gift-price="500"><span aria-hidden="true">🚀</span><strong>Tên lửa</strong><small>500 điểm demo</small></button>
                        <button class="gift-card" type="button" data-gift-name="Ngôi sao" data-gift-price="1000"><span aria-hidden="true">⭐</span><strong>Ngôi sao</strong><small>1.000 điểm demo</small></button>
                    </div>
                    <div class="support-options" data-engagement-panel="support" hidden>
                        <button class="support-option" type="button" data-support-name="Quà tặng" data-support-description="Chọn một món quà để gửi lời cổ vũ.">
                            <span aria-hidden="true">🎁</span><span><strong>Quà tặng</strong><small>Thể hiện sự ủng hộ bằng quà</small></span><span aria-hidden="true">›</span>
                        </button>
                        <button class="support-option" type="button" data-support-name="Super Chat" data-support-description="Làm nổi bật lời nhắn của bạn trong buổi live.">
                            <span aria-hidden="true">💬</span><span><strong>Super Chat</strong><small>Gửi lời nhắn nổi bật</small></span><span aria-hidden="true">›</span>
                        </button>
                        <button class="support-option" type="button" data-support-name="Hội viên" data-support-description="Khám phá đặc quyền dành cho hội viên kênh.">
                            <span aria-hidden="true">🌟</span><span><strong>Hội viên</strong><small>Đặc quyền dành cho hội viên</small></span><span aria-hidden="true">›</span>
                        </button>
                        <button class="support-option" type="button" data-support-name="Tặng gói hội viên" data-support-description="Tặng trải nghiệm hội viên cho người xem khác.">
                            <span aria-hidden="true">🎀</span><span><strong>Tặng gói hội viên</strong><small>Chia sẻ hội viên với người xem</small></span><span aria-hidden="true">›</span>
                        </button>
                    </div>
                    <div class="engagement-selection" data-engagement-selection hidden>
                        <span class="engagement-selection-icon" aria-hidden="true" data-selection-icon>✨</span>
                        <div>
                            <strong data-selection-title></strong>
                            <p data-selection-description></p>
                        </div>
                    </div>
                    <div class="engagement-dialog-footer">
                        <span role="status" data-engagement-result></span>
                        <button class="button-quiet" type="button" data-engagement-back hidden>Quay lại</button>
                        <button type="button" data-engagement-preview disabled>Xem trước</button>
                    </div>
                </div>
            </dialog>
        </section>
    </div>

@endsection

@push('overlays')
    @auth
        <dialog class="comment-report-dialog" id="comment-report-dialog" aria-labelledby="comment-report-title">
            <h2 id="comment-report-title">Báo vi phạm bình luận</h2>
            <p class="muted" id="comment-report-preview"></p>
            <form id="comment-report-form">
                <label class="field" for="comment-report-reason">
                    <span>Lý do (không bắt buộc)</span>
                    <textarea class="comment-report-textarea" id="comment-report-reason" name="reason" rows="3" maxlength="300" placeholder="Ví dụ: xúc phạm, spam, lừa đảo..."></textarea>
                </label>
                <div class="comment-report-dialog-actions">
                    <button class="comment-menu-item" type="button" data-report-cancel>Hủy</button>
                    <button class="danger-button" type="submit" data-report-submit>Gửi báo cáo</button>
                </div>
            </form>
        </dialog>
    @endauth
    @if ($canManageComments)
        <dialog class="comment-delete-dialog" id="comment-delete-dialog" aria-labelledby="comment-delete-title">
            <h2 id="comment-delete-title">Xóa bình luận?</h2>
            <p>Xóa bình luận này? Thao tác sẽ ẩn bình luận khỏi chat.</p>
            <div class="comment-delete-dialog-actions">
                <button class="comment-menu-item" type="button" data-delete-cancel>Hủy</button>
                <button class="danger-button" type="button" data-delete-confirm>Xóa</button>
            </div>
        </dialog>
    @endif
    @if ($canInspectModeration)
        <div class="slide-over-backdrop" id="history-backdrop" aria-hidden="true" hidden></div>
        <aside class="slide-over" id="history-drawer" role="dialog" aria-modal="true"
            aria-labelledby="history-title" aria-hidden="true" inert tabindex="-1">
            <header class="drawer-head">
                <div>
                    <h2 id="history-title">Chi tiết kiểm duyệt</h2>
                    <p id="history-comment-meta">Lịch sử trạng thái và thao tác</p>
                </div>
                <button class="icon-button" id="history-close" type="button" aria-label="Đóng nhật ký">×</button>
            </header>
            <div class="drawer-content" id="history-content" aria-live="polite"></div>
        </aside>
    @endif
@endpush

@push('scripts')
    <script src="{{ asset('js/yt-player.js') }}{{ $ytPlayerJsVersion ? '?v='.$ytPlayerJsVersion : '' }}" defer></script>
    <script type="module" src="{{ asset('js/comments.js') }}{{ $commentsJsVersion ? '?v='.$commentsJsVersion : '' }}"></script>
    <script src="{{ asset('js/chat-engagement.js') }}{{ $chatEngagementJsVersion ? '?v='.$chatEngagementJsVersion : '' }}" defer></script>
@endpush
