/** Final actual owner login, synthetic books only; no financial/settings mutation. */
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {readFile,writeFile,mkdir} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';
import {execFileSync} from 'node:child_process';
import {createHash} from 'node:crypto';
const root=fileURLToPath(new URL('../../../',import.meta.url));
const owner=JSON.parse(await readFile(root+'storage/framework/testing/preview-demo-access.json','utf8'));
assert.equal(owner.username,'synthetic-preview-owner');assert.equal(owner.company_id,66);
const require=createRequire(import.meta.url);
const {chromium}=require('C:/Users/NTK/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const browser=await chromium.launch({channel:'chrome',headless:true});
const context=await browser.newContext({viewport:{width:1440,height:1000}});
const page=await context.newPage();page.setDefaultTimeout(45000);
const folder=new URL('./owner-preview/',import.meta.url);await mkdir(folder,{recursive:true});
const hash=bytes=>createHash('sha256').update(bytes).digest('hex');
const checks=[],screenshots=[],errors=[];let failure;
page.on('pageerror',error=>errors.push(error.message.replaceAll(owner.password,'[redacted]')));
const shot=async name=>{const path=fileURLToPath(new URL(name+'.png',folder));await page.screenshot({path,fullPage:true,mask:[page.locator('input[type=password]')],maskColor:'#cbd5e1'});screenshots.push({path:name+'.png',sha256:hash(await readFile(path))});};
const go=async path=>{const response=await page.goto('http://127.0.0.1:8017'+path);assert.equal(response.status(),200);await page.locator('.tsl-shell main').waitFor();return page.locator('#app').evaluate(el=>JSON.parse(el.dataset.page).props);};
try {
    await page.goto('http://127.0.0.1:8017/login');await page.locator('#login').fill(owner.username);await page.locator('#password').fill(owner.password);
    await page.getByRole('button',{name:'Sign In',exact:true}).click();await page.waitForURL('**/dashboard');
    if(await page.locator('.tsl-company-select').inputValue()!=='66'){
        await page.locator('.tsl-company-select').selectOption('66');await page.waitForLoadState('networkidle');
    }
    const dashboard=await go('/dashboard');assert.equal(dashboard.company.name,'Synthetic Owner Preview Business');
    assert.equal(await page.getByRole('button',{name:'Open user menu',exact:true}).count(),1);
    await page.getByText('Project budgets and contract values',{exact:true}).waitFor();
    await shot('owner-dashboard-1440');checks.push({flow:'Private owner login and real canonical dashboard',status:'PASS',company_id:66});
    const reports=await go('/reports');
    assert.equal(reports.income.revenue,1250000);assert.equal(reports.income.expenses,250000);assert.equal(reports.income.profit_minor,1000000);
    assert.equal(reports.balance.balanced,true);await shot('owner-reports-1440');
    checks.push({flow:'Preserved synthetic owner financial examples',status:'PASS',from:reports.from,to:reports.to,revenue_minor:reports.income.revenue,expenses_minor:reports.income.expenses,profit_minor:reports.income.profit_minor});
    const settings=await go('/admin/settings');assert.equal(settings.aiPolicy.effective_mode,'off');assert.equal(settings.aiPolicy.paid_fallback_enabled,false);
    assert.equal(settings.mailStatus.transport,'log');assert.equal(settings.canManagePlatformRegistration,false);
    assert.equal(settings.settings.smtp_password,undefined);await shot('owner-branding-settings-1440');
    checks.push({flow:'Normal tenant-owner settings, AI Off and private SMTP diagnostics',status:'PASS',platform_administrator:false,ai_mode:'off',paid_fallback:false,mail_transport:'log'});
    await page.setViewportSize({width:390,height:844});await go('/dashboard');await page.getByRole('button',{name:'Toggle navigation menu',exact:true}).click();
    await page.locator('.tsl-sidebar.drawer-open').waitFor();await shot('owner-drawer-390');await page.keyboard.press('Escape');
    assert.deepEqual(errors,[]);
    checks.push({flow:'Actual owner mobile drawer',status:'PASS',viewport:390});
} catch(error){failure=String(error.message).replaceAll(owner.password,'[redacted]');}
finally{await browser.close();}
const result={status:failure?'FAIL':'PASS',failure,source_revision:execFileSync('git',['rev-parse','HEAD'],{cwd:root,encoding:'utf8'}).trim(),
    build_manifest_sha256:hash(await readFile(root+'public/build/manifest.json')),checks,screenshots,page_errors:errors,
    scope:'Existing private synthetic owner account; ordinary login/session metadata only, no settings or financial writes; password not exported'};
await writeFile(new URL('results.json',folder),JSON.stringify(result,null,2));console.log(JSON.stringify({status:result.status,failure,checks,screenshots:screenshots.length},null,2));
if(failure)process.exitCode=1;
