@extends('layouts.app')

@section('title', $stream->title.' · LiveGuard')

@section('content')
    @php
        $isHls = str_ends_with(strtolower(parse_url($stream->stream_source_url, PHP_URL_PATH) ?? ''), '.m3u8');
        $isModerator = auth()->user()?->hasRole('moderator', 'admin') ?? false;
        $statusLabels = [
            'published' => 'Đã duyệt',
            'pending_review' => 'Chờ duyệt',
            'hidden' => 'Đã ẩn',
        ];
    @endphp

    <a class="back-link" href="{{ route('streams.index') }}">← Tất cả phòng</a>
    <div class="stream-layout" id="stream-app"
        data-poll-url="{{ route('streams.comments.poll', $stream) }}"
        data-store-url="{{ route('streams.comments.store', $stream) }}"
        data-after-id="{{ $cursor }}"
        data-moderation-cursor="{{ $moderationCursor }}"
        data-can-moderate="{{ $isModerator ? 'true' : 'false' }}"
        data-moderation-base="{{ url('/moderation/comments') }}">
        <div class="watch-column">
            <section class="watch-player" aria-label="Trình phát livestream">
                <video class="video-player" controls playsinline preload="metadata">
                    <source src="{{ $stream->stream_source_url }}" type="{{ $isHls ? 'application/vnd.apple.mpegurl' : 'video/mp4' }}">
                    Trình duyệt không hỗ trợ phát video.
                </video>
            </section>

            <section class="player-meta">
                <div>
                    <div class="stream-title-row">
                        <h1>{{ $stream->title }}</h1>
                        <span class="live-pill {{ $stream->is_live ? 'is-live' : '' }}">
                            {{ $stream->is_live ? 'LIVE' : 'OFFLINE' }}
                        </span>
                    </div>
                    <div class="channel-line">
                        <span class="channel-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($stream->owner->name, 0, 1)) }}</span>
                        <strong>{{ $stream->owner->name }}</strong>
                        <span aria-hidden="true">·</span>
                        <span class="viewer-count">Lượt xem —</span>
                        <span aria-hidden="true">·</span>
                        <span>{{ $isHls ? 'HLS' : 'Video mẫu' }}</span>
                    </div>
                    @if ($stream->description)
                        <p class="muted" style="line-height:1.55; margin:12px 0 0">{{ $stream->description }}</p>
                    @endif
                </div>
                @auth
                    @can('update', $stream)
                        <div class="watch-actions">
                            <a class="button button-quiet" href="{{ route('streams.edit', $stream) }}">Cài đặt phòng</a>
                        </div>
                    @endcan
                @endauth
            </section>

            @auth
                @can('update', $stream)
                    <section class="threshold-panel" aria-labelledby="spam-threshold-heading">
                        <div class="threshold-heading">
                            <div>
                                <h2 id="spam-threshold-heading">Ngưỡng lọc spam</h2>
                                <p class="muted">Áp dụng cho bình luận mới trong phòng này.</p>
                            </div>
                            <output class="threshold-value" for="spam_threshold" data-threshold-value>{{ number_format((float) old('spam_threshold', $stream->spam_threshold), 2) }}</output>
                        </div>
                        <form class="threshold-control" method="POST" action="{{ route('streams.update', $stream) }}" data-threshold-control>
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="title" value="{{ $stream->title }}">
                            <input type="hidden" name="description" value="{{ $stream->description }}">
                            <input type="hidden" name="stream_source_url" value="{{ $stream->stream_source_url }}">
                            <input type="hidden" name="is_live" value="{{ $stream->is_live ? 1 : 0 }}">
                            <label class="sr-only" for="spam_threshold">Ngưỡng spam từ 0 đến 1</label>
                            <input class="threshold-slider" id="spam_threshold" name="spam_threshold" type="range" min="0" max="1" step="0.01" value="{{ number_format((float) old('spam_threshold', $stream->spam_threshold), 2, '.', '') }}">
                            <div class="threshold-scale" aria-hidden="true">
                                <span>Chặt chẽ hơn · 0.00</span>
                                <span>Ít chặt chẽ · 1.00</span>
                            </div>
                            <p class="threshold-hint">Ngưỡng thấp hơn sẽ đưa nhiều bình luận vào hàng chờ hơn.</p>
                            <button type="submit">Lưu ngưỡng</button>
                        </form>
                    </section>
                @endcan
            @endauth

            <nav class="watch-tabs" role="tablist" aria-label="Nội dung phòng livestream" data-watch-tabs>
                <button class="watch-tab" type="button" role="tab" id="tab-overview" aria-controls="panel-overview" aria-selected="true" data-tab="overview">Tổng quan</button>
                @if ($isModerator)
                    <button class="watch-tab" type="button" role="tab" id="tab-queue" aria-controls="panel-queue" aria-selected="false" data-tab="queue">
                        Hàng chờ <span class="tab-count">{{ $moderationQueue->count() ?: '' }}</span>
                    </button>
                    <button class="watch-tab" type="button" role="tab" id="tab-logs" aria-controls="panel-logs" aria-selected="false" data-tab="logs">Nhật ký xử lý</button>
                @endif
            </nav>

            <section class="watch-tab-panel overview-card" role="tabpanel" id="panel-overview" aria-labelledby="tab-overview" data-panel="overview">
                <p>{{ $stream->description ?: 'Chào mừng bạn đến với buổi livestream.' }}</p>
                <p>Nguồn phát: {{ $isHls ? 'HLS' : 'MP4' }} · Bình luận tự cập nhật sau mỗi 4 giây.</p>
            </section>

            @if ($isModerator)
                <section class="watch-tab-panel moderation-panel" role="tabpanel" id="panel-queue" aria-labelledby="tab-queue" data-panel="queue" hidden>
                    <div class="moderation-panel-heading">
                        <div>
                            <h2>Hàng chờ kiểm duyệt</h2>
                            <p class="muted">Bình luận chờ duyệt và bình luận đã ẩn trong phòng này.</p>
                        </div>
                    </div>
                    @forelse ($moderationQueue as $comment)
                        <article class="moderation-item" data-comment-id="{{ $comment->id }}" data-status="{{ $comment->status }}">
                            <div>
                                <div class="comment-head">
                                    <strong>{{ $comment->user?->name ?? $comment->external_author_name ?? 'Khách' }}</strong>
                                    <span class="status-chip" data-status="{{ $comment->status }}">{{ $statusLabels[$comment->status] ?? $comment->status }}</span>
                                </div>
                                <p>{{ $comment->body }}</p>
                                <span class="muted">{{ $comment->created_at->format('d/m/Y H:i') }}
                                    @if ($comment->spam_score !== null) · Spam score {{ number_format($comment->spam_score, 2) }} @endif
                                </span>
                            </div>
                            <div class="moderation-actions">
                                @php
                                    $actions = $comment->status === 'hidden'
                                        ? ['restore' => 'Khôi phục']
                                        : ['approve' => 'Duyệt', 'hide' => 'Ẩn'];
                                @endphp
                                @foreach ($actions as $action => $label)
                                    <form method="POST" action="{{ route('moderation.comments.update', [$comment, $action]) }}" data-preserve-tab>
                                        @csrf
                                        @method('PATCH')
                                        <button class="{{ $action === 'hide' ? 'danger-button' : 'small-button' }}" type="submit">{{ $label }}</button>
                                    </form>
                                @endforeach
                                <button class="quick-action" type="button" data-history-url="{{ route('moderation.comments.history', $comment) }}">Xem log</button>
                            </div>
                        </article>
                    @empty
                        <p class="empty-state">Không có bình luận trong hàng chờ.</p>
                    @endforelse
                </section>

                <section class="watch-tab-panel moderation-panel" role="tabpanel" id="panel-logs" aria-labelledby="tab-logs" data-panel="logs" hidden>
                    <h2>Nhật ký xử lý gần đây</h2>
                    @forelse ($moderationHistory as $log)
                        <article class="moderation-item">
                            <div>
                                <div class="comment-head">
                                    <strong>{{ $log->actor?->name ?? 'Tài khoản đã xóa' }}</strong>
                                    <span class="muted">{{ $log->action }}</span>
                                </div>
                                <p>{{ $log->comment?->body ?? 'Bình luận không còn khả dụng.' }}</p>
                                <span class="muted">
                                    {{ $log->old_status ?? '—' }} → {{ $log->new_status ?? '—' }} ·
                                    {{ $log->created_at?->format('d/m/Y H:i') }}
                                    @if ($log->new_reason) · {{ $log->new_reason }} @endif
                                </span>
                            </div>
                            @if ($log->comment)
                                <button class="quick-action" type="button" data-history-url="{{ route('moderation.comments.history', $log->comment) }}">Chi tiết</button>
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
                    <h2>Live chat</h2>
                    <p class="muted">Bình luận mới · làm mới 4 giây</p>
                </div>
                <div class="chat-heading-right">
                    <span class="connection-badge is-live" id="live-connection" data-state="{{ $stream->is_live ? 'connecting' : 'disconnected' }}">
                        <span class="status-dot"></span><span id="live-connection-label">Kết nối</span>
                    </span>
                </div>
            </header>
            <div class="chat-tools">
                <div class="chat-tools-row">
                    <label class="sr-only" for="comment-search">Tìm trong bình luận</label>
                    <input class="chat-search" id="comment-search" type="search" placeholder="Tìm trong chat...">
                    <button class="scroll-toggle" id="scroll-toggle" type="button" aria-pressed="false">Tạm dừng cuộn</button>
                </div>
                <div class="filter-chips" role="group" aria-label="Lọc bình luận theo trạng thái">
                    <button class="filter-chip" type="button" data-filter="all" aria-pressed="true">Tất cả</button>
                    <button class="filter-chip" type="button" data-filter="pending_review" aria-pressed="false">Chờ duyệt</button>
                    <button class="filter-chip" type="button" data-filter="published" aria-pressed="false">Đã duyệt</button>
                    @if ($isModerator)
                        <button class="filter-chip" type="button" data-filter="hidden" aria-pressed="false">Đã ẩn</button>
                    @endif
                </div>
            </div>

            <div class="comment-list" id="comment-list" aria-live="polite" aria-relevant="additions text">
                @forelse ($comments as $comment)
                    <article class="comment {{ $comment->status === 'pending_review' ? 'pending-comment' : '' }}"
                        data-comment-id="{{ $comment->id }}" data-status="{{ $comment->status }}">
                        <div class="comment-head">
                            <strong class="comment-author">{{ $comment->status === 'pending_review' ? 'Bình luận của bạn' : ($comment->user?->name ?? $comment->external_author_name ?? 'Khách') }}</strong>
                            @if ($isModerator)
                                <span class="status-chip" data-status="{{ $comment->status }}">{{ $statusLabels[$comment->status] ?? $comment->status }}</span>
                            @endif
                        </div>
                        <p>{{ $comment->status === 'pending_review' ? 'Đang chờ kiểm duyệt' : $comment->body }}</p>
                        <time datetime="{{ $comment->created_at->toIso8601String() }}">{{ $comment->created_at->format('H:i') }}</time>
                        @if ($isModerator)
                            <div class="moderation-quick-actions">
                                @if ($comment->status === 'pending_review')
                                    @foreach (['approve' => 'Duyệt', 'hide' => 'Ẩn'] as $action => $label)
                                        <form method="POST" action="{{ route('moderation.comments.update', [$comment, $action]) }}" data-preserve-tab>
                                            @csrf
                                            @method('PATCH')
                                            <button class="quick-action {{ $action === 'hide' ? 'is-danger' : '' }}" type="submit">{{ $label }}</button>
                                        </form>
                                    @endforeach
                                @elseif ($comment->status === 'hidden')
                                    <form method="POST" action="{{ route('moderation.comments.update', [$comment, 'restore']) }}" data-preserve-tab>
                                        @csrf
                                        @method('PATCH')
                                        <button class="quick-action" type="submit">Khôi phục</button>
                                    </form>
                                @endif
                                <button class="quick-action" type="button" data-history-url="{{ route('moderation.comments.history', $comment) }}">Xem log</button>
                            </div>
                        @endif
                    </article>
                @empty
                    <p class="empty-chat" id="empty-chat">Chưa có bình luận. Hãy bắt đầu cuộc trò chuyện.</p>
                @endforelse
            </div>

            @auth
                <form id="comment-form" class="comment-form">
                    @csrf
                    <label class="sr-only" for="comment-body">Nội dung bình luận</label>
                    <textarea id="comment-body" name="body" rows="2" maxlength="2000" placeholder="Viết bình luận..." required></textarea>
                    <div class="comment-form-footer">
                        <span id="comment-feedback" class="muted" role="status"></span>
                        <button type="submit">Gửi</button>
                    </div>
                    <details class="advanced-toggle">
                        <summary>Tùy chọn nâng cao · Idempotency-Key</summary>
                        <div class="advanced-fields">
                            <label for="idempotency-key">Khóa retry tùy chỉnh (chỉ dùng kiểm thử)</label>
                            <input id="idempotency-key" type="text" maxlength="100" placeholder="Tự tạo an toàn nếu để trống">
                        </div>
                    </details>
                </form>
            @else
                <p class="login-prompt"><a href="{{ route('login') }}">Đăng nhập</a> để tham gia trò chuyện.</p>
            @endauth
        </section>
    </div>

@endsection

@push('overlays')
    @if ($isModerator)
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
    <script src="{{ asset('js/comments.js') }}" defer></script>
@endpush
