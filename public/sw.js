// TSL Business Service Worker
// Financial safety rule: NEVER cache private financial ledgers, POST requests, or mutate offline without safe protocol.

const CACHE_NAME = 'tsl-business-static-v1';
const STATIC_ASSETS = [
    '/',
    '/manifest.json',
    '/favicon.ico',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) => {
            return cache.addAll(STATIC_ASSETS);
        })
    );
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) => {
            return Promise.all(
                keys.map((key) => {
                    if (key !== CACHE_NAME) {
                        return caches.delete(key);
                    }
                })
            );
        })
    );
    self.clients.claim();
});

self.addEventListener('fetch', (event) => {
    const request = event.request;

    // Only intercept GET requests
    if (request.method !== 'GET') {
        return;
    }

    const url = new URL(request.url);

    // Never cache attachment downloads, API endpoints, or financial JSON
    if (
        url.pathname.startsWith('/attachments/') ||
        url.pathname.startsWith('/reports/explain') ||
        url.pathname.endsWith('.pdf') ||
        url.pathname.endsWith('.xlsx') ||
        url.pathname.endsWith('.csv') ||
        url.pathname.includes('/close-report')
    ) {
        return;
    }

    // Network-first strategy for pages, falling back to cache if offline
    event.respondWith(
        fetch(request)
            .then((response) => {
                // If it's a valid static asset (build files), clone to cache
                if (response && response.status === 200 && url.pathname.startsWith('/build/')) {
                    const responseClone = response.clone();
                    caches.open(CACHE_NAME).then((cache) => cache.put(request, responseClone));
                }
                return response;
            })
            .catch(() => {
                return caches.match(request).then((cachedResponse) => {
                    if (cachedResponse) {
                        return cachedResponse;
                    }
                    // If navigation request fails, return standard offline response
                    if (request.mode === 'navigate') {
                        return caches.match('/');
                    }
                    return new Response('Network unavailable. Financial actions paused offline.', {
                        status: 503,
                        statusText: 'Service Unavailable',
                        headers: new Headers({ 'Content-Type': 'text/plain' }),
                    });
                });
            })
    );
});
