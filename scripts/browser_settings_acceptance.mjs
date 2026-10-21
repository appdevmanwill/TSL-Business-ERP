/** Real local Settings/PWA and V01–V08 regression acceptance; synthetic fixture only. */
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {readFile, writeFile, mkdir} from 'node:fs/promises';
import {execFileSync} from 'node:child_process';
import {createHash, randomUUID} from 'node:crypto';
import {fileURLToPath} from 'node:url';

if (process.env.TSL_SETTINGS_ACCEPTANCE_READY !== '1') throw new Error('Integrator must confirm canonical source/build is ready.');
const root = fileURLToPath(new URL('../', import.meta.url));
const origin = 'http://127.0.0.1:8017';
const fixture = JSON.parse(await readFile(root + 'storage/framework/testing/browser-fixture.json', 'utf8'));
const limited = JSON.parse(await readFile(root + 'storage/framework/testing/preview-acceptance.json', 'utf8'));
assert(fixture.username?.startsWith('synthetic-qa-') && fixture.company_id && fixture.privacy_second_company_id);
const secrets = [fixture.password, fixture.privacy_other_password, limited.limited_password].filter(Boolean);
const sanitize = value => secrets.reduce((text, secret) => text.replaceAll(secret, '[redacted]'), String(value));
const hash = value => createHash('sha256').update(value).digest('hex');
const attempt = new Date().toISOString().replaceAll(/[:.]/g, '-');
const output = new URL(`../hands-off to ChatGPT/evidence/settings-pwa-integration-2026-10-21/settings-browser/${attempt}/`, import.meta.url);
await mkdir(output, {recursive:true});
const identity = async () => ({commit:execFileSync('git', ['rev-parse','HEAD'], {cwd:root,encoding:'utf8'}).trim(),
  build_manifest_sha256:hash(await readFile(root + 'public/build/manifest.json')),
  script_sha256:hash(await readFile(fileURLToPath(import.meta.url)))});
