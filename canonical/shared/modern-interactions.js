/**
 * Poricroma - Modern UI/UX Interaction & Animation Engine
 * Lightweight, 60fps GPU-accelerated micro-interactions, scroll reveals, and smart physics.
 */
(function () {
    'use strict';

    const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    // 1. Sticky Header Glassmorphic Elevation + Auto-Hide on Scroll
    function initHeaderScroll() {
        const header = document.querySelector('.topstrip');
        if (!header) return;

        const isAdmin = Boolean(document.querySelector('.admin-container')) || (/^\/admin(?:\/|$)/.test(window.location.pathname) || window.location.hostname.indexOf('admin.') === 0);
        const isEmbedded = document.documentElement.classList.contains('in-iframe') || window.self !== window.top;

        let lastY = Math.max(0, window.scrollY || window.pageYOffset || 0);
        let directionDelta = 0;
        let lastDirection = 0;
        let ticking = false;

        const SHOW_AT_TOP_Y = 72;
        const HIDE_THRESHOLD_DELTA = 12;
        const SHOW_THRESHOLD_DELTA = 8;

        function isOverlayScrollLocked() {
            return document.body.style.overflow === 'hidden'
                || document.documentElement.classList.contains('modal-open')
                || Boolean(document.querySelector('.modal-backdrop.active, .lightbox.active, .cart-drawer.active, .drawer-backdrop.open'));
        }

        function isHeaderPinnedVisible() {
            if (isAdmin || isEmbedded) return true;
            const navMenu = document.getElementById('otherpages');
            const hamburger = document.getElementById('hamburger');
            if ((navMenu && navMenu.classList.contains('active')) || (hamburger && hamburger.classList.contains('active'))) {
                return true;
            }
            if (header.contains(document.activeElement) && document.activeElement !== document.body) {
                return true;
            }
            return false;
        }

        function setHidden(hidden) {
            header.classList.toggle('is-nav-hidden', Boolean(hidden));
        }

        function updateHeader() {
            const docHeight = Math.max(
                document.documentElement.scrollHeight || 0,
                document.body ? document.body.scrollHeight : 0
            );
            const maxScrollY = Math.max(0, docHeight - window.innerHeight);
            const currentY = Math.min(maxScrollY, Math.max(0, window.scrollY || window.pageYOffset || 0));

            header.classList.toggle('is-scrolled', currentY > 15);

            if (isAdmin || isEmbedded) {
                setHidden(false);
                lastY = currentY;
                ticking = false;
                return;
            }

            if (isOverlayScrollLocked()) {
                lastY = currentY;
                ticking = false;
                return;
            }

            const announcement = document.getElementById('announcement_bar');
            const announcementVisibleHeight = (announcement && announcement.offsetParent !== null) ? announcement.offsetHeight : 0;
            const topRevealLimit = SHOW_AT_TOP_Y + announcementVisibleHeight;
            const diff = currentY - lastY;

            if (isHeaderPinnedVisible() || currentY <= topRevealLimit) {
                setHidden(false);
                directionDelta = 0;
                lastDirection = 0;
            } else if (diff > 0) {
                if (lastDirection !== 1) {
                    directionDelta = 0;
                    lastDirection = 1;
                }
                directionDelta += diff;
                if (directionDelta >= HIDE_THRESHOLD_DELTA) {
                    setHidden(true);
                }
            } else if (diff < 0) {
                if (lastDirection !== -1) {
                    directionDelta = 0;
                    lastDirection = -1;
                }
                directionDelta += Math.abs(diff);
                if (directionDelta >= SHOW_THRESHOLD_DELTA) {
                    setHidden(false);
                }
            }

            lastY = currentY;
            ticking = false;
        }

        window.addEventListener('scroll', function () {
            if (!ticking) {
                ticking = true;
                requestAnimationFrame(updateHeader);
            }
        }, { passive: true });

        header.addEventListener('focusin', function () {
            if (!isAdmin && !isEmbedded) setHidden(false);
        });

        updateHeader();
    }

    // 2. Smart Scroll Reveal Observer
    function initScrollReveals() {
        if (prefersReducedMotion || !('IntersectionObserver' in window)) return;

        const observer = new IntersectionObserver((entries, obs) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('is-revealed');
                    obs.unobserve(entry.target);
                }
            });
        }, {
            root: null,
            rootMargin: '0px 0px -40px 0px',
            threshold: 0.08
        });

        function enrollElements() {
            const targets = document.querySelectorAll(
                '.smart-reveal:not(.is-revealed), .watch-card:not(.smart-reveal), .trust-item:not(.smart-reveal), .spotlight-card:not(.smart-reveal)'
            );
            targets.forEach((el, index) => {
                el.classList.add('smart-reveal');
                const staggerClass = `stagger-${(index % 6) + 1}`;
                el.classList.add(staggerClass);
                observer.observe(el);
            });
        }

        enrollElements();
        // Re-enroll if dynamic items (e.g. catalog cards) load into DOM
        const catalogContainer = document.getElementById('watches_catalog_container') || document.querySelector('.watches-grid');
        if (catalogContainer && window.MutationObserver) {
            const mutObs = new MutationObserver(() => {
                enrollElements();
            });
            mutObs.observe(catalogContainer, { childList: true, subtree: true });
        }
    }

    // 3. Cart Badge Tactile Spring Pop
    function initCartBadgeObserver() {
        const badge = document.getElementById('cart_count');
        if (!badge) return;

        let lastCount = badge.textContent.trim();

        function triggerPop() {
            badge.classList.remove('has-popped');
            void badge.offsetWidth; // Trigger reflow
            badge.classList.add('has-popped');
            setTimeout(() => {
                badge.classList.remove('has-popped');
            }, 500);
        }

        // Listen for custom cart-change events or DOM mutations
        if (window.MutationObserver) {
            const obs = new MutationObserver(() => {
                const newCount = badge.textContent.trim();
                if (newCount !== lastCount) {
                    lastCount = newCount;
                    triggerPop();
                }
            });
            obs.observe(badge, { childList: true, characterData: true, subtree: true });
        }

        window.addEventListener('storage', (e) => {
            if (e.key === 'poricroma_cart') {
                triggerPop();
            }
        });
    }

    // 4. Subtle 3D Card Hover Physics on Desktop
    function initCardTilt() {
        if (prefersReducedMotion || window.matchMedia('(pointer: coarse)').matches) return;

        function attachTilt(card) {
            if (card.__hasTilt) return;
            card.__hasTilt = true;

            card.addEventListener('mousemove', (e) => {
                const rect = card.getBoundingClientRect();
                const x = e.clientX - rect.left;
                const y = e.clientY - rect.top;
                const centerX = rect.width / 2;
                const centerY = rect.height / 2;
                const rotateX = ((y - centerY) / centerY) * -3.5;
                const rotateY = ((x - centerX) / centerX) * 3.5;

                card.style.transform = `perspective(1000px) rotateX(${rotateX.toFixed(2)}deg) rotateY(${rotateY.toFixed(2)}deg) translateY(-8px) scale(1.006)`;
            });

            card.addEventListener('mouseleave', () => {
                card.style.transform = '';
            });
        }

        document.querySelectorAll('.watch-card').forEach(attachTilt);

        // Dynamic observer for new cards added by search/filter
        const grid = document.querySelector('.watches-grid');
        if (grid && window.MutationObserver) {
            new MutationObserver(() => {
                grid.querySelectorAll('.watch-card').forEach(attachTilt);
            }).observe(grid, { childList: true });
        }
    }

    // 5. Button Click Haptic Ripple Effect
    function initButtonRipples() {
        if (prefersReducedMotion) return;

        document.addEventListener('click', function (e) {
            const btn = e.target.closest('.add-cart-btn, .order-confirm-btn, .start-btn, .btn-bulk-apply, .btn-primary');
            if (!btn) return;

            const rect = btn.getBoundingClientRect();
            const clientX = (typeof e.clientX === 'number' && e.clientX > 0) ? e.clientX : (rect.left + rect.width / 2);
            const clientY = (typeof e.clientY === 'number' && e.clientY > 0) ? e.clientY : (rect.top + rect.height / 2);
            const circle = document.createElement('span');
            const diameter = Math.max(rect.width, rect.height);
            const radius = diameter / 2;

            circle.style.width = circle.style.height = `${diameter}px`;
            circle.style.left = `${clientX - rect.left - radius}px`;
            circle.style.top = `${clientY - rect.top - radius}px`;
            circle.style.position = 'absolute';
            circle.style.borderRadius = '50%';
            circle.style.pointerEvents = 'none';
            circle.style.background = 'rgba(255, 255, 255, 0.4)';
            circle.style.animation = 'rippleFade 0.6s ease-out forwards';
            circle.style.zIndex = '10';

            const prevRipple = btn.querySelector('.btn-ripple-effect');
            if (prevRipple) prevRipple.remove();

            circle.className = 'btn-ripple-effect';
            btn.appendChild(circle);

            setTimeout(() => {
                circle.remove();
            }, 600);
        });
    }

    // Initialize all modern interactions on DOM ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => {
            initHeaderScroll();
            initScrollReveals();
            initCartBadgeObserver();
            initCardTilt();
            initButtonRipples();
        });
    } else {
        initHeaderScroll();
        initScrollReveals();
        initCartBadgeObserver();
        initCardTilt();
        initButtonRipples();
    }
})();
