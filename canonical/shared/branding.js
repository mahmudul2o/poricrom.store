(function () {
    const STORAGE_KEY = 'poricroma_site_content';
    const DEFAULT_RECEIPT_LOGO = '/home/images/logo.png?v=2';
    let currentBranding = { logo: '', logo_receipt: '', icon: '', icon_192: '', icon_512: '', icon_180: '' };

    function sanitizeBrandPath(value) {
        const text = String(value || '').trim();
        if (!text) return '';
        if (text.startsWith('/uploads/') || text.startsWith('/home/') || text.startsWith('/admin/')) {
            return text;
        }
        return '';
    }

    function normalizeBranding(raw) {
        const src = raw && typeof raw === 'object' ? raw : {};
        return {
            logo: sanitizeBrandPath(src.logo),
            logo_receipt: sanitizeBrandPath(src.logo_receipt),
            icon: sanitizeBrandPath(src.icon),
            icon_192: sanitizeBrandPath(src.icon_192),
            icon_512: sanitizeBrandPath(src.icon_512),
            icon_180: sanitizeBrandPath(src.icon_180)
        };
    }

    function applyLogoElements(logoUrl) {
        const selector = '#logo, .logo-link img, .footer-logo img, .brand-logo img, .showcase-brand img, .pay-topstrip a img, [data-brand-logo]';
        document.querySelectorAll(selector).forEach(function (img) {
            if (!img || img.tagName !== 'IMG') return;
            if (!img.dataset.defaultBrandSrc) {
                img.dataset.defaultBrandSrc = img.getAttribute('src') || '';
                img.dataset.defaultBrandWidth = img.style.width || '';
                img.dataset.defaultBrandHeight = img.style.height || '';
                img.dataset.defaultBrandMaxWidth = img.style.maxWidth || '';
                img.dataset.defaultBrandMaxHeight = img.style.maxHeight || '';
                img.dataset.defaultBrandFit = img.style.objectFit || '';
            }
            if (logoUrl) {
                if (img.getAttribute('src') !== logoUrl) img.setAttribute('src', logoUrl);
                img.style.objectFit = 'contain';
                img.style.width = 'auto';
                if (img.closest('.brand-logo') || img.closest('.showcase-brand')) {
                    img.style.height = 'auto';
                    img.style.maxWidth = '150px';
                    img.style.maxHeight = '32px';
                } else if (img.hasAttribute('data-brand-logo')) {
                    img.style.height = 'auto';
                    img.style.maxWidth = '190px';
                    img.style.maxHeight = '54px';
                }
            } else {
                const defSrc = img.dataset.defaultBrandSrc;
                if (defSrc && img.getAttribute('src') !== defSrc) img.setAttribute('src', defSrc);
                img.style.width = img.dataset.defaultBrandWidth || '';
                img.style.height = img.dataset.defaultBrandHeight || '';
                img.style.maxWidth = img.dataset.defaultBrandMaxWidth || '';
                img.style.maxHeight = img.dataset.defaultBrandMaxHeight || '';
                img.style.objectFit = img.dataset.defaultBrandFit || '';
            }
        });
    }

    function applyFaviconLinks(branding) {
        const customFavicon = branding.icon_192 || branding.icon;
        const customApple = branding.icon_180 || branding.icon_192 || branding.icon;
        const iconLinks = Array.prototype.slice.call(document.querySelectorAll('link[rel="icon"], link[rel="shortcut icon"]'));
        if (!iconLinks.length && customFavicon && document.head) {
            const link = document.createElement('link');
            link.rel = 'icon';
            document.head.appendChild(link);
            iconLinks.push(link);
        }
        iconLinks.forEach(function (link) {
            if (!link.dataset.defaultHref) {
                link.dataset.defaultHref = link.getAttribute('href') || '';
                link.dataset.defaultType = link.getAttribute('type') || '';
            }
            if (customFavicon) {
                if (link.getAttribute('href') !== customFavicon) link.setAttribute('href', customFavicon);
                link.setAttribute('type', 'image/png');
            } else if (link.dataset.defaultHref) {
                link.setAttribute('href', link.dataset.defaultHref);
                if (link.dataset.defaultType) link.setAttribute('type', link.dataset.defaultType);
                else link.removeAttribute('type');
            }
        });

        document.querySelectorAll('link[rel="apple-touch-icon"]').forEach(function (link) {
            if (!link.dataset.defaultHref) {
                link.dataset.defaultHref = link.getAttribute('href') || '';
            }
            if (customApple) {
                if (link.getAttribute('href') !== customApple) link.setAttribute('href', customApple);
            } else if (link.dataset.defaultHref) {
                link.setAttribute('href', link.dataset.defaultHref);
            }
        });
    }

    function applyBranding(rawBranding) {
        currentBranding = normalizeBranding(rawBranding);
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function () {
                applyLogoElements(currentBranding.logo);
                applyFaviconLinks(currentBranding);
            }, { once: true });
        } else {
            applyLogoElements(currentBranding.logo);
        }
        applyFaviconLinks(currentBranding);
    }

    function applyFromStorage() {
        try {
            const raw = localStorage.getItem(STORAGE_KEY);
            if (!raw) return;
            const parsed = JSON.parse(raw);
            if (parsed && typeof parsed === 'object') {
                applyBranding(parsed.branding);
            }
        } catch (e) {}
    }

    async function refreshBranding() {
        try {
            const res = await fetch('/api/site-content', { cache: 'no-store' });
            if (!res.ok) return currentBranding;
            const data = await res.json();
            if (data && data.content && typeof data.content === 'object') {
                try { localStorage.setItem(STORAGE_KEY, JSON.stringify(data.content)); } catch (e) {}
                applyBranding(data.content.branding);
            }
        } catch (e) {}
        return currentBranding;
    }

    applyFromStorage();
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { refreshBranding(); }, { once: true });
    } else {
        refreshBranding();
    }

    window.addEventListener('storage', function (e) {
        if (e.key === STORAGE_KEY) applyFromStorage();
    });
    if (window.BroadcastChannel) {
        try {
            const bc = new BroadcastChannel('poricroma_sync');
            bc.onmessage = function (e) {
                if (e.data && e.data.type === 'CONTENT_UPDATED') {
                    applyFromStorage();
                    refreshBranding();
                }
            };
        } catch (e) {}
    }

    window.PoricromaBranding = {
        getBranding: function () { return Object.assign({}, currentBranding); },
        getLogoSrc: function (fallback) { return currentBranding.logo || fallback || '/home/images/logo.svg'; },
        getReceiptLogoSrc: function () { return currentBranding.logo_receipt || currentBranding.logo || DEFAULT_RECEIPT_LOGO; },
        applyBranding: applyBranding,
        refresh: refreshBranding
    };
})();
