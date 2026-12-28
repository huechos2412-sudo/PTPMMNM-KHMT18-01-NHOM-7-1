(() => {
    const body = document.body;
    const root = document.documentElement;
    const themeButton = document.querySelector('.theme-toggle');
    const mobileMenuButton = document.querySelector('.mobile-menu-toggle');
    const mobileNav = document.querySelector('.mobile-nav');
    const accountMenu = document.querySelector('.account-menu');
    const accountButton = accountMenu?.querySelector('.account-toggle');
    const accountDropdown = accountMenu?.querySelector('.account-dropdown');
    const notificationMenu = document.querySelector('.notification-menu');
    const notificationButton = notificationMenu?.querySelector('.notification-toggle');
    const notificationDropdown = notificationMenu?.querySelector('.notification-dropdown');

    const sidebar = document.querySelector('.yt-sidebar');
    const sidebarToggle = document.querySelector('.sidebar-toggle');
    const sidebarBackdrop = document.querySelector('[data-sidebar-backdrop]');
    const createMenu = document.querySelector('.create-menu');
    const createButton = createMenu?.querySelector('button.create-button');
    const createDropdown = createMenu?.querySelector('.create-dropdown');

    const setMobileSidebarOpen = (open) => {
        if (!sidebar) return;
        sidebar.classList.toggle('mobile-open', open);
        body.classList.toggle('sidebar-mobile-open', open);
        if (sidebarBackdrop) sidebarBackdrop.hidden = !open;
        sidebarToggle?.setAttribute('aria-expanded', String(open));
    };

    const syncSidebarAria = () => {
        if (!sidebarToggle) return;
        if (window.innerWidth <= 760) {
            sidebarToggle.setAttribute('aria-expanded', String(sidebar?.classList.contains('mobile-open') || false));
        } else if (window.innerWidth <= 1366) {
            sidebarToggle.setAttribute('aria-expanded', String(body.classList.contains('sidebar-expanded')));
        } else {
            sidebarToggle.setAttribute('aria-expanded', String(!body.classList.contains('sidebar-mini')));
        }
    };

    try {
        if (localStorage.getItem('liveguard-sidebar-mini') === '1' && window.innerWidth > 1366) {
            body.classList.add('sidebar-mini');
        }
    } catch {
        // Ignore storage restrictions
    }
    syncSidebarAria();

    sidebarToggle?.addEventListener('click', () => {
        if (window.innerWidth <= 760) {
            setMobileSidebarOpen(!sidebar?.classList.contains('mobile-open'));
            return;
        }
        if (window.innerWidth <= 1366) {
            body.classList.toggle('sidebar-expanded');
            syncSidebarAria();
            return;
        }
        const isMini = body.classList.toggle('sidebar-mini');
        try {
            localStorage.setItem('liveguard-sidebar-mini', isMini ? '1' : '0');
        } catch {
            // Ignore storage restrictions
        }
        syncSidebarAria();
    });

    sidebarBackdrop?.addEventListener('click', () => {
        setMobileSidebarOpen(false);
        sidebarToggle?.focus();
    });

    window.addEventListener('resize', () => {
        if (window.innerWidth > 760 && sidebar?.classList.contains('mobile-open')) {
            setMobileSidebarOpen(false);
        }
        syncSidebarAria();
    });

    createButton?.addEventListener('click', () => {
        if (!createDropdown) return;
        if (accountDropdown && !accountDropdown.hidden) {
            accountDropdown.hidden = true;
            accountButton?.setAttribute('aria-expanded', 'false');
        }
        if (notificationDropdown && !notificationDropdown.hidden) {
            notificationDropdown.hidden = true;
            notificationButton?.setAttribute('aria-expanded', 'false');
        }
        createDropdown.hidden = !createDropdown.hidden;
        createButton.setAttribute('aria-expanded', String(!createDropdown.hidden));
    });
    accountButton?.addEventListener('click', () => {
        if (!accountDropdown) return;
        if (createDropdown && !createDropdown.hidden) {
            createDropdown.hidden = true;
            createButton?.setAttribute('aria-expanded', 'false');
        }
        if (notificationDropdown && !notificationDropdown.hidden) {
            notificationDropdown.hidden = true;
            notificationButton?.setAttribute('aria-expanded', 'false');
        }
        accountDropdown.hidden = !accountDropdown.hidden;
        accountButton.setAttribute('aria-expanded', String(!accountDropdown.hidden));
    });
    notificationButton?.addEventListener('click', () => {
        if (!notificationDropdown) return;
        if (createDropdown && !createDropdown.hidden) {
            createDropdown.hidden = true;
            createButton?.setAttribute('aria-expanded', 'false');
        }
        if (accountDropdown && !accountDropdown.hidden) {
            accountDropdown.hidden = true;
            accountButton?.setAttribute('aria-expanded', 'false');
        }
        notificationDropdown.hidden = !notificationDropdown.hidden;
        notificationButton.setAttribute('aria-expanded', String(!notificationDropdown.hidden));
    });
    document.addEventListener('click', (event) => {
        if (!createMenu?.contains(event.target) && createDropdown && !createDropdown.hidden) {
            createDropdown.hidden = true;
            createButton?.setAttribute('aria-expanded', 'false');
        }
        if (!accountMenu?.contains(event.target) && accountDropdown && !accountDropdown.hidden) {
            accountDropdown.hidden = true;
            accountButton?.setAttribute('aria-expanded', 'false');
        }
        if (!notificationMenu?.contains(event.target) && notificationDropdown && !notificationDropdown.hidden) {
            notificationDropdown.hidden = true;
            notificationButton?.setAttribute('aria-expanded', 'false');
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return;
        if (sidebar?.classList.contains('mobile-open')) {
            setMobileSidebarOpen(false);
            sidebarToggle?.focus();
            return;
        }
        if (createDropdown && !createDropdown.hidden) {
            createDropdown.hidden = true;
            createButton?.setAttribute('aria-expanded', 'false');
            createButton?.focus();
        }
        if (accountDropdown && !accountDropdown.hidden) {
            accountDropdown.hidden = true;
            accountButton?.setAttribute('aria-expanded', 'false');
            accountButton?.focus();
        }
        if (notificationDropdown && !notificationDropdown.hidden) {
            notificationDropdown.hidden = true;
            notificationButton?.setAttribute('aria-expanded', 'false');
            notificationButton?.focus();
        }
    });
    document.querySelectorAll('[data-confirm-end-stream]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm('Bạn có chắc muốn kết thúc livestream này?')) {
                event.preventDefault();
            }
        });
    });
    document.querySelectorAll('[data-auto-submit]').forEach((select) => {
        select.addEventListener('change', () => {
            select.closest('form')?.submit();
        });
    });
    document.querySelectorAll('.chip-bar button.filter-chip').forEach((chip) => {
        chip.addEventListener('click', () => {
            document.querySelectorAll('.chip-bar button.filter-chip').forEach((item) => item.classList.remove('active'));
            chip.classList.add('active');
            const filter = chip.dataset.filter;
            document.querySelectorAll('.youtube-stream-card').forEach((card) => {
                card.hidden = filter !== 'Tất cả'
                    && !(filter === 'Đang trực tiếp' && card.dataset.live === '1')
                    && !(filter === 'Đã kết thúc' && card.dataset.live !== '1')
                    && card.dataset.category !== filter;
            });
        });
    });
    document.querySelectorAll('[data-live-studio]').forEach((form) => {
        const preview = form.querySelector('[data-preview]');
        const fileInput = form.querySelector('[name="media_file"]');
        const urlInput = form.querySelector('[name="media_url"]');
        const thumbInput = form.querySelector('[data-thumbnail-input]');
        const thumbPreviewImg = form.querySelector('[data-thumbnail-preview] img');
        const replacePreview = (source) => {
            const type = form.querySelector('[name="media_type"]:checked')?.value || 'image';
            const existingStatus = preview.querySelector('.studio-preview-status');
            preview.innerHTML = type === 'video'
                ? `<video src="${source}" muted loop autoplay></video>`
                : `<img src="${source}" alt="Xem trước livestream">`;
            if (existingStatus) preview.append(existingStatus);
        };
        thumbInput?.addEventListener('change', () => {
            const file = thumbInput.files?.[0];
            if (!file) return;
            const objectUrl = URL.createObjectURL(file);
            if (thumbPreviewImg) {
                thumbPreviewImg.src = objectUrl;
            }
            const hlsVideo = preview?.querySelector('video');
            if (hlsVideo) {
                hlsVideo.setAttribute('poster', objectUrl);
            }
        });
        fileInput?.addEventListener('change', () => {
            const file = fileInput.files?.[0];
            if (file) replacePreview(URL.createObjectURL(file));
        });
        const notifyHlsPreview = (url) => {
            const hlsVideo = preview?.querySelector('video[data-hls-url]');
            if (hlsVideo) {
                hlsVideo.dispatchEvent(new CustomEvent('liveguard:hls-source-change', { detail: { url } }));
            }
        };
        urlInput?.addEventListener('change', () => {
            if (!urlInput.value) return;
            if (/\.m3u8(?:$|\?)/i.test(urlInput.value)) {
                notifyHlsPreview(urlInput.value);
                return;
            }
            replacePreview(urlInput.value);
        });
        form.querySelectorAll('[data-fill-hls-url]').forEach((button) => button.addEventListener('click', () => {
            const videoRadio = form.querySelector('[name="media_type"][value="video"]');
            if (videoRadio) videoRadio.checked = true;
            const hlsUrl = button.dataset.fillHlsUrl || '';
            if (urlInput) {
                urlInput.value = hlsUrl;
                urlInput.focus();
            }
            if (hlsUrl) notifyHlsPreview(hlsUrl);
        }));
        form.querySelectorAll('[data-sample]').forEach((button) => button.addEventListener('click', () => {
            const imageRadio = form.querySelector('[name="media_type"][value="image"]');
            if (imageRadio) imageRadio.checked = true;
            if (urlInput) urlInput.value = button.dataset.sample;
            replacePreview(button.dataset.sample);
        }));
    });

    try {
        const savedTheme = localStorage.getItem('liveguard-theme');
        if (savedTheme === 'light' || savedTheme === 'dark') {
            root.dataset.theme = savedTheme;
            body.dataset.theme = savedTheme;
        }
    } catch (error) {
        console.warn('Không thể tải tùy chọn giao diện đã lưu.', error);
    }

    themeButton?.addEventListener('click', () => {
        const theme = body.dataset.theme === 'dark' ? 'light' : 'dark';
        root.dataset.theme = theme;
        body.dataset.theme = theme;
        try {
            localStorage.setItem('liveguard-theme', theme);
        } catch (error) {
            console.warn('Không thể lưu tùy chọn giao diện.', error);
        }
    });

    mobileMenuButton?.addEventListener('click', () => {
        const isExpanded = mobileMenuButton.getAttribute('aria-expanded') === 'true';
        mobileMenuButton.setAttribute('aria-expanded', String(!isExpanded));
        mobileNav.hidden = isExpanded;
    });

    document.querySelectorAll('[data-threshold-picker]').forEach((picker) => {
        const slider = picker.querySelector('[data-threshold-slider]');
        const markers = [...picker.querySelectorAll('[data-threshold-marker]')];
        const levelInput = picker.querySelector('[data-threshold-level-input]');
        const value = picker.querySelector('[data-threshold-value]');
        const form = picker.closest('[data-threshold-control]');
        const feedback = form?.querySelector('[data-threshold-feedback]');
        if (!slider || !levelInput || !value || !markers.length) return;

        let savedLevel = levelInput.value;
        const renderLevel = (level) => {
            const selected = markers.find((marker) => marker.dataset.thresholdLevel === level);
            if (!selected) return null;

            slider.value = selected.dataset.thresholdIndex;
            slider.setAttribute(
                'aria-valuetext',
                `${selected.dataset.thresholdShortLabel} · ${selected.dataset.thresholdValue}`,
            );
            levelInput.value = level;
            value.textContent = selected.dataset.thresholdValue;
            markers.forEach((marker) => {
                marker.setAttribute('aria-pressed', String(marker === selected));
            });
            return selected;
        };
        const persistLevel = async () => {
            const selected = markers.find((marker) => marker.dataset.thresholdLevel === levelInput.value);
            if (!form || !selected || selected.dataset.thresholdLevel === savedLevel) return;

            const submittedLevel = selected.dataset.thresholdLevel;
            slider.disabled = true;
            markers.forEach((marker) => { marker.disabled = true; });
            if (feedback) feedback.textContent = 'Đang lưu ngưỡng…';

            try {
                const response = await fetch(form.action, {
                    method: 'PATCH',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify({ threshold_level: submittedLevel }),
                });
                const data = await response.json().catch(() => ({}));
                if (!response.ok || data.ok !== true || data.threshold_level !== submittedLevel) {
                    throw new Error(data.message || 'Không thể lưu ngưỡng.');
                }

                savedLevel = submittedLevel;
                value.textContent = Number(data.spam_threshold).toFixed(2);
                if (feedback) {
                    feedback.textContent = `${selected.dataset.thresholdLabel} đã lưu; áp dụng cho bình luận tiếp theo.`;
                }
            } catch (error) {
                renderLevel(savedLevel);
                if (feedback) feedback.textContent = error.message || 'Không thể lưu ngưỡng.';
            } finally {
                slider.disabled = false;
                markers.forEach((marker) => { marker.disabled = false; });
            }
        };

        slider.addEventListener('input', () => {
            const selected = markers.find((marker) => marker.dataset.thresholdIndex === slider.value);
            if (selected) renderLevel(selected.dataset.thresholdLevel);
        });
        slider.addEventListener('change', persistLevel);
        markers.forEach((marker) => {
            marker.addEventListener('click', () => {
                if (marker.disabled) return;
                renderLevel(marker.dataset.thresholdLevel);
                persistLevel();
            });
        });
    });

    // Auto-dismissing flash toasts with manual close and safe timer cleanup
    const toastTimers = new Map();
    const dismissToast = (toast) => {
        if (!toast || toast.dataset.dismissing === 'true') return;
        toast.dataset.dismissing = 'true';
        const timer = toastTimers.get(toast);
        if (timer !== undefined) {
            window.clearTimeout(timer);
            toastTimers.delete(toast);
        }
        toast.classList.add('is-dismissing');
        const removeTimer = window.setTimeout(() => {
            toast.remove();
            toastTimers.delete(toast);
        }, 300);
        toastTimers.set(toast, removeTimer);
    };
    const clearAllToastTimers = () => {
        toastTimers.forEach((timer) => window.clearTimeout(timer));
        toastTimers.clear();
    };
    window.addEventListener('pagehide', clearAllToastTimers, { once: true });

    document.querySelectorAll('[data-toast]').forEach((toast) => {
        toast.querySelector('[data-toast-close]')?.addEventListener('click', () => dismissToast(toast));
        const delayMs = Number(toast.dataset.autoDismiss || 4000);
        if (Number.isFinite(delayMs) && delayMs > 0) {
            const timer = window.setTimeout(() => dismissToast(toast), delayMs);
            toastTimers.set(toast, timer);
        }
    });

    // Copy buttons with plain-HTTP fallback for Radmin VPN
    let copyFeedbackTimer = null;
    window.addEventListener('pagehide', () => {
        if (copyFeedbackTimer !== null) window.clearTimeout(copyFeedbackTimer);
    }, { once: true });

    const copyToClipboard = async (text) => {
        if (navigator.clipboard?.writeText) {
            try {
                await navigator.clipboard.writeText(text);
                return true;
            } catch {
                // Fall back to execCommand on HTTP origins.
            }
        }
        const textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.setAttribute('readonly', '');
        textarea.style.position = 'fixed';
        textarea.style.opacity = '0';
        document.body.append(textarea);
        textarea.select();
        let copied = false;
        try {
            copied = document.execCommand('copy');
        } catch {
            copied = false;
        }
        textarea.remove();
        return copied;
    };

    document.querySelectorAll('[data-copy-text]').forEach((button) => {
        button.addEventListener('click', async () => {
            const text = button.dataset.copyText || '';
            const ok = await copyToClipboard(text);
            const card = button.closest('.obs-credentials-card');
            const feedback = card?.querySelector('[data-copy-feedback]');
            const originalLabel = button.dataset.originalLabel || button.textContent;
            button.dataset.originalLabel = originalLabel;
            button.textContent = ok ? 'Đã chép' : 'Lỗi';
            if (feedback) {
                feedback.textContent = ok
                    ? `Đã sao chép: ${text}`
                    : 'Không thể sao chép tự động; hãy chọn và copy thủ công.';
            }
            if (copyFeedbackTimer !== null) window.clearTimeout(copyFeedbackTimer);
            copyFeedbackTimer = window.setTimeout(() => {
                button.textContent = originalLabel;
                copyFeedbackTimer = null;
            }, 2000);
        });
    });

    const healthBadge = document.getElementById('ai-health-status');
    const healthLabel = document.getElementById('ai-health-label');
    if (!healthBadge || !healthLabel) return;

    const checkHealth = async () => {
        try {
            const response = await fetch(healthBadge.dataset.healthUrl, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                cache: 'no-store',
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.label || 'AI · Offline');
            healthBadge.dataset.state = data.state;
            healthLabel.textContent = data.label;
        } catch {
            healthBadge.dataset.state = 'offline';
            healthLabel.textContent = 'AI · Offline';
        }
    };

    checkHealth();
    window.setInterval(checkHealth, 30000);
})();
