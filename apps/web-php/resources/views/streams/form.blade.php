@extends('layouts.app')

@section('title', ($stream->exists ? 'Chỉnh sửa' : 'Tạo') . ' livestream · LiveGuard')

@section('content')
    @php
        $currentThreshold = (float) old('spam_threshold', $stream->spam_threshold ?? 0.60);
        $selectedThresholdLevel = old(
            'threshold_level',
            \App\Support\ModerationThresholdLevel::fromThreshold($currentThreshold),
        );
        $mediaRtmpUrl = trim((string) config('services.media.rtmp_url', 'rtmp://127.0.0.1:1935/live'));
        $mediaHlsBaseUrl = rtrim(trim((string) config('services.media.hls_base_url')), '/');
        $obsStreamKey = $stream->exists ? 'stream-'.$stream->id : null;
        $suggestedHlsUrl = ($stream->exists && $mediaHlsBaseUrl !== '')
            ? $mediaHlsBaseUrl.'/live/'.$obsStreamKey.'/index.m3u8'
            : null;
        $existingSourceUrl = (string) ($stream->media_url ?: $stream->stream_source_url);
        $existingIsHls = $existingSourceUrl !== ''
            && str_ends_with(strtolower(parse_url($existingSourceUrl, PHP_URL_PATH) ?? ''), '.m3u8');
        $previewPosterUrl = $stream->exists
            ? $stream->thumbnailUrl()
            : asset('images/live-placeholder.svg');
        $previewHlsUrl = $existingIsHls
            ? $existingSourceUrl
            : ($stream->exists ? $suggestedHlsUrl : null);
    @endphp

    <section class="studio-heading">
        <div><p>Tạo livestream</p><h1>{{ $stream->exists ? 'Chuẩn bị phát trực tiếp' : 'Tạo & chuẩn bị Livestream' }}</h1></div>
        <a class="studio-back" href="{{ route('streams.index') }}">Thoát</a>
    </section>

    @if (! $stream->exists && $activeStream)
        <section class="studio-notice" role="alert">
            <p>Bạn đang có một livestream chưa kết thúc. Hãy kết thúc phòng hiện tại trước khi tạo live mới.</p>
            <a class="button" href="{{ $activeStream->status === 'live' ? route('streams.show', $activeStream) : route('streams.edit', $activeStream) }}">Đi tới phòng hiện tại</a>
        </section>
    @else
    <form class="studio-layout" method="POST" enctype="multipart/form-data" action="{{ $stream->exists ? route('streams.update', $stream) : route('streams.store') }}" data-live-studio>
        @csrf
        @if ($stream->exists) @method('PUT') @endif
        <div class="studio-preview-column">
            <div class="studio-preview" data-preview>
                @if ($previewHlsUrl)
                    <video class="studio-hls-preview" muted autoplay playsinline controls preload="metadata"
                        poster="{{ $previewPosterUrl }}"
                        data-hls-url="{{ $previewHlsUrl }}"
                        data-hls-preview="1"
                        data-stream-live="1"
                        data-fallback-url="{{ $previewPosterUrl }}"></video>
                    <span class="studio-preview-status" data-player-status role="status" aria-live="polite">Đang chuẩn bị — Chưa phát trực tiếp</span>
                @elseif (($stream->media_type ?? 'video') === 'image' && $stream->media_url)
                    <img src="{{ str_starts_with($stream->media_url, '/') ? asset(ltrim($stream->media_url, '/')) : $stream->media_url }}" alt="Xem trước livestream">
                    <span class="studio-preview-status">Đang chuẩn bị — Chưa phát trực tiếp</span>
                @elseif ($stream->exists && $stream->stream_source_url)
                    <video src="{{ $stream->stream_source_url }}" muted loop controls></video>
                    <span class="studio-preview-status">Đang chuẩn bị — Chưa phát trực tiếp</span>
                @else
                    <img src="{{ asset('images/live-placeholder.svg') }}" alt="Xem trước livestream">
                    <span class="studio-preview-status">Đang chuẩn bị — Chưa phát trực tiếp</span>
                @endif
            </div>

            <section class="obs-credentials-card" aria-label="Thông tin kết nối OBS">
                <h2>Thông tin phát OBS</h2>
                @if ($stream->exists)
                    <div class="obs-copy-row">
                        <div>
                            <span class="obs-copy-label">Stream ID</span>
                            <code>{{ $stream->id }}</code>
                        </div>
                        <button class="small-button" type="button" data-copy-text="{{ $stream->id }}">Sao chép</button>
                    </div>
                    <div class="obs-copy-row">
                        <div>
                            <span class="obs-copy-label">Stream Key (OBS)</span>
                            <code>{{ $obsStreamKey }}</code>
                        </div>
                        <button class="small-button" type="button" data-copy-text="{{ $obsStreamKey }}">Sao chép</button>
                    </div>
                    <div class="obs-copy-row">
                        <div>
                            <span class="obs-copy-label">RTMP Server URL</span>
                            <code>{{ $mediaRtmpUrl }}</code>
                        </div>
                        <button class="small-button" type="button" data-copy-text="{{ $mediaRtmpUrl }}">Sao chép</button>
                    </div>
                    @if ($suggestedHlsUrl)
                        <div class="obs-copy-row">
                            <div>
                                <span class="obs-copy-label">HLS Playback URL</span>
                                <code>{{ $suggestedHlsUrl }}</code>
                            </div>
                            <div class="obs-copy-actions">
                                <button class="small-button" type="button" data-copy-text="{{ $suggestedHlsUrl }}">Sao chép</button>
                                <button class="small-button" type="button" data-fill-hls-url="{{ $suggestedHlsUrl }}">Điền vào URL phát</button>
                            </div>
                        </div>
                    @endif
                    <p class="muted obs-copy-feedback" data-copy-feedback role="status" aria-live="polite"></p>
                @else
                    <p class="muted">Sau khi bấm <strong>“Lưu nháp / Chờ phát”</strong>, hệ thống sẽ tạo phòng ngay và hiển thị <strong>Stream ID</strong>, <strong>Stream Key</strong> và <strong>RTMP Server URL</strong> có nút sao chép tại đây để dán vào OBS trước khi bắt đầu phát.</p>
                @endif
            </section>

            <div class="media-source-picker">
                <h2>Nguồn phát tượng trưng</h2>
                <label class="source-option">
                    <input type="radio" name="media_type" value="image" @checked(old('media_type', $stream->media_type ?? 'image') === 'image')>
                    <span>Ảnh tĩnh</span>
                </label>
                <label class="source-option">
                    <input type="radio" name="media_type" value="video" @checked(old('media_type', $stream->media_type ?? 'image') === 'video')>
                    <span>Video lặp</span>
                </label>
                <label class="field">Tải ảnh/video từ máy
                    <input type="file" name="media_file" accept="image/*,video/mp4">
                </label>
                <label class="field">Hoặc dán URL MP4/HLS
                    <input type="url" name="media_url" value="{{ old('media_url', $stream->media_url) }}" placeholder="https://...">
                </label>
                @if ($suggestedHlsUrl)
                    <div class="sample-images">
                        <button type="button" data-fill-hls-url="{{ $suggestedHlsUrl }}">Dùng URL OBS/MediaMTX</button>
                    </div>
                    <p class="muted">
                        Gợi ý HLS: <code>{{ $suggestedHlsUrl }}</code>
                        @if ($stream->exists)
                            · Stream Key OBS: <code>stream-{{ $stream->id }}</code>
                        @else
                            · Stream Key OBS: <code>live</code> (có thể đổi sang <code>stream-{id}</code> sau khi tạo phòng)
                        @endif
                    </p>
                @endif
                <div class="sample-images">
                    <button type="button" data-sample="{{ asset('images/live-gaming.svg') }}">Trò chơi</button>
                    <button type="button" data-sample="{{ asset('images/live-music.svg') }}">Âm nhạc</button>
                    <button type="button" data-sample="{{ asset('images/live-chat.svg') }}">Trò chuyện</button>
                    <button type="button" data-sample="{{ asset('images/live-education.svg') }}">Giáo dục</button>
                    <button type="button" data-sample="{{ asset('images/live-tech.svg') }}">Công nghệ</button>
                </div>
                <input type="hidden" name="stream_source_url" value="{{ old('stream_source_url', $stream->stream_source_url) }}">
            </div>
        </div>

        <div class="studio-details">
            <h2>Thông tin phòng phát</h2>
            <label class="field">Tiêu đề livestream <strong>*</strong>
                <input name="title" type="text" maxlength="255" value="{{ old('title', $stream->title) }}" required>
            </label>
            <label class="field">Mô tả
                <textarea name="description" rows="4" maxlength="5000">{{ old('description', $stream->description) }}</textarea>
            </label>
            <fieldset class="category-field">
                <legend>Danh mục</legend>
                @foreach (['Trò chơi', 'Âm nhạc', 'Trò chuyện', 'Giáo dục', 'Công nghệ'] as $category)
                    <label><input type="radio" name="category" value="{{ $category }}" @checked(old('category', $stream->category) === $category || (!$stream->exists && $category === 'Trò chơi'))><span>{{ $category }}</span></label>
                @endforeach
            </fieldset>
            <label class="field">Ảnh thu nhỏ (Thumbnail 16:9)
                <input type="file" name="thumbnail" accept="image/jpeg,image/png,image/webp" data-thumbnail-input>
            </label>
            <div class="studio-thumb-preview" data-thumbnail-preview>
                <img src="{{ $previewPosterUrl }}" alt="Xem trước ảnh thu nhỏ livestream">
            </div>
            <fieldset class="studio-threshold-fieldset">
                <legend>Ngưỡng kiểm duyệt bình luận</legend>
                @include('streams.partials.threshold-picker', [
                    'selectedThresholdLevel' => $selectedThresholdLevel,
                    'ariaLabel' => 'Mức ngưỡng kiểm duyệt bình luận',
                ])
            </fieldset>
            <fieldset class="category-field">
                <legend>Hồ sơ phân tích AI</legend>
                <p class="muted">Hồ sơ phân tích độc lập với ngưỡng số ở trên.</p>
                @foreach (['friendly' => 'Thân thiện', 'balanced' => 'Trung bình', 'strict' => 'Nghiêm ngặt'] as $value => $label)
                    <label><input type="radio" name="moderation_profile" value="{{ $value }}" @checked(old('moderation_profile', $stream->moderation_profile ?? 'balanced') === $value)><span>{{ $label }}</span></label>
                @endforeach
            </fieldset>
            <label class="field">Đối tượng phòng
                <select name="audience_rating">
                    <option value="all" @selected(old('audience_rating', $stream->audience_rating ?? 'all') === 'all')>Mọi độ tuổi</option>
                    <option value="teen" @selected(old('audience_rating', $stream->audience_rating ?? 'all') === 'teen')>Thanh thiếu niên</option>
                    <option value="18+" @selected(old('audience_rating', $stream->audience_rating ?? 'all') === '18+')>Người lớn 18+</option>
                </select>
            </label>
            <label class="field">Chính sách gửi link
                <select name="link_policy">
                    <option value="allow" @selected(old('link_policy', $stream->link_policy ?? 'allow') === 'allow')>Cho phép</option>
                    <option value="review" @selected(old('link_policy', $stream->link_policy ?? 'allow') === 'review')>Đưa vào duyệt</option>
                    <option value="block" @selected(old('link_policy', $stream->link_policy ?? 'allow') === 'block')>Không cho gửi link</option>
                </select>
            </label>
            <input type="hidden" name="subscriber_only_chat" value="0">
            <label class="studio-toggle-option">
                <input type="checkbox" name="subscriber_only_chat" value="1" @checked((bool) old('subscriber_only_chat', $stream->subscriber_only_chat ?? false))>
                <span>Chỉ người đăng ký kênh mới được bình luận</span>
            </label>
            <input type="hidden" name="is_live" value="{{ $stream->exists && $stream->status === 'live' ? '1' : '0' }}">
            <div class="studio-actions">
                @if ($stream->exists && $stream->status === 'live')
                    <button class="studio-live-button" type="submit" name="go_live" value="1">Lưu cài đặt phòng</button>
                @else
                    <button class="studio-live-button" type="submit" name="go_live" value="1">Bắt đầu phát trực tiếp</button>
                    <button class="studio-draft-button" type="submit" name="save_draft" value="1">Lưu nháp / Chờ phát</button>
                @endif
            </div>
            @if ($stream->exists && (in_array($stream->status, ['draft', 'live'], true) || auth()->user()?->can('hide', $stream) || auth()->user()?->can('delete', $stream)))
                <div class="studio-secondary-bar" aria-label="Quản lý phòng và nội dung">
                    @if (in_array($stream->status, ['draft', 'live'], true))
                        <button class="studio-bar-btn is-danger-outline" type="submit" form="studio-end-form">{{ $stream->status === 'live' ? 'Kết thúc livestream' : 'Hủy phòng chờ phát' }}</button>
                    @endif
                    @can('hide', $stream)
                        @if ($stream->visibility === 'hidden')
                            <button class="studio-bar-btn is-ghost" type="submit" form="studio-publish-form">Hiện nội dung công khai</button>
                        @else
                            <button class="studio-bar-btn is-ghost" type="submit" form="studio-hide-form">Ẩn khỏi kênh công khai</button>
                        @endif
                    @endcan
                    @can('delete', $stream)
                        <button class="studio-bar-btn is-danger" type="submit" form="studio-destroy-form">Xóa nội dung</button>
                    @endcan
                </div>
            @endif
        </div>
    </form>
    @if ($stream->exists)
        @if (in_array($stream->status, ['draft', 'live'], true))
            <form id="studio-end-form" class="studio-end-form" method="POST" action="{{ route('streams.end', $stream) }}" data-confirm-end-stream hidden>
                @csrf
                @method('PATCH')
            </form>
        @endif
        @can('hide', $stream)
            @if ($stream->visibility === 'hidden')
                <form id="studio-publish-form" method="POST" action="{{ route('streams.publish', $stream) }}" hidden>
                    @csrf
                    @method('PATCH')
                </form>
            @else
                <form id="studio-hide-form" method="POST" action="{{ route('streams.hide', $stream) }}" hidden>
                    @csrf
                    @method('PATCH')
                </form>
            @endif
        @endcan
        @can('delete', $stream)
            <form id="studio-destroy-form" method="POST" action="{{ route('streams.destroy', $stream) }}" onsubmit="return confirm('Bạn có chắc muốn xóa nội dung này?')" hidden>
                @csrf
                @method('DELETE')
            </form>
        @endcan
    @endif
    @endif
@endsection
