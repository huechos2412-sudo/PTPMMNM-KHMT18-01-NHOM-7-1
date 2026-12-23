@extends('layouts.app')

@section('title', 'Hàng chờ kiểm duyệt · LiveGuard')

@section('content')
    @php
        $statusLabels = [
            'published' => 'Đã duyệt',
            'pending_review' => 'Chờ duyệt',
            'hidden' => 'Đã ẩn',
        ];
    @endphp

    <section class="page-heading">
        <div>
            <p class="eyebrow">LIVEGUARD STUDIO</p>
            <h1>Kiểm duyệt bình luận</h1>
            <p class="muted">Hàng chờ được giới hạn trong từng phòng livestream.</p>
        </div>
    </section>

    <form method="GET" action="{{ route('moderation.index') }}" class="filter-form moderation-filters">
        <div class="filter-heading">
            <strong>Bộ lọc</strong>
            <span class="muted">Thu hẹp hàng chờ theo phòng và thời gian</span>
        </div>
        <label>
            Phòng
            <select name="stream_id">
                <option value="">Chọn một phòng</option>
                @foreach ($streams as $stream)
                    <option value="{{ $stream->id }}" @selected($selectedStream->id == $stream->id)>{{ $stream->title }}</option>
                @endforeach
            </select>
        </label>
        <label>
            Trạng thái
            <select name="status">
                <option value="">Tất cả trạng thái</option>
                @foreach (['pending_review' => 'Chờ duyệt', 'hidden' => 'Đã ẩn'] as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label>Từ ngày <input type="date" name="from" value="{{ $filters['from'] ?? '' }}"></label>
        <label>Đến ngày <input type="date" name="to" value="{{ $filters['to'] ?? '' }}"></label>
        <button type="submit">Lọc</button>
        <a class="button-link secondary" href="{{ route('moderation.index', ['stream_id' => $selectedStream->id]) }}">Xóa lọc</a>
    </form>

    <section class="moderation-panel moderation-queue" aria-live="polite" aria-label="Danh sách bình luận">
        @forelse ($comments as $comment)
            <article class="moderation-item">
                <div class="moderation-content">
                    <div class="moderation-item-top">
                        <span class="moderation-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($comment->user?->name ?? $comment->external_author_name ?? 'K', 0, 1)) }}</span>
                        <div class="moderation-author">
                            <strong>{{ $comment->user?->name ?? $comment->external_author_name ?? 'Khách' }}</strong>
                            <span class="muted">{{ $comment->stream->title }} · {{ $comment->created_at->format('d/m/Y H:i') }}</span>
                        </div>
                        <span class="status-chip" data-status="{{ $comment->status }}">
                            {{ $statusLabels[$comment->status] ?? $comment->status }}
                        </span>
                    </div>
                    <p class="moderation-comment-body">{{ $comment->body }}</p>
                    <div class="moderation-metadata">
                        <span>Nguồn: {{ $comment->moderation_source }}</span>
                        @if ($comment->spam_score !== null)
                            <span>Điểm spam: {{ number_format($comment->spam_score, 3) }}</span>
                        @endif
                    </div>
                    @if ($comment->moderationLogs->isNotEmpty())
                        <details class="moderation-history">
                            <summary>Lịch sử kiểm duyệt <span>({{ $comment->moderationLogs->count() }})</span></summary>
                            <ul>
                                @foreach ($comment->moderationLogs as $log)
                                    <li>
                                        <strong>{{ $log->created_at->format('d/m/Y H:i') }} · {{ $log->actor?->name ?? 'Tài khoản đã xóa' }}</strong>
                                        <span>{{ $log->action }} ({{ $statusLabels[$log->old_status] ?? $log->old_status ?? '—' }} → {{ $statusLabels[$log->new_status] ?? $log->new_status ?? '—' }})</span>
                                        @if ($log->old_reason)
                                            <span>Lý do trước: {{ $log->old_reason }}</span>
                                        @endif
                                        @if ($log->new_reason)
                                            <span>Lý do: {{ $log->new_reason }}</span>
                                        @else
                                            <span class="muted">Không có lý do AI trong lịch sử kiểm duyệt.</span>
                                        @endif
                                        @if (isset($log->metadata['applied_threshold']))
                                            <span class="muted">
                                                Score {{ isset($log->metadata['spam_score']) ? number_format((float) $log->metadata['spam_score'], 2) : '—' }}
                                                · Ngưỡng {{ number_format((float) $log->metadata['applied_threshold'], 2) }}
                                                · {{ $log->metadata['threshold_level'] ?? '—' }}
                                                · {{ $log->metadata['source'] ?? '—' }}
                                            </span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                </div>
                <div class="moderation-actions">
                        @if ($comment->status === 'pending_review')
                            <form method="POST" action="{{ route('moderation.comments.update', ['comment' => $comment, 'action' => 'approve', 'stream_id' => $selectedStream->id]) }}">
                                @csrf
                                @method('PATCH')
                                <input name="reason" maxlength="1000" placeholder="Lý do (không bắt buộc)" aria-label="Lý do duyệt">
                                <button class="small-button" type="submit">Duyệt</button>
                            </form>
                        @endif
                        @if ($comment->status === 'hidden')
                            <form method="POST" action="{{ route('moderation.comments.update', ['comment' => $comment, 'action' => 'restore', 'stream_id' => $selectedStream->id]) }}">
                                @csrf
                                @method('PATCH')
                                <input name="reason" maxlength="1000" placeholder="Lý do (không bắt buộc)" aria-label="Lý do khôi phục">
                                <button class="small-button" type="submit">Khôi phục</button>
                            </form>
                        @elseif ($comment->status !== 'hidden')
                            <form method="POST" action="{{ route('moderation.comments.update', ['comment' => $comment, 'action' => 'hide', 'stream_id' => $selectedStream->id]) }}">
                                @csrf
                                @method('PATCH')
                                <input name="reason" maxlength="1000" placeholder="Lý do (không bắt buộc)" aria-label="Lý do ẩn">
                                <button class="danger-button" type="submit">Ẩn</button>
                            </form>
                        @endif
                </div>
            </article>
        @empty
            <p class="muted">Không có bình luận phù hợp bộ lọc.</p>
        @endforelse
        {{ $comments->links() }}
    </section>
@endsection
