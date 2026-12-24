(() => {
    const body = document.body;
    const root = document.documentElement;
    const themeButton = document.querySelector('.theme-toggle');
    const mobileMenuButton = document.querySelector('.mobile-menu-toggle');
    const mobileNav = document.querySelector('.mobile-nav');
    const accountMenu = document.querySelector('.account-menu');
    const accountButton = accountMenu?.querySelector('.account-toggle');
    const accountDropdown = accountMenu?.querySelector('.account-dropdown');

    document.querySelector('.sidebar-toggle')?.addEventListener('click', () => {
        if (window.innerWidth <= 760) {
            document.querySelector('.yt-sidebar')?.classList.toggle('mobile-open');
            return;
        }
        if (window.innerWidth <= 1366) {
            document.body.classList.toggle('sidebar-expanded');
            return;
        }
        document.body.classList.toggle('sidebar-mini');
    });
    document.querySelector('.create-button')?.addEventListener('click', (event) => {
        const menu = event.currentTarget.nextElementSibling;
        if (!menu) return;
        menu.hidden = !menu.hidden;
        event.currentTarget.setAttribute('aria-expanded', String(!menu.hidden));
    });
    accountButton?.addEventListener('click', () => {
        if (!accountDropdown) return;
        accountDropdown.hidden = !accountDropdown.hidden;
        accountButton.setAttribute('aria-expanded', String(!accountDropdown.hidden));
    });
    document.addEventListener('click', (event) => {
        if (!accountMenu?.contains(event.target) && accountDropdown && !accountDropdown.hidden) {
            accountDropdown.hidden = true;
            accountButton?.setAttribute('aria-expanded', 'false');
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && accountDropdown && !accountDropdown.hidden) {
            accountDropdown.hidden = true;
            accountButton?.setAttribute('aria-expanded', 'false');
            accountButton?.focus();
        }
    });
    document.querySelectorAll('[data-confirm-end-stream]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm('Bạn có chắc muốn kết thúc livestream này?')) {
                event.preventDefault();
            }
        });
    });
    document.querySelectorAll('.filter-chip').forEach((chip) => {
        chip.addEventListener('click', () => {
            document.querySelectorAll('.filter-chip').forEach((item) => item.classList.remove('active'));
            chip.classList.add('active');
            const filter = chip.dataset.filter;
            document.querySelectorAll('.youtube-stream-card').forEach((card) => {
                card.hidden = filter !== 'Tất cả'
                    && !(filter === 'Đang trực tiếp' && card.dataset.live === '1')
                    && !(filter === 'Sắp diễn ra' && card.dataset.live !== '1')
                    && card.dataset.category !== filter;
            });
        });
    });
    document.querySelectorAll('[data-live-studio]').forEach((form) => {
        const preview = form.querySelector('[data-preview]');
        const fileInput = form.querySelector('[name="media_file"]');
        const urlInput = form.querySelector('[name="media_url"]');
        const replacePreview = (source) => {
            const type = form.querySelector('[name="media_type"]:checked')?.value || 'image';
            const existingStatus = preview.querySelector('.studio-preview-status');
            preview.innerHTML = type === 'video'
                ? `<video src="${source}" muted loop autoplay></video>`
                : `<img src="${source}" alt="Xem trước livestream">`;
            if (existingStatus) preview.append(existingStatus);
        };
        fileInput?.addEventListener('change', () => {
            const file = fileInput.files?.[0];
            if (file) replacePreview(URL.createObjectURL(file));
        });
        urlInput?.addEventListener('change', () => {
            if (!urlInput.value || /\.m3u8(?:$|\?)/i.test(urlInput.value)) return;
            replacePreview(urlInput.value);
        });
        form.querySelectorAll('[data-fill-hls-url]').forEach((button) => button.addEventListener('click', () => {
            const videoRadio = form.querySelector('[name="media_type"][value="video"]');
            if (videoRadio) videoRadio.checked = true;
            if (urlInput) {
                urlInput.value = button.dataset.fillHlsUrl || '';
                urlInput.focus();
            }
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