const start = await identity();
const require = createRequire(import.meta.url);
const {chromium} = require('C:/Users/NTK/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const browser = await chromium.launch({channel:'chrome',headless:true});
const context = await browser.newContext({viewport:{width:1440,height:1000},serviceWorkers:'allow'});
const page = await context.newPage();
page.setDefaultTimeout(30000); page.setDefaultNavigationTimeout(60000);
const checks = [], screenshots = [], pageErrors = [], consoleErrors = [], unexpectedNetwork = [];
let secondary, limitedContext, baseline, profileBaseline, restoredFixture = false, restoreError = null, currentFlow = 'startup', status = 'PASS', failure = null;
context.on('request', request => { if (new URL(request.url()).origin !== origin) unexpectedNetwork.push(new URL(request.url()).origin); });
page.on('pageerror', error => pageErrors.push({flow:currentFlow,message:sanitize(error.message)}));
page.on('console', message => { if (message.type() === 'error') consoleErrors.push({flow:currentFlow,message:sanitize(message.text())}); });

async function go(path, target = page) {
  const response = await target.goto(origin + path, {waitUntil:'domcontentloaded'});
  assert.equal(response.status(),200, 'GET ' + path);
  if (new URL(target.url()).pathname !== '/login') await target.locator('.tsl-shell main').waitFor();
  return target.locator('#app').evaluate(el => JSON.parse(el.dataset.page));
}
async function action(work, target = page) {
  const token = randomUUID();
  await target.evaluate(token => {
    window.__settingsQaFinish = null;
    document.addEventListener('inertia:finish', () => { window.__settingsQaFinish = token; }, {once:true});
  }, token);
  await work();
  await target.waitForFunction(token => window.__settingsQaFinish === token, token);
}
async function login(username, password, target = page) {
  await go('/login', target);
  await target.locator('#login').fill(username); await target.locator('#password').fill(password);
  await action(() => target.getByRole('button',{name:'Sign In',exact:true}).click(), target);
  await target.locator('.tsl-shell main').waitFor();
}
async function props(path, target = page) {
  const version = await target.locator('#app').evaluate(el => JSON.parse(el.dataset.page).version);
  const response = await target.request.get(origin + path, {headers:{'X-Inertia':'true','X-Inertia-Version':version,Accept:'text/html, application/xhtml+xml'}});
  assert.equal(response.status(),200,'Inertia ' + path);
  return (await response.json()).props;
}
async function jsonPut(path, data) {
  const token = await page.locator('meta[name="csrf-token"]').getAttribute('content');
  const response = await page.request.put(origin + path, { data, maxRedirects: 0,
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token } });
  return {status:response.status(),body:await response.json().catch(() => ({}))};
}
async function tab(name) { await page.getByRole('button',{name,exact:true}).click(); }
async function settingsTab(name) { await go('/admin/settings'); await tab(name); }
async function shot(name) {
  const path = fileURLToPath(new URL(name + '.png', output));
  await page.screenshot({path,fullPage:true,mask:[page.locator('input[type="password"]')],maskColor:'#cbd5e1'});
  screenshots.push({path:name + '.png',sha256:hash(await readFile(path))});
}
async function flow(name, work) {
  currentFlow = name;
  console.log('START ' + name);
  try { const detail = await work(); checks.push({flow:name,status:'PASS',detail}); console.log('PASS ' + name); }
  catch (error) {
    await shot('failure-' + checks.length).catch(() => {});
    checks.push({flow:name,status:'FAIL',error:sanitize(error.message)});
    console.log('FAIL ' + name + ': ' + sanitize(error.message));
    status = 'FAIL'; failure ||= sanitize(error.message);
    if (!baseline || !profileBaseline) throw error;
  }
}
async function expectNoPageOverflow() { assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1),'Page overflow'); }
async function assertExplainAccepted(accepted, target = page) {
  const responsePromise = target.waitForResponse(r => new URL(r.url()).pathname === '/reports/explain');
  await target.locator('.stat-card-explain-btn').first().click();
  const response = await responsePromise; const request = new URL(response.url());
  assert.equal(request.searchParams.get('from'),accepted.from); assert.equal(request.searchParams.get('to'),accepted.to);
  const data = await response.json(); assert.equal(data.total_minor,accepted.income.revenue);
  await target.getByRole('dialog').getByText('Posted ledger line provenance. AI was not used for this balance.',{exact:true}).waitFor();
  await target.keyboard.press('Escape');
  return {from:request.searchParams.get('from'),to:request.searchParams.get('to'),total_minor:data.total_minor};
}
async function checkAcceptedCaptions(from, to) {
  const text = await page.locator('.card-header p').allTextContents();
  assert(text.includes(`Period: ${from} to ${to}`)); assert(text.includes(`As at ${to}`));
  for (const link of await page.locator('a[href^="/reports/management."]').all()) {
    const href = new URL(await link.getAttribute('href'),origin);
    assert.equal(href.searchParams.get('from'),from); assert.equal(href.searchParams.get('to'),to);
  }
}
async function switchCompany(id) { await action(() => page.locator('.tsl-company-select').selectOption(String(id))); }
async function restoreFixture() {
  if (!baseline || !profileBaseline || restoredFixture) return;
  await context.setOffline(false);
  await go('/dashboard');
  if (await page.locator('.tsl-company-select').inputValue() !== String(fixture.company_id)) await switchCompany(fixture.company_id);
  await go('/admin/settings');
  const restoreGroups = [
    ['general',{default_theme:baseline.settings.default_theme || 'system'}],
    ['localization',{locale:baseline.settings.locale || 'en-NG',timezone:baseline.company.timezone || 'Africa/Lagos'}],
    ['pwa',{pwa_name:baseline.settings.pwa_name || 'TSL Business'}],
    ['mail',{smtp_host:baseline.settings.smtp_host || '',smtp_port:baseline.settings.smtp_port || 587,smtp_username:baseline.settings.smtp_username || '',smtp_password:'',
      from_email:baseline.settings.from_email || 'synthetic-settings@example.test',from_name:baseline.settings.from_name || baseline.company.name}],
  ];
  for (const [group,settings] of restoreGroups) assert.equal((await jsonPut('/admin/settings',{group,settings})).status,302,'Restore ' + group);
  assert.equal((await jsonPut('/profile',{name:profileBaseline.name,username:profileBaseline.username,email:profileBaseline.email,
    display_name:profileBaseline.display_name,phone:profileBaseline.phone,job_title:profileBaseline.job_title,
    theme:profileBaseline.preferences?.theme || 'system',experience_mode:profileBaseline.preferences?.experience_mode || 'professional'})).status,302);
  const restored = (await go('/admin/settings')).props;
  assert.equal(restored.company.timezone,baseline.company.timezone); assert.equal(restored.settings.smtp_password_configured,baseline.settings.smtp_password_configured);
  restoredFixture = true;
}

