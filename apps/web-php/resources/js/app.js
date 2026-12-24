import './bootstrap';

const RETRY_DELAYS_MS = [3000, 5000, 8000, 12000, 15000];
const MAX_RECOVERY_ATTEMPTS = 2;

function describeHlsError(data) {
    const type = data?.type || 'unknown';
    const details = data?.details || 'unknown';
    const statusCode = Number(data?.response?.code || 0);

    if (statusCode === 404) {
        return {
            tag: '404',
            message: 'Luồng chưa sẵn sàng hoặc sai Stream Key (HTTP 404)',
        };
    }
    if (type === 'networkError' && statusCode === 0) {
        return {
            tag: 'CORS/networkError',
            message: 'Không kết nối được MediaMTX (kiểm tra CORS, cổng 8888 hoặc MediaMTX)',
        };
    }
    if (statusCode > 0) {
        return {
            tag: `HTTP ${statusCode}`,
            message: `Lỗi tải luồng HLS (HTTP ${statusCode}, ${details})`,
        };
    }
    if (type === 'mediaError') {
        return {
            tag: 'mediaError',
            message: `Lỗi giải mã video/audio (${details})`,
        };
    }

    return {
        tag: `${type}/${details}`,
        message: `Lỗi phát HLS (${type}: ${details})`,
    };
}

function withCacheBuster(url) {
    try {
        const parsed = new URL(url, window.location.origin);
        parsed.searchParams.set('_t', String(Date.now()));
        return parsed.toString();
    } catch {
        const sep = url.includes('?') ? '&' : '?';
        return `${url}${sep}_t=${Date.now()}`;
    }
}

async function resolveHlsLibrary() {
    if (window.Hls) {
        return window.Hls;
    }
    const mod = await import('hls.js/light');
    return mod?.default || null;
}

