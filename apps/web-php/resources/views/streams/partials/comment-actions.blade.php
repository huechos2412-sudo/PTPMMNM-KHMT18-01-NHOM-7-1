@php
    $canBlockCommentAuthor = $comment->user
        && $comment->user->id !== $stream->owner_id
        && ! $comment->user->hasRole('admin')
        && auth()->user()?->hasRole('streamer')
        && auth()->id() === $stream->owner_id;
    $hasActionMenu = $canInspectModeration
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
        @if ($canInspectModeration)
            <button class="comment-menu-item" type="button" role="menuitem"
                data-history-url="{{ route('moderation.comments.history', ['comment' => $comment, 'stream_id' => $stream->id]) }}">
                Xem log
            </button>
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
                    <button class="comment-menu-item" type="submit" role="menuitem">Ẩn bình luận</button>
                </form>
            @endunless
        @elseif ($canModerate && $comment->status === 'hidden')
            <form method="POST" action="{{ route('moderation.comments.update', ['comment' => $comment, 'action' => 'restore', 'stream_id' => $stream->id]) }}" data-preserve-tab data-comment-mutation="restore" data-mutation-comment-id="{{ $comment->id }}" role="none">
                @csrf
                @method('PATCH')
                <button class="comment-menu-item" type="submit" role="menuitem">Khôi phục</button>
            </form>
        @endif

        @if ($canManageComments && $comment->status !== 'hidden')
            <form method="POST" action="{{ route('streams.comments.hide', [$stream, $comment]) }}" data-preserve-tab data-comment-mutation="hide" data-mutation-comment-id="{{ $comment->id }}" role="none">
                @csrf
                @method('PATCH')
                <button class="comment-menu-item" type="submit" role="menuitem">Ẩn bình luận</button>
            </form>
        @endif

        @if ($canBlockCommentAuthor)
            <a class="comment-menu-item" href="{{ route('channels.blocks.index', $stream->owner) }}#block-user-form" role="menuitem">
                Chặn người dùng…
            </a>
        @endif

        @if ($canManageComments)
            <hr role="separator">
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
    </div>
</div>
@endif
