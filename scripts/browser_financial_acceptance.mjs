/**
 * Real financial acceptance against the isolated local candidate.
 * Uses a fresh Chrome context and the ignored synthetic fixture. Never production.
 * Runtime/UI assertions are supplemented by authenticated Inertia reads and one
 * exact same-UUID HTTP replay. No credentials, cookies or request headers exported.
 */
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { readFile, writeFile, mkdir } from 'node:fs/promises';
import { createHash, randomUUID } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
let playwright;
try { playwright = require('playwright'); }
catch { playwright = require('C:/Users/NTK/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'); }
const root = fileURLToPath(new URL('../', import.meta.url));
const origin = new URL(process.env.TSL_TEST_URL || 'http://127.0.0.1:8017');
if (!['127.0.0.1', 'localhost'].includes(origin.hostname)) throw new Error('Financial acceptance is restricted to localhost.');
const fixture = JSON.parse(await readFile(new URL('../storage/framework/testing/browser-fixture.json', import.meta.url), 'utf8'));
if (!fixture.username?.startsWith('synthetic-qa-') || !fixture.company_id) throw new Error('Only the generated synthetic fixture is allowed.');
const output = new URL(process.env.TSL_SETTINGS_ACCEPTANCE === '1' ? '../hands-off to ChatGPT/evidence/settings-pwa-integration-2026-10-21/financial-browser/' : process.env.TSL_PREVIEW_ACCEPTANCE === '1'
  ? '../hands-off to ChatGPT/evidence/preview-2026-10-21/financial-browser/'
  : '../hands-off to ChatGPT/evidence/post-integration/financial-browser/', import.meta.url);
