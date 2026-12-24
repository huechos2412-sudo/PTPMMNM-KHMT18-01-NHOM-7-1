@extends('layouts.app')

@section('title', $search !== '' ? 'Tìm kiếm: '.$search.' · LiveGuard' : 'Livestream · LiveGuard')

@section('content')
    @if ($search === '')
        <section class="chip-bar" aria-label="Lọc danh mục">
            @foreach (['Tất cả', 'Đang trực tiếp', 'Trò chơi', 'Âm nhạc', 'Trò chuyện', 'Giáo dục', 'Công nghệ', 'Sắp diễn ra'] as $chip)
                <button class="filter-chip {{ $loop->first ? 'active' : '' }}" type="button" data-filter="{{ $chip }}">{{ $chip }}</button>
            @endforeach
        </section>
    @else
        <div class="search-summary">
            <h1>Kết quả cho “{{ $search }}”</h1>
            <p class="muted">{{ $streams->count() }} video / livestream phù hợp</p>
        </div>
    @endif

    @if ($streams->isNotEmpty())
        @if ($search !== '')
            <section class="youtube-search-list" aria-label="Kết quả tìm kiếm livestream">
                @foreach ($streams as $stream)
                    @php
                        $thumbnail = $stream->thumbnail_path
                            ? (str_starts_with($stream->thumbnail_path, 'http') ? $stream->thumbnail_path : asset('storage/'.$stream->thumbnail_path))
                            : ($stream->media_type === 'image' && $stream->media_url ? (str_starts_with($stream->media_url, '/') ? asset(ltrim($stream->media_url, '/')) : $stream->media_url) : asset('images/live-placeholder.svg'));
                    @endphp
                    <article class="youtube-search-card">
                        <a href="{{ route('streams.show', $stream) }}" class="youtube-search-thumb">
                            <img src="{{ $thumbnail }}" alt="{{ $stream->title }}" loading="lazy">
                            <span class="youtube-badge {{ $stream->is_live ? 'live' : 'offline' }}">
                                {{ $stream->is_live ? 'TRỰC TIẾP' : 'ĐÃ KẾT THÚC' }}
                            </span>
                        </a>
                        <div class="youtube-search-body">
                            <a class="youtube-search-title" href="{{ route('streams.show', $stream) }}">{{ $stream->title }}</a>
                            <p class="youtube-search-stats">
                                <span>{{ $stream->is_live ? 'Đang phát trực tiếp' : 'Đã kết thúc' }}</span>
                                @if ($stream->created_at)
                                    <span aria-hidden="true">·</span>
                                    <span>{{ $stream->created_at->diffForHumans() }}</span>
                                @endif
                                @if ($stream->category)
                                    <span aria-hidden="true">·</span>
                                    <span>{{ $stream->category }}</span>
                                @endif
                            </p>
                            <a class="youtube-search-channel" href="{{ route('channels.show', $stream->owner) }}">
                                <span class="youtube-channel-avatar youtube-channel-avatar-sm" aria-hidden="true">{{ mb_strtoupper(mb_substr($stream->owner->name, 0, 1)) }}</span>
                                <span>{{ $stream->owner->name }}</span>
                            </a>
                            @if ($stream->description)
                                <p class="youtube-search-desc">{{ \Illuminate\Support\Str::limit($stream->description, 180) }}</p>
                            @endif
                        </div>
                    </article>
                @endforeach
            </section>
        @else
            <section class="youtube-stream-grid" aria-label="Danh sách phòng livestream">
                @foreach ($streams as $stream)
                    @php
                        $thumbnail = $stream->thumbnail_path
                            ? (str_starts_with($stream->thumbnail_path, 'http') ? $stream->thumbnail_path : asset('storage/'.$stream->thumbnail_path))
                            : ($stream->media_type === 'image' && $stream->media_url ? (str_starts_with($stream->media_url, '/') ? asset(ltrim($stream->media_url, '/')) : $stream->media_url) : asset('images/live-placeholder.svg'));
                    @endphp
                    <article class="youtube-stream-card" data-category="{{ $stream->category ?: 'Tất cả' }}" data-live="{{ $stream->is_live ? '1' : '0' }}">
                        <a href="{{ route('streams.show', $stream) }}" class="youtube-thumbnail">
                            <img src="{{ $thumbnail }}" alt="" loading="lazy">
                            <span class="youtube-badge {{ $stream->is_live ? 'live' : 'offline' }}">{{ $stream->is_live ? 'TRỰC TIẾP' : 'OFFLINE' }}</span>
                        </a>
                        <div class="youtube-card-meta">
                            <span class="youtube-channel-avatar">{{ mb_strtoupper(mb_substr($stream->owner->name, 0, 1)) }}</span>
                            <div class="youtube-card-copy">
                                <a class="youtube-card-title" href="{{ route('streams.show', $stream) }}">{{ $stream->title }}</a>
                                <a class="youtube-channel-name" href="{{ route('channels.show', $stream->owner) }}">{{ $stream->owner->name }}</a>
                                <p>{{ $stream->is_live ? 'Đang phát trực tiếp' : 'Phòng phát trực tiếp' }}</p>
                            </div>
                        </div>
                    </article>
                @endforeach
            </section>
        @endif
    @else
        <div class="empty-state">
            {{ $search !== '' ? 'Không tìm thấy video hoặc livestream phù hợp.' : 'Chưa có phòng livestream.' }}
            @auth
                <a href="{{ route('streams.create') }}">Tạo phòng đầu tiên</a>
            @endauth
        </div>
    @endif
@endsection
