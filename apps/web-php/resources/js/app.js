import './bootstrap';

const player = document.querySelector('[data-hls-url]');

if (player instanceof HTMLVideoElement) {
    const source = (player.dataset.hlsUrl || '').trim();
    const fallbackUrl = (player.dataset.fallbackUrl || '').trim();
    const isLive = player.dataset.streamLive === '1';
    const status = document.querySelector('[data-player-status]');
    const retryDelaysMs = [3000, 5000, 8000, 12000, 15000];

    let hlsInstance = null;
    let retryTimer = null;
    let retryAttempt = 0;
    let mediaRecoveryAttempts = 0;
    let isDisposed = false;

    const setStatus = (message, visible = true) => {
        if (!status) return;
        status.hidden = !visible;
        if (visible && message) status.textContent = message;
    };

    const ensurePoster = () => {
        if (fallbackUrl && !player.getAttribute('poster')) {
            player.setAttribute('poster', fallbackUrl);
        }
    };

    const clearRetryTimer = () => {
        if (retryTimer !== null) {
            window.clearTimeout(retryTimer);
            retryTimer = null;
        }
    };

    const destroyHls = () => {
        if (!hlsInstance) return;
        try {
            hlsInstance.destroy();
        } catch {
            // Keep player teardown completely isolated from chat/moderation scripts.
        }
        hlsInstance = null;
    };

    const scheduleRetry = (retryFn) => {
        clearRetryTimer();
        if (isDisposed || !isLive) return;
        const delay = retryDelaysMs[Math.min(retryAttempt, retryDelaysMs.length - 1)];
        retryAttempt += 1;
        retryTimer = window.setTimeout(() => {
            retryTimer = null;
            if (!isDisposed) retryFn();
        }, delay);
    };

    const cleanup = () => {
        isDisposed = true;
        clearRetryTimer();
        destroyHls();
    };

    window.addEventListener('pagehide', cleanup, { once: true });

    try {
        ensurePoster();

        if (!source) {
            setStatus('Chưa có nguồn phát HLS.');
        } else if (player.canPlayType('application/vnd.apple.mpegurl') !== '') {
            const loadNative = () => {
                if (isDisposed) return;
                setStatus('Đang kết nối luồng HLS…');
                player.src = source;
                player.load();
            };

            player.addEventListener('loadeddata', () => {
                retryAttempt = 0;
                mediaRecoveryAttempts = 0;
                setStatus('', false);
            });
            player.addEventListener('error', () => {
                ensurePoster();
                setStatus(
                    isLive
                        ? 'Đang chờ tín hiệu livestream từ OBS… sẽ tự kết nối lại.'
                        : 'Không thể phát luồng HLS.',
                );
                scheduleRetry(loadNative);
            });

            loadNative();
        } else {
            import('hls.js/light')
                .then(({ default: Hls }) => {
                    if (isDisposed) return;
                    if (!Hls.isSupported()) {
                        setStatus('Trình duyệt không hỗ trợ phát luồng HLS.');
                        return;
                    }

                    const initHls = () => {
                        if (isDisposed) return;
                        destroyHls();
                        setStatus('Đang kết nối luồng HLS…');

                        const hls = new Hls({
                            lowLatencyMode: true,
                            liveSyncDurationCount: 2,
                            liveMaxLatencyDurationCount: 5,
                            backBufferLength: 30,
                            maxLoadingDelay: 4,
                            manifestLoadingMaxRetry: 1,
                        });
                        hlsInstance = hls;

                        hls.on(Hls.Events.MANIFEST_PARSED, () => {
                            retryAttempt = 0;
                            mediaRecoveryAttempts = 0;
                            setStatus('', false);
                        });

                        hls.on(Hls.Events.ERROR, (_event, data) => {
                            if (isDisposed || !data?.fatal) return;

                            if (data.type === Hls.ErrorTypes.MEDIA_ERROR && mediaRecoveryAttempts < 2) {
                                mediaRecoveryAttempts += 1;
                                setStatus('Đang khôi phục luồng phát…');
                                try {
                                    hls.recoverMediaError();
                                    return;
                                } catch {
                                    // Fall through to full retry/fallback.
                                }
                            }

                            destroyHls();
                            ensurePoster();
                            if (data.type === Hls.ErrorTypes.NETWORK_ERROR && isLive) {
                                setStatus('Đang chờ tín hiệu livestream từ OBS… sẽ tự kết nối lại.');
                                scheduleRetry(initHls);
                            } else {
                                setStatus(
                                    isLive
                                        ? 'Mất kết nối luồng HLS… sẽ tự thử lại.'
                                        : 'Không thể phát luồng HLS trên trình duyệt này.',
                                );
                                scheduleRetry(initHls);
                            }
                        });

                        try {
                            hls.loadSource(source);
                            hls.attachMedia(player);
                        } catch {
                            destroyHls();
                            ensurePoster();
                            setStatus('Không thể khởi tạo trình phát HLS.');
                            scheduleRetry(initHls);
                        }
                    };

                    initHls();
                })
                .catch(() => {
                    ensurePoster();
                    setStatus('Không tải được trình phát HLS.');
                });
        }
    } catch {
        ensurePoster();
        setStatus('Không thể khởi tạo trình phát HLS.');
    }
}
