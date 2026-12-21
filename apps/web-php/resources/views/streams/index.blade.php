@extends('layouts.app')

@section('title', 'Livestream · LiveGuard')

@section('content')
    <section class="chip-bar" aria-label="Lọc danh mục">
        @foreach (['Tất cả', 'Đang trực tiếp', 'Trò chơi', 'Âm nhạc', 'Trò chuyện', 'Giáo dục', 'Công nghệ', 'Sắp diễn ra'] as $chip)
            <button class="filter-chip {{ $loop->first ? 'active' : '' }}" type="button" data-filter="{{ $chip }}">{{ $chip }}</button>
        @endforeach
    </section>

    @if ($streams->isNotEmpty())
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
    @elseif ($commentResults->isEmpty())
        <div class="empty-state">
            {{ $search !== '' ? 'Không tìm thấy livestream hoặc bình luận công khai phù hợp.' : 'Chưa có phòng livestream.' }}
            @auth
                <a href="{{ route('streams.create') }}">Tạo phòng đầu tiên</a>
            @endauth
        </div>
    @endif

    @if ($commentResults->isNotEmpty())
        <section class="search-comments">
            <h2 class="section-title">Bình luận công khai</h2>
            <div class="search-result-list">
                @foreach ($commentResults as $comment)
                    <a class="search-result" href="{{ route('streams.show', $comment->stream).'#chat' }}">
                        <span class="search-result-avatar">{{ mb_strtoupper(mb_substr($comment->user?->name ?? $comment->external_author_name ?? 'K', 0, 1)) }}</span>
                        <span class="search-result-copy">
                            <strong>{{ $comment->user?->name ?? $comment->external_author_name ?? 'Khách' }} · {{ $comment->stream->title }}</strong>
                            <span>{{ $comment->body }}</span>
                        </span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif
@endsection
