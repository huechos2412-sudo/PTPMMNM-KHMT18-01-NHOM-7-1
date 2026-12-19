(() => {
    const body = document.body;
    const themeButton = document.querySelector('.theme-toggle');
    const mobileMenuButton = document.querySelector('.mobile-menu-toggle');
    const mobileNav = document.querySelector('.mobile-nav');

    try {
        const savedTheme = localStorage.getItem('liveguard-theme');
        if (savedTheme === 'light' || savedTheme === 'dark') body.dataset.theme = savedTheme;
    } catch (error) {
        console.warn('Không thể tải tùy chọn giao diện đã lưu.', error);
    }

    themeButton?.addEventListener('click', () => {
        const theme = body.dataset.theme === 'dark' ? 'light' : 'dark';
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

    document.querySelectorAll('[data-threshold-control]').forEach((form) => {
        const slider = form.querySelector('[name="spam_threshold"]');
        const value = document.querySelector('[data-threshold-value]');
        if (!slider || !value) return;

        slider.addEventListener('input', () => {
            value.textContent = Number(slider.value).toFixed(2);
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
