@extends('layouts.app')

@section('title', ($stream->exists ? 'Chỉnh sửa' : 'Tạo') . ' livestream · LiveGuard')

@section('content')
    <section class="studio-heading">
        <div><p>Tạo livestream</p><h1>{{ $stream->exists ? 'Chuẩn bị phát trực tiếp' : 'Tạo & chuẩn bị Livestream' }}</h1></div>
        <a class="studio-back" href="{{ route('streams.index') }}">Thoát</a>
    </section>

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
            <label class="studio-threshold">Ngưỡng chặn spam AI
                <div><input type="range" name="spam_threshold" min="0" max="1" step="0.01" value="{{ old('spam_threshold', $stream->spam_threshold ?? 0.60) }}"><output data-threshold-output>{{ number_format((float) old('spam_threshold', $stream->spam_threshold ?? 0.60), 2) }}</output></div>
            </label>
            <input type="hidden" name="is_live" value="0">
            <div class="studio-actions">
                <button class="studio-live-button" type="submit" name="go_live" value="1">Bắt đầu phát trực tiếp</button>
                <button class="studio-draft-button" type="submit" name="save_draft" value="1">Lưu nháp / Chờ phát</button>
            </div>
        </div>
    </form>
@endsection
