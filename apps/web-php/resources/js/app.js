import './bootstrap';

const player = document.querySelector('[data-hls-url]');

if (player instanceof HTMLVideoElement) {
    const source = player.dataset.hlsUrl;
    const status = document.querySelector('[data-player-status]');
    const nativeHls = player.canPlayType('application/vnd.apple.mpegurl') !== '';

    if (nativeHls) {
        player.src = source;
        if (status) status.hidden = true;
    } else {
        import('hls.js/light')
            .then(({ default: Hls }) => {
                if (!Hls.isSupported()) {
                    if (status) status.textContent = 'Trình duyệt không hỗ trợ phát luồng HLS.';
                    return;
                }

                const hls = new Hls();
                hls.loadSource(source);
                hls.attachMedia(player);
                hls.on(Hls.Events.MANIFEST_PARSED, () => {
                    if (status) status.hidden = true;
                });
                hls.on(Hls.Events.ERROR, (_event, data) => {
                    if (data.fatal && status) {
                        status.hidden = false;
                        status.textContent = 'Không thể phát luồng HLS trên trình duyệt này.';
                    }
                });
                window.addEventListener('pagehide', () => hls.destroy(), { once: true });
            })
            .catch(() => {
                if (status) {
                    status.hidden = false;
                    status.textContent = 'Không tải được trình phát HLS.';
                }
            });
    }
}

document.querySelectorAll('video[data-hls-url]').forEach(attachHlsPlayer);