try {
  await flow('synthetic fixture login and real server baseline', async () => {
    await login(fixture.username,fixture.password);
    await go('/dashboard'); if (await page.locator('.tsl-company-select').inputValue() !== String(fixture.company_id)) await switchCompany(fixture.company_id);
    const initial = await go('/admin/settings'); baseline = initial.props;
    assert.equal(baseline.company.id,fixture.company_id); assert.equal(baseline.aiPolicy.server_mode,'off');
    assert.equal(baseline.aiPolicy.effective_mode,'off'); assert.equal(baseline.aiPolicy.paid_fallback_enabled,false);
    assert.equal(baseline.mailStatus.transport,'log'); assert.equal(baseline.mailStatus.deliveryVerified,false);
    assert.equal(baseline.settings.smtp_password,undefined);
    profileBaseline = (await props('/profile')).auth.user;
    return {company_id:fixture.company_id,ai_mode:'off',mail_transport:'log',secret_not_in_props:true};
  });
  await flow('Settings company appearance saved and reloaded', async () => {
    await tab('Appearance & Accessibility');
    const theme = baseline.settings.default_theme === 'dark' ? 'light' : 'dark';
    await page.locator('#default_theme').selectOption(theme);
    await action(() => page.getByRole('button',{name:'Save Appearance Settings',exact:true}).click());
    const reloaded = (await go('/admin/settings')).props;
    assert.equal(reloaded.settings.default_theme,theme); assert.equal(reloaded.company.default_theme,theme);
    return {saved_company_theme:theme,server_reload:true};
  });
  await flow('regional preferences persist and affect money and activity display', async () => {
    await tab('Region & Localization');
    await page.locator('#company_locale').selectOption('en-US'); await page.locator('#company_timezone').selectOption('UTC');
    await action(() => page.getByRole('button',{name:'Save Regional Preferences',exact:true}).click());
    const reloaded = (await go('/admin/settings')).props;
    assert.equal(reloaded.settings.locale,'en-US'); assert.equal(reloaded.company.locale,'en-US');
    assert.equal(reloaded.settings.timezone,'UTC'); assert.equal(reloaded.company.timezone,'UTC');
    assert.equal(reloaded.company.today,new Date().toISOString().slice(0,10));
    await go('/reports'); assert.match(await page.locator('.stat-card-value .money').first().innerText(),/NGN/);
    const profile = (await go('/profile')).props; const current = profile.sessions.find(session => session.is_current);
    assert(current);
    const expected = new Date(current.last_activity * 1000).toLocaleString('en-US',{timeZone:'UTC'});
    assert((await page.locator('.session-table-desktop').innerText()).includes(expected));
    return {locale:'en-US',timezone:'UTC',money_currency_label_observed:true,activity_timestamp_matches_locale_timezone:true};
  });
  await flow('personal light dark and system preferences persist', async () => {
    for (const theme of ['dark','light','system']) {
      await go('/profile'); await page.getByLabel(/^Interface Theme/).selectOption(theme);
      await action(() => page.getByRole('button',{name:'Update Profile',exact:true}).click());
      const updated = (await go('/profile')).props; assert.equal(updated.auth.user.preferences.theme,theme);
      await page.emulateMedia({colorScheme:'dark'});
      await page.waitForFunction(expected => document.documentElement.dataset.theme === expected,theme === 'light' ? 'light' : 'dark');
      if (theme === 'system') { await page.emulateMedia({colorScheme:'light'}); await page.waitForFunction(() => document.documentElement.dataset.theme === 'light'); }
    }
    return {saved:['light','dark','system'],system_media_change:true};
  });
  await flow('private manifest label persists and switches with company context', async () => {
    await settingsTab('Installable App / PWA'); const label = 'TSL Synthetic Settings Review';
    await page.locator('#pwa_name').fill(label); await action(() => page.getByRole('button',{name:'Save App Label',exact:true}).click());
    await go('/admin/settings');
    const manifestResponse = await page.request.get(origin + '/pwa/manifest.json'); assert.equal(manifestResponse.status(),200);
    assert.match(manifestResponse.headers()['cache-control'],/private/);
    assert.match(manifestResponse.headers()['cache-control'],/no-store/);
    const manifest = await manifestResponse.json(); assert.equal(manifest.name,label);
    assert.equal(manifest.start_url,'/dashboard'); assert.equal(manifest.id,'/');
    for (const size of [192,512]) for (const purpose of ['any','maskable']) {
      const icon = manifest.icons.find(icon => icon.sizes === `${size}x${size}` && icon.purpose === purpose); assert(icon);
      const response = await page.request.get(origin + icon.src); assert.equal(response.status(),200); assert.match(response.headers()['content-type'],/image\/png/);
      const png = await response.body(); assert.equal(png.readUInt32BE(16),size); assert.equal(png.readUInt32BE(20),size);
    }
    const previousLogo = baseline.company.logo_url;
    await switchCompany(fixture.privacy_second_company_id); await go('/dashboard');
    const secondManifest = await (await page.request.get(origin + '/pwa/manifest.json')).json(); assert.notEqual(secondManifest.name,label);
    const denied = await page.request.get(origin + '/companies/' + fixture.company_id + '/logo'); assert.equal(denied.status(),404);
    await switchCompany(fixture.company_id); await go('/admin/settings');
    assert.equal((await (await page.request.get(origin + '/pwa/manifest.json')).json()).name,label);
    if (previousLogo) assert.equal((await page.request.get(origin + previousLogo)).status(),200);
    return {manifest_label_applied:true,private_no_store:true,all_four_png_dimensions:true,tenant_switch_separated:true};
  });
  await flow('blank SMTP password remains private and saved configuration sends no mail', async () => {
    await tab('Email Delivery (SMTP)');
    assert.equal(await page.locator('#smtp_password').inputValue(),'');
    await page.locator('#smtp_host').fill('smtp.synthetic.invalid'); await page.locator('#smtp_port').fill('587');
    await page.locator('#smtp_username').fill('synthetic-settings');
    await page.locator('#from_email').fill('synthetic-settings@example.test'); await page.locator('#from_name').fill('Synthetic Settings Review');
    await action(() => page.getByRole('button',{name:'Save SMTP Settings',exact:true}).click());
    const updated = (await go('/admin/settings')).props;
    assert.equal(updated.settings.smtp_host,'smtp.synthetic.invalid');
    assert.equal(updated.settings.smtp_password_configured,baseline.settings.smtp_password_configured);
    assert.equal(updated.settings.smtp_password,undefined); assert.equal(updated.mailStatus.transport,'log');
    assert.equal(updated.mailStatus.testAvailable,false); assert.equal(updated.mailStatus.deliveryVerified,false);
    await tab('Email Delivery (SMTP)'); assert.equal(await page.locator('#smtp_password').inputValue(),'');
    assert.match(await page.locator('main').innerText(),/Saving does not send a message/);
    assert.equal(await page.getByRole('button',{name:/Send.*[Ee]mail|Test.*[Ee]mail/}).count(),0);
    return {blank_secret_preserved:true,password_not_returned:true,transport:'log',no_send_action:true};
  });
  await flow('AI Off ceiling rejects enabling modes without provider calls', async () => {
    await tab('AI & Data Governance');
    assert.deepEqual(await page.locator('#ai_mode option').evaluateAll(options => options.map(option => option.value)),['off']);
    assert.equal(await page.locator('#ai_chat_enabled').isDisabled(),true);
    await action(() => page.getByRole('button',{name:'Save AI Policy',exact:true}).click());
    await go('/admin/settings');
    const rejected = await jsonPut('/admin/settings/ai',{ai_mode:'chat',ai_chat_enabled:true}); assert.equal(rejected.status,422);
    const updated = await props('/admin/settings'); assert.equal(updated.aiPolicy.effective_mode,'off');
    assert.equal(updated.aiPolicy.paid_fallback_enabled,false); assert.equal(updated.aiPolicy.activity_count,baseline.aiPolicy.activity_count);
    await go('/ai'); assert.equal(await page.locator('main').getByRole('textbox').count(),0); assert.match(await page.locator('main').innerText(),/cannot create, edit, or post financial records/);
    return {only_mode:'off',tampered_mode_status:422,activity_unchanged:true,paid_fallback:false};
  });
  await flow('V01 unapplied and rejected report filters retain accepted captions and provenance', async () => {
    const accepted = (await go('/reports')).props;
    await page.getByLabel('Report to date',{exact:true}).fill(accepted.from);
    await checkAcceptedCaptions(accepted.from,accepted.to); assert.match(await page.getByRole('status').innerText(),/not applied yet/);
    const explanation = await assertExplainAccepted(accepted);
    await page.getByLabel('Report from date',{exact:true}).fill('2026-12-31'); await page.getByLabel('Report to date',{exact:true}).fill('2026-01-01');
    await action(() => page.getByRole('button',{name:'Update Period',exact:true}).click());
    await page.locator('.error-summary').first().waitFor(); await checkAcceptedCaptions(accepted.from,accepted.to);
    await shot('V01-rejected-report-filter');
    return {unsubmitted_labels_accepted:true,invalid_range_rejected:true,unchanged_explanation:explanation};
  });
  await flow('V01 successful report period matches statements explanations and three exports', async () => {
    await page.getByLabel('Report from date',{exact:true}).fill('2026-01-01'); await page.getByLabel('Report to date',{exact:true}).fill('2026-01-01');
    const responsePromise = page.waitForResponse(r => new URL(r.url()).pathname === '/reports' && r.request().headers()['x-inertia'] === 'true' && r.status() === 200);
    await action(() => page.getByRole('button',{name:'Update Period',exact:true}).click());
    const accepted = (await (await responsePromise).json()).props; assert.equal(accepted.from,'2026-01-01'); assert.equal(accepted.to,'2026-01-01');
    await checkAcceptedCaptions(accepted.from,accepted.to); await assertExplainAccepted(accepted);
    for (const name of ['Statement of Comprehensive Income','Statement of Financial Position','Statement of Cash Flows','Trial Balance']) {
      await tab(name); const captions = await page.locator('.card-header p').allTextContents(); assert(captions.some(text => text.includes(accepted.to)));
    }
    const exports = [];
    for (const extension of ['pdf','xlsx','csv']) {
      const response = await page.request.get(`${origin}/reports/management.${extension}?from=${accepted.from}&to=${accepted.to}`);
      assert.equal(response.status(),200); assert.match(response.headers()['cache-control'],/no-store/);
      const bytes = await response.body(); assert(bytes.length > 50);
      if (extension === 'pdf') assert.equal(bytes.subarray(0,4).toString(),'%PDF');
      if (extension === 'xlsx') assert.equal(bytes.subarray(0,2).toString(),'PK');
      exports.push({extension,status:response.status(),bytes:bytes.length,sha256:hash(bytes)});
    }
    await tab('Management Report Pack'); await shot('V01-successful-report-filter');
    return {from:accepted.from,to:accepted.to,all_statements_accepted:true,exports};
  });
  await flow('V01 Dashboard edited filters cannot change explanation scope', async () => {
    const accepted = (await go('/dashboard')).props;
    await page.getByLabel('Filter to date',{exact:true}).fill(accepted.from);
    const evidence = await assertExplainAccepted(accepted);
    assert.match(await page.getByRole('status').innerText(),new RegExp('Applied reporting period: ' + accepted.from + ' to ' + accepted.to));
    return evidence;
  });
  await flow('V03 two real browser contexts identify only their actual current session', async () => {
    secondary = await browser.newContext({viewport:{width:1440,height:1000},userAgent:'TSL Synthetic Settings Secondary Browser'});
    const other = await secondary.newPage(); await login(fixture.username,fixture.password,other); await go('/dashboard',other);
    const first = (await go('/profile')).props;
    assert.equal(first.sessions.filter(session => session.is_current).length,1);
    const secondSession = first.sessions.find(session => session.user_agent === 'TSL Synthetic Settings Secondary Browser'); assert(secondSession); assert.equal(secondSession.is_current,false);
    for (const session of first.sessions) assert.deepEqual(Object.keys(session).sort(),['ip_address','is_current','last_activity','user_agent']);
    const second = (await go('/profile',other)).props;
    assert.equal(second.sessions.filter(session => session.is_current).length,1);
    assert.equal(second.sessions.find(session => session.is_current).user_agent,'TSL Synthetic Settings Secondary Browser');
    await shot('V03-correct-current-session');
    return {two_authenticated_contexts:true,correct_current_boolean:true,no_session_identifier_exposed:true};
  });
  await flow('PWA actual diagnostics update check and constrained cache cleanup', async () => {
    await go('/dashboard'); await page.evaluate(async () => {
      await Promise.race([navigator.serviceWorker.ready,new Promise((_,reject) => setTimeout(() => reject(new Error('Worker did not become ready')),20000))]);
    });
    await page.reload(); await page.waitForFunction(() => Boolean(navigator.serviceWorker.controller));
    await settingsTab('Installable App / PWA');
    await page.getByText(/Available: TSL Synthetic Settings Review/).waitFor();
    await page.getByText(/Active \(Cache: tsl-business-public-v\d+\)/).waitFor();
    const current = await page.evaluate(async () => {
      const keys = await caches.keys(); const current = keys.find(key => /^tsl-business-public-v\d+$/.test(key));
      await caches.open('tsl-business-public-v0'); const sentinel = await caches.open('synthetic-settings-unrelated');
      await sentinel.put('/synthetic-sentinel',new Response('synthetic sentinel'));
      localStorage.setItem('synthetic-settings-sentinel','retained'); sessionStorage.setItem('synthetic-settings-sentinel','retained');
      return current;
    }); assert(current);
    await page.getByRole('button',{name:'Clean Public Asset Cache',exact:true}).click();
    await page.getByText(/Removed 1 superseded public cache/).waitFor();
    const retained = await page.evaluate(async () => ({keys:await caches.keys(),local:localStorage.getItem('synthetic-settings-sentinel'),session:sessionStorage.getItem('synthetic-settings-sentinel')}));
    assert(retained.keys.includes(current)); assert(retained.keys.includes('synthetic-settings-unrelated')); assert(!retained.keys.includes('tsl-business-public-v0'));
    assert.equal(retained.local,'retained'); assert.equal(retained.session,'retained');
    await page.getByRole('button',{name:'Check for Updates',exact:true}).click();
    await page.getByText(/Update check completed|A new build is ready/).waitFor();
    const protocol = await context.newCDPSession(page);
    await protocol.send('Page.enable');
    const installability = await protocol.send('Page.getInstallabilityErrors');
    await protocol.detach();
    assert.deepEqual(installability.installabilityErrors.filter(error => error.errorId !== 'in-incognito'),[], 'Chromium manifest/worker installability defects');
    await shot('pwa-real-diagnostics');
    return {worker_cache:current,manifest_fetched:true,update_check_executed:true,unrelated_storage_retained:true,installability_context:installability.installabilityErrors,
      native_installation:'Browser eligibility observed; installation and physical-device acceptance not forced or claimed.'};
  });
  await flow('final responsive screenshots and V02 V04 V05 V06 V07 V08 browser checks', async () => {
    const outcomes = [];
    for (const width of [1440,768,390]) {
      await page.setViewportSize({width,height:1000});
      await go('/admin/settings');
      for (const [index,name] of ['Company Profile & Branding','Appearance & Accessibility','Region & Localization','Installable App / PWA',
        'Email Delivery (SMTP)','AI & Data Governance','Team & User Roles','Account & Security','Integrations & Data Safety'].entries()) {
        await tab(name); await expectNoPageOverflow();
        if (name === 'Installable App / PWA') await page.getByText(/Available: TSL Synthetic Settings Review/).waitFor();
        await shot(`settings-${index + 1}-${width}`);
        if (name === 'Team & User Roles') assert.equal(await page.getByRole('link',{name:'Open User Management',exact:true}).getAttribute('href'),'/admin/users');
      }
      await go('/profile'); await expectNoPageOverflow();
      assert.equal(await page.getByText('Current Session',{exact:true}).evaluateAll(elements => elements.filter(el => el.getClientRects().length > 0).length),1);
      await shot('profile-' + width);
      await go('/dashboard'); await expectNoPageOverflow();
      const explain = await page.locator('.stat-card-explain-btn').evaluateAll(buttons => buttons.map(button => ({height:button.getBoundingClientRect().height,width:button.getBoundingClientRect().width,name:button.getAttribute('aria-label')})));
      assert(explain.length > 0 && explain.every(button => button.height >= 44 && button.width >= 44 && button.name));
      assert.doesNotMatch(await page.locator('main').innerText(),/Strong Integrity & Compliance|statutory checks|Statutory Integrity Verified/);
      await shot('dashboard-' + width);
      await go('/reports'); await tab('Integrity & Health Check');
      assert.match(await page.locator('main').innerText(),/balance-sheet equation/); await shot('report-health-' + width);
      await go('/documents/invoice/create'); await expectNoPageOverflow();
      const dimensions = await page.locator('.document-lines-table tbody tr').first().locator('input,select').evaluateAll(inputs => inputs.map(input => ({width:input.getBoundingClientRect().width,height:input.getBoundingClientRect().height,name:input.getAttribute('aria-label')})));
      assert.equal(dimensions.length,5); assert(dimensions.every(input => input.width >= 70 && input.height >= 44 && input.name?.startsWith('Line 1 ')));
      const scroller = await page.getByRole('region',{name:'Document line items',exact:true}).evaluate(el => ({scroll:el.scrollWidth,width:el.clientWidth}));
      if (width === 390) assert(scroller.scroll > scroller.width);
      await shot('invoice-readable-lines-' + width);
      await go('/accounting'); await page.getByRole('button',{name:'New Journal Entry',exact:true}).click();
      const journal = page.getByRole('dialog');
      for (const name of ['Journal line 1 account','Journal line 1 debit amount','Journal line 1 credit amount','Journal line 1 memo']) assert.equal(await journal.getByLabel(name,{exact:true}).count(),1);
      await shot('journal-labelled-lines-' + width); await page.keyboard.press('Escape');
      await go('/migration'); assert.match(await page.locator('main').innerText(),/single-period trial balance/); await shot('migration-' + width);
      await go('/projects'); assert.match(await page.locator('main').innerText(),/Register projects, customer links, budgets and contract values/); await shot('projects-' + width);
      outcomes.push({width,page_overflow:false,profile_current_correct:true,explain_min44:true,document_inputs:dimensions,journal_names:true});
    }
    return outcomes;
  });
  await flow('PWA cache excludes private routes and offline financial writes are not queued', async () => {
    const inventory = await page.evaluate(async () => {
      const rows = [];
      for (const name of await caches.keys()) if (name.startsWith('tsl-business-')) {
        const cache = await caches.open(name); for (const request of await cache.keys()) rows.push({cache:name,path:new URL(request.url).pathname});
      }
      return rows;
    });
    assert(inventory.length > 0); assert(inventory.every(row => /^\/(offline\.html|favicon\.svg|icon-(192|512)(-maskable)?\.png)$/.test(row.path) || /^\/build\/assets\//.test(row.path)));
    await context.setOffline(true); await page.goto(origin + '/reports').catch(() => {});
    await page.getByText(/offline/i).first().waitFor();
    assert.doesNotMatch(await page.locator('body').innerText(),new RegExp(fixture.company_name.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')));
    const write = await page.evaluate(async () => {
      try { await fetch('/accounting/journals',{method:'POST',body:'synthetic blocked offline attempt'}); return 'unexpected network success'; }
      catch { return 'network unavailable'; }
    }); assert.equal(write,'network unavailable');
    await shot('generic-offline-no-private-data'); await context.setOffline(false); await go('/dashboard');
    return {public_inventory:inventory,generic_offline:true,financial_write:'network unavailable; no offline replay queue'};
  });
  await flow('restore effective synthetic fixture settings and personal preferences', async () => {
    await restoreFixture();
    return {fixture_only:true,nonsecret_effective_defaults_restored:true,existing_smtp_password_untouched:true,
      absent_mail_from_email:'A previously absent sender remains a synthetic example.test value; no delivery occurs.'};
  });
  await flow('logout manifest loses company identity and read-only user is denied Settings', async () => {
    await page.getByRole('button',{name:'Open user menu',exact:true}).click();
    await action(() => page.getByRole('button',{name:'Sign Out',exact:true}).click()); await page.waitForURL('**/login');
    const manifest = await (await page.request.get(origin + '/pwa/manifest.json')).json(); assert.equal(manifest.name,'TSL Business');
    const protectedPage = await page.request.get(origin + '/admin/settings',{maxRedirects:0}); assert.equal(protectedPage.status(),302);
    limitedContext = await browser.newContext({viewport:{width:390,height:1000}});
    const limitedPage = await limitedContext.newPage();
    await login(limited.limited_username,limited.limited_password,limitedPage); await go('/dashboard',limitedPage);
    assert.equal(await limitedPage.locator('.tsl-nav-link[href="/admin/settings"]').count(),0);
    const denied = await limitedPage.request.get(origin + '/admin/settings'); assert.equal(denied.status(),403);
    return {logout_public_manifest:true,logged_out_settings_status:302,limited_role_status:403};
  });
  assert.equal(pageErrors.length,0,'Browser runtime errors'); assert.equal(unexpectedNetwork.length,0,'External network request');
} catch (error) { status = 'FAIL'; failure = sanitize(error.message); console.log('FAIL ' + currentFlow + ': ' + failure); }
finally {
  await context.setOffline(false).catch(() => {});
  if (baseline && !restoredFixture) {
    try { await restoreFixture(); }
    catch (error) {restoreError=sanitize(error.message);status='FAIL';failure=(failure || 'Acceptance cleanup failed') + '; fixture restore failed: ' + restoreError;}
  }
  const end = await identity(); if (JSON.stringify(start) !== JSON.stringify(end)) {status='FAIL';failure='Source/build changed during acceptance';}
  await writeFile(new URL('results.json',output),JSON.stringify({status,failure,...start,end_identity:end,browser:await browser.version(),checks,screenshots,pageErrors,consoleErrors,
    unexpectedNetwork,scope:'Actual canonical local Laravel/MySQL; syntheticQA Settings only; no owner financial writes, real SMTP, paid AI or deployment.',
    restore_status:restoredFixture ? 'PASS' : 'NOT RUN',restore_error:restoreError},null,2));
  if (secondary) await secondary.close(); if (limitedContext) await limitedContext.close(); await browser.close();
  console.log('EVIDENCE ' + fileURLToPath(output));
}
if (status !== 'PASS') throw new Error(failure || 'Settings acceptance failed');
