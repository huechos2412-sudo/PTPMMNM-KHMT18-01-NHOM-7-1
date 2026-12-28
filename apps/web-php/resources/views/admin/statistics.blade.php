@extends('layouts.app')

@section('title', 'Thống kê kiểm duyệt · LiveGuard')

@section('content')
    <section class="page-heading">
        <h1>Thống kê kiểm duyệt</h1>
        <p class="muted">Tổng hợp trạng thái bình luận, nguồn kiểm duyệt và hoạt động gần đây.</p>
    </section>

    <section class="stats-grid" aria-label="Tổng quan bình luận">
        <article class="stat-card"><strong>{{ $totalComments }}</strong><span>Tổng bình luận</span></article>
        <article class="stat-card"><strong>{{ $statusCounts['published'] ?? 0 }}</strong><span>Đã duyệt</span></article>
        <article class="stat-card"><strong>{{ $statusCounts['pending_review'] ?? 0 }}</strong><span>Chờ kiểm duyệt</span></article>
        <article class="stat-card"><strong>{{ $statusCounts['hidden'] ?? 0 }}</strong><span>Đã ẩn</span></article>
    </section>

    <section class="moderation-panel">
        <h2>Nguồn quyết định</h2>
        <ul>
            <li>AI: {{ $sourceCounts['ai'] ?? 0 }}</li>
            <li>Thủ công: {{ $sourceCounts['manual'] ?? 0 }}</li>
            <li>Dự phòng chờ duyệt: {{ $sourceCounts['fallback_pending'] ?? 0 }}</li>
        </ul>
    </section>

    <section class="moderation-panel">
        <h2>Theo phòng livestream</h2>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Phòng</th><th>Tổng</th><th>Chờ duyệt</th><th>Đã duyệt</th><th>Đã ẩn</th></tr></thead>
                <tbody>
                    @forelse ($streams as $stream)
                        <tr>
                            <td>{{ $stream->title }}</td>
                            <td>{{ $stream->comments_count }}</td>
                            <td>{{ $stream->pending_comments_count }}</td>
                            <td>{{ $stream->published_comments_count }}</td>
                            <td>{{ $stream->hidden_comments_count }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5">Chưa có phòng livestream.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="moderation-panel" id="user-reports">
        <h2>Báo cáo vi phạm từ người dùng ({{ $userReports->count() }})</h2>
        @forelse ($userReports as $report)
            <article class="moderation-item">
                <div>
                    <strong>{{ $report->actor?->name ?? 'Người dùng đã xóa' }}</strong>
                    <span class="muted"> báo cáo bình luận của <strong>{{ $report->comment?->user?->name ?? 'Khách' }}</strong> · {{ $report->created_at?->format('d/m/Y H:i') }}</span>
                    @if ($report->comment)
                        <p>“{{ $report->comment->body }}”</p>
                    @endif
                    <span class="muted">Lý do: {{ $report->new_reason ?: 'Người xem báo vi phạm bình luận.' }}</span>
                    @if ($report->comment?->stream)
                        <div>
                            <a class="quick-action" href="{{ route('streams.show', $report->comment->stream) }}">Mở phòng: {{ $report->comment->stream->title }}</a>
                        </div>
                    @endif
                </div>
            </article>
        @empty
            <p class="muted">Chưa có báo cáo vi phạm nào từ người dùng.</p>
        @endforelse
    </section>

    <section class="moderation-panel">
        <h2>Hoạt động kiểm duyệt gần đây</h2>
        @forelse ($recentLogs as $log)
            <article class="moderation-item">
                <div>
                    <strong>{{ $log->actor?->name ?? 'Tài khoản đã xóa' }}</strong>
                    <span class="muted"> · {{ $log->created_at->format('Y-m-d H:i') }} · {{ $log->comment->stream->title }}</span>
                    <p>{{ $log->action }}: {{ $log->old_status ?? '—' }} → {{ $log->new_status ?? '—' }}</p>
                    @if ($log->old_reason)<span class="muted">Lý do trước: {{ $log->old_reason }} · </span>@endif
                    @if ($log->new_reason)<span class="muted">Lý do: {{ $log->new_reason }}</span>@endif
                </div>
            </article>
        @empty
            <p class="muted">Chưa có hoạt động kiểm duyệt.</p>
        @endforelse
    </section>
@endsection
