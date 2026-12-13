const CACHE_NAME = 'poricroma-admin-shell-v2';
const STATIC_ASSETS = [
    '/manifest.webmanifest',
    '/icons/icon-192.png',
    '/icons/icon-512.png',
    '/icons/icon-maskable-512.png',
    '/icons/apple-touch-icon.png',
    '/style.css?v=6.0',
    '/login/style.css?v=1.0',
    '/shared/fonts.css',
    '/home/images/logo-wordmark.svg'
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then((cache) => cache.addAll(STATIC_ASSETS).catch(() => undefined))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(
                keys.filter((key) => key !== CACHE_NAME).map((key) => caches.delete(key))
            ))
            .then(() => self.clients.claim())
    );
});

function offlinePageResponse() {
    const html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
        + '<meta name="viewport" content="width=device-width,initial-scale=1.0">'
        + '<title>Poricroma Admin — Offline</title>'
        + '<style>body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;'
        + 'background:#f8fafc;color:#111827;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:24px;}'
        + '.card{max-width:360px;background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:24px;text-align:center;'
        + 'box-shadow:0 10px 30px rgba(0,0,0,.06);}h1{font-size:18px;margin:0 0 8px;}p{font-size:14px;color:#596573;margin:0 0 18px;line-height:1.5;}'
        + 'button,a.retry-btn{display:inline-block;text-decoration:none;background:#0055b8;color:#fff;border:0;border-radius:10px;padding:10px 18px;font-size:14px;font-weight:600;cursor:pointer;}</style>'
        + '</head><body><div class="card"><h1>You are offline</h1>'
        + '<p>Poricroma Admin needs an internet connection to sync live orders and inventory.</p>'
        + '<a class="retry-btn" href="">Retry</a></div></body></html>';
    return new Response(html, {
        status: 503,
        headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' }
    });
}

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') return;

    const url = new URL(req.url);
    if (url.origin !== self.location.origin) return;
    if (url.pathname.startsWith('/api/')) return;

    if (req.mode === 'navigate') {
        event.respondWith(
            fetch(req).catch(() => offlinePageResponse())
        );
        return;
    }

    const isStaticAdminAsset = url.pathname.startsWith('/icons/')
        || url.pathname.endsWith('.css')
        || url.pathname === '/pwa.js'
        || url.pathname === '/manifest.webmanifest'
        || url.pathname.startsWith('/shared/')
        || url.pathname.startsWith('/home/images/');

    if (!isStaticAdminAsset) return;

    event.respondWith(
        fetch(req)
            .then((networkRes) => {
                if (networkRes && networkRes.ok && !url.pathname.endsWith('.html')) {
                    const copy = networkRes.clone();
                    caches.open(CACHE_NAME).then((cache) => cache.put(req, copy)).catch(() => undefined);
                }
                return networkRes;
            })
            .catch(() => caches.match(req))
    );
});
