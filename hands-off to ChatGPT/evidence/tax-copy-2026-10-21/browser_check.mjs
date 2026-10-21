/** Real Laravel/MySQL rendering in isolated Chrome; no financial writes or AI. */
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { readFile, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/NTK/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const folder = fileURLToPath(new URL('./', import.meta.url));
const root = fileURLToPath(new URL('../../../', import.meta.url));
const origin = 'http://127.0.0.1:8017';
const original = JSON.parse(await readFile(root + 'storage/framework/testing/browser-fixture.json', 'utf8'));
assert(original.username.startsWith('synthetic-qa-'));
const sha = value => createHash('sha256').update(value).digest('hex');
const head = () => execFileSync('git', ['rev-parse', 'HEAD'], { cwd: root, encoding: 'utf8' }).trim();
const identity = async () => ({ source_revision: head(), build_manifest_sha256: sha(await readFile(root + 'public/build/manifest.json')),
  tax_page_sha256: sha(await readFile(root + 'resources/js/Pages/Tax/Index.tsx')),
  layout_sha256: sha(await readFile(root + 'resources/js/Layouts/AppLayout.tsx')) });
const initial = await identity();
const safe = value => String(value).replaceAll(original.password, '[redacted]').slice(0, 1200);
const fixture = action => JSON.parse(execFileSync('php', [folder + 'tax_browser_fixture.php', action], { cwd: root, encoding: 'utf8' }));
const browser = await chromium.launch({ channel: 'chrome', headless: true, timeout: 60000 });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await context.newPage();
page.setDefaultTimeout(45000); page.setDefaultNavigationTimeout(60000);
const checks = [], screenshots = [], pageErrors = [], consoleErrors = [], requestFailures = [];
page.on('pageerror', error => pageErrors.push(safe(error.message)));
page.on('console', msg => { if (msg.type() === 'error') consoleErrors.push(safe(msg.text())); });
page.on('requestfailed', req => requestFailures.push({ path: new URL(req.url()).pathname, error: safe(req.failure()?.errorText) }));
let prepared = false, cleanup = null;
async function check(name, work) {
  const detail = await work(); checks.push({ name, status: 'PASS', detail }); console.log('PASS ' + name);
}
async function shot(name) {
  const path = folder + name + '.png'; await page.screenshot({ path, fullPage: true });
  screenshots.push({ path: name + '.png', sha256: sha(await readFile(path)) });
}
async function goto(path) { const response = await page.goto(origin + path); assert.equal(response.status(), 200); }
async function copyAndLayout(state) {
  for (const width of [1440, 768, 390]) {
    await page.setViewportSize({ width, height: 1000 });
    await page.locator('h1', { hasText: 'Tax overview' }).waitFor();
    const text = await page.locator('main').innerText();
    for (const required of ['Implemented:', 'Configurable data:', 'Unavailable:', 'Withholding tax (WHT)',
      'company income tax', 'PAYE', 'not implemented', 'not legally certified tax calculations',
      'AI cannot approve tax treatment', 'do not automatically set posting rules']) assert(text.includes(required), required);
    for (const removed of ['Default seeded regime', 'Default Baseline', 'Jurisdiction Compliance Architecture',
      'Tax computations are compiled periodically', 'Historical VAT and statutory return computations']) assert(!text.includes(removed), removed);
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Horizontal page overflow');
    await shot(state + '-' + width);
    checks.push({ name: state + ' copy and layout at ' + width, status: 'PASS', detail: { width, page_overflow: false } });
  }
}
let status = 'PASS', failure = null;
try {
  const setup = fixture('prepare'); prepared = true;
  await check('unauthenticated Tax page requires login', async () => {
    await goto('/tax'); assert.equal(new URL(page.url()).pathname, '/login');
    await page.locator('#login').fill(original.username); await page.locator('#password').fill(original.password);
    await page.getByRole('button', { name: 'Sign In', exact: true }).click();
    await page.locator('.tsl-company-select').waitFor();
    return { login_required: true };
  });
  await check('real company switch and empty server props', async () => {
    await Promise.all([
      page.waitForResponse(r => new URL(r.url()).pathname === '/dashboard'),
      page.locator('.tsl-company-select').selectOption(String(setup.company_id)),
    ]);
    await page.waitForLoadState('networkidle');
    await goto('/tax');
    const props = JSON.parse(await page.locator('[data-page]').getAttribute('data-page')).props;
    assert.equal(Number(props.company.id), Number(setup.company_id));
    assert.equal(props.returns.length, 0); assert.equal(props.regimes.length, 0); assert.equal(props.activeRegime, null);
    await page.getByText('No saved regime for this date', { exact: true }).waitFor();
    await page.getByText('No saved tax return records', { exact: true }).waitFor();
    return { real_laravel_props: true, saved_regimes: 0, saved_returns: 0 };
  });
  await copyAndLayout('empty');
  await check('populated metadata and saved record come from real MySQL', async () => {
    const populated = fixture('populate'); assert.equal(populated.saved_regimes, 1); assert.equal(populated.saved_returns, 1);
    await goto('/tax');
    const props = JSON.parse(await page.locator('[data-page]').getAttribute('data-page')).props;
    assert.equal(props.activeRegime.name, 'Synthetic saved metadata'); assert.equal(props.returns[0].amount_minor, 12345);
    await page.getByText('Saved parameters (display only):', { exact: true }).waitFor();
    await page.getByRole('columnheader', { name: 'Recorded amount', exact: true }).waitFor();
    await page.getByRole('columnheader', { name: 'Recorded status', exact: true }).waitFor();
    assert((await page.locator('main').innerText()).includes('not confirmation of tax-authority acceptance'));
    assert.equal(await page.locator('main img[src="x"]').count(), 0);
    assert.equal(await page.evaluate(() => window.__taxCopyXss), undefined);
    assert((await page.locator('pre').innerText()).includes('<img src=x onerror=window.__taxCopyXss=1>'));
    return { saved_metadata_only: true, saved_amount_minor: 12345, untrusted_parameters_plain_text: true };
  });
  await copyAndLayout('saved');
  await check('keyboard navigation label and unaffected reports route', async () => {
    await page.setViewportSize({ width: 1440, height: 1000 });
    const taxLink = page.getByRole('link', { name: 'Tax overview', exact: true }).first();
    await taxLink.focus(); assert(await taxLink.evaluate(el => el === document.activeElement));
    await page.getByRole('link', { name: 'Reports & Statements', exact: true }).first().click();
    await page.waitForURL('**/reports'); await page.locator('main').waitFor();
    await taxLink.click(); await page.waitForURL('**/tax'); await page.getByText('Saved metadata', { exact: true }).waitFor();
    await shot('keyboard-navigation');
    return { actual_inertia_navigation: true, keyboard_focus: true };
  });
  await check('no financial journal created and logout protects Tax page', async () => {
    const snapshot = fixture('snapshot'); assert.equal(snapshot.financial_journals_created, 0);
    await page.getByRole('button', { name: 'Open user menu', exact: true }).click();
    await page.getByRole('button', { name: 'Sign Out', exact: true }).click();
    await page.waitForURL('**/login'); await goto('/tax'); assert.equal(new URL(page.url()).pathname, '/login');
    return { financial_journals_created: 0, logout_access_denied: true };
  });
  assert.equal(pageErrors.length, 0); assert.equal(consoleErrors.length, 0);
} catch (error) {
  status = 'FAIL'; failure = safe(error.message); await shot('failure').catch(() => {});
} finally {
  if (prepared) { try { cleanup = fixture('cleanup'); } catch (error) { status = 'FAIL'; failure = safe(error.message); } }
  const end = await identity(); assert.deepEqual(end, initial, 'Source/build identity changed during browser acceptance');
  const result = { status, failure, ...initial, end_identity: end, browser: await browser.version(),
    script_sha256: sha(await readFile(fileURLToPath(import.meta.url))), environment: 'isolated Chrome / localhost Laravel / synthetic MySQL metadata / AI off',
    checks, screenshots, pageErrors, consoleErrors, requestFailures, cleanup,
    limitation: 'Targeted copy/state/navigation/browser acceptance; previous full browser suites were not replayed. Synthetic saved tax records are not calculated/filed returns.' };
  await writeFile(folder + 'browser-results.json', JSON.stringify(result, null, 2));
  await browser.close();
}
if (status !== 'PASS') throw new Error(failure || 'Browser acceptance failed');
