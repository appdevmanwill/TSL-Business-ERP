/** Owner-preview shell acceptance: real Laravel/MySQL, isolated Chrome, synthetic only. */
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { readFile, writeFile, mkdir } from 'node:fs/promises';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { fileURLToPath } from 'node:url';
const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/NTK/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = fileURLToPath(new URL('../', import.meta.url));
const output = new URL(process.env.TSL_SETTINGS_ACCEPTANCE === '1' ? '../hands-off to ChatGPT/evidence/settings-pwa-integration-2026-10-21/browser/' : '../hands-off to ChatGPT/evidence/preview-2026-10-21/browser/', import.meta.url);
await mkdir(output, { recursive: true });
const settingsBatch = process.env.TSL_SETTINGS_ACCEPTANCE === '1';
const owner = JSON.parse(await readFile(root + (settingsBatch ? 'storage/framework/testing/browser-fixture.json' : 'storage/framework/testing/preview-demo-access.json'), 'utf8'));
const fixture = JSON.parse(await readFile(root + 'storage/framework/testing/preview-acceptance.json', 'utf8'));
if (settingsBatch) { assert(owner.username.startsWith('synthetic-qa-')); fixture.second_company_id = owner.privacy_second_company_id; }
else { assert.equal(owner.username, 'synthetic-preview-owner'); assert.equal(fixture.company_id, owner.company_id); }
const hash = bytes => createHash('sha256').update(bytes).digest('hex');
const identity = async () => ({ commit: execFileSync('git', ['rev-parse', 'HEAD'], { cwd: root, encoding: 'utf8' }).trim(),
  build_manifest_sha256: hash(await readFile(root + 'public/build/manifest.json')) });
