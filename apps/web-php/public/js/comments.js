import {
    getAvatarColor,
    getCommentMutationId,
    getExponentialBackoffDelay,
    getPollingDelay,
    isTransientPollingError,
    reconcileCommentNode,
    shouldShowPollingWarning,
} from './chat-optimistic.js';

(() => {
    const app = document.getElementById('stream-app');
    const list = document.getElementById('comment-list');
    if (!app || !list) return;
    const moderationList = document.getElementById('moderation-realtime-list');

    const canModerate = app.dataset.canModerate === 'true';
    const canManageComments = app.dataset.canManageComments === 'true';
    const canInspect = app.dataset.canInspect === 'true';
    const canBlockUsers = app.dataset.canBlockUsers === 'true';
    const currentUserId = Number(app.dataset.currentUserId || 0);
    const currentUserName = (app.dataset.currentUserName || '').trim();
    const streamerId = Number(app.dataset.streamerId || 0);
    const blockUsersUrl = app.dataset.blockUsersUrl || '';
    const blockStoreUrl = app.dataset.blockStoreUrl || '';
    const reportBase = app.dataset.reportBase || '';
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    let isChannelBlocked = false;
    let afterId = Number(app.dataset.afterId || 0);
    let moderationCursor = Number(app.dataset.moderationCursor || 0);
    let polling = false;
    let pollTimer = null;
    let pendingKey = null;
    let pendingBody = null;
    let pendingTempId = null;
    let searchTerm = '';
    let autoScrollPaused = false;
    let newMessageCount = 0;
    let lastFocusedElement = null;
    let activeActionMenu = null;
    let pushConnected = false;
    let pushConnecting = false;
    let pushAbortController = null;
    let pushPollRequested = false;
    let pushFlushTimer = null;
    let pushRetryCount = 0;
    let pollFailureCount = 0;
    let pollWarningFailures = 0;
    const queuedPushEvents = [];
    const clientTempIdsByCommentId = new Map();

    const statusLabels = {
        published: 'Đã duyệt',
        pending_review: 'Chờ duyệt',
        hidden: 'Đã ẩn',
    };

    function findComment(id, container = list) {
        const targetContainer = container instanceof Element
            || container instanceof DocumentFragment
            ? container
            : list;
        if (!targetContainer || typeof targetContainer.querySelectorAll !== 'function') {
            return null;
        }

        return [...targetContainer.querySelectorAll('[data-comment-id]')]
            .find((element) => Number(element.dataset.commentId) === Number(id));
    }

    function updateModerationQueueState() {
        if (!moderationList) return;
        const pendingCount = moderationList.querySelectorAll('[data-status="pending_review"]').length;
        const count = document.querySelector('[data-moderation-count]');
        if (count) count.textContent = pendingCount ? String(pendingCount) : '';
        const empty = document.getElementById('moderation-queue-empty');
        if (empty) empty.hidden = moderationList.querySelectorAll('[data-comment-id]').length > 0;
    }

    function nearBottom() {
        return list.scrollHeight - list.scrollTop - list.clientHeight < 70;
    }

    function setConnection(state, label) {
        const badge = document.getElementById('live-connection');
        if (!badge) return;
        badge.dataset.state = state;
        const text = badge.querySelector('span:last-child');
        if (text) text.textContent = label;
    }

    function markConnectionHealthy() {
        pollFailureCount = 0;
        pollWarningFailures = 0;
        const pollFeedback = document.getElementById('chat-poll-feedback');
        if (pollFeedback) {
            pollFeedback.hidden = true;
            pollFeedback.textContent = '';
            pollFeedback.removeAttribute('title');
        }
        setConnection('connected', pushConnected ? 'Chat realtime' : 'Kết nối ổn định');
    }

    function findOptimisticComment(tempId) {
        return [...app.querySelectorAll('[data-client-temp-id]')]
            .find((element) => element.dataset.clientTempId === tempId);
    }

    function removeOptimisticComment(tempId) {
        findOptimisticComment(tempId)?.remove();
        updateVisibleComments();
    }

    function renderOptimisticComment(tempId, body) {
        removeOptimisticComment(tempId);
        const wasAtBottom = nearBottom();
        const article = document.createElement('article');
        article.className = 'comment is-optimistic';
        article.dataset.clientTempId = tempId;

        const head = document.createElement('div');
        head.className = 'comment-head';
        const displayName = currentUserName || 'Bạn';
        const author = document.createElement('strong');
        author.className = 'comment-author';
        author.textContent = displayName;
        const avatar = document.createElement('span');
        avatar.className = 'comment-avatar';
        avatar.setAttribute('aria-hidden', 'true');
        avatar.textContent = initials(displayName);
        avatar.style.backgroundColor = getAvatarColor(currentUserId, displayName);
        const state = document.createElement('span');
        state.className = 'comment-send-state';
        state.textContent = 'Đang gửi...';
        const content = document.createElement('p');
        content.className = 'comment-body';
        content.textContent = body;
        head.append(avatar, author, content, state);
        article.append(head);
        list.append(article);
        applyFilters();
        if (wasAtBottom && !autoScrollPaused) {
            list.scrollTop = list.scrollHeight;
        } else {
            newMessageCount += 1;
            updateNewMessagesButton();
        }
    }

    function addActionForm(parent, commentId, action, label, danger = false) {
        const form = document.createElement('form');
        form.method = 'POST';
        const url = new URL(`${app.dataset.moderationBase}/${commentId}/${action}`, window.location.origin);
        url.searchParams.set('stream_id', app.dataset.streamId);
        form.action = url.toString();
        form.dataset.mutationCommentId = String(commentId);
        form.dataset.preserveTab = '';
        form.dataset.commentMutation = action;
        form.setAttribute('role', 'none');

        const token = document.createElement('input');
        token.type = 'hidden';
        token.name = '_token';
        token.value = csrf;
        const method = document.createElement('input');
        method.type = 'hidden';
        method.name = '_method';
        method.value = 'PATCH';
        const button = document.createElement('button');
        button.type = 'submit';
        button.className = `comment-menu-item${danger ? ' is-danger' : ''}`;
        button.setAttribute('role', 'menuitem');
        button.textContent = label;
        form.append(token, method, button);
        parent.append(form);
    }

    function addHistoryButton(parent, commentId) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'comment-menu-item';
        button.setAttribute('role', 'menuitem');
        const url = new URL(`${app.dataset.moderationBase}/${commentId}/history`, window.location.origin);
        url.searchParams.set('stream_id', app.dataset.streamId);
        button.dataset.historyUrl = url.toString();
        button.textContent = 'Xem log';
        parent.append(button);
    }

    function addManualCommentAction(parent, commentId, action, label, danger = false) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.setAttribute('role', 'none');
        form.dataset.mutationCommentId = String(commentId);
        form.dataset.preserveTab = '';
        form.dataset.commentMutation = action;
        if (action === 'delete') form.dataset.confirmDelete = '';
        form.action = action === 'hide'
            ? `${window.location.origin}/streams/${app.dataset.streamId}/comments/${commentId}/hide`
            : `${window.location.origin}/streams/${app.dataset.streamId}/comments/${commentId}`;

        const token = document.createElement('input');
        token.type = 'hidden';
        token.name = '_token';
        token.value = csrf;
        const method = document.createElement('input');
        method.type = 'hidden';
        method.name = '_method';
        method.value = action === 'delete' ? 'DELETE' : 'PATCH';
        const button = document.createElement('button');
        button.type = 'submit';
        button.className = `comment-menu-item${danger ? ' is-danger' : ''}`;
        button.setAttribute('role', 'menuitem');
        button.textContent = label;
        form.append(token, method, button);
        parent.append(form);
    }

    function addMenuSeparator(menu) {
        const separator = document.createElement('hr');
        separator.setAttribute('role', 'separator');
        menu.append(separator);
    }

    function canReportAuthor(comment) {
        const authorId = Number(comment?.author_id || 0);
        return currentUserId > 0
            && Boolean(reportBase)
            && authorId !== currentUserId;
    }

    function canBlockAuthor(comment) {
        const authorId = Number(comment?.author_id || 0);
        return canBlockUsers
            && Boolean(blockStoreUrl)
            && authorId > 0
            && authorId !== streamerId
            && authorId !== currentUserId
            && comment?.author_badge !== 'Admin';
    }

    function applyChannelBlockedState(message) {
        const text = message || 'Bạn đã bị chặn bình luận trên kênh này.';
        if (isChannelBlocked) return;
        isChannelBlocked = true;
        window.clearTimeout(pollTimer);
        pollTimer = null;
        pushAbortController?.abort();
        pushConnected = false;

        const form = document.getElementById('comment-form');
        const input = document.getElementById('comment-body');
        const submitButton = form?.querySelector('button[type="submit"]');
        const feedback = document.getElementById('comment-feedback');
        if (input) {
            input.disabled = true;
            input.value = '';
            input.placeholder = 'Bạn đã bị chặn bình luận trên kênh này.';
        }
        if (submitButton) submitButton.disabled = true;
        if (feedback) feedback.textContent = text;

        if (form && !document.getElementById('chat-blocked-banner')) {
            const banner = document.createElement('div');
            banner.className = 'chat-blocked-banner';
            banner.id = 'chat-blocked-banner';
            banner.setAttribute('role', 'alert');
            banner.textContent = text;
            form.parentElement?.insertBefore(banner, form);
        }

        setConnection('disconnected', 'Đã bị chặn');
        showToast(text, 'error');
    }

    async function blockUserFromComment(userId, userName) {
        if (!canBlockUsers || !blockStoreUrl) return;
        const confirmed = window.confirm(`Chặn người dùng "${userName}" trên kênh này?`);
        if (!confirmed) return;

        try {
            const response = await fetch(blockStoreUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({
                    blocked_user_id: Number(userId),
                    duration: 'permanent',
                }),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
                const validationMsg = payload?.errors?.email?.[0] || payload?.errors?.blocked_user_id?.[0];
                throw new Error(validationMsg || payload?.message || 'Không thể chặn người dùng.');
            }
            showToast(payload?.message || `Đã chặn ${userName} khỏi kênh.`);
        } catch (error) {
            showToast(error?.message || 'Không thể chặn người dùng.', 'error');
        }
    }

    function createMenuSvg(paths) {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '2');
        svg.setAttribute('stroke-linecap', 'round');
        svg.setAttribute('stroke-linejoin', 'round');
        paths.forEach((attrs) => {
            const el = document.createElementNS('http://www.w3.org/2000/svg', attrs.tag);
            Object.entries(attrs).forEach(([k, v]) => {
                if (k !== 'tag') el.setAttribute(k, v);
            });
            svg.append(el);
        });
        return svg;
    }

    function createCommentActionMenu(comment) {
        const items = [];
        if (canReportAuthor(comment)) items.push('report');
        if (canBlockAuthor(comment)) items.push('block-user');
        if (canInspect) items.push('history');
        if (canModerate && comment.status === 'pending_review') {
            items.push('approve');
            if (!canManageComments) items.push('moderate-hide');
        } else if (canModerate && comment.status === 'hidden') {
            items.push('restore');
        }
        if (canManageComments && comment.status !== 'hidden') items.push('manual-hide');
        if (canManageComments) items.push('delete');
        if (!items.length) return null;

        const wrap = document.createElement('div');
        wrap.className = 'comment-action-wrap';
        wrap.dataset.commentActionWrap = '';

        const trigger = document.createElement('button');
        trigger.className = 'comment-menu-trigger';
        trigger.type = 'button';
        trigger.id = `comment-menu-trigger-chat-${comment.id}`;
        trigger.setAttribute('aria-label', 'Thao tác với bình luận');
        trigger.setAttribute('aria-haspopup', 'menu');
        trigger.setAttribute('aria-expanded', 'false');
        trigger.dataset.commentMenuTrigger = '';

        const icon = document.createElement('span');
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = '⋮';
        trigger.append(icon);

        const menu = document.createElement('div');
        menu.className = 'comment-action-menu';
        menu.id = `comment-menu-chat-${comment.id}`;
        menu.setAttribute('role', 'menu');
        menu.setAttribute('aria-labelledby', trigger.id);
        menu.hidden = true;
        trigger.setAttribute('aria-controls', menu.id);

        const hasQuickActions = canReportAuthor(comment) || canBlockAuthor(comment);
        const hasModerationActions = canInspect
            || (canModerate && (comment.status === 'pending_review' || comment.status === 'hidden'))
            || canManageComments;

        if (canReportAuthor(comment)) {
            const reportButton = document.createElement('button');
            reportButton.type = 'button';
            reportButton.className = 'comment-menu-item';
            reportButton.setAttribute('role', 'menuitem');
            reportButton.dataset.reportCommentId = String(comment.id);
            reportButton.dataset.reportUrl = `${reportBase}/${comment.id}/report`;
            reportButton.dataset.reportPreview = (comment.body || '').slice(0, 120);
            reportButton.append(
                createMenuSvg([{ tag: 'path', d: 'M4 22V4a1 1 0 0 1 1-1h11l-1.5 4.5L16 12H4' }]),
                document.createTextNode('Báo vi phạm'),
            );
            menu.append(reportButton);
        }
        if (canBlockAuthor(comment)) {
            const blockButton = document.createElement('button');
            blockButton.type = 'button';
            blockButton.className = 'comment-menu-item is-danger';
            blockButton.setAttribute('role', 'menuitem');
            blockButton.dataset.blockUserId = String(comment.author_id);
            blockButton.dataset.blockUserName = comment.author || 'người dùng';
            blockButton.append(
                createMenuSvg([
                    { tag: 'circle', cx: '12', cy: '12', r: '9' },
                    { tag: 'path', d: 'm6.5 6.5 11 11' },
                ]),
                document.createTextNode('Chặn người dùng này trên kênh'),
            );
            menu.append(blockButton);
        }
        if (hasQuickActions && hasModerationActions) {
            addMenuSeparator(menu);
        }
        if (canInspect) addHistoryButton(menu, comment.id);
        if (canModerate && comment.status === 'pending_review') {
            addActionForm(menu, comment.id, 'approve', 'Duyệt');
            if (!canManageComments) addActionForm(menu, comment.id, 'hide', 'Ẩn bình luận', true);
        } else if (canModerate && comment.status === 'hidden') {
            addActionForm(menu, comment.id, 'restore', 'Khôi phục');
        }
        if (canManageComments && comment.status !== 'hidden') {
            addManualCommentAction(menu, comment.id, 'hide', 'Ẩn bình luận');
        }
        if (canManageComments) {
            if (menu.childElementCount) addMenuSeparator(menu);
            addManualCommentAction(menu, comment.id, 'delete', 'Xóa bình luận', true);
        }

        wrap.append(trigger, menu);
        return wrap;
    }

    function getActionMenuItems(menu) {
        return [...menu.querySelectorAll('[role="menuitem"]:not(:disabled)')];
    }

    function positionActionMenu() {
        if (!activeActionMenu) return;
        const { menu, trigger } = activeActionMenu;
        const triggerRect = trigger.getBoundingClientRect();
        const gutter = 8;
        const width = Math.min(196, window.innerWidth - gutter * 2);

        menu.style.width = `${width}px`;
        menu.style.maxHeight = `${Math.max(120, window.innerHeight - gutter * 2)}px`;
        const menuRect = menu.getBoundingClientRect();
        const left = Math.max(
            gutter,
            Math.min(triggerRect.right - width, window.innerWidth - width - gutter),
        );
        const below = triggerRect.bottom + 6;
        const top = below + menuRect.height <= window.innerHeight - gutter
            ? below
            : Math.max(gutter, triggerRect.top - menuRect.height - 6);

        menu.style.left = `${left}px`;
        menu.style.top = `${top}px`;
    }

    function closeActionMenu(returnFocus = false) {
        if (!activeActionMenu) return;
        const { menu, trigger, origin } = activeActionMenu;
        menu.hidden = true;
        menu.style.removeProperty('width');
        menu.style.removeProperty('max-height');
        menu.style.removeProperty('left');
        menu.style.removeProperty('top');
        trigger.setAttribute('aria-expanded', 'false');
        if (origin.isConnected) origin.append(menu);
        activeActionMenu = null;
        if (returnFocus && trigger.isConnected) trigger.focus();
    }

    function openActionMenu(trigger) {
        const wrap = trigger.closest('[data-comment-action-wrap]');
        const menu = wrap?.querySelector('[role="menu"]');
        if (!wrap || !menu) return;
        if (activeActionMenu?.trigger === trigger) {
            closeActionMenu();
            return;
        }
        closeActionMenu();
        activeActionMenu = { menu, trigger, origin: wrap };
        trigger.setAttribute('aria-expanded', 'true');
        document.body.append(menu);
        menu.hidden = false;
        positionActionMenu();
        getActionMenuItems(menu)[0]?.focus();
    }

    function updateNewMessagesButton() {
        const button = document.getElementById('new-messages-button');
        if (!button) return;
        button.textContent = newMessageCount > 1
            ? `${newMessageCount} tin nhắn mới bên dưới`
            : 'Tin nhắn mới bên dưới';
        button.hidden = newMessageCount === 0;
    }

    function initials(name) {
        return (name || 'K').trim().slice(0, 1).toLocaleUpperCase('vi');
    }

    function avatarColor(authorId, name) {
        return getAvatarColor(authorId, name);
    }

    function renderComment(comment, targetList = list) {
        targetList = targetList instanceof Element
            || targetList instanceof DocumentFragment
            ? targetList
            : list;
        const isOwnPendingComment = comment.status === 'pending_review'
            && Number(comment.author_id) === currentUserId;
        if (comment.status !== 'published' && !canInspect && !isOwnPendingComment) {
            findComment(comment.id)?.remove();
            updateVisibleComments();
            return;
        }
        if (comment.status === 'hidden' && !canInspect) {
            findComment(comment.id)?.remove();
            updateVisibleComments();
            return;
        }

        if (comment.status === 'published' && targetList === list) {
            if (moderationList) findComment(comment.id, moderationList)?.remove();
            updateModerationQueueState();
        } else if (targetList !== list) {
            findComment(comment.id, list)?.remove();
            updateVisibleComments();
        }

        const wasAtBottom = targetList === list && nearBottom();
        if (
            activeActionMenu
            && Number(activeActionMenu.trigger.closest('[data-comment-id]')?.dataset.commentId) === Number(comment.id)
        ) {
            closeActionMenu();
        }
        const previousScrollTop = targetList.scrollTop;
        const previousScrollHeight = targetList.scrollHeight;
        let element = findComment(comment.id, targetList);
        const clientTempId = clientTempIdsByCommentId.get(String(comment.id));
        const optimisticElement = clientTempId ? findOptimisticComment(clientTempId) : null;
        if (element || optimisticElement) {
            element = reconcileCommentNode(element, optimisticElement, comment.id);
            if (element.parentElement !== targetList) targetList.append(element);
            clientTempIdsByCommentId.delete(String(comment.id));
        }
        const isNew = !element;
        let insertedBefore = false;
        if (!element) {
            element = document.createElement('article');
            element.className = targetList === list ? 'comment' : 'moderation-item';
            element.dataset.commentId = String(comment.id);
            const nextComment = [...targetList.querySelectorAll('[data-comment-id]')]
                .find((item) => Number(item.dataset.commentId) > Number(comment.id));
            if (nextComment) {
                insertedBefore = true;
                targetList.insertBefore(element, nextComment);
            } else {
                targetList.append(element);
            }
        }

        element.classList.toggle('pending-comment', comment.status === 'pending_review');
        element.dataset.status = comment.status;
        element.replaceChildren();

        const head = document.createElement('div');
        head.className = 'comment-head';
        const authorName = comment.author || currentUserName || 'Bạn';
        const avatar = document.createElement('span');
        avatar.className = 'comment-avatar';
        avatar.setAttribute('aria-hidden', 'true');
        avatar.textContent = initials(authorName);
        avatar.style.backgroundColor = avatarColor(comment.author_id, authorName);
        let author;
        if (targetList === list && (canBlockAuthor(comment) || canReportAuthor(comment))) {
            author = document.createElement('button');
            author.type = 'button';
            author.className = 'comment-author comment-author-button';
            author.dataset.openCommentMenu = '';
            author.title = `Mở thao tác cho ${authorName}`;
            author.textContent = authorName;
        } else {
            author = document.createElement('strong');
            author.className = 'comment-author';
            author.textContent = authorName;
        }
        head.append(avatar, author);

        if (comment.author_badge) {
            const badge = document.createElement('span');
            badge.className = `author-badge${comment.author_badge === 'Moderator' || comment.author_badge === 'Admin' ? ' is-moderator' : ''}`;
            badge.textContent = comment.author_badge;
            head.append(badge);
        }

        if (canInspect && comment.status !== 'published') {
            const chip = document.createElement('span');
            chip.className = 'status-chip';
            chip.dataset.status = comment.status;
            chip.textContent = statusLabels[comment.status] || comment.status;
            head.append(chip);
        }
        const actionMenu = createCommentActionMenu(comment);
        const content = document.createElement('p');
        content.className = targetList === list ? 'comment-body' : '';
        content.textContent = comment.body || '';
        if (targetList === list) {
            head.append(content);
            if (actionMenu) head.append(actionMenu);
            element.append(head);
        } else {
            if (actionMenu) head.append(actionMenu);
            const contentParent = document.createElement('div');
            contentParent.className = 'moderation-content';
            contentParent.append(head, content);
            element.append(contentParent);
            if (comment.created_at) {
                const time = document.createElement('time');
                time.dateTime = comment.created_at;
                time.textContent = new Date(comment.created_at).toLocaleTimeString('vi-VN', {
                    hour: '2-digit',
                    minute: '2-digit',
                });
                contentParent.append(time);
            }
        }

        if (targetList === list) {
            applyFilters();
            updateVisibleComments();
        } else {
            updateModerationQueueState();
        }
        if (wasAtBottom && !autoScrollPaused) {
            list.scrollTop = list.scrollHeight;
            newMessageCount = 0;
            updateNewMessagesButton();
        } else if (isNew && insertedBefore) {
            targetList.scrollTop = previousScrollTop + (targetList.scrollHeight - previousScrollHeight);
        } else if (isNew && comment.status === 'published' && !element.hidden) {
            newMessageCount += 1;
            updateNewMessagesButton();
        }
    }

    function removeComment(id) {
        const elements = [...app.querySelectorAll('[data-comment-id]')]
            .filter((element) => Number(element.dataset.commentId) === Number(id));
        if (!elements.length) return;
        if (activeActionMenu && Number(activeActionMenu.trigger.closest('[data-comment-id]')?.dataset.commentId) === Number(id)) {
            closeActionMenu();
        }
        elements.forEach((element) => {
            if (element.dataset.removing === 'true') return;
            element.dataset.removing = 'true';
            element.classList.add('comment-removing');
            window.setTimeout(() => {
                const adjustment = scrollCompensationFor([element]);
                element.remove();
                list.scrollTop = Math.max(0, list.scrollTop - adjustment);
                updateVisibleComments();
                updateModerationQueueState();
            }, 150);
        });
    }

    function scrollCompensationFor(elements) {
        const viewportTop = list.getBoundingClientRect().top + list.clientTop;
        return elements
            .filter((element) => (
                list.contains(element)
                && !element.hidden
                && element.getBoundingClientRect().bottom <= viewportTop
            ))
            .reduce((total, element) => total + element.getBoundingClientRect().height, 0);
    }

    function snapshotCommentNodes(id) {
        return [...app.querySelectorAll('[data-comment-id]')]
            .filter((element) => Number(element.dataset.commentId) === Number(id))
            .map((element) => ({
                parent: element.parentNode,
                nextSibling: element.nextSibling,
                clone: element.cloneNode(true),
            }));
    }

    function restoreCommentNodes(id, snapshots, scrollTop) {
        app.querySelectorAll('[data-comment-id]').forEach((element) => {
            if (Number(element.dataset.commentId) === Number(id)) element.remove();
        });
        snapshots.forEach(({ parent, nextSibling, clone }) => {
            if (!parent?.isConnected) return;
            const anchor = nextSibling?.parentNode === parent ? nextSibling : null;
            parent.insertBefore(clone, anchor);
        });
        list.scrollTop = scrollTop;
        applyFilters();
    }

    function setCommentStatus(id, status) {
        const elements = [...app.querySelectorAll('[data-comment-id]')]
            .filter((element) => Number(element.dataset.commentId) === Number(id));
        elements.forEach((element) => {
            if (status === 'published' && element.classList.contains('moderation-item')) {
                element.remove();
                return;
            }
            if (status === 'hidden' && !element.classList.contains('moderation-item')) {
                element.remove();
                return;
            }
            element.dataset.status = status;
            element.classList.toggle('pending-comment', status === 'pending_review');
            element.querySelectorAll('.status-chip').forEach((chip) => {
                chip.dataset.status = status;
                chip.textContent = statusLabels[status] || status;
            });
        });
        applyFilters();
        updateModerationQueueState();
    }

    function updateVisibleComments() {
        const comments = [...list.querySelectorAll('[data-comment-id]')];
        const empty = document.getElementById('empty-chat');
        if (empty) empty.hidden = comments.length > 0;
        const noMatches = document.getElementById('comment-search-empty');
        const hasVisible = comments.some((comment) => !comment.hidden);
        if (!hasVisible && comments.length > 0) {
            if (!noMatches) {
                const message = document.createElement('p');
                message.className = 'comment-search-empty';
                message.id = 'comment-search-empty';
                message.textContent = 'Không có bình luận khớp bộ lọc.';
                list.append(message);
            }
        } else {
            noMatches?.remove();
        }
    }

    function applyFilters() {
        list.querySelectorAll('[data-comment-id]').forEach((comment) => {
            const matchesSearch = !searchTerm || comment.textContent.toLocaleLowerCase('vi')
                .includes(searchTerm.toLocaleLowerCase('vi'));
            comment.hidden = !matchesSearch;
        });
        updateVisibleComments();
    }

    function retryAfterMilliseconds(value) {
        if (!value) return 0;
        const seconds = Number(value);
        if (Number.isFinite(seconds)) return Math.max(0, seconds * 1000);
        const timestamp = Date.parse(value);
        return Number.isNaN(timestamp) ? 0 : Math.max(0, timestamp - Date.now());
    }

    async function poll() {
        if (polling || isChannelBlocked) return;
        polling = true;
        let retryDelayMs = 0;
        let pollTimedOut = false;
        const controller = new AbortController();
        const timeoutId = window.setTimeout(() => {
            pollTimedOut = true;
            controller.abort();
        }, 10000);
        try {
            const url = new URL(app.dataset.pollUrl, window.location.origin);
            url.searchParams.set('after_id', String(afterId));
            url.searchParams.set('after_moderation_log_id', String(moderationCursor));
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller.signal,
            });
            if (!response.ok) {
                const errorData = await response.json().catch(() => ({}));
                if (response.status === 403 && errorData?.is_blocked) {
                    applyChannelBlockedState(errorData.message);
                    return;
                }
                const error = new Error('Comment polling request failed.');
                error.httpStatus = response.status;
                error.retryAfterMs = retryAfterMilliseconds(response.headers.get('Retry-After'));
                throw error;
            }

            const data = await response.json();
            if (
                !data
                || !Array.isArray(data.comments)
                || !Array.isArray(data.comment_updates)
                || !Array.isArray(data.moderation_comments)
                || !Array.isArray(data.removed_ids)
            ) {
                const error = new Error('Comment polling response is invalid.');
                error.code = 'invalid_response';
                throw error;
            }
            data.comments.forEach((comment) => renderComment(comment, list));
            data.comment_updates.forEach((comment) => renderComment(comment, list));
            data.moderation_comments.forEach((comment) => {
                if (moderationList) renderComment(comment, moderationList);
            });
            data.removed_ids.forEach(removeComment);
            (data.deleted_ids || []).forEach(removeComment);
            afterId = Math.max(afterId, Number(data.next_after_id || afterId));
            moderationCursor = Math.max(
                moderationCursor,
                Number(data.next_moderation_log_id || moderationCursor),
            );
            app.dataset.afterId = String(afterId);
            app.dataset.moderationCursor = String(moderationCursor);
            const viewerCountEl = document.querySelector('[data-viewer-count]');
            if (viewerCountEl && viewerCountEl.dataset.isLive === '1' && typeof data.active_viewers === 'number') {
                viewerCountEl.textContent = data.active_viewers > 0
                    ? `${data.active_viewers.toLocaleString('vi-VN')} đang xem`
                    : 'Đang phát trực tiếp';
            }
            markConnectionHealthy();
            updateVisibleComments();
            updateModerationQueueState();
        } catch (error) {
            const transientFailure = isTransientPollingError(error);
            pollFailureCount = transientFailure
                ? Math.min(5, pollFailureCount + 1)
                : 0;
            pollWarningFailures = transientFailure
                ? Math.min(3, pollWarningFailures + 1)
                : 0;
            const backoffDelay = transientFailure
                ? Math.max(
                    getExponentialBackoffDelay(pollFailureCount),
                    getPollingDelay(pushConnected, document.hidden),
                )
                : Math.max(5000, getPollingDelay(false, document.hidden));
            retryDelayMs = error.httpStatus === 429 && Number(error.retryAfterMs) > 0
                ? Math.max(backoffDelay, Number(error.retryAfterMs))
                : Math.min(30000, Math.max(backoffDelay, Number(error.retryAfterMs) || 0));
            const errorCode = Number.isInteger(error.httpStatus)
                ? String(error.httpStatus)
                : (pollTimedOut || error.name === 'AbortError'
                    ? 'timeout'
                    : (error.code === 'invalid_response'
                        ? 'data'
                        : (error instanceof TypeError ? 'offline' : 'error')));
            const retrySeconds = Math.max(1, Math.ceil(retryDelayMs / 1000));
            const pollFeedback = document.getElementById('chat-poll-feedback');
            if (pollFeedback && shouldShowPollingWarning(pollWarningFailures)) {
                pollFeedback.textContent = `${errorCode} · ${retrySeconds}s`;
                pollFeedback.title = `Không đồng bộ được bình luận (${errorCode}); thử lại sau ${retrySeconds} giây.`;
                pollFeedback.hidden = false;
            } else if (pollFeedback) {
                pollFeedback.hidden = true;
            }
            if (shouldShowPollingWarning(pollWarningFailures)) {
                setConnection('disconnected', 'Đang đồng bộ lại');
            }
        } finally {
            window.clearTimeout(timeoutId);
            polling = false;
            if (!isChannelBlocked) {
                const delay = retryDelayMs > 0
                    ? retryDelayMs
                    : (pushPollRequested ? 0 : getPollingDelay(pushConnected, document.hidden));
                pushPollRequested = false;
                pollTimer = window.setTimeout(poll, delay);
            }
        }
    }

    function requestPoll() {
        if (polling) {
            pushPollRequested = true;
            return;
        }
        window.clearTimeout(pollTimer);
        pollTimer = window.setTimeout(poll, 0);
    }

    function handlePushEvent(eventName, data) {
        if (Number(data.stream_id) !== Number(app.dataset.streamId)) return;
        if (eventName === 'resync_required') {
            requestPoll();
            return;
        }

        queuedPushEvents.push({ eventName, data });
        if (pushFlushTimer !== null) return;
        pushFlushTimer = window.setTimeout(() => {
            pushFlushTimer = null;
            queuedPushEvents.splice(0).forEach(({ eventName: queuedName, data: queuedData }) => {
                if (queuedData.comment_id && queuedData.client_temp_id) {
                    clientTempIdsByCommentId.set(String(queuedData.comment_id), queuedData.client_temp_id);
                }
                if (
                    queuedData.client_temp_id
                    && queuedData.status === 'pending_review'
                    && !canInspect
                ) {
                    removeOptimisticComment(queuedData.client_temp_id);
                    clientTempIdsByCommentId.delete(String(queuedData.comment_id));
                    const feedback = document.getElementById('comment-feedback');
                    if (feedback) feedback.textContent = 'Bình luận đã được tiếp nhận và đang chờ kiểm duyệt.';
                }
                if (queuedName === 'user.blocked' && Number(queuedData.author_id) === currentUserId) {
                    applyChannelBlockedState(queuedData.reason);
                    return;
                }
                if (queuedName === 'stream.status_changed') {
                    const livePill = document.querySelector('.live-pill');
                    if (livePill && queuedData.stream_status) {
                        livePill.textContent = queuedData.stream_status === 'live' ? 'TRỰC TIẾP' : 'ĐÃ KẾT THÚC';
                        livePill.classList.toggle('is-live', queuedData.stream_status === 'live');
                    }
                }
            });
            requestPoll();
        }, 80);
    }

    function parseSseFrame(frame) {
        let eventName = 'message';
        const dataLines = [];
        frame.split('\n').forEach((line) => {
            if (line.startsWith('event:')) eventName = line.slice(6).trim();
            if (line.startsWith('data:')) dataLines.push(line.slice(5).trim());
        });
        if (!dataLines.length) return;
        try {
            handlePushEvent(eventName, JSON.parse(dataLines.join('\n')));
        } catch {
            requestPoll();
        }
    }

    async function refreshPushToken() {
        const response = await fetch(app.dataset.pushTokenUrl, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            cache: 'no-store',
        });
        if (!response.ok) {
            const error = new Error('Push token refresh failed.');
            error.httpStatus = response.status;
            throw error;
        }
        const settings = await response.json();
        if (!settings.url || !settings.token) throw new Error('Kênh realtime chưa được cấu hình.');
        app.dataset.pushUrl = settings.url;
        app.dataset.pushToken = settings.token;
    }

    async function connectPush() {
        if (!app.dataset.pushUrl || !app.dataset.pushToken || pushConnecting) return;
        pushConnecting = true;
        try {
            while (true) {
                const controller = new AbortController();
                let pushFailureCode = 'offline';
                pushAbortController = controller;
                try {
                    const response = await fetch(app.dataset.pushUrl, {
                        headers: {
                            Accept: 'text/event-stream',
                            Authorization: `Bearer ${app.dataset.pushToken}`,
                        },
                        cache: 'no-store',
                        signal: controller.signal,
                    });
                    if (response.status === 401) {
                        await refreshPushToken();
                        const error = new Error('Push token refreshed.');
                        error.httpStatus = 401;
                        throw error;
                    }
                    if (response.status === 403) {
                        pushFailureCode = '403';
                        return;
                    }
                    if (!response.ok || !response.body) {
                        const error = new Error('Push stream unavailable.');
                        error.httpStatus = response.status;
                        throw error;
                    }

                    pushConnected = true;
                    pushRetryCount = 0;
                    setConnection('connected', 'Chat realtime');
                    requestPoll();
                    const reader = response.body.getReader();
                    const decoder = new TextDecoder();
                    let buffer = '';
                    while (true) {
                        const { value, done } = await reader.read();
                        if (done) break;
                        buffer += decoder.decode(value, { stream: true }).replace(/\r\n/g, '\n');
                        let frameEnd = buffer.indexOf('\n\n');
                        while (frameEnd !== -1) {
                            parseSseFrame(buffer.slice(0, frameEnd));
                            buffer = buffer.slice(frameEnd + 2);
                            frameEnd = buffer.indexOf('\n\n');
                        }
                    }
                } catch (error) {
                    if (controller.signal.aborted) return;
                    if (error.name === 'AbortError') return;
                    pushFailureCode = Number.isInteger(error.httpStatus)
                        ? String(error.httpStatus)
                        : 'offline';
                } finally {
                    if (pushAbortController === controller) pushAbortController = null;
                    pushConnected = false;
                    if (!controller.signal.aborted) {
                        setConnection('disconnected', `Push ${pushFailureCode} · polling`);
                        requestPoll();
                    }
                }

                pushRetryCount = Math.min(5, pushRetryCount + 1);
                await new Promise((resolve) => window.setTimeout(
                    resolve,
                    getExponentialBackoffDelay(pushRetryCount),
                ));
            }
        } finally {
            pushConnecting = false;
        }
    }

    function createIdempotencyKey() {
        if (window.crypto?.randomUUID) return window.crypto.randomUUID();
        return `lg-${Date.now()}-${Math.random().toString(16).slice(2)}`;
    }

    function createClientTempId() {
        if (window.crypto?.randomUUID) return window.crypto.randomUUID();
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (character) => {
            const random = Math.random() * 16 | 0;
            return (character === 'x' ? random : (random & 0x3 | 0x8)).toString(16);
        });
    }

    function showToast(message, type = 'success') {
        const toast = document.createElement('div');
        toast.className = `toast runtime-toast toast-${type}`;
        toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
        toast.textContent = message;
        document.querySelector('.site-main')?.append(toast);
        window.setTimeout(() => toast.remove(), 6500);
    }

    function commentRequestErrorMessage(error) {
        const status = error.httpStatus;
        if (status === 401) return '401 · Phiên đăng nhập hết hạn. Hãy đăng nhập lại.';
        if (status === 403) return '403 · Bạn không có quyền gửi bình luận trong phòng này.';
        if (status === 419) return '419 · Phiên bảo mật hết hạn. Hãy tải lại trang.';
        if (status === 422) return `422 · ${error.validationMessage || 'Nội dung bình luận không hợp lệ.'}`;
        if (status === 429) {
            const retrySeconds = Math.max(1, Math.ceil((Number(error.retryAfterMs) || 0) / 1000));
            return `429 · Gửi quá nhanh. Thử lại sau ${retrySeconds}s.`;
        }
        if (Number.isInteger(status) && status >= 500) {
            return `${status} · Máy chủ lỗi. Bình luận đã được khôi phục; hãy thử lại.`;
        }
        if (Number.isInteger(status)) return `HTTP ${status} · Không thể gửi bình luận.`;
        if (error instanceof TypeError || navigator.onLine === false) {
            return 'offline · Không kết nối được. Bình luận đã được khôi phục.';
        }
        return 'Lỗi · Không thể gửi bình luận. Hãy thử lại.';
    }

    document.getElementById('comment-form')?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (isChannelBlocked) return;
        const form = event.currentTarget;
        const input = form.elements.body;
        const button = form.querySelector('button[type="submit"]');
        const feedback = document.getElementById('comment-feedback');
        const customKey = document.getElementById('idempotency-key')?.value.trim();
        const body = input.value;

        if (!body.trim()) {
            input.setCustomValidity('Bình luận không được để trống.');
            input.reportValidity();
            return;
        }
        input.setCustomValidity('');
        button.disabled = true;
        feedback.textContent = 'Đang gửi bình luận...';
        if (pendingBody !== body) {
            if (pendingTempId) removeOptimisticComment(pendingTempId);
            pendingBody = body;
            pendingKey = customKey || createIdempotencyKey();
            pendingTempId = createClientTempId();
        }
        const clientTempId = pendingTempId;
        renderOptimisticComment(clientTempId, body);

        try {
            const response = await fetch(app.dataset.storeUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'Idempotency-Key': pendingKey,
                },
                body: JSON.stringify({ body, client_temp_id: clientTempId }),
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                if (response.status === 403 && data?.is_blocked) {
                    removeOptimisticComment(clientTempId);
                    input.value = '';
                    pendingKey = null;
                    pendingBody = null;
                    pendingTempId = null;
                    applyChannelBlockedState(data.message);
                    return;
                }
                const error = new Error();
                error.httpStatus = response.status;
                error.retryAfterMs = retryAfterMilliseconds(response.headers.get('Retry-After'))
                    || (Number(data?.retry_after) > 0 ? Number(data.retry_after) * 1000 : 0);
                error.validationMessage = data?.errors?.body?.[0] || '';
                throw error;
            }

            if (data.auto_blocked) {
                removeOptimisticComment(clientTempId);
                input.value = '';
                pendingKey = null;
                pendingBody = null;
                pendingTempId = null;
                applyChannelBlockedState(data.message);
                return;
            }

            if (data.comment) {
                clientTempIdsByCommentId.set(String(data.comment.id), clientTempId);
                const targetList = data.comment.status !== 'published' && moderationList
                    ? moderationList
                    : list;
                renderComment(data.comment, targetList);
            } else {
                if (data.auto_blocked) {
                    removeOptimisticComment(clientTempId);
                } else if (data.comment_id) {
                    clientTempIdsByCommentId.set(String(data.comment_id), clientTempId);
                    const optimistic = findOptimisticComment(clientTempId);
                    const state = optimistic?.querySelector('.comment-send-state');
                    if (state) state.textContent = 'Đang chờ kiểm duyệt';
                }
            }
            input.value = '';
            pendingKey = null;
            pendingBody = null;
            pendingTempId = null;
            feedback.textContent = data.comment?.status === 'published'
                ? 'Bình luận đã được đăng.'
                : (data.comment ? 'Bình luận đã chuyển vào hàng chờ kiểm duyệt.' :
                    (data.message || 'Bình luận đã được tiếp nhận.'));
            if (data.moderation_fallback) {
                feedback.textContent = 'AI chưa phản hồi; bình luận được giữ để kiểm duyệt thủ công.';
                showToast('Dịch vụ AI đang gián đoạn. Bình luận đã được chuyển sang hàng chờ kiểm duyệt.', 'error');
            }
            markConnectionHealthy();
            requestPoll();
        } catch (error) {
            removeOptimisticComment(clientTempId);
            feedback.textContent = commentRequestErrorMessage(error);
            showToast(feedback.textContent, 'error');
        } finally {
            if (!isChannelBlocked) button.disabled = false;
        }
    });

    document.getElementById('comment-search')?.addEventListener('input', (event) => {
        searchTerm = event.currentTarget.value.trim();
        applyFilters();
    });

    const scrollToggle = document.getElementById('scroll-toggle');
    scrollToggle?.addEventListener('click', () => {
        autoScrollPaused = !autoScrollPaused;
        scrollToggle.setAttribute('aria-pressed', String(autoScrollPaused));
        scrollToggle.textContent = autoScrollPaused ? 'Tiếp tục cuộn' : 'Tạm dừng cuộn';
        if (!autoScrollPaused) list.scrollTop = list.scrollHeight;
        if (!autoScrollPaused) {
            newMessageCount = 0;
            updateNewMessagesButton();
        }
    });
    document.getElementById('new-messages-button')?.addEventListener('click', () => {
        autoScrollPaused = false;
        if (scrollToggle) {
            scrollToggle.setAttribute('aria-pressed', 'false');
            scrollToggle.textContent = 'Tạm dừng cuộn';
        }
        list.scrollTo({ top: list.scrollHeight, behavior: 'smooth' });
        newMessageCount = 0;
        updateNewMessagesButton();
    });
    list.addEventListener('scroll', () => {
        if (nearBottom()) {
            if (!autoScrollPaused) {
                newMessageCount = 0;
                updateNewMessagesButton();
            }
            const newest = list.querySelector('[data-comment-id]:last-of-type');
            if (newest) newest.dataset.read = 'true';
        }
    }, { passive: true });

    const tabs = document.querySelector('[data-watch-tabs]');
    if (tabs) {
        const activateTab = (name, focus = false) => {
            const tab = tabs.querySelector(`[data-tab="${name}"]`);
            if (!tab) return;
            tabs.querySelectorAll('[role="tab"]').forEach((item) => {
                item.setAttribute('aria-selected', String(item === tab));
                item.tabIndex = item === tab ? 0 : -1;
            });
            document.querySelectorAll('[data-panel]').forEach((panel) => {
                panel.hidden = panel.dataset.panel !== name;
            });
            try {
                sessionStorage.setItem('liveguard-watch-tab', name);
            } catch (error) {
                console.warn('Không thể lưu tab đang mở.', error);
            }
            if (focus) tab.focus();
        };
        tabs.addEventListener('click', (event) => {
            const tab = event.target.closest('[data-tab]');
            if (tab) activateTab(tab.dataset.tab);
        });
        document.querySelectorAll('[data-tab-trigger]').forEach((button) => {
            button.addEventListener('click', () => activateTab(button.dataset.tabTrigger, true));
        });
        tabs.addEventListener('keydown', (event) => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            const available = [...tabs.querySelectorAll('[role="tab"]')];
            const current = available.indexOf(document.activeElement);
            const next = event.key === 'Home' ? 0
                : event.key === 'End' ? available.length - 1
                    : (current + (event.key === 'ArrowRight' ? 1 : -1) + available.length) % available.length;
            event.preventDefault();
            activateTab(available[next].dataset.tab, true);
        });
        document.addEventListener('submit', (event) => {
            const form = event.target.closest('[data-preserve-tab]');
            if (!form) return;
            const selected = tabs.querySelector('[aria-selected="true"]')?.dataset.tab || 'overview';
            try {
                sessionStorage.setItem('liveguard-watch-tab', selected);
            } catch (error) {
                console.warn('Không thể lưu tab đang mở.', error);
            }
        });
        try {
            activateTab(sessionStorage.getItem('liveguard-watch-tab') || 'overview');
        } catch {
            activateTab('overview');
        }
    }

    const drawer = document.getElementById('history-drawer');
    const backdrop = document.getElementById('history-backdrop');
    const drawerContent = document.getElementById('history-content');
    const drawerMeta = document.getElementById('history-comment-meta');
    const backgroundRoots = [...document.querySelectorAll('.topbar, .mobile-nav, .site-main')];

    function closeDrawer() {
        if (!drawer) return;
        drawer.classList.remove('is-open');
        drawer.setAttribute('aria-hidden', 'true');
        drawer.inert = true;
        backdrop.hidden = true;
        backgroundRoots.forEach((root) => { root.inert = false; });
        document.body.classList.remove('drawer-open');
        if (lastFocusedElement?.isConnected) lastFocusedElement.focus();
    }

    async function openHistory(button) {
        if (!drawer || !drawerContent) return;
        lastFocusedElement = button.closest('[data-comment-action-wrap]')
            ?.querySelector('[data-comment-menu-trigger]') || button;
        drawerContent.replaceChildren();
        const loading = document.createElement('p');
        loading.className = 'drawer-empty';
        loading.textContent = 'Đang tải nhật ký...';
        drawerContent.append(loading);
        for (let index = 0; index < 2; index += 1) {
            const skeleton = document.createElement('div');
            skeleton.className = 'skeleton';
            skeleton.setAttribute('aria-hidden', 'true');
            drawerContent.append(skeleton);
        }
        drawerMeta.textContent = `Bình luận #${button.closest('[data-comment-id]')?.dataset.commentId || ''}`;
        backdrop.hidden = false;
        drawer.inert = false;
        drawer.classList.add('is-open');
        drawer.setAttribute('aria-hidden', 'false');
        backgroundRoots.forEach((root) => { root.inert = true; });
        document.body.classList.add('drawer-open');
        document.getElementById('history-close')?.focus();

        try {
            const response = await fetch(button.dataset.historyUrl, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                cache: 'no-store',
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Không thể tải nhật ký.');
            drawerContent.replaceChildren();

            const details = document.createElement('p');
            details.className = 'muted';
            const status = statusLabels[data.comment.status] || data.comment.status;
            details.textContent = `Trạng thái hiện tại: ${status}${data.comment.spam_score !== null ? ` · Spam score ${Number(data.comment.spam_score).toFixed(2)}` : ''}`;
            drawerContent.append(details);

            const note = document.createElement('p');
            note.className = 'drawer-note';
            note.textContent = data.reason_note;
            drawerContent.append(note);

            if (!data.logs.length) {
                const empty = document.createElement('p');
                empty.className = 'drawer-empty';
                empty.textContent = 'Chưa có nhật ký thao tác.';
                drawerContent.append(empty);
                return;
            }
            data.logs.forEach((log) => {
                const item = document.createElement('article');
                item.className = 'history-item';
                const title = document.createElement('strong');
                title.textContent = `${log.actor} · ${log.action}`;
                const transition = document.createElement('p');
                transition.textContent = `${statusLabels[log.old_status] || log.old_status || '—'} → ${statusLabels[log.new_status] || log.new_status || '—'}`;
                item.append(title, transition);
                const reason = document.createElement('p');
                reason.textContent = log.display_reason || log.new_reason || log.old_reason || 'Không có lý do được ghi trong nhật ký này.';
                item.append(reason);
                if (log.metadata?.applied_threshold !== undefined) {
                    const threshold = document.createElement('p');
                    const score = log.metadata.spam_score === null
                        ? '—'
                        : Number(log.metadata.spam_score).toFixed(2);
                    threshold.textContent = `Score ${score} · Ngưỡng ${Number(log.metadata.applied_threshold).toFixed(2)} · ${log.metadata.threshold_level || '—'} · ${log.metadata.source || '—'}`;
                    item.append(threshold);
                }
                const time = document.createElement('time');
                time.textContent = log.created_at ? new Date(log.created_at).toLocaleString('vi-VN') : '';
                item.append(time);
                drawerContent.append(item);
            });
        } catch (error) {
            drawerContent.replaceChildren();
            const message = document.createElement('p');
            message.className = 'drawer-error';
            message.textContent = error.message || 'Không thể tải nhật ký.';
            drawerContent.append(message);
        }
    }

    const reportDialog = document.getElementById('comment-report-dialog');
    const reportForm = document.getElementById('comment-report-form');
    const reportPreview = document.getElementById('comment-report-preview');
    const reportReason = document.getElementById('comment-report-reason');
    let pendingReportUrl = '';
    let reportReturnFocus = null;

    function openReportDialog(button) {
        if (!reportDialog?.showModal) {
            showToast('Trình duyệt không hỗ trợ hộp báo vi phạm.', 'error');
            return;
        }
        pendingReportUrl = button.dataset.reportUrl || '';
        if (!pendingReportUrl) return;
        reportReturnFocus = activeActionMenu?.trigger
            || button.closest('[data-comment-action-wrap]')?.querySelector('[data-comment-menu-trigger]')
            || null;
        closeActionMenu();
        if (reportPreview) {
            reportPreview.textContent = button.dataset.reportPreview
                ? `Nội dung: “${button.dataset.reportPreview}”`
                : '';
        }
        if (reportReason) reportReason.value = '';
        reportDialog.showModal();
        reportReason?.focus();
    }

    reportDialog?.querySelector('[data-report-cancel]')?.addEventListener('click', () => {
        reportDialog.close('cancel');
    });
    reportDialog?.addEventListener('close', () => {
        if (reportReturnFocus?.isConnected) reportReturnFocus.focus();
        reportReturnFocus = null;
        pendingReportUrl = '';
    });
    reportForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!pendingReportUrl) return;
        const submitBtn = reportForm.querySelector('[data-report-submit]');
        if (submitBtn) submitBtn.disabled = true;
        try {
            const response = await fetch(pendingReportUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({
                    reason: reportReason?.value.trim() || '',
                }),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(payload?.message || 'Không thể gửi báo cáo vi phạm.');
            }
            reportDialog.close('submitted');
            showToast(payload?.message || 'Đã gửi báo cáo vi phạm tới Admin.');
        } catch (error) {
            showToast(error?.message || 'Không thể gửi báo cáo vi phạm.', 'error');
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
    });

    const deleteDialog = document.getElementById('comment-delete-dialog');
    let pendingDeleteForm = null;
    let pendingDeleteSubmitter = null;
    let deleteReturnFocus = null;

    document.addEventListener('submit', (event) => {
        const form = event.target.closest('form[data-confirm-delete]');
        if (!form) return;
        if (form.dataset.confirmed === 'true') {
            delete form.dataset.confirmed;
            return;
        }

        event.preventDefault();
        if (!deleteDialog?.showModal) {
            showToast('Trình duyệt không hỗ trợ hộp xác nhận xóa.', 'error');
            return;
        }

        pendingDeleteForm = form;
        pendingDeleteSubmitter = event.submitter;
        deleteReturnFocus = activeActionMenu?.trigger
            || form.closest('[data-comment-action-wrap]')?.querySelector('[data-comment-menu-trigger]')
            || null;
        closeActionMenu();
        deleteDialog.showModal();
        deleteDialog.querySelector('[data-delete-cancel]')?.focus();
    });

    deleteDialog?.querySelector('[data-delete-cancel]')?.addEventListener('click', () => {
        deleteDialog.close('cancel');
    });
    deleteDialog?.querySelector('[data-delete-confirm]')?.addEventListener('click', () => {
        if (!pendingDeleteForm) return;
        const form = pendingDeleteForm;
        const submitter = pendingDeleteSubmitter;
        pendingDeleteForm = null;
        pendingDeleteSubmitter = null;
        form.dataset.confirmed = 'true';
        deleteDialog.close('confirm');
        if (submitter && submitter.form === form) form.requestSubmit(submitter);
        else form.requestSubmit();
    });
    deleteDialog?.addEventListener('close', () => {
        if (deleteDialog.returnValue !== 'confirm' && deleteReturnFocus?.isConnected) {
            deleteReturnFocus.focus();
        }
        deleteReturnFocus = null;
    });

    function commentMutationError(status, payload) {
        if (status === 403) return 'Bạn không có quyền thực hiện thao tác này.';
        if (status === 404) return 'Bình luận không còn tồn tại trong phòng này.';
        if (status === 419) return 'Phiên bảo mật đã hết hạn. Hãy tải lại trang rồi thử lại.';
        if (status >= 500) return 'Máy chủ gặp lỗi khi cập nhật bình luận. Trạng thái đã được khôi phục.';
        if (status === 422) return payload?.message || 'Yêu cầu không hợp lệ. Trạng thái đã được khôi phục.';
        if (status) return 'Không thể cập nhật bình luận. Trạng thái đã được khôi phục.';
        return 'Không kết nối được máy chủ. Trạng thái đã được khôi phục.';
    }

    document.addEventListener('submit', async (event) => {
        const form = event.target.closest('form[data-comment-mutation]');
        if (!form || event.defaultPrevented) return;

        const action = form.dataset.commentMutation;
        const commentId = getCommentMutationId(form);
        const submitter = event.submitter || form.querySelector('button[type="submit"]');
        if (commentId === null || submitter?.disabled) return;
        event.preventDefault();

        const focusTriggerId = activeActionMenu?.trigger.id
            || form.closest('[data-comment-action-wrap]')?.querySelector('[data-comment-menu-trigger]')?.id;
        const focusFallback = [...app.querySelectorAll('[data-comment-menu-trigger]')]
            .find((trigger) => (
                Number(trigger.closest('[data-comment-id]')?.dataset.commentId) !== commentId
                && !trigger.closest('[hidden]')
            ));
        closeActionMenu(true);
        const snapshots = snapshotCommentNodes(commentId);
        const previousScrollTop = list.scrollTop;
        const method = (form.querySelector('input[name="_method"]')?.value || form.method).toUpperCase();
        const requestUrl = form.action;
        const csrfToken = csrf || form.querySelector('input[name="_token"]')?.value || '';
        if (submitter) submitter.disabled = true;

        if (action === 'delete') {
            const elements = [...app.querySelectorAll('[data-comment-id]')]
                .filter((element) => Number(element.dataset.commentId) === commentId);
            const adjustment = scrollCompensationFor(elements);
            elements.forEach((element) => element.remove());
            list.scrollTop = Math.max(0, list.scrollTop - adjustment);
            updateVisibleComments();
        } else if (action === 'hide') {
            setCommentStatus(commentId, 'hidden');
            list.scrollTop = previousScrollTop;
        } else if (action === 'approve' || action === 'restore') {
            setCommentStatus(commentId, 'published');
            list.scrollTop = previousScrollTop;
        }

        try {
            const response = await fetch(requestUrl, {
                method,
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                cache: 'no-store',
            });
            const payload = await response.json().catch(() => null);
            if (!response.ok) {
                const error = new Error(commentMutationError(response.status, payload));
                error.status = response.status;
                throw error;
            }
            if (
                payload?.ok !== true
                || Number(payload.comment_id) !== commentId
                || payload.deleted !== (action === 'delete')
                || !statusLabels[payload.status]
            ) {
                throw new Error('Phản hồi cập nhật không hợp lệ. Trạng thái đã được khôi phục.');
            }

            if (payload.deleted) {
                app.querySelectorAll('[data-comment-id]').forEach((element) => {
                    if (Number(element.dataset.commentId) === commentId) element.remove();
                });
                updateVisibleComments();
            } else {
                setCommentStatus(commentId, payload.status);
                list.scrollTop = previousScrollTop;
            }
            const focusTarget = (focusTriggerId ? document.getElementById(focusTriggerId) : null)
                || (focusFallback?.isConnected ? focusFallback : null);
            focusTarget?.focus();
            showToast(payload.message || 'Đã cập nhật bình luận.');
            window.setTimeout(poll, 0);
        } catch (error) {
            restoreCommentNodes(commentId, snapshots, previousScrollTop);
            const restoredTrigger = focusTriggerId ? document.getElementById(focusTriggerId) : null;
            (restoredTrigger || (focusFallback?.isConnected ? focusFallback : null))?.focus();
            showToast(
                error.status
                    ? commentMutationError(error.status, null)
                    : (error instanceof TypeError
                        ? commentMutationError(0)
                        : (error.message || commentMutationError(0))),
                'error',
            );
        } finally {
            if (submitter?.isConnected) submitter.disabled = false;
        }
    });

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;

        const trigger = target.closest('[data-comment-menu-trigger]');
        if (trigger) {
            openActionMenu(trigger);
            return;
        }

        const reportButton = target.closest('[data-report-comment-id]');
        if (reportButton) {
            openReportDialog(reportButton);
            return;
        }

        const blockButton = target.closest('[data-block-user-id]');
        if (blockButton) {
            if (activeActionMenu?.menu.contains(blockButton)) closeActionMenu();
            blockUserFromComment(
                blockButton.dataset.blockUserId,
                blockButton.dataset.blockUserName || 'người dùng',
            );
            return;
        }

        const openMenuButton = target.closest('[data-open-comment-menu]');
        if (openMenuButton) {
            const rowTrigger = openMenuButton.closest('[data-comment-id]')
                ?.querySelector('[data-comment-menu-trigger]');
            if (rowTrigger) openActionMenu(rowTrigger);
            return;
        }

        const commentRow = target.closest('#comment-list .comment[data-comment-id]');
        if (
            commentRow
            && !target.closest('a, button, form, input, textarea, [role="menu"]')
        ) {
            const rowTrigger = commentRow.querySelector('[data-comment-menu-trigger]');
            if (rowTrigger) {
                openActionMenu(rowTrigger);
                return;
            }
        }

        const historyButton = target.closest('[data-history-url]');
        if (historyButton) {
            if (activeActionMenu?.menu.contains(historyButton)) closeActionMenu();
            openHistory(historyButton);
            return;
        }

        if (activeActionMenu && !activeActionMenu.menu.contains(target)) {
            closeActionMenu();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (!activeActionMenu) return;
        const items = getActionMenuItems(activeActionMenu.menu);
        const currentIndex = items.indexOf(document.activeElement);

        if (event.key === 'Escape') {
            event.preventDefault();
            closeActionMenu(true);
            return;
        }
        if (event.key === 'Tab') {
            event.preventDefault();
            closeActionMenu(true);
            return;
        }
        if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key) || !items.length) return;

        event.preventDefault();
        const nextIndex = event.key === 'Home'
            ? 0
            : event.key === 'End'
                ? items.length - 1
                : (currentIndex + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
        items[nextIndex].focus();
    });

    window.addEventListener('resize', positionActionMenu);
    window.addEventListener('scroll', positionActionMenu, true);

    document.getElementById('history-close')?.addEventListener('click', closeDrawer);
    backdrop?.addEventListener('click', closeDrawer);
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && drawer?.classList.contains('is-open')) closeDrawer();
        if (event.key !== 'Tab' || !drawer?.classList.contains('is-open')) return;
        const focusable = [...drawer.querySelectorAll('button, a[href], input, textarea, select, [tabindex]:not([tabindex="-1"])')]
            .filter((element) => !element.disabled && element.offsetParent !== null);
        if (focusable.length === 0) {
            event.preventDefault();
            drawer.focus();
            return;
        }
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (!drawer.contains(document.activeElement)) {
            event.preventDefault();
            first.focus();
        } else if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });

    list.scrollTop = list.scrollHeight;
    const commentInput = document.getElementById('comment-body');
    commentInput?.addEventListener('keydown', (event) => {
        if (
            event.key !== 'Enter'
            || event.shiftKey
            || event.isComposing
            || event.keyCode === 229
        ) {
            return;
        }

        event.preventDefault();
        document.getElementById('comment-form')?.requestSubmit();
    });
    updateVisibleComments();
    window.addEventListener('beforeunload', () => {
        pushAbortController?.abort();
        window.clearTimeout(pushFlushTimer);
    });
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            requestPoll();
        }
    });
    poll();
    connectPush();
})();
