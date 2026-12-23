import {
    getCommentMutationId,
    getExponentialBackoffDelay,
    getPollingDelay,
    isTransientPollingError,
    reconcileCommentNode,
} from './chat-optimistic.js';

(() => {
    const app = document.getElementById('stream-app');
    const list = document.getElementById('comment-list');
    if (!app || !list) return;
    const moderationList = document.getElementById('moderation-realtime-list');

    const canModerate = app.dataset.canModerate === 'true';
    const canManageComments = app.dataset.canManageComments === 'true';
    const canInspect = app.dataset.canInspect === 'true';
    const blockUsersUrl = app.dataset.blockUsersUrl || '';
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    let afterId = Number(app.dataset.afterId || 0);
    let moderationCursor = Number(app.dataset.moderationCursor || 0);
    let polling = false;
    let pollTimer = null;
    let pollFailureCount = 0;
    let pollDelay = 1000;
    let pollRequested = false;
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
    const queuedPushEvents = [];
    const clientTempIdsByCommentId = new Map();

    const statusLabels = {
        published: 'Đã duyệt',
        pending_review: 'Chờ duyệt',
        hidden: 'Đã ẩn',
    };

    function findComment(id, container = list) {
        return [...container.querySelectorAll('[data-comment-id]')]
            .find((element) => (
                element.dataset.commentId === String(id)
                || element.dataset.clientTempId === String(id)
            ));
    }

    function findCommentByTempId(tempId, container = list) {
        return [...container.querySelectorAll('[data-client-temp-id]')]
            .find((element) => element.dataset.clientTempId === String(tempId));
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
        badge.hidden = state === 'connected';
        const text = badge.querySelector('span:last-child');
        if (text) text.textContent = label;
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
        const author = document.createElement('strong');
        author.className = 'comment-author';
        author.textContent = 'Bạn';
        const avatar = document.createElement('span');
        avatar.className = 'comment-avatar';
        avatar.setAttribute('aria-hidden', 'true');
        avatar.textContent = 'B';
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

    function createCommentActionMenu(comment) {
        if (comment.client_temp_id) return null;
        const items = [];
        if (canInspect) items.push('history');
        if (canModerate && comment.status === 'pending_review') {
            items.push('approve');
            if (!canManageComments) items.push('moderate-hide');
        } else if (canModerate && comment.status === 'hidden') {
            items.push('restore');
        }
        if (canManageComments && comment.status !== 'hidden') items.push('manual-hide');
        if (blockUsersUrl) items.push('block-user');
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
        if (blockUsersUrl) {
            const blockLink = document.createElement('a');
            blockLink.className = 'comment-menu-item';
            blockLink.href = blockUsersUrl;
            blockLink.setAttribute('role', 'menuitem');
            blockLink.textContent = 'Chặn người dùng…';
            menu.append(blockLink);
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

    function avatarColor(name) {
        let hash = 0;
        for (const character of name || '') hash = (hash * 31 + character.codePointAt(0)) | 0;
        return `hsl(${Math.abs(hash) % 360} 42% 38%)`;
    }

    function renderComment(comment, targetList = list) {
        if (comment.status !== 'published' && !canInspect) {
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
        if (comment.client_temp_id) {
            element.dataset.clientTempId = comment.client_temp_id;
        }
        element.replaceChildren();

        const head = document.createElement('div');
        head.className = 'comment-head';
        const authorName = comment.author || 'Bạn';
        const avatar = document.createElement('span');
        avatar.className = 'comment-avatar';
        avatar.setAttribute('aria-hidden', 'true');
        avatar.textContent = initials(authorName);
        avatar.style.backgroundColor = avatarColor(authorName);
        const author = document.createElement('strong');
        author.className = 'comment-author';
        author.textContent = authorName;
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
<<<<<<< HEAD
        contentParent.append(content);
=======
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
>>>>>>> dev-test-e2e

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

<<<<<<< HEAD
    function resetPollBackoff() {
        pollFailureCount = 0;
        pollDelay = 1000;
    }

    function retryDelay(response) {
        const retryAfter = response?.headers?.get('Retry-After');
        if (retryAfter) {
            const seconds = Number(retryAfter);
            if (Number.isFinite(seconds) && seconds >= 0) {
                return Math.min(10000, Math.max(1500, seconds * 1000));
            }
            const retryAt = Date.parse(retryAfter);
            if (Number.isFinite(retryAt)) {
                return Math.min(10000, Math.max(1500, retryAt - Date.now()));
            }
        }
        return Math.min(10000, 1500 * (2 ** Math.max(0, pollFailureCount - 1)));
=======
    function retryAfterMilliseconds(value) {
        if (!value) return 0;
        const seconds = Number(value);
        if (Number.isFinite(seconds)) return Math.max(0, seconds * 1000);
        const timestamp = Date.parse(value);
        return Number.isNaN(timestamp) ? 0 : Math.max(0, timestamp - Date.now());
>>>>>>> dev-test-e2e
    }

    async function poll() {
        if (polling) {
            pollRequested = true;
            return;
        }
        polling = true;
<<<<<<< HEAD
        pollRequested = false;
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 5000);
=======
        let retryDelayMs = 0;
        let pollTimedOut = false;
        const controller = new AbortController();
        const timeoutId = window.setTimeout(() => {
            pollTimedOut = true;
            controller.abort();
        }, 10000);
>>>>>>> dev-test-e2e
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
<<<<<<< HEAD
                const error = new Error('Không thể tải bình luận mới.');
                error.status = response.status;
                error.retryAfter = response.headers.get('Retry-After');
=======
                const error = new Error('Comment polling request failed.');
                error.httpStatus = response.status;
                error.retryAfterMs = retryAfterMilliseconds(response.headers.get('Retry-After'));
>>>>>>> dev-test-e2e
                throw error;
            }

            const data = await response.json();
            if (
<<<<<<< HEAD
                !Array.isArray(data.comments)
=======
                !data
                || !Array.isArray(data.comments)
>>>>>>> dev-test-e2e
                || !Array.isArray(data.comment_updates)
                || !Array.isArray(data.moderation_comments)
                || !Array.isArray(data.removed_ids)
            ) {
<<<<<<< HEAD
                throw new Error('Phản hồi đồng bộ không hợp lệ.');
=======
                const error = new Error('Comment polling response is invalid.');
                error.code = 'invalid_response';
                throw error;
>>>>>>> dev-test-e2e
            }
            data.comments.forEach(renderComment);
            data.comment_updates.forEach(renderComment);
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
<<<<<<< HEAD
            resetPollBackoff();
            setConnection('connected', 'Kết nối ổn định');
            updateVisibleComments();
            updateModerationQueueState();
        } catch (error) {
            pollFailureCount += 1;
            pollDelay = error.status === 429
                ? retryDelay({ headers: { get: () => error.retryAfter } })
                : retryDelay();
            setConnection('disconnected', 'Đang đồng bộ lại');
            const feedback = document.getElementById('comment-feedback');
            if (feedback) feedback.textContent = 'Mất kết nối tạm thời. Đang thử lại...';
        } finally {
            window.clearTimeout(timeout);
            polling = false;
            const delay = pollRequested ? 0 : Math.max(document.hidden ? 4000 : 1000, pollDelay);
=======
            pollFailureCount = 0;
            const pollFeedback = document.getElementById('chat-poll-feedback');
            if (pollFeedback) {
                pollFeedback.hidden = true;
                pollFeedback.textContent = '';
                pollFeedback.removeAttribute('title');
            }
            setConnection('connected', pushConnected ? 'Chat realtime' : 'Kết nối ổn định');
            updateVisibleComments();
            updateModerationQueueState();
        } catch (error) {
            const transientFailure = isTransientPollingError(error);
            pollFailureCount = transientFailure
                ? Math.min(5, pollFailureCount + 1)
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
            if (pollFeedback) {
                pollFeedback.textContent = `${errorCode} · ${retrySeconds}s`;
                pollFeedback.title = `Không đồng bộ được bình luận (${errorCode}); thử lại sau ${retrySeconds} giây.`;
                pollFeedback.hidden = false;
            }
            setConnection('disconnected', 'Đang đồng bộ lại');
        } finally {
            window.clearTimeout(timeoutId);
            polling = false;
            const delay = retryDelayMs > 0
                ? retryDelayMs
                : (pushPollRequested ? 0 : getPollingDelay(pushConnected, document.hidden));
            pushPollRequested = false;
>>>>>>> dev-test-e2e
            pollTimer = window.setTimeout(poll, delay);
        }
    }

<<<<<<< HEAD
    function requestDeltaFetch() {
        pollRequested = true;
        if (!polling) {
            window.clearTimeout(pollTimer);
            poll();
=======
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
>>>>>>> dev-test-e2e
        }
    }

    function createIdempotencyKey() {
        if (window.crypto?.randomUUID) return window.crypto.randomUUID();
        return `lg-${Date.now()}-${Math.random().toString(16).slice(2)}`;
    }

    function createClientTempId() {
<<<<<<< HEAD
        return `temp-${createIdempotencyKey()}`;
=======
        if (window.crypto?.randomUUID) return window.crypto.randomUUID();
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (character) => {
            const random = Math.random() * 16 | 0;
            return (character === 'x' ? random : (random & 0x3 | 0x8)).toString(16);
        });
>>>>>>> dev-test-e2e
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
        const form = event.currentTarget;
        const input = form.elements.body;
        const button = form.querySelector('button[type="submit"]');
        const feedback = document.getElementById('comment-feedback');
        const customKey = document.getElementById('idempotency-key')?.value.trim();
        const body = input.value;
        const clientTempId = createClientTempId();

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

        const optimisticComment = {
            id: clientTempId,
            client_temp_id: clientTempId,
            author: app.dataset.currentUserName || 'Bạn',
            author_badge: null,
            body,
            status: 'published',
            created_at: null,
        };
        renderComment(optimisticComment);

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
                const error = new Error();
                error.httpStatus = response.status;
                error.retryAfterMs = retryAfterMilliseconds(response.headers.get('Retry-After'))
                    || (Number(data?.retry_after) > 0 ? Number(data.retry_after) * 1000 : 0);
                error.validationMessage = data?.errors?.body?.[0] || '';
                throw error;
            }

            findCommentByTempId(clientTempId)?.remove();
            if (data.comment) {
                clientTempIdsByCommentId.set(String(data.comment.id), clientTempId);
                const targetList = data.comment.status !== 'published' && moderationList
                    ? moderationList
                    : list;
                renderComment(data.comment, targetList);
            } else {
                removeOptimisticComment(clientTempId);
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
            requestDeltaFetch();
        } catch (error) {
<<<<<<< HEAD
            findCommentByTempId(clientTempId)?.remove();
            feedback.textContent = error.message || 'Không thể gửi bình luận. Hãy thử lại.';
=======
            removeOptimisticComment(clientTempId);
            feedback.textContent = commentRequestErrorMessage(error);
            showToast(feedback.textContent, 'error');
>>>>>>> dev-test-e2e
        } finally {
            button.disabled = false;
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
    const characterCount = document.getElementById('comment-character-count');
    const updateCharacterCount = () => {
        if (commentInput && characterCount) {
            characterCount.textContent = `${commentInput.value.length}/${commentInput.maxLength}`;
        }
    };
    commentInput?.addEventListener('input', updateCharacterCount);
    updateCharacterCount();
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