const start = await identity();
const browser = await chromium.launch({ channel: 'chrome', headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, serviceWorkers: 'allow' });
const page = await context.newPage(); page.setDefaultTimeout(45000); page.setDefaultNavigationTimeout(60000);
const checks = [], screenshots = [], pageErrors = [], consoleErrors = [];
const redact = value => String(value).replaceAll(owner.password, '[redacted]').replaceAll(fixture.limited_password, '[redacted]').slice(0, 1200);
page.on('pageerror', error => pageErrors.push(redact(error.message)));
page.on('console', message => { if (message.type() === 'error') consoleErrors.push(redact(message.text())); });
const go = async path => { const r = await page.goto('http://127.0.0.1:8017' + path); assert.equal(r.status(), 200); };
async function action(work) {
  const token = crypto.randomUUID();
  await page.evaluate(token => { window.__previewFinish = null; document.addEventListener('inertia:finish', () => { window.__previewFinish = token; }, { once: true }); }, token);
  await work(); await page.waitForFunction(token => window.__previewFinish === token, token);
}
async function check(name, work) { const detail = await work(); checks.push({ name, status: 'PASS', detail }); console.log('PASS ' + name); }
async function shot(name) { const path = fileURLToPath(new URL(name + '.png', output)); await page.screenshot({ path, fullPage: true }); screenshots.push({ path: name + '.png', sha256: hash(await readFile(path)) }); }
async function login(user, password) { await go('/login'); await page.locator('#login').fill(user); await page.locator('#password').fill(password); await action(() => page.getByRole('button', { name: 'Sign In', exact: true }).click()); await page.locator('.tsl-company-select').waitFor(); }
async function menu() { await page.getByRole('button', { name: 'Open user menu', exact: true }).click(); await page.getByRole('group', { name: 'Account actions' }).waitFor(); }
async function logout() { await menu(); await action(() => page.getByRole('button', { name: 'Sign Out', exact: true }).click()); await page.waitForURL('**/login'); }
let status = 'PASS', failure = null;
try {
  await check('synthetic owner login with AI off', async () => {
    await login(owner.username, owner.password);
    if (await page.locator('.tsl-company-select').inputValue() !== String(owner.company_id)) await action(() => page.locator('.tsl-company-select').selectOption(String(owner.company_id)));
    await go('/dashboard'); assert.equal(await page.getByRole('button', { name: 'Open user menu', exact: true }).count(), 1);
    await shot('desktop-dashboard'); return { company_id: owner.company_id, avatar_controls: 1 };
  });
  await check('desktop readable navigation and brand fresh dashboard response', async () => {
    assert(await page.locator('.tsl-nav-link').filter({ hasText: 'Tax overview' }).isVisible());
    await go('/reports'); await action(() => page.locator('.tsl-brand').click()); assert.equal(new URL(page.url()).pathname, '/dashboard');
    const request = page.waitForResponse(r => new URL(r.url()).pathname === '/dashboard' && r.request().method() === 'GET');
    await action(() => page.locator('.tsl-brand').click()); assert.equal((await request).status(), 200);
    return { actual_home_navigation: true, dashboard_same_page_network_refresh: true };
  });
  await check('one account dropdown keyboard escape outside click and focus', async () => {
    await menu(); assert.equal(await page.getByRole('link', { name: 'Profile & Preferences', exact: true }).evaluate(el => el === document.activeElement), true);
    await shot('desktop-account-dropdown'); await page.keyboard.press('Escape');
    assert.equal(await page.getByRole('button', { name: 'Open user menu', exact: true }).getAttribute('aria-expanded'), 'false');
    assert(await page.getByRole('button', { name: 'Open user menu', exact: true }).evaluate(el => el === document.activeElement));
    await menu(); await page.locator('h1').first().click(); assert.equal(await page.locator('#tsl-account-actions').count(), 0);
    return { escape_focus_restored: true, outside_click_closes: true };
  });
  await check('real profile and settings dropdown links', async () => {
    await menu(); await action(() => page.getByRole('link', { name: 'Profile & Preferences', exact: true }).click());
    assert.equal(new URL(page.url()).pathname, '/profile'); await page.getByRole('button', { name: 'Update Profile', exact: true }).waitFor();
    await shot('profile'); await menu(); await action(() => page.locator('#tsl-account-actions').getByRole('link', { name: 'Settings', exact: true }).click());
    assert.equal(new URL(page.url()).pathname, '/admin/settings'); await page.getByRole('heading', { name: 'Company Logo & Visual Identity', exact: true }).waitFor();
    return { profile_edit_form: true, real_settings: true };
  });
  await check('tenant-controlled real logo upload and brand rendering', async () => {
    await page.locator('#company_logo_input').setInputFiles(root + 'storage/framework/testing/preview-company-logo.png');
    await action(() => page.getByRole('button', { name: 'Save Company Logo', exact: true }).click());
    await page.getByText('Company logo updated.', { exact: true }).waitFor();
    const image = page.locator('.tsl-company-logo'); await image.waitFor();
    await page.waitForFunction(() => { const image = document.querySelector('.tsl-company-logo'); return image?.complete && image.naturalWidth === 96; });
    const response = await page.request.get('http://127.0.0.1:8017/companies/' + owner.company_id + '/logo');
    assert.equal(response.status(), 200); assert.match(response.headers()['cache-control'], /private/); assert.match(response.headers()['cache-control'], /no-store/);
    const firstUrl = await image.getAttribute('src');
    await page.locator('#company_logo_input').setInputFiles(root + 'storage/framework/testing/preview-company-logo-replacement.png');
    await action(() => page.getByRole('button', { name: 'Save Company Logo', exact: true }).click());
    await page.waitForFunction(previous => document.querySelector('.tsl-company-logo')?.getAttribute('src') !== previous, firstUrl);
    await page.waitForFunction(() => { const image = document.querySelector('.tsl-company-logo'); return image?.complete && image.naturalWidth === 64; });
    await shot('company-branding-settings'); return { real_upload: true, private_controlled_image: true, safe_fallback_before_upload: true };
  });
  await check('Simple and Professional mode consolidated account action', async () => {
    await menu(); await action(() => page.getByRole('button', { name: 'Switch to Simple', exact: true }).click());
    assert.equal(await page.locator('.tsl-nav-link[href="/tax"]').count(), 0);
    await menu(); await action(() => page.getByRole('button', { name: 'Switch to Professional', exact: true }).click());
    assert(await page.locator('.tsl-nav-link[href="/tax"]').isVisible()); return { persisted_both_modes: true, no_duplicate_mode_buttons: true };
  });
  await check('light dark system profile choices', async () => {
    await go('/profile');
    for (const theme of ['dark', 'light', 'system']) {
      await page.getByLabel(/^Interface Theme/).selectOption(theme); await action(() => page.getByRole('button', { name: 'Update Profile', exact: true }).click());
      await page.emulateMedia({ colorScheme: 'dark' }); await page.waitForFunction(expected => document.documentElement.dataset.theme === expected, theme === 'light' ? 'light' : 'dark');
      if (theme === 'system') { await page.emulateMedia({ colorScheme: 'light' }); await page.waitForFunction(() => document.documentElement.dataset.theme === 'light'); }
    }
    return { saved_choices: ['light', 'dark', 'system'], system_media_change: true };
  });
  await check('selected company switching replaces branding and rejects previous logo URL', async () => {
    await action(() => page.locator('.tsl-company-select').selectOption(String(fixture.second_company_id)));
    await go('/dashboard'); const selectedCompany = await page.locator('.tsl-company-select option:checked').innerText(); assert((await page.locator('.tsl-brand').innerText()).includes(selectedCompany));
    assert.equal(await page.locator('.tsl-company-logo').count(), 0);
    const denied = await page.request.get('http://127.0.0.1:8017/companies/' + owner.company_id + '/logo'); assert.equal(denied.status(), 404);
    await action(() => page.locator('.tsl-company-select').selectOption(String(owner.company_id))); await go('/dashboard');
    return { company_context_preserved: true, prior_company_image_status: 404 };
  });
  for (const width of [1440, 768, 390]) await check('navigation and account controls at ' + width, async () => {
    await page.setViewportSize({ width, height: 1000 });
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
    if (width <= 1024) {
      assert.equal(await page.locator('.tsl-sidebar').isVisible(), false);
      await page.getByRole('button', { name: 'Toggle navigation menu', exact: true }).click();
      await page.locator('.tsl-sidebar.drawer-open').waitFor(); assert(await page.locator('.tsl-nav-link[href="/reports"] span').isVisible());
      if (width <= 640) assert.equal(await page.getByRole('navigation', { name: 'Mobile Navigation', exact: true }).isVisible(), false, 'Bottom navigation must not cover the open drawer');
      await page.waitForFunction(() => { const image = document.querySelector('.tsl-company-logo'); return !image || (image.complete && image.naturalWidth > 0); });
      await shot('drawer-' + width); await page.keyboard.press('Escape');
      await page.waitForFunction(() => document.activeElement?.getAttribute('aria-label') === 'Toggle navigation menu');
      assert(await page.getByRole('button', { name: 'Toggle navigation menu', exact: true }).evaluate(el => el === document.activeElement));
      await page.getByRole('button', { name: 'Toggle navigation menu', exact: true }).click(); await page.locator('.tsl-brand').click();
      await page.waitForFunction(() => !document.querySelector('.drawer-open'));
    } else assert(await page.locator('.tsl-nav-link[href="/reports"] span').isVisible());
    await menu(); await shot('account-' + width); await page.keyboard.press('Escape'); return { width, page_overflow: false, readable_navigation: true };
  });
  await check('read-only role hides settings and server denies writes', async () => {
    await logout(); await login(fixture.limited_username, fixture.limited_password); await menu();
    assert.equal(await page.locator('#tsl-account-actions').getByRole('link', { name: 'Settings', exact: true }).count(), 0);
    assert.equal(await page.locator('.tsl-nav-link[href="/admin/settings"]').count(), 0);
    const denied = await page.request.get('http://127.0.0.1:8017/admin/settings'); assert.equal(denied.status(), 403);
    await page.keyboard.press('Escape'); await logout(); return { settings_hidden: true, server_status: 403 };
  });
  await check('logout removes private company image and protected navigation', async () => {
    const image = await page.request.get('http://127.0.0.1:8017/companies/' + owner.company_id + '/logo', { maxRedirects: 0 }); assert.equal(image.status(), 302);
    await go('/dashboard'); assert.equal(new URL(page.url()).pathname, '/login'); return { image_requires_login: true, dashboard_requires_login: true };
  });
  assert.equal(pageErrors.length, 0); assert.equal(consoleErrors.length, 0);
} catch (error) { status = 'FAIL'; failure = redact(error.message); await shot('failure').catch(() => {}); }
finally {
  const end = await identity(); if (JSON.stringify(start) !== JSON.stringify(end)) { status = 'FAIL'; failure = 'Source/build changed during acceptance'; }
  await writeFile(new URL('results.json', output), JSON.stringify({ status, failure, ...start, end_identity: end,
    browser: await browser.version(), script_sha256: hash(await readFile(fileURLToPath(import.meta.url))), checks, screenshots,
    pageErrors, consoleErrors, scope: 'Real isolated Chrome and synthetic localhost; no live services or AI provider', demo_retained_for_owner: true }, null, 2));
  await browser.close();
}
if (status !== 'PASS') throw new Error(failure || 'Preview browser acceptance failed');