await mkdir(output, { recursive: true });
const hash = bytes => createHash('sha256').update(bytes).digest('hex');
const tracked = execFileSync('git', ['ls-files', '-z', 'app', 'routes', 'resources', 'public', 'scripts', 'composer.lock', 'package-lock.json'], { cwd: root, encoding: 'utf8' }).split('\0').filter(Boolean).sort();
const sourceHashes = {};
for (const path of tracked) sourceHashes[path] = hash(await readFile(new URL('../' + path, import.meta.url)));
const sourceEvidence = {
  commit: execFileSync('git', ['rev-parse', 'HEAD'], { cwd: root, encoding: 'utf8' }).trim(),
  source_sha256: hash(JSON.stringify(sourceHashes)), source_hashes: sourceHashes,
  build_manifest_sha256: hash(await readFile(new URL('../public/build/manifest.json', import.meta.url))),
};
const run = 'SYN-FIN-' + Date.now();
const browser = await playwright.chromium.launch({ channel: 'chrome', headless: true, timeout: 60000 });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await context.newPage();
page.setDefaultTimeout(45000);
page.setDefaultNavigationTimeout(60000);
const checks = [], pageErrors = [], consoleErrors = [], httpFailures = [];
page.on('pageerror', error => pageErrors.push(error.message));
page.on('console', message => { if (message.type() === 'error') consoleErrors.push(message.text()); });
page.on('response', response => {
  if (response.status() >= 400) httpFailures.push({ path: new URL(response.url()).pathname, status: response.status() });
});
let version = null;
const screenshot = async name => {
  await page.evaluate(() => window.scrollTo(0, 0));
  return page.screenshot({ path: fileURLToPath(new URL(name + '.png', output)), fullPage: true });
};
async function flow(name, work) {
  try { const detail = await work(); checks.push({ flow: name, status: 'PASS', detail }); console.log('PASS ' + name); return detail; }
  catch (error) { await screenshot('failure-' + checks.length).catch(() => {}); checks.push({ flow: name, status: 'FAIL', error: error.message }); console.log('FAIL ' + name + ': ' + error.message); return null; }
}
async function props(path) {
  const response = await page.request.get(new URL(path, origin).href, { timeout: 60000, headers: { 'X-Inertia': 'true', 'X-Inertia-Version': version || '', Accept: 'text/html, application/xhtml+xml' } });
  assert.equal(response.status(), 200, 'Inertia read failed: ' + path);
  const data = await response.json();
  assert.equal(Number(data.props.company?.id), Number(fixture.company_id), 'Unexpected company context.');
  return data.props;
}
async function journals() {
  const first = (await props('/accounting')).journals;
  const rows = [...first.data];
  assert(first.last_page <= 30, 'Synthetic acceptance journal pagination exceeded its safety bound.');
  for (let p = 2; p <= first.last_page; p++) rows.push(...(await props('/accounting?page=' + p)).journals.data);
  return { total: first.total, rows };
}
async function document(id) { return (await props('/documents/view/' + id)).document; }
function balanced(entry, total) {
  assert(entry, 'Expected ledger entry.');
  const debit = entry.lines.reduce((sum, line) => sum + BigInt(line.debit_minor), BigInt(0));
  const credit = entry.lines.reduce((sum, line) => sum + BigInt(line.credit_minor), BigInt(0));
  assert.equal(debit, credit, 'Ledger entry is unbalanced.');
  if (total !== undefined) assert.equal(debit, BigInt(total));
}
async function jsonPost(path, data) {
  const csrf = await page.locator('meta[name=csrf-token]').getAttribute('content');
  return page.request.post(new URL(path, origin).href, { data, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'Idempotency-Key': randomUUID() }, maxRedirects: 0 });
}
async function createDocument(type, net, options = {}) {
  await page.goto(new URL('/documents/' + type + '/create', origin).href);
  await page.locator('#contact_id').selectOption(String(fixture.contact_id));
  await page.locator('#reference').fill(run + '-' + type + '-' + randomUUID().slice(0, 6));
  if (options.currency) {
    await page.locator('#currency').selectOption(options.currency);
    await page.locator('#exchange_rate').fill(options.rate);
  }
  const row = page.locator('tbody tr').first();
  await row.locator('input').nth(0).fill(run + ' synthetic ' + type);
  await row.locator('input').nth(2).fill(net);
  await row.locator('select').nth(0).selectOption(String(type === 'bill' ? fixture.expense_account_id : fixture.income_account_id));
  if (options.tax !== false) await row.locator('select').nth(1).selectOption(String(fixture.tax_code_id));
  await page.getByRole('button', { name: 'Save Draft', exact: true }).click();
  await page.waitForURL('**/documents/view/*');
  const id = Number(new URL(page.url()).pathname.split('/').at(-1));
  const draft = await document(id);
  assert.equal(draft.status, 'draft');
  assert(!(await journals()).rows.some(entry => entry.source_type === 'business_document' && Number(entry.source_id) === id));
  await page.getByRole('button', { name: 'Post to Ledger', exact: true }).click();
  const dialog = page.getByRole('dialog');
  await dialog.getByRole('button', { name: 'Post to Ledger', exact: true }).click();
  await page.getByText('Document posted.', { exact: true }).waitFor();
  const posted = await document(id);
  assert.equal(posted.status, 'posted');
  balanced((await journals()).rows.find(entry => entry.source_type === 'business_document' && Number(entry.source_id) === id), Math.round(Number(net) * 100 * (options.tax === false ? 1 : 1.075) * Number(options.rate || 1)));
  return posted;
}
async function settle(direction, amount, allocations) {
  await page.goto(new URL('/payments', origin).href);
  await page.locator('#direction').selectOption(direction);
  await page.locator('#contact_id').selectOption(String(fixture.contact_id));
  await page.locator('#amount').fill(amount);
  await page.locator('#cash_account_id').selectOption(String(fixture.cash_account_id));
  await page.locator('#reference').fill(run + '-settlement');
  for (const item of allocations) {
    await page.getByLabel('Amount settled on ' + item.document.number + ' in ' + item.document.currency, { exact: true }).fill(item.documentAmount);
    if (item.document.currency !== 'NGN') await page.getByLabel('Payment amount for ' + item.document.number + ' in NGN', { exact: true }).fill(item.paymentAmount);
  }
  await page.getByRole('button', { name: 'Review & Post Payment', exact: true }).click();
  await screenshot('payment-review-' + checks.length);
  await page.getByRole('dialog').getByRole('button', { name: 'Post Payment', exact: true }).click();
  await page.getByText('Payment posted.', { exact: true }).waitFor();
}
async function quick(type, amount, description, invalidDate = false) {
  await page.goto(new URL('/transactions', origin).href);
  await page.locator('#type').selectOption(type);
  await page.locator('#amount').fill(amount);
  await page.locator('#cash_account_id').selectOption(String(fixture.cash_account_id));
  await page.locator('#category_account_id').selectOption(String(type === 'income' ? fixture.income_account_id : fixture.expense_account_id));
  await page.locator('#tax_code_id').selectOption(String(fixture.tax_code_id));
  await page.locator('#description').fill(description);
  if (invalidDate) {
    // Admin acceptance intentionally creates historical years. Inspect the real
    // period catalogue rather than assuming a particular old date is invalid.
    const periods = (await props('/accounting')).periods;
    const candidates = Array.from({ length: 101 }, (_, index) => `${1800 + index}-01-01`);
    const missingPeriodDate = candidates.find(date => !periods.some(period => period.starts_on <= date && period.ends_on >= date));
    assert(missingPeriodDate, 'No uncovered synthetic validation date is available.');
    await page.locator('#transaction_date').fill(missingPeriodDate);
  }
  await page.getByRole('button', { name: 'Record & Post', exact: true }).click();
  const capture = page.waitForRequest(request => request.method() === 'POST' && new URL(request.url()).pathname === '/transactions');
  await page.getByRole('dialog').getByRole('button', { name: 'Confirm & Post Transaction', exact: true }).click();
  return capture;
}

