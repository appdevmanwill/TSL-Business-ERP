/**
 * Isolated localhost privacy acceptance. Run only after root confirms merged build:
 * TSL_PRIVACY_ACCEPTANCE_READY=1 node scripts/pwa_privacy_acceptance.mjs
 * Credentials are read privately and never copied into evidence.
 */
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { readFile, writeFile, mkdir } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';

if (process.env.TSL_PRIVACY_ACCEPTANCE_READY !== '1') {
  throw new Error('Privacy acceptance requires the integrator to confirm the merged local build is ready.');
}
const origin = 'http://127.0.0.1:8017';
const projectRoot = fileURLToPath(new URL('../', import.meta.url));
const sha256 = bytes => createHash('sha256').update(bytes).digest('hex');
async function sourceIdentity() {
  return {
    source_revision: execFileSync('git', ['rev-parse', 'HEAD'], { cwd: projectRoot, encoding: 'utf8' }).trim(),
    script: 'scripts/pwa_privacy_acceptance.mjs',
    script_sha256: sha256(await readFile(fileURLToPath(import.meta.url))),
    worker_sha256: sha256(await readFile(new URL('../public/sw.js', import.meta.url))),
    build_manifest_sha256: sha256(await readFile(new URL('../public/build/manifest.json', import.meta.url))),
  };
}
const identity = await sourceIdentity();
const output = new URL(process.env.TSL_SETTINGS_ACCEPTANCE === '1' ? '../hands-off to ChatGPT/evidence/settings-pwa-integration-2026-10-21/privacy/' : process.env.TSL_PREVIEW_ACCEPTANCE === '1'
  ? '../hands-off to ChatGPT/evidence/preview-2026-10-21/privacy/'
  : '../hands-off to ChatGPT/evidence/post-integration/privacy/', import.meta.url);
const fixture = JSON.parse(await readFile(new URL('../storage/framework/testing/browser-fixture.json', import.meta.url), 'utf8'));
const require = createRequire(import.meta.url);
let playwright;
try { playwright = require('playwright'); }
catch { playwright = require('C:/Users/NTK/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'); }

await mkdir(output, { recursive: true });
const checks = [];
const inventory = [];
const pageErrors = [];
let currentFlow = 'startup';
const marker = 'SYNTHETIC-LEGACY-PRIVATE-CACHE-MARKER';
const sentinel = 'synthetic-unrelated-privacy-sentinel';
const credentials = [fixture.username, fixture.password, fixture.privacy_other_username, fixture.privacy_other_password].filter(Boolean);
const sanitize = value => credentials.reduce((text, secret) => text.split(secret).join('[redacted]'), String(value));
function record(flow, status, detail = undefined) {
  checks.push({ flow, status, ...(detail ? { detail: sanitize(detail) } : {}) });
  console.log(JSON.stringify({ flow, status }));
}
async function run(flow, action) {
  currentFlow = flow;
  console.log(JSON.stringify({ flow, status: 'STARTED' }));
  try {
    await action();
    record(flow, 'PASS');
  } catch (error) {
    record(flow, 'FAIL', error.message);
    throw error;
  }
}
const browser = await playwright.chromium.launch({ channel: 'chrome', headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, serviceWorkers: 'allow' });
context.setDefaultTimeout(60_000);
context.setDefaultNavigationTimeout(60_000);
const page = await context.newPage();
page.on('pageerror', error => pageErrors.push({ message: sanitize(error.message),
  flow: currentFlow, path: new URL(page.url()).pathname, stack: sanitize(error.stack || '') }));
