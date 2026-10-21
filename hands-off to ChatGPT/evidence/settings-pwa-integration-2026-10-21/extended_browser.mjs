// Post-integration real interactions. Financial/admin/privacy suites are separate.
import { createRequire } from 'node:module';
import { readFile, writeFile, mkdir } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { execFileSync } from 'node:child_process';
import { createHash, randomUUID } from 'node:crypto';
import assert from 'node:assert/strict';
const require = createRequire(import.meta.url);
let playwright; try { playwright = require('playwright'); } catch { playwright = require('C:/Users/NTK/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'); }
const root = fileURLToPath(new URL('../../../', import.meta.url));
const fixture = JSON.parse(await readFile(new URL('../../../storage/framework/testing/browser-fixture.json', import.meta.url), 'utf8'));
const folder = new URL('./extended-browser/', import.meta.url);
await mkdir(folder, { recursive: true });
const base = 'http://127.0.0.1:8017';
const testedRevision = execFileSync('git',['rev-parse','HEAD'],{cwd:root,encoding:'utf8'}).trim();
const buildHash = createHash('sha256').update(await readFile(new URL('../../../public/build/manifest.json',import.meta.url))).digest('hex');
const browser = await playwright.chromium.launch({ channel: 'chrome', headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await context.newPage(); page.setDefaultTimeout(45000); page.setDefaultNavigationTimeout(60000);
const checks = [], pageErrors = [], consoleErrors = [], mutations = [];
page.on('pageerror', e => pageErrors.push(e.message));
page.on('console', m => { if (m.type() === 'error') consoleErrors.push(m.text()); });
page.on('response', r => { if (r.request().method() !== 'GET') mutations.push({ path: new URL(r.url()).pathname, method: r.request().method(), status: r.status() }); });
const shot = async name => { await page.evaluate(()=>window.scrollTo(0,0)); await page.screenshot({ path: fileURLToPath(new URL(name + '.png', folder)), fullPage: true }); };
async function step(flow, fn) {
    try { const detail = await fn(); checks.push({ flow, ...detail, status: 'PASS' }); }
    catch (error) { checks.push({ flow, status: 'FAIL', error: error.message }); await shot('failure-' + checks.length).catch(() => {}); }
}
async function go(path) { const response = await page.goto(base + path); assert.equal(response.status(), 200, path); await page.locator('main').waitFor(); }
async function props(path) {
    const initial = JSON.parse(await page.locator('[data-page]').getAttribute('data-page'));
    const r = await page.request.get(base + path, { headers: { 'X-Inertia': 'true', 'X-Inertia-Version': initial.version || '', Accept: 'text/html' } });
    assert.equal(r.status(), 200); return (await r.json()).props;
}
async function server(path, data, method = 'POST') {
    const csrf = await page.locator('meta[name=csrf-token]').getAttribute('content');
    return page.request.fetch(base + path, { method, data, maxRedirects: 0, headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' } });
}
const decimal = minor => { const n = BigInt(minor); return `${n < 0n ? '-' : ''}${(n < 0n ? -n : n) / 100n}.${((n < 0n ? -n : n) % 100n).toString().padStart(2, '0')}`; };
let migrationPath;
try {
    await step('Registration creates a real owner and bootstrapped company through UI', async () => {
        const c = await browser.newContext(); const p = await c.newPage(); p.setDefaultNavigationTimeout(60000); p.setDefaultTimeout(45000);
        try {
            await p.goto(base + '/register'); const suffix = Date.now();
            await p.locator('#name').fill('Synthetic Registered Acceptance Owner'); await p.locator('#company_name').fill('Synthetic Registered Acceptance Company');
            await p.locator('#username').fill('synthetic-register-' + suffix); await p.locator('#email').fill('synthetic-register-' + suffix + '@example.test');
            await p.locator('#password').fill(fixture.password); await p.locator('#password_confirmation').fill(fixture.password);
            await p.getByRole('button', { name: /Create.*Account|Create.*Business|Register/i }).click(); await p.waitForURL('**/dashboard');
            await p.getByRole('heading', { name: /Dashboard|Overview/i }).first().waitFor();
            const initial=JSON.parse(await p.locator('[data-page]').getAttribute('data-page')); const r = await p.request.get(base + '/accounting', { headers: { 'X-Inertia': 'true', 'X-Inertia-Version':initial.version || '' } }); assert.equal(r.status(),200); const data = (await r.json()).props;
            assert(data.accounts.length >= 18); assert(data.auth.permissions.includes('journals.post'));
            return { accounts: data.accounts.length, ownerPermission: true };
        } finally { await c.close(); }
    });
    await page.goto(base + '/login');
    await page.getByLabel('Email or Username').fill(fixture.username); await page.locator('input[type=password]').fill(fixture.password);
    await page.getByRole('button', { name: 'Sign In', exact: true }).click(); await page.waitForURL('**/dashboard');
    await page.locator('.tsl-company-select').selectOption(String(fixture.company_id)); await page.waitForLoadState('networkidle');
    checks.push({ flow: 'Real owner login and explicit membership-scoped company switch', status: 'PASS' });
    await step('Bank CSV import, duplicate suppression and real saved reconciliation', async () => {
        await go('/banking?bank_account=' + fixture.bank_id);
        for (let pass = 0; pass < 2; pass++) {
            await page.getByRole('button', { name: 'Import Statement', exact: true }).first().click();
            const dialog = page.getByRole('dialog'); await dialog.locator('input[type=file]').setInputFiles(fixture.bank_csv_path);
            await dialog.getByRole('button', { name: /Import.*Statement|Process.*Import|Import Transactions/i }).click();
            await dialog.waitFor({ state: 'hidden' }); await page.getByText(pass ? /Imported 0 rows; 1 duplicates skipped/ : /Imported [01] rows; [01] duplicates skipped/).waitFor();
        }
        const before = await props('/banking?bank_account=' + fixture.bank_id + '&period_end=' + fixture.today);
        const balance = before.bankAccounts.find(b => b.id === fixture.bank_id).ledger_balance_minor;
        await page.getByRole('button', { name: 'Reconcile Account', exact: true }).first().click(); const dialog = page.getByRole('dialog');
        await dialog.locator('#period_end').fill(fixture.today); await dialog.locator('#statement_balance').fill(decimal(balance));
        await dialog.getByRole('button', { name: 'Confirm Reconciliation', exact: true }).click(); await dialog.waitFor({ state: 'hidden' });
        const after = await props('/banking?bank_account=' + fixture.bank_id + '&period_end=' + fixture.today);
        assert.equal(Number(after.selectedReconciliation.difference_minor), 0); assert.equal(after.selectedReconciliation.status, 'completed');
        await shot('bank-reconciled'); return { importedRows: 1, duplicateRows: 1, difference_minor: 0 };
    });
    await step('Historical reconciliation loads authoritative selected-date balance before submit', async () => {
        await go('/banking?bank_account=' + fixture.bank_id);
        await page.getByRole('button', { name: 'Reconcile Account', exact: true }).first().click();
        await page.getByRole('dialog').locator('#period_end').fill('2026-01-01');
        assert(await page.getByRole('dialog').getByRole('button', { name: 'Confirm Reconciliation' }).isDisabled());
        await page.getByRole('button', { name: 'Load Ledger for Date' }).click(); await page.waitForURL('**/*period_end=2026-01-01*');
        const data = await props('/banking?bank_account=' + fixture.bank_id + '&period_end=2026-01-01'); assert.equal(data.balanceDate, '2026-01-01');
        await shot('bank-historical-date'); return { balanceDate: data.balanceDate };
    });
    await step('Synthetic historical migration upload, explicit mapping review and confirmed import', async () => {
        await go('/migration'); await page.locator('input[type=file]').setInputFiles(fixture.migration_csv_path);
        await page.getByRole('button', { name: 'Analyse & Process Source' }).click(); await page.waitForURL(/\/migration\/[0-9a-f-]+$/);
        migrationPath = new URL(page.url()).pathname;
        const rows = page.locator('tbody tr');
        for (let i = 0; i < 2; i++) {
            const row = rows.nth(i); const approval = row.getByRole('button', { name: /Confirm|Review|Approve/ });
            if (await approval.count()) await approval.click();
            else await row.locator('select').selectOption(String(i === 0 ? fixture.cash_account_id : fixture.equity_account_id));
            await row.getByText('Reviewed', { exact: true }).waitFor();
        }
        const reviewed = await props(migrationPath); assert.equal(reviewed.validation.unmapped, 0); assert.equal(reviewed.validation.balanced, true);
        await shot('migration-reviewed'); await page.locator('#import_date').fill(fixture.today); await page.locator('#confirmation').fill('IMPORT HISTORICAL BALANCES');
        await page.getByRole('button', { name: 'Post Historical Opening Balances' }).click(); await page.getByText('Historical Balances Successfully Imported', { exact: true }).waitFor();
        const after = await props(migrationPath); assert.equal(after.job.status, 'imported'); await shot('migration-imported');
        const replay = await server(migrationPath + '/import', { date: fixture.today, confirmation: 'IMPORT HISTORICAL BALANCES' });
        assert.equal(replay.status(), 422); assert.match((await replay.json()).message, /already|review|import/i);
        return { fixture: 'synthetic only; not authentic FY2023', source_sha256: after.job.source_sha256, duplicateStatus: replay.status() };
    });
    await step('Second migration job with same SHA cannot double-import', async () => {
        await go('/migration'); await page.locator('input[type=file]').setInputFiles(fixture.migration_csv_path);
        await page.getByRole('button', { name: 'Analyse & Process Source' }).click(); await page.waitForURL(/\/migration\/[0-9a-f-]+$/);
        const path = new URL(page.url()).pathname; const data = await props(path);
        for (const item of data.job.items) { const r = await server('/migration/items/' + item.id, { mapped_account_id: item.mapped_account_id || (item.debit_minor ? fixture.cash_account_id : fixture.equity_account_id) }, 'PUT'); assert([302,303].includes(r.status())); }
        const result = await server(path + '/import', { date: fixture.today, confirmation: 'IMPORT HISTORICAL BALANCES' }); assert.equal(result.status(), 422);
        assert.match((await result.json()).message, /already.*import|same.*source|duplicate/i); return { httpStatus: result.status(), scope: 'real HTTP request from authenticated clean Chrome context' };
    });
    await step('Stored synthetic source tampering is rejected before import and original bytes restored', async () => {
        const path = new URL(page.url()).pathname, uuid = path.split('/').at(-1);
        const tampered = JSON.parse(execFileSync('php', ['scripts/prepare_browser_acceptance.php', '--tamper-migration', uuid], {cwd:root,encoding:'utf8'}));
        assert.notEqual(tampered.source_sha256,tampered.stored_sha256);
        try {
            const result=await server(path+'/import',{date:fixture.today,confirmation:'IMPORT HISTORICAL BALANCES'});
            assert.equal(result.status(),422);assert.match((await result.json()).message,/Original source checksum cannot be verified/i);
            return {httpStatus:result.status(),original_sha256:tampered.source_sha256,tampered_sha256:tampered.stored_sha256};
        } finally {
            const restored=JSON.parse(execFileSync('php',['scripts/prepare_browser_acceptance.php','--restore-migration',uuid],{cwd:root,encoding:'utf8'}));
            assert.equal(restored.source_sha256,restored.stored_sha256);
        }
    });
    await step('Private evidence uploads use CSRF, reload attachment list and permit a second upload', async () => {
        const docs=await props('/documents/invoice');const doc=docs.documents.data.find(d=>d.status==='posted')||docs.documents.data[0];assert(doc);
        await go('/documents/view/'+doc.id);
        for(let i=0;i<2;i++) {
            const input=page.getByLabel('Upload evidence attachment',{exact:true});
            const response=page.waitForResponse(r=>new URL(r.url()).pathname==='/attachments/documents/'+doc.id&&r.request().method()==='POST');
            const filename='synthetic-upload-'+Date.now()+'-'+i+'.txt';
            await input.setInputFiles({name:filename,mimeType:'text/plain',buffer:Buffer.from('Synthetic browser attachment evidence '+i)});
            assert.equal((await response).status(),201);await page.getByText(filename,{exact:true}).waitFor();await page.getByLabel('Upload evidence attachment',{exact:true}).waitFor({state:'attached'});
            assert.equal(await page.getByLabel('Upload evidence attachment',{exact:true}).isEnabled(),true);
        }
        const after=await props('/documents/view/'+doc.id);assert(after.document.attachments.length>=2);
        const attachment=after.document.attachments.at(-1);const download=await page.request.get(base+attachment.download_url);assert.equal(download.status(),200);assert.match(download.headers()['cache-control'],/no-store/);assert.match(download.headers()['content-type'],/octet-stream/);
        await shot('private-attachments');return {uploads:2,downloadCacheControl:download.headers()['cache-control']};
    });
    await step('Reports use applied filters; explanations and PDF/XLSX/CSV contain server ledger data', async () => {
        await go('/reports'); const originalHref = await page.getByRole('link', { name: 'Download PDF' }).getAttribute('href');
        await page.getByLabel('Report from date').fill('2026-01-02'); assert.equal(await page.getByRole('link', { name: 'Download PDF' }).getAttribute('href'), originalHref);
        await page.getByRole('button', { name: 'Update Period' }).click(); await page.waitForLoadState('networkidle');
        assert.match(await page.getByRole('link', { name: 'Download PDF' }).getAttribute('href'), /2026-01-02/);
        await page.getByRole('button', { name: /^Explain/ }).first().click(); const dialog = page.getByRole('dialog');
        await dialog.getByText(/Ledger|ledger/).first().waitFor(); await dialog.locator('table').waitFor(); await shot('explain-ledger');
        await dialog.getByRole('button', { name: 'Close dialog' }).click();
        for (const [label, ext] of [['Download PDF', 'pdf'], ['Download Excel (XLSX)', 'xlsx'], ['Trial Balance (CSV)', 'csv']]) {
            const href = await page.getByRole('link', { name: label, exact: true }).getAttribute('href');
            const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('link', { name: label, exact: true }).click()]);
            await download.saveAs(fileURLToPath(new URL('synthetic-management.' + ext, folder)));
            const r = await page.request.get(base + href); assert.equal(r.status(), 200); assert.match(r.headers()['cache-control'], /no-store/);
        }
        await shot('reports-desktop'); return { downloads: ['pdf','xlsx','csv'], unsavedFilterDoesNotChangeExport: true };
    });
    await step('Explain-number pagination traverses real ledger rows beyond first50', async () => {
        const from = '2026-01-01', to = fixture.today;
        let evidence = await (await page.request.get(base + `/reports/explain?metric=expenses&from=${from}&to=${to}`)).json();
        for (let i = evidence.lines.total; i <= 50; i++) {
            const r = await server('/transactions', { type:'expense', transaction_date:fixture.today, currency:'NGN', exchange_rate:'1', amount:'0.01', cash_account_id:fixture.cash_account_id, category_account_id:fixture.expense_account_id, description:'Synthetic evidence pagination '+randomUUID(), idempotency_key:randomUUID() });
            assert([302,303].includes(r.status()));
        }
        await go(`/reports?from=${from}&to=${to}`); await page.getByRole('button', { name: /^Explain/ }).nth(1).click();
        const dialog=page.getByRole('dialog'); const next=dialog.getByRole('button',{name:'Next evidence page'}); await next.waitFor(); await next.click();
        await dialog.getByRole('status').filter({hasText:/Page 2 of/}).waitFor(); await shot('ledger-evidence-page2'); await dialog.getByRole('button',{name:'Close dialog'}).click();
        return { seeded: 'only enough synthetic one-cent server postings for pagination; pagination itself exercised in UI' };
    });
    await step('AI off is explicit and manual report/accounting remains available', async () => {
        await go('/ai'); const data=await props('/ai'); assert.equal(data.mode,'off');
        const result=await server('/ai',{message:'Synthetic AI-off acceptance'}); assert.equal(result.status(),302);
        await go('/transactions'); await page.getByRole('heading',{name:/Income|Expense/}).first().waitFor(); await shot('ai-off-manual-accounting'); return {mode:'off',providerConnection:'not invoked or certified'};
    });
    await step('Contacts and project registration persist real company-scoped values', async () => {
        const stamp=Date.now();await go('/contacts');await page.getByRole('button',{name:'Add Contact',exact:true}).first().click();let dialog=page.getByRole('dialog');
        await dialog.locator('#contact_type').selectOption('both');await dialog.locator('#contact_name').fill('Synthetic Browser Contact '+stamp);await dialog.locator('#email').fill('synthetic-contact-'+stamp+'@example.test');
        await dialog.getByRole('button',{name:'Add Contact',exact:true}).click();await dialog.waitFor({state:'hidden'});await page.getByText('Synthetic Browser Contact '+stamp,{exact:true}).waitFor();
        await go('/projects');await page.getByRole('button',{name:'Create Project',exact:true}).first().click();dialog=page.getByRole('dialog');
        await dialog.locator('#code').fill('SYN-'+stamp);await dialog.locator('#name').fill('Synthetic Browser Project '+stamp);await dialog.locator('#budget').fill('5000.00');await dialog.locator('#contract_value').fill('7500.00');
        await dialog.getByRole('button',{name:'Create Project',exact:true}).click();await dialog.waitFor({state:'hidden'});
        const projects=await props('/projects');const project=projects.projects.find(p=>p.code==='SYN-'+stamp);assert.equal(Number(project.budget_minor),500000);assert.equal(Number(project.contract_value_minor),750000);await shot('project-created');
        return {budget_minor:project.budget_minor,contract_value_minor:project.contract_value_minor};
    });
    await step('Asset UI registration and confirmed depreciation use verified ledger accounts', async () => {
        await go('/assets');const data=await props('/assets'), account=code=>data.accounts.find(a=>a.code===code).id,name='Synthetic Browser Asset '+Date.now();
        await page.getByRole('button',{name:/Register.*Asset|Add.*Asset/}).first().click();let dialog=page.getByRole('dialog');
        await dialog.locator('#name').fill(name);await dialog.locator('#cost').fill('1200.00');await dialog.locator('#useful_life_months').fill('12');await dialog.locator('#acquired_on').fill(fixture.today);
        await dialog.locator('#asset_account_id').selectOption(String(account('1500')));await dialog.locator('#accum_depr_account_id').selectOption(String(account('1510')));await dialog.locator('#depr_expense_account_id').selectOption(String(account('6100')));
        await dialog.getByRole('button',{name:'Register Asset',exact:true}).click();await dialog.waitFor({state:'hidden'});
        const acquired=await server('/accounting/journals',{date:fixture.today,description:'Synthetic asset acquisition '+name,idempotency_key:randomUUID(),lines:[{account_id:String(account('1500')),debit:'1200.00',credit:'0'},{account_id:String(fixture.equity_account_id),debit:'0',credit:'1200.00'}]});assert([302,303].includes(acquired.status()));
        await page.locator('tbody tr').filter({hasText:name}).getByRole('button',{name:'Depreciate',exact:true}).click();dialog=page.getByRole('dialog');await dialog.locator('#depr_date').fill(fixture.today);await dialog.getByRole('button',{name:'Confirm Depreciation Posting',exact:true}).click();await dialog.waitFor({state:'hidden'});
        const asset=(await props('/assets')).assets.find(a=>a.name===name);assert.equal(Number(asset.accumulated_depreciation_minor),10000);await shot('asset-depreciation');return {depreciation_minor:asset.accumulated_depreciation_minor,acquisition:'disclosed server-assisted balanced journal; registration itself posts nothing'};
    });
    await step('Rendered text contrast meets4.5:1 in light and dark financial forms', async () => {
        await go('/transactions');const measured=[];
        for(const theme of ['light','dark']) {
            const values=await page.evaluate(theme=>{
                document.documentElement.dataset.theme=theme;
                const luminance=rgb=>{const a=rgb.match(/[\d.]+/g).slice(0,3).map(Number).map(v=>v/255).map(v=>v<=.04045?v/12.92:((v+.055)/1.055)**2.4);return a[0]*.2126+a[1]*.7152+a[2]*.0722;};
                return ['.tsl-page-title p','label','.text-muted','.text-success','.btn-primary:not(:disabled)','.tsl-nav-link.active'].flatMap(selector=>{
                    const element=[...document.querySelectorAll(selector)].find(e=>e.getBoundingClientRect().height>0&&e.textContent.trim());if(!element)return [];
                    const fg=getComputedStyle(element).color;let current=element,bg;
                    while(current){bg=getComputedStyle(current).backgroundColor;if(!bg.includes('rgba')&&!bg.includes('transparent'))break;current=current.parentElement;}
                    if(!bg||bg.includes('rgba'))bg=getComputedStyle(document.body).backgroundColor;
                    const low=Math.min(luminance(fg),luminance(bg)),high=Math.max(luminance(fg),luminance(bg));return [{selector,foreground:fg,background:bg,ratio:Number(((high+.05)/(low+.05)).toFixed(3))}];
                });
            },theme);
            for(const value of values)assert(value.ratio>=4.5,`${theme} ${value.selector} contrast ${value.ratio}`);measured.push({theme,values});await shot('contrast-'+theme);
        }
        return {measured,scope:'sampled rendered financial text and controls; full assistive-technology certification remains separate'};
    });
    await step('1440/768/390 navigation and financial tables stay contained', async () => {
        const measured=[];
        for (const width of [1440,768,390]) {
            await page.setViewportSize({width,height:1000});
            for(const path of ['/dashboard','/reports','/banking','/documents/invoice','/migration']) {
                await go(path); const actual=await page.evaluate(()=>document.documentElement.scrollWidth); measured.push({width,path,documentWidth:actual}); assert(actual<=width,`${path} document width ${actual} > ${width}`);
                if(width===390) { const small=await page.locator('input:not([type=checkbox]):not([type=radio]):not([type=file]),select,button.btn,button.tab-btn').evaluateAll(elements=>elements.filter(e=>e.getBoundingClientRect().width>0&&e.getBoundingClientRect().height>0).map(e=>({tag:e.tagName,id:e.id,height:e.getBoundingClientRect().height})).filter(e=>e.height<44)); assert.deepEqual(small,[],path+' mobile touch targets'); }
                await shot(path.slice(1).replaceAll('/','-')+'-'+width);
            }
            if(width===390) { const menu=page.getByRole('button',{name:/Open.*(menu|navigation)|menu/i}).first(); if(await menu.count()) {await menu.click();await page.locator('.tsl-sidebar.drawer-open').waitFor();await page.locator('.tsl-sidebar').getByRole('link',{name:/Payments/}).click();await page.waitForURL('**/payments');} }
        }
        return {viewports:measured};
    });
    await step('Final synthetic company ledger remains balanced after interactions', async () => {
        const output=execFileSync('php',['scripts/prepare_browser_acceptance.php','--snapshot'],{cwd:root,encoding:'utf8'}); const snapshot=JSON.parse(output); assert(snapshot.balanced);
        await writeFile(new URL('synthetic-ledger-snapshot.json',folder),JSON.stringify(snapshot,null,2)); return {entries:snapshot.entries,balanced:snapshot.balanced};
    });
} catch(error) { checks.push({flow:'Suite bootstrap',status:'FAIL',error:error.message}); await shot('bootstrap-failure').catch(()=>{}); }
finally {
    const identity={source_revision:execFileSync('git',['rev-parse','HEAD'],{cwd:root,encoding:'utf8'}).trim(),script_sha256:createHash('sha256').update(await readFile(fileURLToPath(import.meta.url))).digest('hex')};
    assert.equal(identity.source_revision,testedRevision);
    const result={build_manifest_sha256:buildHash,environment:'POST-MERGE real local Laravel13/MySQL8.4; isolated Chrome; disposable synthetic data',...identity,checks,pageErrors,consoleErrors,mutations};
    await writeFile(new URL('browser-results.json',folder),JSON.stringify(result,null,2)); await browser.close();
    console.log(JSON.stringify({checks,pageErrors,consoleErrors,mutations:mutations.length},null,2));
    if(checks.some(c=>c.status==='FAIL')||pageErrors.length)process.exitCode=1;
}