try {
  await flow('Synthetic owner login in clean Chrome', async () => {
    await page.goto(new URL('/login', origin).href);
    await page.locator('#login').fill(fixture.username);
    await page.locator('#password').fill(fixture.password);
    await page.getByRole('button', { name: 'Sign In', exact: true }).click();
    await page.waitForURL('**/dashboard');
    version = await page.locator('#app').evaluate(element => JSON.parse(element.dataset.page).version);
    const current = await props('/dashboard');
    assert.equal(Number(current.company.id), Number(fixture.company_id));
    await screenshot('authenticated-dashboard');
    return { company_id: fixture.company_id };
  });
  if (!version) throw new Error('Login did not establish a verified application context.');

  await flow('Financial form default uses company calendar at the UTC midnight boundary', async () => {
    const actualNow = new Date();
    await page.clock.setFixedTime(new Date('2026-10-20T23:30:00Z'));
    try {
      await page.goto(new URL('/transactions', origin).href);
      assert.equal((await props('/transactions')).company.timezone, 'Africa/Lagos');
      assert.equal(await page.locator('#transaction_date').inputValue(), '2026-10-21');
    } finally { await page.clock.setFixedTime(actualNow); }
    return { instant: '2026-10-20T23:30:00Z', company_timezone: 'Africa/Lagos', default_date: '2026-10-21', scope: 'real UI; no financial mutation during the clock probe' };
  });

  await flow('Income VAT confirmation, exact same-UUID retry and no duplicate journal', async () => {
    const before = await journals();
    const captured = await quick('income', '100.00', run + '-income');
    await page.getByText('Transaction recorded and posted.', { exact: true }).waitFor();
    const after = await journals(); assert.equal(after.total, before.total + 1);
    const entry = after.rows.find(row => row.description.includes('Quick income') && !before.rows.some(old => old.id === row.id));
    balanced(entry, 10750);
    const payload = captured.postDataJSON();
    const headers = captured.headers();
    assert.match(headers['idempotency-key'], /^[0-9a-f-]{36}$/i);
    const replay = await page.request.post(new URL('/transactions', origin).href, { data: payload,
      headers: { 'X-XSRF-TOKEN': headers['x-xsrf-token'] || '', 'X-CSRF-TOKEN': headers['x-csrf-token'] || '', 'Idempotency-Key': headers['idempotency-key'], Accept: 'text/html, application/xhtml+xml' }, maxRedirects: 0 });
    assert([302, 303].includes(replay.status()));
    assert.equal(replay.headers()['x-idempotent-replay'], 'true');
    assert.equal((await journals()).total, after.total);
    await screenshot('income-vat');
    return { journal_id: entry.id, debit_minor: 10750, credit_minor: 10750, replay: true };
  });
  await flow('Expense VAT form with explicit posting confirmation', async () => {
    const before = await journals();
    await quick('expense', '20.00', run + '-expense');
    await page.getByText('Transaction recorded and posted.', { exact: true }).waitFor();
    const after = await journals(); assert.equal(after.total, before.total + 1);
    const entry = after.rows.find(row => !before.rows.some(old => old.id === row.id));
    balanced(entry, 2150); await screenshot('expense-vat');
    return { journal_id: entry.id, debit_minor: 2150, credit_minor: 2150 };
  });
  await flow('Accounting validation stays visible and commits nothing', async () => {
    const before = await journals();
    await quick('income', '1.00', run + '-invalid-period', true);
    await page.getByRole('alert').filter({ hasText: /open fiscal year|posting|period/i }).first().waitFor();
    assert.equal((await journals()).total, before.total);
    assert.equal(await page.getByRole('dialog').count(), 1);
    await screenshot('validation-error-retained');
    return { journal_delta: 0, confirmation_retained: true };
  });
  const invoice1 = await flow('Invoice VAT draft creation and explicit ledger posting', () => createDocument('invoice', '100.00'));
  const invoice2 = await flow('Second invoice VAT draft creation and posting', () => createDocument('invoice', '100.00'));
  const bill = await flow('Supplier bill VAT draft creation and explicit posting', () => createDocument('bill', '50.00'));
  if (invoice1) await flow('Source credit copies original account and VAT line', async () => {
    await page.goto(new URL('/documents/sales_credit/create?source_document_id=' + invoice1.id, origin).href);
    await page.getByRole('button', { name: 'Copy Source Line', exact: true }).first().click();
    const row = page.locator('tbody tr').filter({ has: page.locator('input') }).last();
    await row.locator('input[type=number]').nth(1).fill('20.00');
    assert.equal(await row.locator('select').first().inputValue(), String(fixture.income_account_id));
    assert.equal(await row.locator('select').nth(1).inputValue(), String(fixture.tax_code_id));
    await page.getByRole('button', { name: 'Save Draft', exact: true }).click();
    await page.waitForURL('**/documents/view/*');
    const id = Number(new URL(page.url()).pathname.split('/').at(-1));
    await page.getByRole('button', { name: 'Post to Ledger', exact: true }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Post to Ledger', exact: true }).click();
    await page.getByText('Document posted.', { exact: true }).waitFor();
    const source = await document(invoice1.id); assert.equal(Number(source.balance_minor), 8600);
    const credit = await document(id); assert.equal(Number(credit.tax_minor), 150);
    await screenshot('source-credit-posted');
    return { credit_id: id, original_document_id: invoice1.id, remaining_minor: 8600, reversed_vat_minor: 150 };
  });
  if (invoice1 && invoice2) {
    await flow('Two-document partial receipt allocations', async () => {
      await settle('receipt', '50.00', [{ document: invoice1, documentAmount: '20.00' }, { document: invoice2, documentAmount: '30.00' }]);
      assert.equal(Number((await document(invoice1.id)).balance_minor), 6600);
      assert.equal(Number((await document(invoice2.id)).balance_minor), 7750);
      await screenshot('partial-two-document-receipt');
      return { remaining_minor: [6600, 7750] };
    });
    await flow('Two-document final receipt allocations exhaust balances', async () => {
      await settle('receipt', '143.50', [{ document: invoice1, documentAmount: '66.00' }, { document: invoice2, documentAmount: '77.50' }]);
      for (const item of [invoice1, invoice2]) { const final = await document(item.id); assert.equal(final.status, 'paid'); assert.equal(Number(final.balance_minor), 0); }
      await screenshot('complete-two-document-receipt'); return { remaining_minor: [0, 0] };
    });
  }
  if (bill) await flow('Supplier bill settlement through payment direction', async () => {
    await settle('payment', '53.75', [{ document: bill, documentAmount: '53.75' }]);
    assert.equal((await document(bill.id)).status, 'paid');
    return { bill_id: bill.id, remaining_minor: 0 };
  });
  const foreign = await flow('Foreign invoice preserves original functional-currency rate', () => createDocument('invoice', '10.00', { currency: 'USD', rate: '1500', tax: false }));
  if (foreign) await flow('Cross-currency receipt uses distinct document and payment allocations', async () => {
    await settle('receipt', '15000.00', [{ document: foreign, documentAmount: '10.00', paymentAmount: '15000.00' }]);
    const final = await document(foreign.id); assert.equal(final.status, 'paid');
    const payments = (await props('/payments')).payments.data;
    const payment = payments.find(row => row.allocations.some(allocation => Number(allocation.business_document_id) === foreign.id));
    assert(payment);
    const allocation = payment.allocations.find(row => Number(row.business_document_id) === foreign.id);
    assert.equal(Number(allocation.document_amount_minor), 1000); assert.equal(Number(allocation.payment_amount_minor), 1500000);
    assert.equal(Number(allocation.fx_gain_loss_minor), 0);
    balanced((await journals()).rows.find(row => row.source_type === 'payment' && Number(row.source_id) === payment.id), 1500000);
    await screenshot('fx-dual-allocation'); return { payment_id: payment.id, document_amount_minor: 1000, payment_amount_minor: 1500000, fx_minor: 0 };
  });
  await flow('Manual journal reversal preserves original lines and rejects repeat', async () => {
    await page.goto(new URL('/accounting', origin).href);
    const accounts = (await props('/accounting')).accounts;
    const capital = accounts.find(account => account.code === '3000'); assert(capital);
    await page.getByRole('button', { name: 'New Journal Entry', exact: true }).first().click();
    let dialog = page.getByRole('dialog');
    await dialog.locator('#journal_desc').fill(run + '-capital');
    const rows = dialog.locator('tbody tr');
    await rows.nth(0).locator('select').selectOption(String(fixture.cash_account_id));
    await rows.nth(0).locator('input[type=number]').nth(0).fill('12.34');
    await rows.nth(1).locator('select').selectOption(String(capital.id));
    await rows.nth(1).locator('input[type=number]').nth(1).fill('12.34');
    await dialog.getByRole('button', { name: 'Post Balanced Journal', exact: true }).click();
    await page.getByText('Journal posted.', { exact: true }).waitFor();
    const original = (await journals()).rows.find(row => row.description === run + '-capital'); assert(original); balanced(original, 1234);
    const originalLines = original.lines.map(line => [line.account_id, line.debit_minor, line.credit_minor]);
    let targetPage = 1;
    for (;;) { const list = (await props('/accounting?page=' + targetPage)).journals; if (list.data.some(row => row.id === original.id)) break; assert(targetPage < list.last_page); targetPage++; }
    await page.goto(new URL('/accounting?page=' + targetPage, origin).href);
    await page.getByRole('button', { name: /^Journal Entries/ }).click();
    const journalRow = page.getByRole('row').filter({ hasText: run + '-capital' }).first();
    await journalRow.getByRole('button', { name: 'Reverse', exact: true }).click();
    dialog = page.getByRole('dialog');
    await dialog.locator('#reason').fill('Synthetic independent acceptance correction');
    await dialog.getByRole('button', { name: 'Post Reversing Journal', exact: true }).click();
    await page.getByText('Reversal journal posted.', { exact: true }).waitFor();
    const after = await journals();
    const unchanged = after.rows.find(row => row.id === original.id);
    assert.deepEqual(unchanged.lines.map(line => [line.account_id, line.debit_minor, line.credit_minor]), originalLines);
    assert.equal(unchanged.status, 'posted');
    const reversed = after.rows.find(row => Number(row.reverses_entry_id) === original.id); balanced(reversed, 1234);
    for (const line of original.lines) {
      assert(reversed.lines.some(reverse => Number(reverse.account_id) === Number(line.account_id) && Number(reverse.debit_minor) === Number(line.credit_minor) && Number(reverse.credit_minor) === Number(line.debit_minor)));
    }
    const repeat = await jsonPost('/accounting/journals/' + original.id + '/reverse', { date: original.entry_date.slice(0, 10), reason: 'Synthetic duplicate correction rejected' });
    assert.equal(repeat.status(), 422); assert.equal((await journals()).total, after.total);
    await screenshot('journal-reversal-preserved');
    return { original_id: original.id, reversal_id: reversed.id, original_lines_unchanged: true, repeat_status: repeat.status() };
  });
} catch (error) {
  checks.push({ flow: 'Financial acceptance prerequisites', status: 'FAIL', error: error.message });
} finally {
  const finalSourceHashes = {};
  for (const path of tracked) finalSourceHashes[path] = hash(await readFile(new URL('../' + path, import.meta.url)));
  const sourceStable = hash(JSON.stringify(finalSourceHashes)) === sourceEvidence.source_sha256;
  checks.push({ flow: 'Source remained unchanged during financial browser acceptance', status: sourceStable ? 'PASS' : 'FAIL' });
  const result = { environment: 'Clean isolated Chrome; real local Laravel/MySQL synthetic company only', started_run: run,
    ...sourceEvidence, checked_at: new Date().toISOString(), source_stable: sourceStable, checks,
    page_errors: pageErrors, console_errors: consoleErrors, http_failures: httpFailures,
    notice: 'HTTP replay and Inertia ledger reads supplement actual browser forms. No production or authentic FY2023 workbook acceptance is claimed.' };
  await writeFile(new URL('results.json', output), JSON.stringify(result, null, 2));
  await browser.close();
  console.log(JSON.stringify({ passed: checks.filter(check => check.status === 'PASS').length, failed: checks.filter(check => check.status === 'FAIL').length, page_errors: pageErrors.length }));
  if (checks.some(check => check.status === 'FAIL') || pageErrors.length) process.exitCode = 1;
}