async function shot(name) {
  await page.screenshot({ path: fileURLToPath(new URL(name, output)), fullPage: true,
    mask: [page.locator('input[type="password"]')] });
}
async function inertiaAction(action) {
  const token = crypto.randomUUID();
  await page.evaluate(token => {
    window.__privacyQaFinished = null;
    document.addEventListener('inertia:finish', () => { window.__privacyQaFinished = token; }, { once: true });
  }, token);
  await action();
  await page.waitForFunction(token => window.__privacyQaFinished === token, token, { timeout: 60_000 });
}
async function login(username = fixture.username, password = fixture.password) {
  await page.goto(origin + '/login', { waitUntil: 'domcontentloaded' });
  await page.locator('#login').waitFor({ state: 'visible', timeout: 60_000 });
  await page.locator('#login').fill(username);
  await page.locator('#password').fill(password);
  await inertiaAction(() => page.getByRole('button', { name: 'Sign In', exact: true }).click());
  // Laravel may legitimately restore an intended protected route after logout.
  await page.locator('.tsl-shell main').waitFor({ state: 'visible', timeout: 60_000 });
}
async function visit(path) {
  const link = page.locator('a[href="' + path + '"]').first();
  if (await link.count()) {
    await inertiaAction(() => link.click());
    await page.waitForURL(url => url.pathname === path, { waitUntil: 'domcontentloaded' });
    await page.locator('.tsl-shell main').waitFor({ state: 'visible', timeout: 60_000 });
  } else {
    await page.goto(origin + path, { waitUntil: 'domcontentloaded' });
    await page.locator('.tsl-shell main').waitFor({ state: 'visible', timeout: 60_000 });
  }
}
async function logout() {
  await page.locator('.tsl-user-badge').click();
  await inertiaAction(() => page.getByRole('button', { name: 'Sign Out', exact: true }).click());
  await page.waitForURL('**/login', { waitUntil: 'domcontentloaded' });
  await page.locator('#login').waitFor({ state: 'visible', timeout: 60_000 });
}
async function switchCompany(id) {
  await inertiaAction(() => page.getByRole('combobox', { name: 'Switch active company' }).selectOption(String(id)));
  await page.waitForURL('**/dashboard', { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(company => document.querySelector('[aria-label="Switch active company"]')?.value === String(company), id);
}
async function inspectCaches(label) {
  const result = await page.evaluate(async ({ expectedOrigin, legacyMarker, privateMarker, unrelated }) => {
    const found = [];
    const violations = [];
    for (const name of await caches.keys()) {
      if (name === unrelated) continue;
      if (!name.startsWith('tsl-business-')) continue;
      const cache = await caches.open(name);
      for (const request of await cache.keys()) {
        const url = new URL(request.url);
        const response = await cache.match(request);
        const type = response?.headers.get('Content-Type') || '';
        const text = await response.clone().text();
        const pathAllowed = url.pathname === '/offline.html' || url.pathname === '/favicon.svg'
          || /^\/icon-(?:192|512)(?:-maskable)?\.png$/.test(url.pathname)
          || /^\/build\/assets\/[^/]+-[a-zA-Z0-9_-]+\.(?:js|css)$/.test(url.pathname);
        const permitted = request.method === 'GET' && url.origin === expectedOrigin && !url.search
          && pathAllowed && !type.toLowerCase().includes('json') && !response.redirected;
        // Public Inertia JavaScript contains selectors such as script[data-page=].
        // Those are code, so recognize serialized page shapes only in documents;
        // synthetic private markers remain forbidden in every cached MIME type.
        const documentBody = /^(?:text\/html|application\/(?:json|[a-z0-9.+-]+\+json))(?:;|$)/i.test(type);
        const privateBody = text.includes(legacyMarker) || (privateMarker && text.includes(privateMarker))
          || (documentBody && (text.includes('data-page=') || text.includes('"component":"Auth/') || text.includes('"component":"Dashboard"')));
        found.push({ cache: name, path: url.pathname, type, permitted, privateBody: Boolean(privateBody) });
        if (!permitted || privateBody) violations.push({ path: url.pathname, reason: privateBody ? 'private_body' : 'not_static_allowlist' });
      }
    }
    return { found, violations };
  }, { expectedOrigin: origin, legacyMarker: marker, privateMarker: fixture.privacy_private_marker || '', unrelated: sentinel });
  inventory.push({ label, ...result });
  assert.deepEqual(result.violations, [], 'App caches contain private or disallowed content.');
}
async function assertNoPrivateHistory() {
  const text = await page.locator('body').innerText();
  assert(!text.includes(marker), 'Legacy private cache content was displayed.');
  if (fixture.privacy_private_marker) {
    assert(!text.includes(fixture.privacy_private_marker), 'Primary tenant private content was restored.');
  }
  assert.equal(await page.locator('.tsl-shell').count(), 0, 'An authenticated shell was restored after logout while offline.');
}
let executionError = null;
try {
  await run('legacy private cache removal, unrelated cache retention and activated controller', async () => {
    // Public static document has no app bundle, so seed the old cache before any SW registration.
    await page.goto(origin + '/offline.html', { waitUntil: 'domcontentloaded' });
    const servedWorker = await context.request.get(origin + '/sw.js');
    assert.equal(servedWorker.status(), 200, 'The candidate service worker was not served.');
    assert.equal(sha256(await servedWorker.body()), identity.worker_sha256, 'Served service worker differs from the recorded candidate source.');
    await page.evaluate(async ({ legacyMarker, unrelated }) => {
      await (await caches.open('tsl-business-static-v1')).put('/', new Response(legacyMarker, { headers: { 'Content-Type': 'text/html' } }));
      await (await caches.open(unrelated)).put('/synthetic-sentinel', new Response('retain'));
      const registration = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
      await registration.update();
      await navigator.serviceWorker.ready;
    }, { legacyMarker: marker, unrelated: sentinel });
    await page.waitForFunction(() => navigator.serviceWorker.controller?.state === 'activated');
    const state = await page.evaluate(async unrelated => ({
      keys: await caches.keys(),
      sentinelPresent: Boolean(await (await caches.open(unrelated)).match('/synthetic-sentinel')),
      controlled: navigator.serviceWorker.controller?.state === 'activated',
    }), sentinel);
    assert(state.controlled);
    assert(!state.keys.includes('tsl-business-static-v1'), 'Legacy private app cache survived activation.');
    assert(state.sentinelPresent, 'Unrelated origin cache was deleted.');
    await inspectCaches('activated worker');
  });

  await run('private history encryption and no-store page/JSON/export/attachment policy', async () => {
    await login();
    if (fixture.company_id) await switchCompany(fixture.company_id);
    await visit('/reports');
    await page.waitForFunction(() => window.history.state?.page instanceof ArrayBuffer);
    const routes = ['/reports', '/reports/explain?metric=revenue', '/reports/management.pdf', '/reports/management.xlsx', '/reports/management.csv'];
    if (fixture.privacy_attachment_id) routes.push('/attachments/' + fixture.privacy_attachment_id + '/download');
    else record('private attachment response browser coverage', 'BLOCKED', 'privacy_attachment_id is missing from the private synthetic fixture.');
    const responses = await page.evaluate(async routes => {
      const result = [];
      for (const path of routes) {
        const response = await fetch(path, { headers: { Accept: path.includes('/explain') ? 'application/json' : '*/*' } });
        await response.arrayBuffer();
        result.push({ path, status: response.status, cacheControl: response.headers.get('Cache-Control') });
      }
      return result;
    }, routes);
    for (const response of responses) {
      assert.equal(response.status, 200, 'Private response unavailable: ' + response.path);
      assert(response.cacheControl?.includes('no-store'), 'Private response lacks no-store: ' + response.path);
    }
    await inspectCaches('private routes fetched');
    await shot('reports-private-session.png');
  });

  await run('logout invalidates private history before offline Back/Forward and reload', async () => {
    await visit('/transactions');
    await logout();
    await context.setOffline(true);
    await page.goBack({ waitUntil: 'domcontentloaded' }).catch(() => {});
    await page.waitForTimeout(700);
    await assertNoPrivateHistory();
    await shot('logout-back-offline.png');
    await page.goForward({ waitUntil: 'domcontentloaded' }).catch(() => {});
    await page.waitForTimeout(500);
    await assertNoPrivateHistory();
    await page.goto(origin + '/dashboard', { waitUntil: 'domcontentloaded' });
    await assertNoPrivateHistory();
    assert((await page.locator('body').innerText()).toLowerCase().includes('offline'), 'Offline reload lacks the public offline notice.');
    await inspectCaches('logout offline navigation');
    await shot('logout-offline-reload.png');
    await context.setOffline(false);
  });

  await run('logout invalidates another open tab and its offline history', async () => {
    await login();
    await switchCompany(fixture.company_id);
    const otherTab = await context.newPage();
    try {
      await otherTab.goto(origin + '/transactions', { waitUntil: 'domcontentloaded' });
      await otherTab.locator('.tsl-shell main').waitFor({ state: 'visible', timeout: 60_000 });
      await otherTab.waitForFunction(() => window.history.state?.page instanceof ArrayBuffer);
      await logout();
      await otherTab.waitForURL('**/login', { waitUntil: 'domcontentloaded' });
      await otherTab.locator('#login').waitFor({ state: 'visible', timeout: 60_000 });
      assert.equal(await otherTab.locator('.tsl-shell').count(), 0, 'Another tab retained its private application after logout.');
      await context.setOffline(true);
      await otherTab.goBack({ waitUntil: 'domcontentloaded' }).catch(() => {});
      await otherTab.waitForTimeout(700);
      assert.equal(await otherTab.locator('.tsl-shell').count(), 0, 'Other tab restored private history offline after logout.');
      await otherTab.screenshot({ path: fileURLToPath(new URL('cross-tab-logout-offline.png', output)), fullPage: true });
    } finally {
      await context.setOffline(false);
      await otherTab.close();
    }
  });

  if (fixture.privacy_second_company_id) {
    await run('company switch invalidates previous company history and offline financial page', async () => {
      await login();
      await switchCompany(fixture.company_id);
      await visit('/transactions');
      await switchCompany(fixture.privacy_second_company_id);
      await page.waitForFunction(() => window.history.state?.page instanceof ArrayBuffer);
      await context.setOffline(true);
      await page.goBack({ waitUntil: 'domcontentloaded' }).catch(() => {});
      await page.waitForTimeout(700);
      const selected = await page.locator('[aria-label="Switch active company"]').inputValue().catch(() => null);
      assert(selected === null || selected === String(fixture.privacy_second_company_id), 'Old company selection was restored from browser history.');
      const content = await page.locator('main').innerText().catch(() => '');
      if (fixture.privacy_private_marker) assert(!content.includes(fixture.privacy_private_marker), 'Old company transaction content was restored.');
      await page.goto(origin + '/reports', { waitUntil: 'domcontentloaded' });
      assert.equal(await page.locator('.tsl-shell').count(), 0, 'Private shell was available on offline reload.');
      await inspectCaches('company switch offline');
      await shot('company-switch-offline.png');
      await context.setOffline(false);
    });
  } else record('company switch invalidates previous company history', 'BLOCKED', 'privacy_second_company_id is missing from the private fixture.');

  if (fixture.privacy_other_username && fixture.privacy_other_password && fixture.privacy_other_company_id) {
    await run('different account cannot restore prior account or fetch its private attachment', async () => {
      await context.setOffline(false);
      await page.goto(origin + '/dashboard', { waitUntil: 'domcontentloaded' });
      await page.locator('.tsl-shell main').waitFor({ state: 'visible', timeout: 60_000 });
      await logout();
      await login(fixture.privacy_other_username, fixture.privacy_other_password);
      const selected = await page.locator('[aria-label="Switch active company"]').inputValue();
      assert.equal(selected, String(fixture.privacy_other_company_id));
      if (fixture.privacy_attachment_id) {
        const denied = await page.evaluate(async path => (await fetch(path)).status, '/attachments/' + fixture.privacy_attachment_id + '/download');
        assert.equal(denied, 404, 'Other account could fetch the primary account private attachment.');
      }
      await context.setOffline(true);
      await page.goBack({ waitUntil: 'domcontentloaded' }).catch(() => {});
      await page.waitForTimeout(700);
      const restoredCompany = await page.locator('[aria-label="Switch active company"]').inputValue().catch(() => null);
      assert(restoredCompany === null || restoredCompany === String(fixture.privacy_other_company_id), 'Previous account company restored.');
      const content = await page.locator('main').innerText().catch(() => '');
      if (fixture.privacy_private_marker) assert(!content.includes(fixture.privacy_private_marker), 'Previous account financial content restored.');
      await inspectCaches('different account history');
      await shot('different-account-offline-history.png');
      await context.setOffline(false);
    });
  } else record('different account browser isolation', 'BLOCKED', 'Distinct synthetic account fixture fields are missing.');

  await run('offline POST is not queued or replayed after reconnect', async () => {
    await context.setOffline(false);
    await page.goto(origin + '/login', { waitUntil: 'domcontentloaded' });
    await page.locator('#login, .tsl-shell main').first().waitFor({ state: 'visible', timeout: 60_000 });
    if (await page.locator('.tsl-shell').count()) await logout();
    await login();
    await switchCompany(fixture.company_id);
    await visit('/transactions');
    const offlineReference = 'SYN-PRIVACY-OFFLINE-' + crypto.randomUUID();
    await context.setOffline(true);
    const attempt = await page.evaluate(async ({ reference, cash, income }) => {
      let failed = false;
      try {
        await fetch('/transactions', { method: 'POST', headers: {
          'Content-Type': 'application/json', Accept: 'application/json',
          'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
          'Idempotency-Key': crypto.randomUUID(),
        }, body: JSON.stringify({ type: 'income', transaction_date: new Date().toISOString().slice(0, 10),
          currency: 'NGN', exchange_rate: '1', cash_account_id: cash, category_account_id: income,
          amount: '0.01', description: reference }) });
      } catch { failed = true; }
      const registration = await navigator.serviceWorker.ready;
      return { failed, syncTags: registration.sync ? await registration.sync.getTags() : [],
        periodicTags: registration.periodicSync ? await registration.periodicSync.getTags() : [] };
    }, { reference: offlineReference, cash: fixture.cash_account_id, income: fixture.income_account_id });
    assert(attempt.failed, 'Offline financial POST unexpectedly returned a response.');
    assert.deepEqual(attempt.syncTags, [], 'Financial background sync is registered.');
    assert.deepEqual(attempt.periodicTags, [], 'Unexpected periodic background work is registered.');
    await context.setOffline(false);
    await page.waitForTimeout(700);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await page.locator('.tsl-shell main').waitFor({ state: 'visible', timeout: 60_000 });
    assert.equal(await page.getByText(offlineReference, { exact: true }).count(), 0, 'Offline financial request was replayed after reconnect.');
    await inspectCaches('offline POST and reconnect');
  });
  assert.deepEqual(pageErrors, [], 'Browser JavaScript errors occurred during privacy acceptance.');
} catch (error) {
  executionError = error;
  await context.setOffline(false).catch(() => {});
  await shot('privacy-failure.png').catch(() => {});
} finally {
  const endIdentity = await sourceIdentity().catch(() => null);
  if (!endIdentity || Object.keys(identity).some(key => identity[key] !== endIdentity[key])) {
    record('candidate source remains unchanged during privacy acceptance', 'FAIL', 'Source revision, script, worker or build manifest changed during the run.');
    executionError ??= new Error('Candidate source changed during privacy acceptance.');
  }
  const status = executionError ? 'FAIL' : checks.some(check => check.status === 'BLOCKED') ? 'PARTIAL' : 'PASS';
  await writeFile(new URL('privacy-results.json', output), JSON.stringify({
    status, ...identity, end_identity: endIdentity,
    environment: 'isolated clean Chrome; real localhost Laravel at 127.0.0.1:8017; synthetic data only',
    checks, pageErrors, error: executionError ? sanitize(executionError.message) : null,
    limitations: ['Offline POST absence is verified in the displayed latest transaction page and worker sync tags; this script does not certify arbitrary offline ledger replay.',
      'Already visible information cannot be remotely revoked while a device remains disconnected; boundary events protect cooperating open tabs and later navigation.'],
  }, null, 2));
  await writeFile(new URL('cache-inventory.json', output), JSON.stringify(inventory, null, 2));
  await context.setOffline(false).catch(() => {});
  await browser.close();
  console.log(JSON.stringify({ status, checks: checks.map(({ flow, status }) => ({ flow, status })), pageErrorCount: pageErrors.length }));
}
if (executionError) process.exitCode = 1;
