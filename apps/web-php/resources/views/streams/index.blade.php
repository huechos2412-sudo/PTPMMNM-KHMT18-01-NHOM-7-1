@extends('layouts.app')

@section('title', $search !== '' ? 'Tìm kiếm: '.$search.' · LiveGuard' : 'Livestream · LiveGuard')

@section('content')
    @php
        $buildFilterUrl = static function (array $overrides = []) use ($search, $statusFilter, $category, $sort): string {
            $params = array_merge([
                'q' => $search !== '' ? $search : null,
                'status' => $statusFilter !== 'all' ? $statusFilter : null,
                'category' => $category !== '' ? $category : null,
                'sort' => $sort !== 'newest' ? $sort : null,
            ], $overrides);

            return route('streams.index', array_filter($params, fn ($v) => $v !== null && $v !== ''));
        };
        $categories = \App\Models\Stream::categories();
        $liveCount = $streams->filter(fn ($s) => $s->isActuallyLive())->count();
    @endphp

    <section class="chip-bar" aria-label="Lọc danh mục và trạng thái">
        <a class="filter-chip {{ $statusFilter === 'all' && $category === '' ? 'active' : '' }}"
            href="{{ $buildFilterUrl(['status' => null, 'category' => null, 'live' => null]) }}">Tất cả</a>
        <a class="filter-chip {{ $statusFilter === 'live' ? 'active' : '' }}"
            href="{{ $buildFilterUrl(['status' => 'live', 'live' => null]) }}">Đang trực tiếp</a>
        <a class="filter-chip {{ $statusFilter === 'ended' ? 'active' : '' }}"
            href="{{ $buildFilterUrl(['status' => 'ended', 'live' => null]) }}">Đã kết thúc</a>
        @foreach ($categories as $cat)
            <a class="filter-chip {{ $category === $cat ? 'active' : '' }}"
                href="{{ $buildFilterUrl(['category' => $category === $cat ? null : $cat]) }}">{{ $cat }}</a>
        @endforeach
    </section>

    <div class="filter-toolbar">
        <div class="filter-toolbar-summary">
            @if ($search !== '')
                <h1>Kết quả cho “{{ $search }}”</h1>
            @endif
            <span class="filter-count">
                <strong>{{ number_format($streams->count()) }}</strong> phòng
                @if ($liveCount > 0)
                    <span aria-hidden="true">·</span>
                    <span class="filter-live-count">{{ number_format($liveCount) }} đang phát</span>
                @endif
            </span>
            @if ($hasActiveFilters)
                <a class="filter-reset-link" href="{{ route('streams.index') }}">Xóa bộ lọc</a>
            @endif
        </div>

        <form class="filter-sort-form" method="GET" action="{{ route('streams.index') }}">
            @if ($search !== '')
                <input type="hidden" name="q" value="{{ $search }}">
            @endif
            @if ($statusFilter !== 'all')
                <input type="hidden" name="status" value="{{ $statusFilter }}">
            @endif
            @if ($category !== '')
                <input type="hidden" name="category" value="{{ $category }}">
            @endif
            <label class="sr-only" for="stream-sort">Sắp xếp kết quả</label>
            <select class="filter-sort-select" id="stream-sort" name="sort" data-auto-submit>
                <option value="newest" @selected($sort === 'newest')>Mới nhất</option>
                <option value="comments" @selected($sort === 'comments')>Nhiều bình luận</option>
                <option value="subscribers" @selected($sort === 'subscribers')>Kênh phổ biến</option>
            </select>
        </form>
    </div>

    @if ($streams->isNotEmpty())
        @if ($search !== '')
            <section class="youtube-search-list" aria-label="Kết quả tìm kiếm livestream">
                @foreach ($streams as $stream)
                    @php
                        $isLive = $stream->isActuallyLive();
                        $thumbnail = $stream->thumbnailUrl();
                        $fallbackThumb = $stream->fallbackThumbnailUrl();
                        $viewerCount = (int) ($activeViewersByStream[$stream->id] ?? 0);
                        $commentsCount = (int) ($stream->published_comments_count ?? 0);
                        $subsCount = (int) ($stream->owner->subscribers_count ?? 0);
                    @endphp
                    <article class="youtube-search-card" data-category="{{ $stream->category ?: 'Tất cả' }}" data-live="{{ $isLive ? '1' : '0' }}">
                        <a href="{{ route('streams.show', $stream) }}" class="youtube-search-thumb">
                            <img src="{{ $thumbnail }}" alt="{{ $stream->title }}" loading="lazy"
                                onerror="this.onerror=null;this.src='{{ $fallbackThumb }}';">
                            <span class="thumb-play-overlay" aria-hidden="true">
                                <svg viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
                            </span>
                            <span class="youtube-badge {{ $isLive ? 'live' : 'offline' }}">
                                {{ $stream->statusBadgeText(true) }}
                            </span>
                        </a>
                        <div class="youtube-search-body">
                            <a class="youtube-search-title" href="{{ route('streams.show', $stream) }}">{{ $stream->title }}</a>
                            <p class="youtube-search-stats">
                                @if ($isLive && $viewerCount > 0)
                                    <span class="stat-live-viewers">{{ number_format($viewerCount) }} đang xem</span>
                                @else
                                    <span>{{ $isLive ? 'Đang phát trực tiếp' : 'Đã kết thúc' }}</span>
                                @endif
                                <span aria-hidden="true">·</span>
                                <span>{{ number_format($commentsCount) }} bình luận</span>
                                @if ($stream->created_at)
                                    <span aria-hidden="true">·</span>
                                    <span>{{ $stream->created_at->diffForHumans() }}</span>
                                @endif
                                @if ($stream->category)
                                    <span class="card-category-pill">{{ $stream->category }}</span>
                                @endif
                            </p>
                            <a class="youtube-search-channel" href="{{ route('channels.show', $stream->owner) }}">
                                @php $searchOwnerAvatar = $stream->owner->avatarUrl(); @endphp
                                <span class="youtube-channel-avatar youtube-channel-avatar-sm" aria-hidden="true"
                                    style="background-color: {{ \App\Support\AvatarColor::for($stream->owner_id, $stream->owner->name) }}">
                                    @if ($searchOwnerAvatar)
                                        <img class="avatar-img" src="{{ $searchOwnerAvatar }}" alt="">
                                    @else
                                        {{ mb_strtoupper(mb_substr($stream->owner->name, 0, 1)) }}
                                    @endif
                                </span>
                                <span><strong>{{ $stream->owner->name }}</strong> · {{ number_format($subsCount) }} người đăng ký</span>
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
                        $isLive = $stream->isActuallyLive();
                        $thumbnail = $stream->thumbnailUrl();
                        $fallbackThumb = $stream->fallbackThumbnailUrl();
                        $viewerCount = (int) ($activeViewersByStream[$stream->id] ?? 0);
                        $commentsCount = (int) ($stream->published_comments_count ?? 0);
                        $subsCount = (int) ($stream->owner->subscribers_count ?? 0);
                    @endphp
                    <article class="youtube-stream-card" data-category="{{ $stream->category ?: 'Tất cả' }}" data-live="{{ $isLive ? '1' : '0' }}">
                        <a href="{{ route('streams.show', $stream) }}" class="youtube-thumbnail">
                            <img src="{{ $thumbnail }}" alt="{{ $stream->title }}" loading="lazy"
                                onerror="this.onerror=null;this.src='{{ $fallbackThumb }}';">
                            <span class="thumb-play-overlay" aria-hidden="true">
                                <svg viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>
                            </span>
                            @if ($isLive && $viewerCount > 0)
                                <span class="youtube-viewers-chip">{{ number_format($viewerCount) }} đang xem</span>
                            @endif
                            <span class="youtube-badge {{ $isLive ? 'live' : 'offline' }}">{{ $stream->statusBadgeText() }}</span>
                        </a>
                        <div class="youtube-card-meta">
                            @php $cardOwnerAvatar = $stream->owner->avatarUrl(); @endphp
                            <a class="youtube-channel-avatar" href="{{ route('channels.show', $stream->owner) }}"
                                aria-label="Xem kênh {{ $stream->owner->name }}"
                                style="background-color: {{ \App\Support\AvatarColor::for($stream->owner_id, $stream->owner->name) }}">
                                @if ($cardOwnerAvatar)
                                    <img class="avatar-img" src="{{ $cardOwnerAvatar }}" alt="">
                                @else
                                    {{ mb_strtoupper(mb_substr($stream->owner->name, 0, 1)) }}
                                @endif
                            </a>
                            <div class="youtube-card-copy">
                                <a class="youtube-card-title" href="{{ route('streams.show', $stream) }}">{{ $stream->title }}</a>
                                <a class="youtube-channel-name" href="{{ route('channels.show', $stream->owner) }}">
                                    <span>{{ $stream->owner->name }}</span>
                                    <span class="channel-subs-inline">· {{ number_format($subsCount) }} người đăng ký</span>
                                </a>
                                <p class="youtube-card-stats">
                                    @if ($isLive && $viewerCount > 0)
                                        <span class="stat-live-viewers">{{ number_format($viewerCount) }} đang xem</span>
                                    @else
                                        <span>{{ $isLive ? 'Đang phát trực tiếp' : 'Đã kết thúc' }}</span>
                                    @endif
                                    <span aria-hidden="true">·</span>
                                    <span>{{ number_format($commentsCount) }} bình luận</span>
                                    @if ($stream->created_at)
                                        <span aria-hidden="true">·</span>
                                        <span>{{ $stream->created_at->diffForHumans() }}</span>
                                    @endif
                                </p>
                                @if ($stream->category)
                                    <span class="card-category-pill">{{ $stream->category }}</span>
                                @endif
                            </div>
                        </div>
                    </article>
                @endforeach
            </section>
        @endif
    @else
        <div class="empty-state">
            <p>{{ $hasActiveFilters ? 'Không tìm thấy video hoặc livestream phù hợp với bộ lọc hiện tại.' : 'Chưa có phòng livestream nào.' }}</p>
            <div class="empty-state-actions">
                @if ($hasActiveFilters)
                    <a class="button button-quiet" href="{{ route('streams.index') }}">Xóa bộ lọc</a>
                @endif
                @auth
                    <a class="button" href="{{ route('streams.create') }}">Tạo phòng livestream</a>
                @endauth
            </div>
        </div>
    @endif
@endsection
