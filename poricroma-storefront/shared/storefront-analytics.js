(function () {
    'use strict';

    const route = window.location.pathname.match(/^\/(home|watches|cart|order|payment|about|tracking)(?:\/|$)/);
    const page = route ? '/' + route[1] + '/' : '/';
    const isEmbedded = window.self !== window.top;
    const sessionKey = 'pc_analytics_session_id';
    const attributionKey = 'pc_ad_attribution';
    const queuedPixelEvents = [];
    let pixelConfigLoaded = false;

    function cookieValue(name) {
        const prefix = name + '=';
        const entry = document.cookie.split(';').map(function (part) { return part.trim(); }).find(function (part) {
            return part.indexOf(prefix) === 0;
        });
        return entry ? decodeURIComponent(entry.slice(prefix.length)) : '';
    }

    function attribution() {
        let saved = {};
        try {
            saved = JSON.parse(localStorage.getItem(attributionKey) || '{}');
            if (!saved || typeof saved !== 'object' || Array.isArray(saved)) saved = {};
        } catch (_error) {}
        const params = new URLSearchParams(window.location.search);
        ['utm_source', 'utm_medium', 'utm_campaign', 'fbclid', 'gclid'].forEach(function (key) {
            const value = params.get(key);
            if (value) saved[key] = value.slice(0, 250);
        });
        saved.fbp = cookieValue('_fbp') || saved.fbp || '';
        saved.fbc = cookieValue('_fbc') || saved.fbc || '';
        if (!saved.fbc && saved.fbclid) saved.fbc = 'fb.1.' + Date.now() + '.' + saved.fbclid;
        try {
            localStorage.setItem(attributionKey, JSON.stringify(saved));
        } catch (_error) {}
        return saved;
    }

    function metaPixelEvent(eventType, payload, eventID) {
        if (typeof window.fbq !== 'function') {
            if (!pixelConfigLoaded && queuedPixelEvents.length < 50) queuedPixelEvents.push([eventType, payload, eventID]);
            return;
        }
        const detail = payload || {};
        const value = Number(detail.value) || 0;
        const contentId = detail.itemId || detail.id || '';
        const eventMap = {
            product_view: ['ViewContent', { content_ids: contentId ? [contentId] : [], content_type: 'product', value: value, currency: 'BDT' }],
            quick_view: ['ViewContent', { content_ids: contentId ? [contentId] : [], content_type: 'product', value: value, currency: 'BDT' }],
            add_to_cart: ['AddToCart', { content_ids: contentId ? [contentId] : [], content_type: 'product', quantity: Number(detail.quantity) || 1, value: value, currency: 'BDT' }],
            checkout_start: ['InitiateCheckout', { value: value, currency: 'BDT', num_items: Number(detail.itemCount) || undefined }],
            order_placed: ['Purchase', { value: value, currency: 'BDT', order_id: detail.orderId || '' }]
        };
        const mapped = eventMap[eventType];
        if (mapped) window.fbq('track', mapped[0], mapped[1], { eventID: eventID });
    }

    fetch('/api/marketing/config', { cache: 'no-store' }).then(function (response) {
        return response.ok ? response.json() : null;
    }).then(function (config) {
        pixelConfigLoaded = true;
        const pixelId = config && String(config.meta_pixel_id || '').trim();
        if (!pixelId || !/^\d{5,30}$/.test(pixelId) || window.fbq) {
            queuedPixelEvents.length = 0;
            return;
        }
        (function (f, b, e, v, n, t, s) {
            if (f.fbq) return;
            n = f.fbq = function () { n.callMethod ? n.callMethod.apply(n, arguments) : n.queue.push(arguments); };
            if (!f._fbq) f._fbq = n;
            n.push = n;
            n.loaded = true;
            n.version = '2.0';
            n.queue = [];
            t = b.createElement(e);
            t.async = true;
            t.src = v;
            s = b.getElementsByTagName(e)[0];
            s.parentNode.insertBefore(t, s);
        }(window, document, 'script', 'https://connect.facebook.net/en_US/fbevents.js'));
        window.fbq('init', pixelId);
        if (!isEmbedded && page !== '/') window.fbq('track', 'PageView');
        queuedPixelEvents.splice(0).forEach(function (queued) {
            metaPixelEvent(queued[0], queued[1], queued[2]);
        });
    }).catch(function () {
        pixelConfigLoaded = true;
        queuedPixelEvents.length = 0;
    });

    function sessionId() {
        try {
            let value = sessionStorage.getItem(sessionKey);
            if (!value) {
                value = (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : 's-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
                sessionStorage.setItem(sessionKey, value);
            }
            return value;
        } catch (_error) {
            return 's-' + Date.now().toString(36);
        }
    }

    function eventId() {
        return (window.crypto && crypto.randomUUID)
            ? crypto.randomUUID()
            : 'e-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
    }

    function record(eventType, detail) {
        const eventDetail = detail || {};
        const clientEventId = eventDetail.metaPixelEventId || eventId();
        const payload = Object.assign({
            eventType: eventType,
            page: page,
            ts: new Date().toISOString(),
            source: isEmbedded ? 'embedded' : 'storefront',
            sessionId: sessionId(),
            clientEventId: clientEventId
        }, eventDetail);
        payload.attribution = attribution();
        metaPixelEvent(eventType, payload, clientEventId);
        const body = JSON.stringify(payload);
        if (navigator.sendBeacon) {
            try {
                if (navigator.sendBeacon('/api/analytics/events', new Blob([body], { type: 'application/json' }))) return;
            } catch (_error) {}
        }
        fetch('/api/analytics/events', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: body,
            keepalive: true
        }).catch(function () {});
    }

    window.PoricromaAnalytics = { record: record, page: page, sessionId: sessionId, attribution: attribution };
    window.poricromaAnalytics = window.PoricromaAnalytics;

    if (!isEmbedded && page !== '/') record('page_view');

    const eventMap = {
        'poricroma:product-view': 'product_view',
        'poricroma:quick-view': 'quick_view',
        'poricroma:search': 'search',
        'poricroma:checkout-start': 'checkout_start'
    };
    Object.keys(eventMap).forEach(function (name) {
        window.addEventListener(name, function (event) {
            record(eventMap[name], event.detail || {});
        });
    });

    window.addEventListener('poricroma:cart-add', function (event) {
        const detail = event.detail || {};
        record('add_to_cart', {
            itemId: detail.itemId || detail.id || '',
            variantId: detail.variantId || '',
            quantity: detail.quantity || 1,
            value: detail.value || '',
            source: detail.source || (isEmbedded ? 'embedded' : 'storefront')
        });
    });

    window.addEventListener('poricroma:order-placed', function (event) {
        record('order_placed', event.detail || {});
    });

    window.addEventListener('poricroma:coupon', function (event) {
        const detail = event.detail || {};
        const applied = detail.applied === true || detail.status === 'applied';
        record(applied ? 'coupon_applied' : 'coupon_rejected', {
            couponCode: detail.couponCode || detail.code || '',
            discount: detail.discount || 0,
            value: detail.value || '',
            reason: detail.reason || (applied ? '' : 'invalid')
        });
    });

    window.addEventListener('poricroma:payment-method', function (event) {
        const detail = event.detail || {};
        record('payment_method_selected', {
            status: detail.method || detail.status || '',
            value: detail.value || ''
        });
    });

    window.addEventListener('poricroma:payment', function (event) {
        const detail = event.detail || {};
        const statusMap = {
            initiated: 'payment_initiated',
            submitted: 'payment_submitted',
            verified: 'payment_verified',
            failed: 'payment_failed',
            cancelled: 'payment_failed',
            failed_cancelled: 'payment_failed'
        };
        const eventType = statusMap[detail.status] || (detail.status === 'verified' ? 'payment_verified' : 'payment_failed');
        record(eventType, {
            orderId: detail.orderId || '',
            paymentId: detail.paymentId || '',
            value: detail.value || '',
            status: detail.status || '',
            reason: detail.reason || ''
        });
    });
}());
