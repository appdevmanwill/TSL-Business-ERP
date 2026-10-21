// Dependency-free executable policy tests for the real worker source.
import assert from 'node:assert/strict';
import { readFile, mkdir, writeFile } from 'node:fs/promises';
import vm from 'node:vm';
import { createHash } from 'node:crypto';
const source = await readFile(new URL('../public/sw.js', import.meta.url), 'utf8');
const origin = 'https://synthetic.example.test';
const handlers = {}, stores = new Map(), requests = [], checks = [];
let offline = false, cacheControl = '', mimeOverride = '', redirected = false;
let skipWaitingCalls = 0;
const fake = (url, body = 'PUBLIC', mime = 'text/javascript') => ({ status: 200, type: 'basic', url, redirected,
    headers: new Headers({ 'Content-Type': mimeOverride || mime, 'Cache-Control': cacheControl }),
    clone() { return this; }, async text() { return body; } });
const caches = {
    async keys() { return [...stores.keys()]; }, async delete(name) { return stores.delete(name); },
    async open(name) {
        if (!stores.has(name)) stores.set(name, new Map());
        const store = stores.get(name);
        const key = r => typeof r === 'string' ? r : r.url;
        return { async match(r) { return store.get(key(r)); }, async put(r, v) { store.set(key(r), v); },
            async keys() { return [...store.keys()].map(url => new Request(url)); }, async delete(r) { return store.delete(key(r)); } };
    },
};
vm.runInNewContext(source, { URL, Request, Response, Headers, caches, self: {
    location: { origin }, addEventListener(name, handler) { handlers[name] = handler; },
    async skipWaiting() { skipWaitingCalls++; }, clients: { async claim() {} },
}, fetch: async request => {
    requests.push(request);
    if (offline) throw new TypeError('Synthetic offline');
    const url = request.url || request;
    return fake(url, url.endsWith('/offline.html') ? '<h1>You are offline</h1>' : 'PUBLIC', url.endsWith('.html') ? 'text/html' : url.endsWith('.svg') ? 'image/svg+xml' : url.endsWith('.png') ? 'image/png' : url.endsWith('.css') ? 'text/css' : 'text/javascript');
} });
async function event(name, request) {
    const pending = []; let response, intercepted = false;
    handlers[name]({ request, waitUntil(p) { pending.push(p); }, respondWith(p) { intercepted = true; response = p; } });
    const result = await response;
    await Promise.all(pending);
    return { intercepted, response: result };
}
const request = (path, options = {}) => ({ url: new URL(path, origin).href, method: 'GET', mode: 'cors', headers: new Headers(), ...options });
async function test(name, fn) { await fn(); checks.push({ flow: name, status: 'PASS' }); }
await test('Install fetches only explicit public assets with credentials omitted', async () => {
    await event('install'); assert.deepEqual(requests.map(r => new URL(r.url).pathname), ['/offline.html', '/favicon.svg', '/icon-192.png', '/icon-512.png', '/icon-192-maskable.png', '/icon-512-maskable.png']);
    assert(requests.every(r => r.credentials === 'omit')); assert(!requests.some(r => new URL(r.url).pathname === '/'));
    assert.equal(skipWaitingCalls, 0, 'Installing an update must not interrupt an open entry.');
});
await test('Worker diagnostics return the real public cache version without financial data', async () => {
    let reply;
    handlers.message({data:{type:'PUBLIC_CACHE_STATUS'}, ports:[{postMessage(value) {reply = value;}}]});
    assert.equal(reply.cache_name, 'tsl-business-public-v4');
    assert.deepEqual(Object.keys(reply).sort(), ['cache_name','version']);
});
await test('Waiting worker activation requires the explicit update message', async () => {
    handlers.message({data:{type:'UNKNOWN'}}); assert.equal(skipWaitingCalls, 0);
    handlers.message({data:{type:'SKIP_WAITING'}}); assert.equal(skipWaitingCalls, 1);
});
await test('Activation purges unsafe legacy TSL cache and preserves unrelated caches', async () => {
    await (await caches.open('tsl-business-static-v1')).put(origin + '/', fake(origin + '/', 'PRIVATE_ACCOUNT_A', 'text/html'));
    await caches.open('unrelated-sentinel'); await caches.open('tsl-business-private-sentinel'); await event('activate');
    assert(!stores.has('tsl-business-static-v1')); assert(stores.has('unrelated-sentinel'));
    assert(stores.has('tsl-business-private-sentinel'));
});
await test('Financial/auth/JSON/download and write requests never enter caching handler', async () => {
    for (const path of ['/', '/login', '/dashboard', '/reports', '/reports/explain', '/reports/management.pdf', '/attachments/1/download', '/manifest.json', '/pwa/manifest.json', '/companies/1/logo']) {
        assert.equal((await event('fetch', request(path))).intercepted, false, path);
    }
    assert.equal((await event('fetch', request('/transactions', { method: 'POST' }))).intercepted, false);
    assert.equal((await event('fetch', request('https://other.example/build/assets/main-abcdefgh.js'))).intercepted, false);
    assert.equal((await event('fetch', request('/build/assets/main-abcdefgh.js', { headers: new Headers({ 'X-Inertia': 'true' }) }))).intercepted, false);
});
await test('Only same-origin versioned JavaScript/CSS is cached', async () => {
    assert.equal((await event('fetch', request('/build/assets/main-abcdefgh.js'))).intercepted, true);
    const cache = await caches.open('tsl-business-public-v4'); assert(await cache.match(origin + '/build/assets/main-abcdefgh.js'));
    for (const path of ['/build/manifest.json', '/build/assets/private.json', '/build/assets/main.js', '/build/assets/main-abcdefgh.js?user=1']) assert.equal((await event('fetch', request(path))).intercepted, false);
});
await test('Private/no-store/no-cache, HTML and redirected static responses are rejected', async () => {
    const cache = await caches.open('tsl-business-public-v4'); let i = 0;
    for (const policy of ['private', 'no-store', 'no-cache']) { cacheControl = policy; const path = `/build/assets/test${i++}-abcdefgh.js`; await event('fetch', request(path)); assert.equal(await cache.match(origin + path), undefined); }
    cacheControl = ''; mimeOverride = 'text/html'; const path = '/build/assets/html-abcdefgh.js'; await event('fetch', request(path)); assert.equal(await cache.match(origin + path), undefined);
    mimeOverride = ''; redirected = true; const redirect = '/build/assets/redirect-abcdefgh.js'; await event('fetch', request(redirect)); assert.equal(await cache.match(origin + redirect), undefined); redirected = false;
});
await test('Online navigation is network-only; offline navigation is generic503 with no private fallback', async () => {
    const before = [...stores.get('tsl-business-public-v4').keys()];
    await event('fetch', request('/dashboard', { mode: 'navigate' })); assert.deepEqual([...stores.get('tsl-business-public-v4').keys()], before);
    offline = true; const result = await event('fetch', request('/dashboard', { mode: 'navigate' }));
    assert.equal(result.response.status, 503); assert.equal(result.response.headers.get('Cache-Control'), 'no-store');
    const body = await result.response.text(); assert(body.includes('You are offline')); assert(!body.includes('PRIVATE_ACCOUNT_A'));
});
const result = { status: 'PASS', checks, worker_sha256: createHash('sha256').update(source).digest('hex'), scope: 'Executable worker policy tests; real browser/session acceptance recorded separately.' };
const folder = new URL(process.env.TSL_SETTINGS_ACCEPTANCE === '1' ? '../hands-off to ChatGPT/evidence/settings-pwa-integration-2026-10-21/' : process.env.TSL_PREVIEW_ACCEPTANCE === '1'
    ? '../hands-off to ChatGPT/evidence/preview-2026-10-21/'
    : '../hands-off to ChatGPT/evidence/post-integration/', import.meta.url);
await mkdir(folder, { recursive: true }); await writeFile(new URL('service-worker-policy.json', folder), JSON.stringify(result, null, 2));
console.log(JSON.stringify(result, null, 2));
