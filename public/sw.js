/* Public assets only. Accounting pages and writes always require the server. */
const CACHE_PREFIX = 'tsl-business-';
const CACHE_NAME = `${CACHE_PREFIX}public-v5`;
const PUBLIC_ASSETS = [
    '/offline.html',
    '/favicon.svg',
    '/icon-192.png',
    '/icon-512.png',
    '/icon-192-maskable.png',
    '/icon-512-maskable.png'
];
const BUILD_ASSET = /^\/build\/assets\/[A-Za-z0-9_-]+-[A-Za-z0-9_-]{8,}\.(js|css)$/;

function publicAsset(url) {
    return url.origin === self.location.origin && !url.search &&
        (PUBLIC_ASSETS.includes(url.pathname) || BUILD_ASSET.test(url.pathname));
}

function safeResponse(url, response) {
    if (!response || response.status !== 200 || response.redirected || response.type !== 'basic') return false;
    if (!response.url || new URL(response.url).href !== url.href) return false;
    // Cache Storage ignores HTTP cache controls, so enforce them explicitly.
    if (/(?:private|no-store|no-cache)/i.test(response.headers.get('Cache-Control') || '')) return false;
    if (response.headers.has('Set-Cookie') || response.headers.get('X-Inertia')) return false;
    const type = (response.headers.get('Content-Type') || '').split(';')[0].trim().toLowerCase();
    if (url.pathname === '/offline.html') return type === 'text/html';
    if (url.pathname === '/favicon.svg') return type === 'image/svg+xml';
    if (url.pathname.endsWith('.png')) return type === 'image/png';
    return url.pathname.endsWith('.css') ? type === 'text/css' : ['text/javascript', 'application/javascript'].includes(type);
}

async function fetchPublic(url, event) {
    const cache = await caches.open(CACHE_NAME);
    const cached = await cache.match(url.href);
    if (cached && safeResponse(url, cached)) return cached;
    const response = await fetch(new Request(url.href, { credentials: 'omit', redirect: 'error', cache: 'reload' }));
    if (safeResponse(url, response)) event.waitUntil(cache.put(url.href, response.clone()));
    return response;
}

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const cache = await caches.open(CACHE_NAME);
        for (const path of PUBLIC_ASSETS) {
            const url = new URL(path, self.location.origin);
            const response = await fetch(new Request(url.href, { credentials: 'omit', redirect: 'error', cache: 'reload' }));
            if (!safeResponse(url, response)) throw new Error('Public offline asset is unavailable or unsafe.');
            await cache.put(url.href, response);
        }
        // Updates wait for the user's explicit reload; an open entry is never interrupted.
    })());
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        // Remove unsafe root cache and superseded TSL caches, only.
        await Promise.all((await caches.keys()).filter(name => /^tsl-business-(?:public-v\d+|static-v1)$/.test(name) && name !== CACHE_NAME).map(name => caches.delete(name)));
        const cache = await caches.open(CACHE_NAME);
        for (const request of await cache.keys()) {
            const url = new URL(request.url);
            if (!publicAsset(url) || !safeResponse(url, await cache.match(request))) await cache.delete(request);
        }
        await self.clients.claim();
    })());
});

self.addEventListener('message', (event) => {
    if (event.data && event.data.type === 'PUBLIC_CACHE_STATUS' && event.ports?.[0]) {
        event.ports[0].postMessage({ cache_name: CACHE_NAME, version: 'public-v5' });
    }
    if (event.data && event.data.type === 'SKIP_WAITING') {
        self.skipWaiting();
    }
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);
    if (request.method !== 'GET' || url.origin !== self.location.origin) return;
    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(async () => {
            const cache = await caches.open(CACHE_NAME);
            const offline = await cache.match(new URL('/offline.html', self.location.origin).href);
            return new Response(offline ? await offline.text() : 'You are offline. Reconnect to use TSL Business.', {
                status: 503,
                headers: { 'Content-Type': offline ? 'text/html; charset=utf-8' : 'text/plain; charset=utf-8', 'Cache-Control': 'no-store', 'Content-Security-Policy': "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'" },
            });
        }));
        return;
    }
    // No catch-all cache lookup: JSON, Inertia, auth, reports, downloads bypass storage.
    if (!request.headers.has('X-Inertia') && publicAsset(url)) event.respondWith(fetchPublic(url, event));
});
