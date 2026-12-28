import './bootstrap';

const RETRY_DELAYS_MS = [2000, 2000, 3000, 3000, 4000, 5000];
const PROBE_TIMEOUT_MS = 2500;
const MAX_RECOVERY_ATTEMPTS = 1;

function describeHlsError(data) {
    const type = data?.type || 'unknown';
    const details = data?.details || 'unknown';
    const statusCode = Number(data?.response?.code || 0);

    if (statusCode === 404) {
        return {
            tag: '404',
            isNotFound: true,
            message: 'Đang chờ tín hiệu OBS… (tự kết nối khi bạn bấm Start Streaming)',
        };
    }
    if (type === 'networkError' && statusCode === 0) {
        return {
            tag: 'CORS/networkError',
            isNotFound: false,
            message: 'Không kết nối được MediaMTX (kiểm tra CORS, cổng 8888 hoặc MediaMTX)',
        };
    }
    if (statusCode > 0) {
        return {
            tag: `HTTP ${statusCode}`,
            isNotFound: false,
            message: `Lỗi tải luồng HLS (HTTP ${statusCode}, ${details})`,
        };
    }
    if (type === 'mediaError') {
        return {
            tag: 'mediaError',
            isNotFound: false,
            message: `Lỗi giải mã video/audio (${details})`,
        };
    }

    return {
        tag: `${type}/${details}`,
        isNotFound: false,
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

async function probeManifest(url, externalSignal) {
    const controller = new AbortController();
    let timedOut = false;

    const onExternalAbort = () => controller.abort();
    if (externalSignal) {
        if (externalSignal.aborted) {
            return { ready: false, aborted: true };
        }
        externalSignal.addEventListener('abort', onExternalAbort, { once: true });
    }

    const timeoutId = window.setTimeout(() => {
        timedOut = true;
        controller.abort();
    }, PROBE_TIMEOUT_MS);

    try {
        const response = await fetch(withCacheBuster(url), {
            method: 'GET',
            cache: 'no-store',
            signal: controller.signal,
        });

        if (response.status === 404) {
            return {
                ready: false,
                isNotFound: true,
                tag: '404',
                message: 'Đang chờ tín hiệu OBS… (tự kết nối khi bạn bấm Start Streaming)',
            };
        }

        if (!response.ok) {
            return {
                ready: false,
                tag: `HTTP ${response.status}`,
                message: `Luồng chưa sẵn sàng (HTTP ${response.status})`,
            };
        }

        const body = await response.text();
        if (!body.trimStart().startsWith('#EXTM3U')) {
            return {
                ready: false,
                tag: 'not-m3u8',
                message: 'Đang chờ tín hiệu OBS… (manifest chưa sẵn sàng)',
            };
        }

        return { ready: true };
    } catch (err) {
        if (externalSignal?.aborted && !timedOut) {
            return { ready: false, aborted: true };
        }
        if (timedOut) {
            return {
                ready: false,
                tag: 'timeout',
                message: 'Đang chờ tín hiệu OBS… (MediaMTX phản hồi chậm)',
            };
        }
        console.debug('[LiveGuard HLS] Probe failed', { url, err: err?.message || err });
        return {
            ready: false,
            tag: 'CORS/networkError',
            message: 'Không kết nối được MediaMTX (kiểm tra CORS, cổng 8888 hoặc MediaMTX)',
        };
    } finally {
        window.clearTimeout(timeoutId);
        if (externalSignal) {
            externalSignal.removeEventListener('abort', onExternalAbort);
        }
    }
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
    let hlsClass = null;
    let hlsLibraryLoaded = false;
    let retryTimer = null;
    let probeController = null;
    let isProbing = false;
    let retryAttempt = 0;
    let networkRecoveryAttempts = 0;
    let mediaRecoveryAttempts = 0;
    let nativeListenersBound = false;
    let lastNativeUrl = source;
    let isDisposed = false;
    let sessionId = 0;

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

    const abortProbe = () => {
        if (probeController) {
            probeController.abort();
            probeController = null;
        }
        isProbing = false;
    };

    const destroyHls = () => {
        if (!hlsInstance) return;
        const current = hlsInstance;
        hlsInstance = null;
        try {
            current.destroy();
        } catch {
            // Keep player teardown isolated from chat/moderation scripts.
        }
    };

    const resetSession = () => {
        sessionId += 1;
        clearRetryTimer();
        abortProbe();
        destroyHls();
        return sessionId;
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

    const waitMessage = (errorInfo) => {
        if (errorInfo?.isNotFound) {
            return isPreview
                ? 'Đang chờ tín hiệu OBS… (tự hiển thị preview khi bạn bấm Start Streaming)'
                : errorInfo.message;
        }
        if (isPreview) {
            return errorInfo
                ? `Đang chuẩn bị — ${errorInfo.message}. Đang thử lại…`
                : 'Đang chờ tín hiệu OBS…';
        }
        return errorInfo
            ? `${errorInfo.message} — sẽ tự kết nối lại…`
            : 'Đang chờ tín hiệu livestream từ OBS… sẽ tự kết nối lại.';
    };

    const scheduleProbe = (currentSession) => {
        clearRetryTimer();
        if (isDisposed || currentSession !== sessionId || !isLive || !source) return;
        const delay = RETRY_DELAYS_MS[Math.min(retryAttempt, RETRY_DELAYS_MS.length - 1)];
        retryAttempt += 1;
        retryTimer = window.setTimeout(() => {
            retryTimer = null;
            if (!isDisposed && currentSession === sessionId) {
                probeAndConnect(currentSession);
            }
        }, delay);
    };

    const loadNative = (currentSession) => {
        if (isDisposed || currentSession !== sessionId || !source) return;
        const targetUrl = withCacheBuster(source);
        lastNativeUrl = targetUrl;
        setStatus(isPreview ? 'Đang kết nối preview HLS…' : 'Đang kết nối luồng HLS…');
        player.src = targetUrl;
        player.load();
        attemptPlay(isPreview);
    };

    const bindNativeListeners = () => {
        if (nativeListenersBound) return;
        nativeListenersBound = true;
        player.addEventListener('loadeddata', () => {
            retryAttempt = 0;
            networkRecoveryAttempts = 0;
            mediaRecoveryAttempts = 0;
            setStatus('', false);
            if (isPreview) attemptPlay(true);
        });
        player.addEventListener('error', () => {
            if (isDisposed || !isLive || !source) return;
            const errCode = player.error?.code ?? null;
            console.warn('[LiveGuard HLS] Native HLS error', {
                url: lastNativeUrl,
                errorCode: errCode,
                errorMessage: player.error?.message ?? null,
            });
            ensurePoster();
            const currentSession = resetSession();
            setStatus(waitMessage({
                isNotFound: false,
                message: errCode
                    ? `Không thể phát luồng HLS (native, code ${errCode})`
                    : 'Không thể phát luồng HLS (native)',
            }));
            scheduleProbe(currentSession);
        });
    };

    const startHlsInstance = (Hls, currentSession) => {
        if (isDisposed || currentSession !== sessionId || !source) return;
        destroyHls();
        setStatus(isPreview ? 'Đang kết nối preview từ OBS…' : 'Đang kết nối luồng HLS…');

        const hls = new Hls({
            lowLatencyMode: false,
            liveSyncDurationCount: 3,
            liveMaxLatencyDurationCount: 6,
            maxBufferLength: 30,
            backBufferLength: 30,
            manifestLoadingMaxRetry: 2,
            manifestLoadingRetryDelay: 1000,
            levelLoadingMaxRetry: 2,
            levelLoadingRetryDelay: 1000,
            fragLoadingMaxRetry: 3,
            fragLoadingRetryDelay: 1000,
        });
        hlsInstance = hls;

        hls.on(Hls.Events.MANIFEST_PARSED, () => {
            if (isDisposed || currentSession !== sessionId) return;
            retryAttempt = 0;
            networkRecoveryAttempts = 0;
            mediaRecoveryAttempts = 0;
            setStatus('', false);
            if (isPreview) attemptPlay(true);
        });

        hls.on(Hls.Events.FRAG_BUFFERED, () => {
            if (isDisposed || currentSession !== sessionId) return;
            retryAttempt = 0;
            networkRecoveryAttempts = 0;
            mediaRecoveryAttempts = 0;
            setStatus('', false);
        });

        hls.on(Hls.Events.ERROR, (_event, data) => {
            if (isDisposed || currentSession !== sessionId) return;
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

            // 404 means the publisher is not active yet — skip startLoad() and probe cleanly.
            if (
                isLive
                && !info.isNotFound
                && data.type === Hls.ErrorTypes.NETWORK_ERROR
                && networkRecoveryAttempts < MAX_RECOVERY_ATTEMPTS
            ) {
                networkRecoveryAttempts += 1;
                setStatus('Mạng chập chờn — đang tải lại luồng HLS…');
                try {
                    hls.startLoad();
                    return;
                } catch {
                    // Fall through to fresh probe + reconnect.
                }
            }

            if (
                isLive
                && data.type === Hls.ErrorTypes.MEDIA_ERROR
                && mediaRecoveryAttempts < MAX_RECOVERY_ATTEMPTS
            ) {
                mediaRecoveryAttempts += 1;
                setStatus('Đang khôi phục luồng phát…');
                try {
                    hls.recoverMediaError();
                    return;
                } catch {
                    // Fall through to fresh probe + reconnect.
                }
            }

            const nextSession = resetSession();
            ensurePoster();
            if (isLive) {
                networkRecoveryAttempts = 0;
                mediaRecoveryAttempts = 0;
                setStatus(waitMessage(info));
                scheduleProbe(nextSession);
            } else {
                setStatus(`Không thể phát luồng HLS (${info.tag}).`);
            }
        });

        try {
            hls.loadSource(withCacheBuster(source));
            hls.attachMedia(player);
        } catch (err) {
            console.error('[LiveGuard HLS] Attach failed', { url: source, err });
            const nextSession = resetSession();
            ensurePoster();
            setStatus(waitMessage({ isNotFound: false, message: 'Không thể khởi tạo trình phát HLS' }));
            scheduleProbe(nextSession);
        }
    };

    const connectUsingEngine = (currentSession) => {
        if (isDisposed || currentSession !== sessionId || !source) return;

        if (hlsClass && typeof hlsClass.isSupported === 'function' && hlsClass.isSupported()) {
            startHlsInstance(hlsClass, currentSession);
            return;
        }

        if (player.canPlayType('application/vnd.apple.mpegurl') !== '') {
            console.info('[LiveGuard HLS] hls.js unsupported; falling back to native HLS', { url: source });
            bindNativeListeners();
            loadNative(currentSession);
            return;
        }

        ensurePoster();
        setStatus('Trình duyệt không hỗ trợ phát luồng HLS.');
    };

    const probeAndConnect = async (currentSession) => {
        if (isDisposed || currentSession !== sessionId || !isLive || !source) return;

        abortProbe();
        const controller = new AbortController();
        probeController = controller;
        isProbing = true;

        const probeResult = await probeManifest(source, controller.signal);
        if (probeController === controller) {
            probeController = null;
            isProbing = false;
        }

        if (isDisposed || currentSession !== sessionId || probeResult.aborted) return;

        if (!probeResult.ready) {
            ensurePoster();
            setStatus(waitMessage(probeResult));
            scheduleProbe(currentSession);
            return;
        }

        connectUsingEngine(currentSession);
    };

    const startFreshSession = () => {
        const currentSession = resetSession();
        retryAttempt = 0;
        networkRecoveryAttempts = 0;
        mediaRecoveryAttempts = 0;

        if (!source) {
            ensurePoster();
            setStatus(isPreview ? 'Đang chuẩn bị — Chưa phát trực tiếp' : 'Chưa có nguồn phát HLS.');
            return;
        }

        if (!isPreview && !isLive) {
            ensurePoster();
            setStatus('Phiên live đã kết thúc (không có bản ghi xem lại)');
            return;
        }

        setStatus(waitMessage({ isNotFound: true, message: 'Đang chờ tín hiệu OBS… (tự kết nối khi bạn bấm Start Streaming)' }));
        probeAndConnect(currentSession);
    };

    const onVisibilityChange = () => {
        if (
            document.visibilityState === 'visible'
            && !isDisposed
            && isLive
            && source
            && hlsLibraryLoaded
            && !hlsInstance
            && !isProbing
        ) {
            const currentSession = resetSession();
            retryAttempt = 0;
            probeAndConnect(currentSession);
        }
    };

    document.addEventListener('visibilitychange', onVisibilityChange);

    player.addEventListener('liveguard:hls-source-change', (event) => {
        source = (event.detail?.url || '').trim();
        player.dataset.hlsUrl = source;
        isLive = isPreview || player.dataset.streamLive === '1';
        if (!hlsLibraryLoaded) return;
        startFreshSession();
    });

    window.addEventListener('pagehide', () => {
        isDisposed = true;
        document.removeEventListener('visibilitychange', onVisibilityChange);
        resetSession();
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

        if (!isPreview && !isLive) {
            setStatus('Phiên live đã kết thúc (không có bản ghi xem lại)');
            return;
        }

        // Always prefer hls.js (window.Hls or local Vite-bundled hls.js/light) over native HLS.
        resolveHlsLibrary()
            .then((Hls) => {
                if (isDisposed) return;
                hlsClass = Hls;
                hlsLibraryLoaded = true;
                console.info('[LiveGuard HLS] Using engine', {
                    engine: Hls?.isSupported?.() ? 'hls.js' : 'native',
                    url: source,
                });
                startFreshSession();
            })
            .catch((err) => {
                if (isDisposed) return;
                console.error('[LiveGuard HLS] Failed to load hls.js module', err);
                hlsClass = null;
                hlsLibraryLoaded = true;
                startFreshSession();
            });
    } catch (err) {
        console.error('[LiveGuard HLS] Unexpected player error', err);
        ensurePoster();
        setStatus('Không thể khởi tạo trình phát HLS.');
    }
}

document.querySelectorAll('video[data-hls-url]').forEach(attachHlsPlayer);
