@php
    $canReportComment = auth()->check()
        && $comment->user_id !== auth()->id();
    $canBlockCommentAuthor = $comment->user
        && $comment->user->id !== $stream->owner_id
        && $comment->user->id !== auth()->id()
        && ! $comment->user->hasRole('admin')
        && (auth()->user()?->can('manageBlocks', $stream->owner) ?? false);
    $hasActionMenu = $canReportComment
        || $canInspectModeration
        || $canManageComments
        || ($canModerate && in_array($comment->status, ['pending_review', 'hidden'], true))
        || $canBlockCommentAuthor;
@endphp

@if ($hasActionMenu)
<div class="comment-action-wrap" data-comment-action-wrap>
    <button class="comment-menu-trigger" type="button" aria-label="Thao tác với bình luận"
        aria-haspopup="menu" aria-expanded="false" aria-controls="comment-menu-{{ $context }}-{{ $comment->id }}"
        id="comment-menu-trigger-{{ $context }}-{{ $comment->id }}" data-comment-menu-trigger>
        <span aria-hidden="true">⋮</span>
    </button>
    <div class="comment-action-menu" id="comment-menu-{{ $context }}-{{ $comment->id }}" role="menu"
        aria-labelledby="comment-menu-trigger-{{ $context }}-{{ $comment->id }}" hidden>
        @php
            $hasTopModerationActions = $canManageComments
                || $canInspectModeration
                || ($canModerate && in_array($comment->status, ['pending_review', 'hidden'], true));
            $hasBottomViewerActions = $canReportComment || $canBlockCommentAuthor;
        @endphp

        @if ($canManageComments && $comment->status !== 'hidden')
            <form method="POST" action="{{ route('streams.comments.hide', [$stream, $comment]) }}" data-preserve-tab data-comment-mutation="hide" data-mutation-comment-id="{{ $comment->id }}" role="none">
                @csrf
                @method('PATCH')
                <button class="comment-menu-item" type="submit" role="menuitem">
                    <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M17.94 17.94A10.94 10.94 0 0 1 12 20c-7 0-11-8-11-8a21.77 21.77 0 0 1 5.06-6.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a21.8 21.8 0 0 1-2.16 3.19M1 1l22 22"/>
                    </svg>
                    Ẩn bình luận
                </button>
            </form>
        @endif

        @if ($canManageComments)
            <form method="POST" action="{{ route('streams.comments.destroy', [$stream, $comment]) }}" data-confirm-delete data-preserve-tab data-comment-mutation="delete" data-mutation-comment-id="{{ $comment->id }}" role="none">
                @csrf
                @method('DELETE')
                <button class="comment-menu-item is-danger" type="submit" role="menuitem">
                    <svg aria-hidden="true" viewBox="0 0 24 24">
                        <path d="M4 7h16M10 11v6m4-6v6M6 7l1 14h10l1-14M9 7V4h6v3"></path>
                    </svg>
                    Xóa bình luận
                </button>
            </form>
        @endif

        @if ($canModerate && $comment->status === 'pending_review')
            <form method="POST" action="{{ route('moderation.comments.update', ['comment' => $comment, 'action' => 'approve', 'stream_id' => $stream->id]) }}" data-preserve-tab data-comment-mutation="approve" data-mutation-comment-id="{{ $comment->id }}" role="none">
                @csrf
                @method('PATCH')
                <button class="comment-menu-item" type="submit" role="menuitem">Duyệt</button>
            </form>
            @unless ($canManageComments)
                <form method="POST" action="{{ route('moderation.comments.update', ['comment' => $comment, 'action' => 'hide', 'stream_id' => $stream->id]) }}" data-preserve-tab data-comment-mutation="hide" data-mutation-comment-id="{{ $comment->id }}" role="none">
                    @csrf
                    @method('PATCH')
                    <button class="comment-menu-item" type="submit" role="menuitem">
                        <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M17.94 17.94A10.94 10.94 0 0 1 12 20c-7 0-11-8-11-8a21.77 21.77 0 0 1 5.06-6.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a21.8 21.8 0 0 1-2.16 3.19M1 1l22 22"/>
                        </svg>
                        Ẩn bình luận
                    </button>
                </form>
            @endunless
        @elseif ($canModerate && $comment->status === 'hidden')
            <form method="POST" action="{{ route('moderation.comments.update', ['comment' => $comment, 'action' => 'restore', 'stream_id' => $stream->id]) }}" data-preserve-tab data-comment-mutation="restore" data-mutation-comment-id="{{ $comment->id }}" role="none">
                @csrf
                @method('PATCH')
                <button class="comment-menu-item" type="submit" role="menuitem">Khôi phục</button>
            </form>
        @endif

        @if ($canInspectModeration)
            <button class="comment-menu-item" type="button" role="menuitem"
                data-history-url="{{ route('moderation.comments.history', ['comment' => $comment, 'stream_id' => $stream->id]) }}">
                Xem log
            </button>
        @endif

        @if ($hasTopModerationActions && $hasBottomViewerActions)
            <hr role="separator">
        @endif

        @if ($canReportComment)
            <button class="comment-menu-item" type="button" role="menuitem"
                data-report-comment-id="{{ $comment->id }}"
                data-report-url="{{ route('streams.comments.report', [$stream, $comment]) }}"
                data-report-preview="{{ \Illuminate\Support\Str::limit($comment->body, 120) }}">
                <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M4 22V4a1 1 0 0 1 1-1h11l-1.5 4.5L16 12H4"/>
                </svg>
                Báo vi phạm
            </button>
        @endif

        @if ($canBlockCommentAuthor)
            <button class="comment-menu-item is-danger" type="button" role="menuitem"
                data-block-user-id="{{ $comment->user->id }}"
                data-block-user-name="{{ $comment->user->name }}">
                <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="9"/>
                    <path d="m6.5 6.5 11 11"/>
                </svg>
                Chặn người dùng này trên kênh
            </button>
        @endif
    </div>
</div>
@endif
