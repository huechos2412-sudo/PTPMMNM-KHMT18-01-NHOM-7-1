@extends('layouts.app')

@section('title', ($stream->exists ? 'Chỉnh sửa' : 'Tạo') . ' livestream · LiveGuard')

@section('content')
    @php
        $currentThreshold = (float) old('spam_threshold', $stream->spam_threshold ?? 0.60);
        $selectedThresholdLevel = old(
            'threshold_level',
            \App\Support\ModerationThresholdLevel::fromThreshold($currentThreshold),
        );
        $mediaHlsBaseUrl = rtrim(trim((string) config('services.media.hls_base_url')), '/');
        $suggestedHlsUrl = $mediaHlsBaseUrl !== ''
            ? $mediaHlsBaseUrl.'/'.($stream->exists ? 'stream-'.$stream->id : 'live').'/index.m3u8'
            : null;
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
                @if (($stream->media_type ?? 'video') === 'image' && $stream->media_url)
                    <img src="{{ str_starts_with($stream->media_url, '/') ? asset(ltrim($stream->media_url, '/')) : $stream->media_url }}" alt="Xem trước livestream">
                @elseif ($stream->exists && $stream->stream_source_url)
                    <video src="{{ $stream->stream_source_url }}" muted loop controls></video>
                @else
                    <img src="{{ asset('images/live-placeholder.svg') }}" alt="Xem trước livestream">
                @endif
                <span class="studio-preview-status">Đang chuẩn bị — Chưa phát trực tiếp</span>
            </div>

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
                    <button type="button" data-sample="{{ asset('images/live-placeholder.svg') }}">Mẫu 1</button>
                    <button type="button" data-sample="{{ asset('images/live-gaming.svg') }}">Mẫu 2</button>
                    <button type="button" data-sample="{{ asset('images/live-music.svg') }}">Mẫu 3</button>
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
            <label class="field">Ảnh thu nhỏ
                <input type="file" name="thumbnail" accept="image/jpeg,image/png,image/webp">
            </label>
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
            <input type="hidden" name="is_live" value="0">
            <div class="studio-actions">
                <button class="studio-live-button" type="submit" name="go_live" value="1">Bắt đầu phát trực tiếp</button>
                <button class="studio-draft-button" type="submit" name="save_draft" value="1">Lưu nháp / Chờ phát</button>
            </div>
        </div>
    </form>
    @if ($stream->exists && in_array($stream->status, ['draft', 'live'], true))
        <form class="studio-end-form" method="POST" action="{{ route('streams.end', $stream) }}" data-confirm-end-stream>
            @csrf
            @method('PATCH')
            <button class="danger-button" type="submit">{{ $stream->status === 'live' ? 'Kết thúc livestream' : 'Hủy phòng chờ phát' }}</button>
        </form>
    @endif
    @if ($stream->exists)
        @canany(['hide', 'delete'], $stream)
            <section class="studio-content-actions" aria-label="Quản lý trạng thái nội dung">
                @can('hide', $stream)
                    @if ($stream->visibility === 'hidden')
                        <form method="POST" action="{{ route('streams.publish', $stream) }}">
                            @csrf
                            @method('PATCH')
                            <button class="small-button" type="submit">Hiện nội dung công khai</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('streams.hide', $stream) }}">
                            @csrf
                            @method('PATCH')
                            <button class="small-button" type="submit">Ẩn khỏi kênh công khai</button>
                        </form>
                    @endif
                @endcan
                @can('delete', $stream)
                    <form method="POST" action="{{ route('streams.destroy', $stream) }}" onsubmit="return confirm('Bạn có chắc muốn xóa nội dung này?')">
                        @csrf
                        @method('DELETE')
                        <button class="danger-button" type="submit">Xóa nội dung</button>
                    </form>
                @endcan
            </section>
        @endcanany
    @endif
    @endif
@endsection
