(() => {
    const app = document.getElementById('stream-app');
    const list = document.getElementById('comment-list');
    if (!app || !list) return;

    const canModerate = app.dataset.canModerate === 'true';
    const canInspect = app.dataset.canInspect === 'true';
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    let afterId = Number(app.dataset.afterId || 0);
    let moderationCursor = Number(app.dataset.moderationCursor || 0);
    let polling = false;
    let pendingKey = null;
    let pendingBody = null;
    let activeFilter = 'all';
    let searchTerm = '';
    let autoScrollPaused = false;
    let newMessageCount = 0;
    let lastFocusedElement = null;

    const statusLabels = {
        published: 'Đã duyệt',
        pending_review: 'Chờ duyệt',
        hidden: 'Đã ẩn',
    };

    function findComment(id) {
        return [...list.querySelectorAll('[data-comment-id]')]
            .find((element) => Number(element.dataset.commentId) === Number(id));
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

    function addActionForm(parent, commentId, action, label, danger = false) {
        const form = document.createElement('form');
        form.method = 'POST';
        const url = new URL(`${app.dataset.moderationBase}/${commentId}/${action}`, window.location.origin);
        url.searchParams.set('stream_id', app.dataset.streamId);
        form.action = url.toString();
        form.dataset.preserveTab = '';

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
        button.className = `quick-action${danger ? ' is-danger' : ''}`;
        button.textContent = label;
        form.append(token, method, button);
        parent.append(form);
    }

    function addHistoryButton(parent, commentId) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'quick-action';
        const url = new URL(`${app.dataset.moderationBase}/${commentId}/history`, window.location.origin);
        url.searchParams.set('stream_id', app.dataset.streamId);
        button.dataset.historyUrl = url.toString();
        button.textContent = 'Xem log';
        parent.append(button);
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

    function renderComment(comment) {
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

        const wasAtBottom = nearBottom();
        const previousScrollTop = list.scrollTop;
        const previousScrollHeight = list.scrollHeight;
        let element = findComment(comment.id);
        const isNew = !element;
        let insertedBefore = false;
        if (!element) {
            element = document.createElement('article');
            element.className = 'comment';
            element.dataset.commentId = String(comment.id);
            const nextComment = [...list.querySelectorAll('[data-comment-id]')]
                .find((item) => Number(item.dataset.commentId) > Number(comment.id));
            if (nextComment) {
                insertedBefore = true;
                list.insertBefore(element, nextComment);
            } else {
                list.append(element);
            }
        }

        element.classList.toggle('pending-comment', comment.status === 'pending_review');
        element.dataset.status = comment.status;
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

        if (canModerate) {
            const chip = document.createElement('span');
            chip.className = 'status-chip';
            chip.dataset.status = comment.status;
            chip.textContent = statusLabels[comment.status] || comment.status;
            head.append(chip);
        }
        element.append(head);

        const content = document.createElement('p');
        content.textContent = comment.body || '';
        element.append(content);

        if (comment.created_at) {
            const time = document.createElement('time');
            time.dateTime = comment.created_at;
            time.textContent = new Date(comment.created_at).toLocaleTimeString('vi-VN', {
                hour: '2-digit',
                minute: '2-digit',
            });
            element.append(time);
        }

        if (canModerate) {
            const actions = document.createElement('div');
            actions.className = 'moderation-quick-actions';
            if (comment.status === 'pending_review') {
                addActionForm(actions, comment.id, 'approve', 'Duyệt');
                addActionForm(actions, comment.id, 'hide', 'Ẩn', true);
            } else if (comment.status === 'hidden') {
                addActionForm(actions, comment.id, 'restore', 'Khôi phục');
            }
            addHistoryButton(actions, comment.id);
            element.append(actions);
        }

        applyFilters();
        updateVisibleComments();
        if (wasAtBottom && !autoScrollPaused) {
            list.scrollTop = list.scrollHeight;
            newMessageCount = 0;
            updateNewMessagesButton();
        } else if (isNew && insertedBefore) {
            list.scrollTop = previousScrollTop + (list.scrollHeight - previousScrollHeight);
        } else if (isNew && comment.status === 'published' && !element.hidden) {
            newMessageCount += 1;
            updateNewMessagesButton();
        }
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
            const matchesStatus = activeFilter === 'all' || comment.dataset.status === activeFilter;
            const matchesSearch = !searchTerm || comment.textContent.toLocaleLowerCase('vi')
                .includes(searchTerm.toLocaleLowerCase('vi'));
            comment.hidden = !(matchesStatus && matchesSearch);
        });
        updateVisibleComments();
    }

    async function poll() {
        if (polling) return;
        polling = true;
        try {
            const url = new URL(app.dataset.pollUrl, window.location.origin);
            url.searchParams.set('after_id', String(afterId));
            url.searchParams.set('after_moderation_log_id', String(moderationCursor));
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                cache: 'no-store',
            });
            if (!response.ok) throw new Error('Không thể tải bình luận mới.');

            const data = await response.json();
            data.comments.forEach(renderComment);
            data.comment_updates.forEach(renderComment);
            data.moderation_comments.forEach(renderComment);
            data.removed_ids.forEach((id) => findComment(id)?.remove());
            afterId = Math.max(afterId, Number(data.next_after_id || afterId));
            moderationCursor = Math.max(
                moderationCursor,
                Number(data.next_moderation_log_id || moderationCursor),
            );
            app.dataset.afterId = String(afterId);
            app.dataset.moderationCursor = String(moderationCursor);
            setConnection('connected', 'Kết nối ổn định');
            updateVisibleComments();
        } catch {
            setConnection('disconnected', 'Mất kết nối');
            const feedback = document.getElementById('comment-feedback');
            if (feedback) feedback.textContent = 'Mất kết nối tạm thời. Đang thử lại...';
        } finally {
            polling = false;
        }
    }

    function createIdempotencyKey() {
        if (window.crypto?.randomUUID) return window.crypto.randomUUID();
        return `lg-${Date.now()}-${Math.random().toString(16).slice(2)}`;
    }

    function showToast(message, type = 'success') {
        const toast = document.createElement('div');
        toast.className = `toast runtime-toast toast-${type}`;
        toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
        toast.textContent = message;
        document.querySelector('.site-main')?.append(toast);
        window.setTimeout(() => toast.remove(), 6500);
    }

    document.getElementById('comment-form')?.addEventListener('submit', async (event) => {
        event.preventDefault();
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
            pendingBody = body;
            pendingKey = customKey || createIdempotencyKey();
        }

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
                body: JSON.stringify({ body }),
            });
            const data = await response.json();
            if (!response.ok) {
                throw new Error(data.errors?.body?.[0] || data.message || 'Không thể gửi bình luận.');
            }

            if (data.comment) renderComment(data.comment);
            input.value = '';
            pendingKey = null;
            pendingBody = null;
            feedback.textContent = data.comment
                ? 'Bình luận đã được đăng.'
                : (data.message || 'Bình luận đã được tiếp nhận.');
            if (data.moderation_fallback) {
                feedback.textContent = 'AI chưa phản hồi; bình luận được giữ để kiểm duyệt thủ công.';
                showToast('Dịch vụ AI đang gián đoạn. Bình luận đã được chuyển sang hàng chờ kiểm duyệt.', 'error');
            }
        } catch (error) {
            feedback.textContent = error.message || 'Không thể gửi bình luận. Hãy thử lại.';
        } finally {
            button.disabled = false;
        }
    });

    document.querySelectorAll('.filter-chip').forEach((chip) => {
        chip.addEventListener('click', () => {
            activeFilter = chip.dataset.filter;
            document.querySelectorAll('.filter-chip').forEach((item) => {
                item.setAttribute('aria-pressed', String(item === chip));
            });
            applyFilters();
        });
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
        document.querySelectorAll('[data-preserve-tab]').forEach((form) => {
            form.addEventListener('submit', () => {
                const selected = tabs.querySelector('[aria-selected="true"]')?.dataset.tab || 'overview';
                try {
                    sessionStorage.setItem('liveguard-watch-tab', selected);
                } catch (error) {
                    console.warn('Không thể lưu tab đang mở.', error);
                }
            });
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
        lastFocusedElement = button;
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

    document.addEventListener('click', (event) => {
        const historyButton = event.target.closest('[data-history-url]');
        if (historyButton) openHistory(historyButton);
    });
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
    const characterCount = document.getElementById('comment-character-count');
    const updateCharacterCount = () => {
        if (commentInput && characterCount) {
            characterCount.textContent = `${commentInput.value.length}/${commentInput.maxLength}`;
        }
    };
    commentInput?.addEventListener('input', updateCharacterCount);
    updateCharacterCount();
    updateVisibleComments();
    poll();
    window.setInterval(poll, 4000);
})();