function attachHlsPlayer(player) {
    if (!(player instanceof HTMLVideoElement) || player.dataset.hlsBound === '1') return;
    player.dataset.hlsBound = '1';

    const status = player.parentElement?.querySelector('[data-player-status]')
        || document.querySelector('[data-player-status]');
    const isPreview = player.dataset.hlsPreview === '1';
    const fallbackUrl = (player.dataset.fallbackUrl || '').trim();

    let source = (player.dataset.hlsUrl || '').trim();
    let isLive = isPreview || player.dataset.streamLive === '1';
    let hlsInstance = null;
    let retryTimer = null;
    let retryAttempt = 0;
    let networkRecoveryAttempts = 0;
    let mediaRecoveryAttempts = 0;
    let nativeListenersBound = false;
    let nativeHasTried = false;
    let lastNativeUrl = source;
    let isDisposed = false;
    let initPlaybackImpl = null;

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
            // Keep player teardown isolated from chat/moderation scripts.
        }
        hlsInstance = null;
    };

    const attemptPlay = (forceMuted = false) => {
        if (forceMuted || isPreview) {
            player.muted = true;
            player.playsInline = true;
        }
        player.play().catch((err) => {
            console.debug('[LiveGuard HLS] Autoplay/play deferred by browser', err?.message || err);
        });
    };

    const scheduleRetry = (retryFn) => {
        clearRetryTimer();
        if (isDisposed || !isLive || !source) return;
        const delay = RETRY_DELAYS_MS[Math.min(retryAttempt, RETRY_DELAYS_MS.length - 1)];
        retryAttempt += 1;
        retryTimer = window.setTimeout(() => {
            retryTimer = null;
            if (!isDisposed) retryFn();
        }, delay);
    };

    const waitMessage = (errorInfo) => {
        if (isPreview) {
            return errorInfo
                ? `Đang chuẩn bị — ${errorInfo.message}. Đang thử lại…`
                : 'Đang chuẩn bị — Chờ tín hiệu OBS…';
        }
        return errorInfo
            ? `${errorInfo.message} — sẽ tự kết nối lại…`
            : 'Đang chờ tín hiệu livestream từ OBS… sẽ tự kết nối lại.';
    };

    const loadNative = (useCacheBuster = false) => {
        if (isDisposed || !source) return;
        const targetUrl = useCacheBuster ? withCacheBuster(source) : source;
        lastNativeUrl = targetUrl;
        nativeHasTried = true;
        setStatus(isPreview ? 'Đang kết nối preview HLS…' : 'Đang kết nối luồng HLS…');
        player.src = targetUrl;
        player.load();
        attemptPlay(isPreview);
    };

    const bindNativeFallback = () => {
        initPlaybackImpl = () => loadNative(nativeHasTried);
        if (!nativeListenersBound) {
            nativeListenersBound = true;
            player.addEventListener('loadeddata', () => {
                retryAttempt = 0;
                networkRecoveryAttempts = 0;
                mediaRecoveryAttempts = 0;
                setStatus('', false);
                if (isPreview) attemptPlay(true);
            });
            player.addEventListener('error', () => {
                const errCode = player.error?.code ?? null;
                console.warn('[LiveGuard HLS] Native HLS error', {
                    url: lastNativeUrl,
                    errorCode: errCode,
                    errorMessage: player.error?.message ?? null,
                });
                ensurePoster();
                setStatus(waitMessage({
                    message: errCode
                        ? `Không thể phát luồng HLS (native, code ${errCode})`
                        : 'Không thể phát luồng HLS (native)',
                }));
                scheduleRetry(() => loadNative(true));
            });
        }
        loadNative(false);
    };

    const restartWithUrl = (nextUrl) => {
        source = (nextUrl || '').trim();
        player.dataset.hlsUrl = source;
        isLive = isPreview || player.dataset.streamLive === '1';
        retryAttempt = 0;
        networkRecoveryAttempts = 0;
        mediaRecoveryAttempts = 0;
        nativeHasTried = false;
        clearRetryTimer();
        destroyHls();
        if (!source) {
            ensurePoster();
            setStatus(isPreview ? 'Đang chuẩn bị — Chưa phát trực tiếp' : 'Chưa có nguồn phát HLS.');
            return;
        }
        if (initPlaybackImpl) initPlaybackImpl();
    };

    player.addEventListener('liveguard:hls-source-change', (event) => {
        restartWithUrl(event.detail?.url || '');
    });

    window.addEventListener('pagehide', () => {
        isDisposed = true;
        clearRetryTimer();
        destroyHls();
    }, { once: true });

    try {
        ensurePoster();
        if (isPreview) {
            player.muted = true;
            player.playsInline = true;
        }

        if (!source) {
            setStatus(isPreview ? 'Đang chuẩn bị — Chưa phát trực tiếp' : 'Chưa có nguồn phát HLS.');
            return;
        }

        // Always prefer hls.js (window.Hls or local Vite-bundled hls.js/light) over native HLS.
        resolveHlsLibrary()
            .then((Hls) => {
                if (isDisposed) return;

                if (Hls && typeof Hls.isSupported === 'function' && Hls.isSupported()) {
                    const initHls = () => {
                        if (isDisposed || !source) return;
                        destroyHls();
                        setStatus(isPreview ? 'Đang kết nối preview từ OBS…' : 'Đang kết nối luồng HLS…');

                        const hls = new Hls({
                            lowLatencyMode: false,
                            liveSyncDurationCount: 3,
                            liveMaxLatencyDurationCount: 6,
                            maxBufferLength: 30,
                            backBufferLength: 30,
                            manifestLoadingMaxRetry: 6,
                            manifestLoadingRetryDelay: 1000,
                            levelLoadingMaxRetry: 6,
                            levelLoadingRetryDelay: 1000,
                            fragLoadingMaxRetry: 6,
                            fragLoadingRetryDelay: 1000,
                        });
                        hlsInstance = hls;

                        hls.on(Hls.Events.MANIFEST_PARSED, () => {
                            retryAttempt = 0;
                            networkRecoveryAttempts = 0;
                            mediaRecoveryAttempts = 0;
                            setStatus('', false);
                            if (isPreview) attemptPlay(true);
                        });

                        hls.on(Hls.Events.FRAG_BUFFERED, () => {
                            retryAttempt = 0;
                            networkRecoveryAttempts = 0;
                            mediaRecoveryAttempts = 0;
                            setStatus('', false);
                        });

                        hls.on(Hls.Events.ERROR, (_event, data) => {
                            if (isDisposed) return;
                            const info = describeHlsError(data);

                            if (!data?.fatal) {
                                console.debug('[LiveGuard HLS] Non-fatal error', {
                                    url: data?.url || source,
                                    type: data?.type,
                                    details: data?.details,
                                    httpStatus: data?.response?.code ?? null,
                                });
                                return;
                            }

                            console.error('[LiveGuard HLS] Fatal error', {
                                url: data?.url || source,
                                tag: info.tag,
                                type: data?.type,
                                details: data?.details,
                                httpStatus: data?.response?.code ?? null,
                                fatal: true,
                            });

                            if (
                                data.type === Hls.ErrorTypes.NETWORK_ERROR
                                && networkRecoveryAttempts < MAX_RECOVERY_ATTEMPTS
                            ) {
                                networkRecoveryAttempts += 1;
                                setStatus('Mạng chập chờn — đang tải lại luồng HLS…');
                                try {
                                    hls.startLoad();
                                    return;
                                } catch {
                                    // Fall through to full reconnect.
                                }
                            }

                            if (
                                data.type === Hls.ErrorTypes.MEDIA_ERROR
                                && mediaRecoveryAttempts < MAX_RECOVERY_ATTEMPTS
                            ) {
                                mediaRecoveryAttempts += 1;
                                setStatus('Đang khôi phục luồng phát…');
                                try {
                                    hls.recoverMediaError();
                                    return;
                                } catch {
                                    // Fall through to full reconnect.
                                }
                            }

                            destroyHls();
                            ensurePoster();
                            if (isLive) {
                                setStatus(waitMessage(info));
                                scheduleRetry(initHls);
                            } else {
                                setStatus(`Không thể phát luồng HLS (${info.tag}).`);
                            }
                        });

                        try {
                            hls.loadSource(source);
                            hls.attachMedia(player);
                        } catch (err) {
                            console.error('[LiveGuard HLS] Attach failed', { url: source, err });
                            destroyHls();
                            ensurePoster();
                            setStatus(waitMessage({ message: 'Không thể khởi tạo trình phát HLS' }));
                            scheduleRetry(initHls);
                        }
                    };

                    initPlaybackImpl = initHls;
                    console.info('[LiveGuard HLS] Using hls.js engine', { url: source });
                    initHls();
                    return;
                }

                // Fallback to native HLS only when hls.js is unsupported (e.g., iOS Safari).
                if (player.canPlayType('application/vnd.apple.mpegurl') !== '') {
                    console.info('[LiveGuard HLS] hls.js unsupported; falling back to native HLS', { url: source });
                    bindNativeFallback();
                    return;
                }

                ensurePoster();
                setStatus('Trình duyệt không hỗ trợ phát luồng HLS.');
            })
            .catch((err) => {
                console.error('[LiveGuard HLS] Failed to load hls.js module', err);
                if (player.canPlayType('application/vnd.apple.mpegurl') !== '') {
                    console.info('[LiveGuard HLS] Falling back to native HLS after module load error', { url: source });
                    bindNativeFallback();
                    return;
                }
                ensurePoster();
                setStatus('Không tải được trình phát HLS.');
            });
    } catch (err) {
        console.error('[LiveGuard HLS] Unexpected player error', err);
        ensurePoster();
        setStatus('Không thể khởi tạo trình phát HLS.');
    }
}

document.querySelectorAll('video[data-hls-url]').forEach(attachHlsPlayer);
