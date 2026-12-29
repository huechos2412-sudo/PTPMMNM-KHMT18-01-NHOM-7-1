(() => {
    const HIDE_DELAY_MS = 2600;
    const THEATER_STORAGE_KEY = 'liveguard-theater-mode';

    const formatTime = (seconds) => {
        if (!Number.isFinite(seconds) || seconds < 0) return '0:00';
        const total = Math.floor(seconds);
        const hrs = Math.floor(total / 3600);
        const mins = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        const paddedSecs = String(secs).padStart(2, '0');
        if (hrs > 0) {
            return `${hrs}:${String(mins).padStart(2, '0')}:${paddedSecs}`;
        }
        return `${mins}:${paddedSecs}`;
    };

    const FLASH_ICONS = {
        play: '<svg viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg>',
        pause: '<svg viewBox="0 0 24 24"><path d="M6 5h4v14H6zM14 5h4v14h-4z"/></svg>',
        mute: '<svg viewBox="0 0 24 24"><path d="M11 5L6 9H2v6h4l5 4V5z"/><path d="M22 9l-6 6M16 9l6 6"/></svg>',
        volume: '<svg viewBox="0 0 24 24"><path d="M11 5L6 9H2v6h4l5 4V5z"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07M19.07 4.93a10 10 0 0 1 0 14.14"/></svg>',
        back: '<svg viewBox="0 0 24 24"><path d="M11 19l-7-7 7-7M19 19l-7-7 7-7"/></svg>',
        forward: '<svg viewBox="0 0 24 24"><path d="M13 5l7 7-7 7M5 5l7 7-7 7"/></svg>',
    };

    const initPlayer = (root) => {
        if (!(root instanceof HTMLElement) || root.dataset.ytBound === '1') return;
        const video = root.querySelector('video.video-player');
        if (!(video instanceof HTMLVideoElement)) return;

        root.dataset.ytBound = '1';
        video.removeAttribute('controls');

        const streamApp = root.closest('#stream-app') || document.getElementById('stream-app');
        const isLiveDeclared = root.dataset.isLive === '1';

        const bigPlayBtn = root.querySelector('[data-yt-big-play]');
        const playBtn = root.querySelector('[data-yt-play]');
        const muteBtn = root.querySelector('[data-yt-mute]');
        const volumeSlider = root.querySelector('[data-yt-volume]');
        const currentTimeEl = root.querySelector('[data-yt-current]');
        const durationEl = root.querySelector('[data-yt-duration]');
        const progressWrap = root.querySelector('[data-yt-progress]');
        const progressPlayed = root.querySelector('[data-yt-played]');
        const progressBuffer = root.querySelector('[data-yt-buffer]');
        const progressHover = root.querySelector('[data-yt-hover]');
        const tooltipEl = root.querySelector('[data-yt-tooltip]');
        const settingsToggle = root.querySelector('[data-yt-settings-toggle]');
        const settingsMenu = root.querySelector('[data-yt-settings-menu]');
        const speedButtons = [...root.querySelectorAll('[data-yt-speed]')];
        const loopBtn = root.querySelector('[data-yt-loop]');
        const pipBtn = root.querySelector('[data-yt-pip]');
        const theaterBtn = root.querySelector('[data-yt-theater]');
        const fullscreenBtn = root.querySelector('[data-yt-fullscreen]');
        const liveBtn = root.querySelector('[data-yt-live-btn]');
        const liveText = root.querySelector('[data-yt-live-text]');
        const topLiveEdgeBtn = root.querySelector('[data-live-edge-button]');
        const spinner = root.querySelector('[data-yt-spinner]');
        const flashEl = root.querySelector('[data-yt-flash]');
        const errorOverlay = root.querySelector('[data-yt-error]');
        const errorText = root.querySelector('[data-yt-error-text]');

        let hideTimer = null;
        let flashTimer = null;
        let isScrubbing = false;
        let clickToggleTimer = null;
        let lastVolume = video.volume > 0 ? video.volume : 1;

        const isLive = () => isLiveDeclared || video.duration === Infinity;

        const showFlash = (key) => {
            if (!flashEl || !FLASH_ICONS[key]) return;
            flashEl.innerHTML = FLASH_ICONS[key];
            flashEl.hidden = false;
            flashEl.classList.remove('is-active');
            // Restart animation cleanly
            void flashEl.offsetWidth;
            flashEl.classList.add('is-active');
            if (flashTimer !== null) window.clearTimeout(flashTimer);
            flashTimer = window.setTimeout(() => {
                flashEl.classList.remove('is-active');
                flashEl.hidden = true;
                flashTimer = null;
            }, 520);
        };

        const setSettingsOpen = (open) => {
            if (!settingsMenu || !settingsToggle) return;
            settingsMenu.hidden = !open;
            settingsToggle.setAttribute('aria-expanded', String(open));
            root.classList.toggle('is-menu-open', open);
            if (open) {
                revealControls(false);
            } else {
                scheduleHideControls();
            }
        };

        const clearHideTimer = () => {
            if (hideTimer !== null) {
                window.clearTimeout(hideTimer);
                hideTimer = null;
            }
        };

        const shouldKeepControlsVisible = () => {
            if (video.paused || video.ended || isScrubbing) return true;
            if (settingsMenu && !settingsMenu.hidden) return true;
            if (root.querySelector('.yt-controls:hover')) return true;
            return false;
        };

        const scheduleHideControls = () => {
            clearHideTimer();
            if (shouldKeepControlsVisible()) return;
            hideTimer = window.setTimeout(() => {
                if (!shouldKeepControlsVisible()) {
                    root.classList.remove('is-controls-visible');
                }
                hideTimer = null;
            }, HIDE_DELAY_MS);
        };

        const revealControls = (autoHide = true) => {
            root.classList.add('is-controls-visible');
            clearHideTimer();
            if (autoHide) scheduleHideControls();
        };

        const updatePlayState = () => {
            const ended = video.ended && !isLive();
            const paused = video.paused;
            root.classList.toggle('is-paused', paused);
            root.classList.toggle('is-playing', !paused);
            root.classList.toggle('is-ended', ended);
            if (!paused) {
                root.classList.add('has-started');
            }
            if (playBtn) {
                const label = ended ? 'Phát lại' : (paused ? 'Phát (k)' : 'Tạm dừng (k)');
                playBtn.setAttribute('aria-label', label);
                playBtn.title = label;
            }
            if (bigPlayBtn) {
                bigPlayBtn.setAttribute('aria-label', ended ? 'Phát lại video' : 'Phát video');
            }
            if (paused || ended) {
                revealControls(false);
            } else {
                scheduleHideControls();
            }
        };

        const updateVolumeState = () => {
            const muted = video.muted || video.volume === 0;
            const level = muted ? 0 : video.volume;
            let state = 'high';
            if (muted) state = 'mute';
            else if (level < 0.5) state = 'low';

            root.dataset.volumeState = state;
            if (volumeSlider) {
                volumeSlider.value = String(level);
                volumeSlider.style.setProperty('--yt-vol-pct', `${Math.round(level * 100)}%`);
            }
            if (muteBtn) {
                const label = muted ? 'Bật tiếng (m)' : 'Tắt tiếng (m)';
                muteBtn.setAttribute('aria-label', label);
                muteBtn.title = label;
            }
        };

        const getSeekableRange = () => {
            try {
                if (video.seekable && video.seekable.length > 0) {
                    const start = video.seekable.start(0);
                    const end = video.seekable.end(video.seekable.length - 1);
                    if (Number.isFinite(start) && Number.isFinite(end) && end > start) {
                        return { start, end };
                    }
                }
            } catch {
                // Ignore transient seekable errors
            }
            try {
                if (video.buffered && video.buffered.length > 0) {
                    const start = video.buffered.start(0);
                    const end = video.buffered.end(video.buffered.length - 1);
                    if (Number.isFinite(start) && Number.isFinite(end) && end > start) {
                        return { start, end };
                    }
                }
            } catch {
                // Ignore transient buffered errors
            }
            return null;
        };

        const getLiveEdgePosition = () => getSeekableRange()?.end ?? null;

        const updateLiveState = () => {
            if (!isLive()) return;
            const range = getSeekableRange();
            const edge = range?.end ?? null;
            const start = range?.start ?? 0;
            const windowSpan = edge !== null ? Math.max(0, edge - start) : 0;
            const behind = edge !== null ? Math.max(0, edge - video.currentTime) : 0;
            const atLive = !video.paused && (edge === null || behind <= 6);
            if (liveBtn) {
                liveBtn.classList.toggle('is-at-live', atLive);
                liveBtn.classList.toggle('is-behind-live', !atLive);
                liveBtn.setAttribute('aria-label', atLive ? 'Đang xem trực tiếp' : 'Nhảy về trực tiếp');
            }
            if (liveText) {
                liveText.textContent = atLive ? 'TRỰC TIẾP' : 'VỀ TRỰC TIẾP';
            }
            if (progressPlayed) {
                if (atLive || windowSpan <= 0) {
                    progressPlayed.style.width = '100%';
                } else {
                    const ratio = Math.max(0, Math.min(1, (video.currentTime - start) / windowSpan));
                    progressPlayed.style.width = `${ratio * 100}%`;
                }
            }
            if (progressBuffer) {
                progressBuffer.style.width = windowSpan > 0 ? '100%' : '0%';
            }
            if (progressWrap && windowSpan > 0) {
                const pct = Math.max(0, Math.min(100, Math.round(((video.currentTime - start) / windowSpan) * 100)));
                progressWrap.setAttribute('aria-valuenow', String(pct));
                progressWrap.setAttribute('aria-valuetext', atLive ? 'Trực tiếp' : `-${formatTime(behind)}`);
            }
        };

        const updateProgress = () => {
            if (isLive()) {
                updateLiveState();
                return;
            }
            const duration = Number.isFinite(video.duration) && video.duration > 0 ? video.duration : 0;
            const current = Math.max(0, Math.min(duration || video.currentTime, video.currentTime));
            const pct = duration > 0 ? (current / duration) * 100 : 0;

            if (progressPlayed) progressPlayed.style.width = `${pct}%`;
            if (currentTimeEl) currentTimeEl.textContent = formatTime(current);
            if (durationEl) durationEl.textContent = formatTime(duration);
            if (progressWrap) {
                progressWrap.setAttribute('aria-valuenow', String(Math.round(pct)));
                progressWrap.setAttribute('aria-valuetext', `${formatTime(current)} / ${formatTime(duration)}`);
            }

            if (progressBuffer && duration > 0 && video.buffered && video.buffered.length > 0) {
                let bufferedEnd = 0;
                for (let i = 0; i < video.buffered.length; i += 1) {
                    if (video.buffered.start(i) <= current && video.buffered.end(i) >= bufferedEnd) {
                        bufferedEnd = video.buffered.end(i);
                    } else if (bufferedEnd === 0 && video.buffered.end(i) > bufferedEnd) {
                        bufferedEnd = video.buffered.end(i);
                    }
                }
                const bufferPct = Math.max(pct, Math.min(100, (bufferedEnd / duration) * 100));
                progressBuffer.style.width = `${bufferPct}%`;
            }
        };

        const togglePlay = async (withFlash = true) => {
            if (errorOverlay && !errorOverlay.hidden) return;
            try {
                if (video.paused || video.ended) {
                    if (video.ended && !isLive()) video.currentTime = 0;
                    await video.play();
                    if (withFlash) showFlash('play');
                } else {
                    video.pause();
                    if (withFlash) showFlash('pause');
                }
            } catch (err) {
                if (err?.name === 'NotAllowedError') {
                    video.muted = true;
                    updateVolumeState();
                    video.play().catch(() => {});
                }
            }
        };

        const toggleMute = (withFlash = true) => {
            if (video.muted || video.volume === 0) {
                video.muted = false;
                video.volume = lastVolume > 0 ? lastVolume : 1;
                if (withFlash) showFlash('volume');
            } else {
                lastVolume = video.volume;
                video.muted = true;
                if (withFlash) showFlash('mute');
            }
            updateVolumeState();
        };

        const jumpToLive = () => {
            if (topLiveEdgeBtn) {
                topLiveEdgeBtn.click();
            } else {
                const edge = getLiveEdgePosition();
                if (edge !== null) video.currentTime = Math.max(0, edge - 0.5);
            }
            if (video.paused) video.play().catch(() => {});
            updateLiveState();
        };

        const seekFromClientX = (clientX, updateTooltipOnly = false) => {
            if (!progressWrap) return;
            const rect = progressWrap.getBoundingClientRect();
            if (rect.width <= 0) return;
            const ratio = Math.max(0, Math.min(1, (clientX - rect.left) / rect.width));

            if (isLive()) {
                const range = getSeekableRange();
                if (progressHover) progressHover.style.width = `${ratio * 100}%`;
                if (!range) {
                    if (tooltipEl) {
                        tooltipEl.hidden = false;
                        tooltipEl.textContent = 'Trực tiếp';
                        tooltipEl.style.left = `${Math.max(4, Math.min(96, ratio * 100))}%`;
                    }
                    return;
                }
                const targetTime = range.start + ratio * (range.end - range.start);
                const behindSec = Math.max(0, range.end - targetTime);
                if (tooltipEl) {
                    tooltipEl.hidden = false;
                    tooltipEl.textContent = behindSec <= 2 ? 'Trực tiếp' : `-${formatTime(behindSec)}`;
                    tooltipEl.style.left = `${Math.max(4, Math.min(96, ratio * 100))}%`;
                }
                if (!updateTooltipOnly) {
                    video.currentTime = targetTime;
                    updateLiveState();
                }
                return;
            }

            const duration = Number.isFinite(video.duration) && video.duration > 0 ? video.duration : 0;
            if (progressHover) progressHover.style.width = `${ratio * 100}%`;
            if (tooltipEl && duration > 0) {
                tooltipEl.hidden = false;
                tooltipEl.textContent = formatTime(ratio * duration);
                tooltipEl.style.left = `${Math.max(4, Math.min(96, ratio * 100))}%`;
            }
            if (!updateTooltipOnly && duration > 0) {
                video.currentTime = ratio * duration;
                updateProgress();
            }
        };

        const setTheater = (enabled, persist = true) => {
            if (!streamApp || !theaterBtn) return;
            streamApp.classList.toggle('is-theater', enabled);
            root.classList.toggle('is-theater', enabled);
            theaterBtn.setAttribute('aria-pressed', String(enabled));
            theaterBtn.setAttribute('aria-label', enabled ? 'Chế độ mặc định (t)' : 'Chế độ rạp chiếu phim (t)');
            theaterBtn.title = enabled ? 'Chế độ mặc định (t)' : 'Chế độ rạp chiếu phim (t)';
            if (persist) {
                try {
                    localStorage.setItem(THEATER_STORAGE_KEY, enabled ? '1' : '0');
                } catch {
                    // Ignore storage failures
                }
            }
        };

        const toggleFullscreen = async () => {
            try {
                if (document.fullscreenElement === root || document.fullscreenElement === video) {
                    await document.exitFullscreen();
                } else if (root.requestFullscreen) {
                    await root.requestFullscreen();
                } else if (video.webkitEnterFullscreen) {
                    video.webkitEnterFullscreen();
                }
            } catch {
                // Fullscreen may be blocked outside user gesture
            }
        };

        const syncFullscreenState = () => {
            const active = document.fullscreenElement === root || document.fullscreenElement === video;
            root.classList.toggle('is-fullscreen', active);
            if (fullscreenBtn) {
                const label = active ? 'Thoát toàn màn hình (f)' : 'Toàn màn hình (f)';
                fullscreenBtn.setAttribute('aria-label', label);
                fullscreenBtn.title = label;
            }
        };

        const setSpeed = (rate) => {
            video.playbackRate = rate;
            speedButtons.forEach((btn) => {
                const active = Number(btn.dataset.ytSpeed) === rate;
                btn.classList.toggle('is-active', active);
                btn.setAttribute('aria-checked', String(active));
            });
        };

        const skipBy = (deltaSec) => {
            if (isLive()) {
                const range = getSeekableRange();
                if (!range) return;
                video.currentTime = Math.max(range.start, Math.min(range.end - 0.5, video.currentTime + deltaSec));
                updateLiveState();
                showFlash(deltaSec < 0 ? 'back' : 'forward');
                revealControls(true);
                return;
            }
            const duration = Number.isFinite(video.duration) ? video.duration : Infinity;
            video.currentTime = Math.max(0, Math.min(duration, video.currentTime + deltaSec));
            updateProgress();
            showFlash(deltaSec < 0 ? 'back' : 'forward');
            revealControls(true);
        };

        // Restore theater mode preference
        try {
            if (localStorage.getItem(THEATER_STORAGE_KEY) === '1' && window.innerWidth >= 1024) {
                setTheater(true, false);
            }
        } catch {
            // Ignore storage failures
        }

        // Picture-in-Picture support detection
        if (pipBtn && document.pictureInPictureEnabled && typeof video.requestPictureInPicture === 'function') {
            pipBtn.hidden = false;
            pipBtn.addEventListener('click', async () => {
                try {
                    if (document.pictureInPictureElement === video) {
                        await document.exitPictureInPicture();
                    } else {
                        await video.requestPictureInPicture();
                    }
                } catch {
                    // Ignore PiP rejection
                }
            });
        }

        // Button listeners
        bigPlayBtn?.addEventListener('click', (event) => {
            event.stopPropagation();
            togglePlay(false);
        });
        playBtn?.addEventListener('click', () => togglePlay(true));
        muteBtn?.addEventListener('click', () => toggleMute(true));
        liveBtn?.addEventListener('click', jumpToLive);
        theaterBtn?.addEventListener('click', () => setTheater(!streamApp?.classList.contains('is-theater')));
        fullscreenBtn?.addEventListener('click', toggleFullscreen);

        volumeSlider?.addEventListener('input', () => {
            const next = Number(volumeSlider.value);
            video.volume = Math.max(0, Math.min(1, next));
            video.muted = next === 0;
            if (next > 0) lastVolume = next;
            updateVolumeState();
        });

        settingsToggle?.addEventListener('click', (event) => {
            event.stopPropagation();
            setSettingsOpen(Boolean(settingsMenu?.hidden));
        });
        speedButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                setSpeed(Number(btn.dataset.ytSpeed) || 1);
                setSettingsOpen(false);
            });
        });
        loopBtn?.addEventListener('click', () => {
            video.loop = !video.loop;
            loopBtn.setAttribute('aria-checked', String(video.loop));
            loopBtn.classList.toggle('is-active', video.loop);
        });

        // Video click: single click play/pause, double click fullscreen
        video.addEventListener('click', () => {
            if (settingsMenu && !settingsMenu.hidden) {
                setSettingsOpen(false);
                return;
            }
            if (clickToggleTimer !== null) {
                window.clearTimeout(clickToggleTimer);
                clickToggleTimer = null;
                toggleFullscreen();
                return;
            }
            clickToggleTimer = window.setTimeout(() => {
                clickToggleTimer = null;
                togglePlay(true);
            }, 210);
        });

        // Progress bar interactions (click, drag scrub, hover preview, keyboard)
        progressWrap?.addEventListener('pointerdown', (event) => {
            isScrubbing = true;
            root.classList.add('is-scrubbing');
            progressWrap.setPointerCapture?.(event.pointerId);
            seekFromClientX(event.clientX, false);
            revealControls(false);
        });
        progressWrap?.addEventListener('pointermove', (event) => {
            seekFromClientX(event.clientX, !isScrubbing);
        });
        const stopScrubbing = () => {
            if (!isScrubbing) return;
            isScrubbing = false;
            root.classList.remove('is-scrubbing');
            scheduleHideControls();
        };
        progressWrap?.addEventListener('pointerup', stopScrubbing);
        progressWrap?.addEventListener('pointercancel', stopScrubbing);
        progressWrap?.addEventListener('pointerleave', () => {
            if (!isScrubbing) {
                if (progressHover) progressHover.style.width = '0%';
                if (tooltipEl) tooltipEl.hidden = true;
            }
        });
        progressWrap?.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowLeft') { event.preventDefault(); skipBy(-5); }
            if (event.key === 'ArrowRight') { event.preventDefault(); skipBy(5); }
        });

        // Hover / activity control visibility
        root.addEventListener('pointermove', () => revealControls(true));
        root.addEventListener('pointerleave', () => {
            if (settingsMenu?.hidden !== false) scheduleHideControls();
        });
        root.addEventListener('focusin', () => revealControls(false));
        root.addEventListener('focusout', () => scheduleHideControls());

        // Close settings menu on outside click
        document.addEventListener('click', (event) => {
            if (settingsMenu && !settingsMenu.hidden && !root.querySelector('.yt-settings-wrap')?.contains(event.target)) {
                setSettingsOpen(false);
            }
        });

        // Keyboard shortcuts when player is focused
        root.addEventListener('keydown', (event) => {
            const tag = event.target?.tagName;
            if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || event.target?.isContentEditable) return;
            const key = event.key.toLowerCase();

            if (event.key === 'Escape' && settingsMenu && !settingsMenu.hidden) {
                event.preventDefault();
                setSettingsOpen(false);
                settingsToggle?.focus();
                return;
            }
            if (event.target === progressWrap && (key === 'arrowleft' || key === 'arrowright')) return;

            if (key === 'k' || (key === ' ' && tag !== 'BUTTON')) {
                event.preventDefault();
                togglePlay(true);
            } else if (key === 'm') {
                event.preventDefault();
                toggleMute(true);
            } else if (key === 'f') {
                event.preventDefault();
                toggleFullscreen();
            } else if (key === 't') {
                event.preventDefault();
                setTheater(!streamApp?.classList.contains('is-theater'));
            } else if (key === 'i' && pipBtn && !pipBtn.hidden) {
                event.preventDefault();
                pipBtn.click();
            } else if (key === 'j') {
                event.preventDefault();
                skipBy(-10);
            } else if (key === 'l') {
                event.preventDefault();
                skipBy(10);
            } else if (key === 'arrowleft') {
                event.preventDefault();
                skipBy(-5);
            } else if (key === 'arrowright') {
                event.preventDefault();
                skipBy(5);
            } else if (key === 'arrowup') {
                event.preventDefault();
                video.muted = false;
                video.volume = Math.min(1, video.volume + 0.05);
                lastVolume = video.volume;
                updateVolumeState();
                revealControls(true);
            } else if (key === 'arrowdown') {
                event.preventDefault();
                video.volume = Math.max(0, video.volume - 0.05);
                video.muted = video.volume === 0;
                updateVolumeState();
                revealControls(true);
            }
        });

        // Media events
        video.addEventListener('play', () => {
            if (errorOverlay) errorOverlay.hidden = true;
            updatePlayState();
        });
        video.addEventListener('pause', updatePlayState);
        video.addEventListener('ended', updatePlayState);
        video.addEventListener('loadedmetadata', () => {
            if (errorOverlay) errorOverlay.hidden = true;
            updateProgress();
        });
        video.addEventListener('durationchange', updateProgress);
        video.addEventListener('timeupdate', updateProgress);
        video.addEventListener('progress', updateProgress);
        video.addEventListener('volumechange', updateVolumeState);
        video.addEventListener('waiting', () => {
            root.classList.add('is-buffering');
            if (spinner) spinner.hidden = false;
        });
        const clearBuffering = () => {
            root.classList.remove('is-buffering');
            if (spinner) spinner.hidden = true;
        };
        video.addEventListener('playing', clearBuffering);
        video.addEventListener('canplay', clearBuffering);
        video.addEventListener('seeked', clearBuffering);
        video.addEventListener('pause', clearBuffering);
        video.addEventListener('error', () => {
            // For live HLS, app.js handles reconnection status gracefully.
            if (isLiveDeclared) return;
            clearBuffering();
            if (errorOverlay) errorOverlay.hidden = false;
            if (errorText) errorText.textContent = 'Không thể tải video. Vui lòng thử lại sau.';
        });

        document.addEventListener('fullscreenchange', syncFullscreenState);

        // Initial render
        updatePlayState();
        updateVolumeState();
        updateProgress();
        syncFullscreenState();
    };

    document.querySelectorAll('[data-yt-player]').forEach(initPlayer);
})();
