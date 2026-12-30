@php
    $slides = [
        [
            'src' => asset('images/auth-showcase.jpg'),
            'alt' => 'Minh họa nền tảng livestream LiveGuard với trình phát và dải màu tím hồng',
        ],
        [
            'src' => asset('images/auth-showcase-2.jpg'),
            'alt' => 'Không gian studio livestream tối giản với ánh sáng neon tím hồng và micro phát sóng',
        ],
        [
            'src' => asset('images/auth-showcase-3.jpg'),
            'alt' => 'Góc phát sóng và bàn làm việc livestream hiện đại với ánh sáng tím hồng',
        ],
        [
            'src' => asset('images/auth-showcase-4.jpg'),
            'alt' => 'Đồ họa glassmorphism 3D về làn sóng âm thanh, tín hiệu phát sóng và nút play',
        ],
        [
            'src' => asset('images/auth-showcase-5.jpg'),
            'alt' => 'Không gian kết nối cộng đồng khán giả với các luồng sáng tím hồng',
        ],
    ];
    $fallbackSrc = asset('images/login-showcase.svg');
@endphp

<div class="auth-media-pane" data-auth-slideshow>
    @foreach ($slides as $slide)
        <img
            class="auth-slide{{ $loop->first ? ' is-active' : '' }}"
            src="{{ $slide['src'] }}"
            alt="{{ $slide['alt'] }}"
            loading="eager"
            decoding="async"
            onerror="this.onerror=null;this.src='{{ $fallbackSrc }}';">
    @endforeach

    <div class="auth-slide-dots" aria-hidden="true">
        @foreach ($slides as $slide)
            <span class="auth-slide-dot{{ $loop->first ? ' is-active' : '' }}"></span>
        @endforeach
    </div>
</div>

<script>
    (() => {
        const initAuthSlideshow = () => {
            const root = document.querySelector('[data-auth-slideshow]');
            if (!root) return;

            if (root._authSlideshowTimer) {
                window.clearInterval(root._authSlideshowTimer);
                root._authSlideshowTimer = null;
            }
            if (root._authSlideshowCleanupTimer) {
                window.clearTimeout(root._authSlideshowCleanupTimer);
                root._authSlideshowCleanupTimer = null;
            }

            const slides = Array.from(root.querySelectorAll('.auth-slide'));
            const dots = Array.from(root.querySelectorAll('.auth-slide-dot'));
            if (slides.length <= 1) return;

            slides.forEach((slide) => {
                const preloader = new Image();
                preloader.src = slide.currentSrc || slide.src;
            });

            let index = slides.findIndex((slide) => slide.classList.contains('is-active'));
            if (index < 0) index = 0;

            let isTransitioning = false;

            root._authSlideshowTimer = window.setInterval(() => {
                if (isTransitioning) return;
                isTransitioning = true;

                const prevIndex = index;
                index = (index + 1) % slides.length;

                const prevSlide = slides[prevIndex];
                const nextSlide = slides[index];

                slides.forEach((slide, i) => {
                    if (i !== prevIndex && i !== index) {
                        slide.classList.remove('is-active', 'is-underneath', 'is-uncovering');
                    }
                });

                // Place incoming slide underneath at translateX(0), z-index: 1
                nextSlide.classList.remove('is-active', 'is-uncovering');
                nextSlide.classList.add('is-underneath');

                // Keep outgoing slide at z-index: 3 and force reflow before sliding left
                prevSlide.style.transition = 'none';
                prevSlide.classList.remove('is-active', 'is-underneath', 'is-uncovering');
                prevSlide.style.zIndex = '3';
                void prevSlide.offsetWidth;
                prevSlide.style.transition = '';

                prevSlide.classList.add('is-uncovering');

                dots[prevIndex]?.classList.remove('is-active');
                dots[index]?.classList.add('is-active');

                let finished = false;
                const finishUncover = () => {
                    if (finished) return;
                    finished = true;

                    if (root._authSlideshowCleanupTimer) {
                        window.clearTimeout(root._authSlideshowCleanupTimer);
                        root._authSlideshowCleanupTimer = null;
                    }
                    prevSlide.removeEventListener('transitionend', onTransitionEnd);

                    nextSlide.classList.remove('is-underneath');
                    nextSlide.classList.add('is-active');

                    // Reset outgoing slide silently underneath without flicker
                    prevSlide.style.transition = 'none';
                    prevSlide.classList.remove('is-uncovering');
                    prevSlide.style.zIndex = '';
                    void prevSlide.offsetWidth;
                    prevSlide.style.transition = '';

                    isTransitioning = false;
                };

                const onTransitionEnd = (event) => {
                    if (event.target === prevSlide && event.propertyName === 'transform') {
                        finishUncover();
                    }
                };

                prevSlide.addEventListener('transitionend', onTransitionEnd);
                const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                root._authSlideshowCleanupTimer = window.setTimeout(finishUncover, reducedMotion ? 50 : 950);
            }, 4500);

            window.addEventListener('pagehide', () => {
                if (root._authSlideshowTimer) {
                    window.clearInterval(root._authSlideshowTimer);
                    root._authSlideshowTimer = null;
                }
                if (root._authSlideshowCleanupTimer) {
                    window.clearTimeout(root._authSlideshowCleanupTimer);
                    root._authSlideshowCleanupTimer = null;
                }
            }, { once: true });
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initAuthSlideshow, { once: true });
        } else {
            initAuthSlideshow();
        }
    })();
</script>
