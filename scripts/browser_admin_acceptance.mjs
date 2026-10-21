import assert from 'node:assert/strict';
import {readFile, writeFile, mkdir} from 'node:fs/promises';
import {createHash, randomBytes} from 'node:crypto';
import {createRequire} from 'node:module';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';

// Run only after the integrated source is built and the disposable localhost server is ready.
if (process.env.TSL_ADMIN_BROWSER_READY !== '1') throw new Error('Set TSL_ADMIN_BROWSER_READY=1 after Codex confirms the integrated localhost server is ready.');
const require = createRequire(import.meta.url);
let playwright;
try { playwright = require('playwright'); }
catch { playwright = require('C:/Users/NTK/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright'); }
const root = fileURLToPath(new URL('../', import.meta.url));
const base = 'http://127.0.0.1:8017';
const folder = new URL(process.env.TSL_SETTINGS_ACCEPTANCE === '1' ? '../hands-off to ChatGPT/evidence/settings-pwa-integration-2026-10-21/admin-browser/' : '../hands-off to ChatGPT/evidence/post-integration/admin-browser/', import.meta.url);
await mkdir(folder, {recursive:true});
const fixture = JSON.parse(await readFile(new URL('../storage/framework/testing/browser-fixture.json', import.meta.url), 'utf8'));
const stamp = Date.now().toString(36);
const qaUsername = `admin_qa_${stamp}`;
const qaPassword = randomBytes(24).toString('base64url');
const checks = [], pageErrors = [], networkErrors = [];
let browser, owner, limited, activePage;
let phase='fixture preparation';
const check = (flow, detail = {}) => {checks.push({flow,status:'PASS',...detail});console.log('[PASS] '+flow);};
const safeError = error => String(error?.message || error).split('\n')[0].replaceAll(fixture.password, '[redacted]').replaceAll(qaPassword, '[redacted]');

/** Server assistance is limited to a named disposable company and disclosed setup operations. */
function assistance(mode, payload = {}) {
  const php = String.raw`
require 'vendor/autoload.php'; $app=require 'bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$f=json_decode(file_get_contents('storage/framework/testing/browser-fixture.json'),true,512,JSON_THROW_ON_ERROR);
if(!app()->environment('local') || parse_url(config('app.url'),PHP_URL_HOST)!=='127.0.0.1' || config('database.connections.'.config('database.default').'.database')!=='tsl_business_candidate') throw new RuntimeException('Disposable local candidate guard failed.');
$args=json_decode(getenv('TSL_ADMIN_QA_INPUT'),true,512,JSON_THROW_ON_ERROR); $company=App\Models\Company::findOrFail($f['company_id']);
if($args['mode']==='prepare') {
 $role=App\Models\Role::firstOrCreate(['company_id'=>$company->id,'slug'=>'synthetic-browser-limited-admin'],['name'=>'Synthetic Browser Limited Admin','system'=>false]);
 $role->permissions()->sync(App\Models\Permission::whereIn('slug',['dashboard.view','transactions.view','contacts.view','users.manage'])->pluck('id'));
 $years=[];for($y=1901;$y<1950 && count($years)<2;$y++)if(!App\Models\FiscalYear::where('company_id',$company->id)->where('starts_on','<=',$y.'-12-31')->where('ends_on','>=',$y.'-01-01')->exists())$years[]=$y;
 if(count($years)!==2)throw new RuntimeException('No disposable historical years available.');echo json_encode(['role_id'=>$role->id,'years'=>$years]);
} elseif($args['mode']==='year') {
 $year=App\Models\FiscalYear::where('company_id',$company->id)->where('name',$args['name'])->firstOrFail();echo json_encode(['id'=>$year->id,'status'=>$year->status]);
} elseif($args['mode']==='prepare_close') {
 $year=app(App\Services\FiscalYearService::class)->create($company->id,$args['name'],$args['year'].'-01-01',$args['year'].'-12-31');$owner=App\Models\User::where('username',$f['username'])->firstOrFail();$close=app(App\Services\CloseService::class);
 foreach(App\Models\AccountingPeriod::where('fiscal_year_id',$year->id)->get() as $period){foreach(App\Services\CloseService::ITEMS as $key=>$label)$close->checklist($period,$key,true,$owner->id,'SYNTHETIC browser setup: '.$args['name']);$close->lock($period,$owner->id);}
 echo json_encode(['id'=>$year->id,'status'=>$year->status,'periods'=>12]);
} else throw new RuntimeException('Unknown assistance mode.');`;
  const output = execFileSync(process.env.PHP_BINARY || 'php', ['-r',php], {cwd:root,env:{...process.env,TSL_ADMIN_QA_INPUT:JSON.stringify({mode,...payload})},encoding:'utf8',stdio:['ignore','pipe','pipe']});
  return JSON.parse(output.trim());
}

async function shot(page,name) { await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:fileURLToPath(new URL(name,folder)),fullPage:true}); }
async function go(page,path) { const response=await page.goto(base+path,{waitUntil:'domcontentloaded'});assert.equal(response.status(),200);await page.locator('main').waitFor(); }
async function mutation(page,action) {
  const marker=randomBytes(8).toString('hex');
  await page.evaluate(marker=>{window.__adminQaFinish=null;document.addEventListener('inertia:finish',()=>{window.__adminQaFinish=marker;},{once:true});},marker);
  await action();
  await page.waitForFunction(marker=>window.__adminQaFinish===marker,marker,{timeout:45000});
}
async function login(page,username,password) {
  await page.goto(base+'/login',{waitUntil:'domcontentloaded'}); await page.getByLabel('Email or Username',{exact:true}).fill(username);
  await page.locator('#password').fill(password);await mutation(page,()=>page.getByRole('button',{name:'Sign In',exact:true}).click());await page.waitForURL('**/dashboard',{waitUntil:'domcontentloaded'});
}
async function success(page,message) { await page.getByText(message,{exact:true}).first().waitFor(); }
async function currentProps(page,path) {
  return page.evaluate(async path => {
    const initial=JSON.parse(document.querySelector('[data-page]').getAttribute('data-page'));
    const response=await fetch(path,{headers:{'X-Inertia':'true','X-Inertia-Version':initial.version || '',Accept:'text/html'}});
    if(!response.ok)throw new Error('Inertia props request failed');return (await response.json()).props;
  },path);
}
async function status(page,value) {
  const row=page.locator('tbody tr').filter({hasText:qaUsername});await row.getByRole('button',{name:'Change Status',exact:true}).click();
  const dialog=page.getByRole('dialog');await dialog.locator('#member_status').selectOption(value);await mutation(page,()=>dialog.getByRole('button',{name:'Save Status',exact:true}).click());
  await success(page,'Company membership updated.');await dialog.waitFor({state:'hidden'});await row.getByRole('cell').nth(3).locator('.badge').filter({hasText:new RegExp('^'+value+'$','i')}).waitFor();
}

try {
  const setup=assistance('prepare');check('server-assisted fixture preparation',{scope:'company-scoped limited role; two unused historical years; no secrets exported'});
  browser=await playwright.chromium.launch({channel:'chrome',headless:true});
  owner=await browser.newContext({viewport:{width:1440,height:1000}});owner.setDefaultTimeout(45000);owner.setDefaultNavigationTimeout(60000);const page=await owner.newPage();activePage=page;
  page.on('pageerror',error=>pageErrors.push(safeError(error)));
  page.on('requestfailed',request=>networkErrors.push({path:new URL(request.url()).pathname,error:request.failure()?.errorText}));
  phase='owner login';await login(page,fixture.username,fixture.password);check('owner login on real Laravel');

  // Profile persistence and all three theme modes, including live system preference changes.
  phase='profile and theme';await go(page,'/profile');const original=await currentProps(page,'/profile');
  const originalDisplay=original.auth.user.display_name || '';const originalTheme=original.auth.user.preferences?.theme || 'system';
  await page.getByLabel('Display Name',{exact:true}).fill('Synthetic Admin Browser QA');
  await mutation(page,()=>page.getByRole('button',{name:'Update Profile',exact:true}).click());await success(page,'Profile updated.');
  for(const theme of ['light','dark','system']) {
    await page.getByLabel(/^Interface Theme/).selectOption(theme);await mutation(page,()=>page.getByRole('button',{name:'Update Profile',exact:true}).click());await success(page,'Profile updated.');
    await page.emulateMedia({colorScheme:'dark'});await page.waitForFunction(expected=>document.documentElement.dataset.theme===expected,theme==='light'?'light':'dark');
    if(theme==='system'){await page.emulateMedia({colorScheme:'light'});await page.waitForFunction(()=>document.documentElement.dataset.theme==='light');}
    check('profile theme '+theme);
  }
  await page.getByLabel('Display Name',{exact:true}).fill(originalDisplay);await page.getByLabel(/^Interface Theme/).selectOption(originalTheme);
  await mutation(page,()=>page.getByRole('button',{name:'Update Profile',exact:true}).click());await success(page,'Profile updated.');check('profile save and original preference restoration');await shot(page,'profile.png');

  // Create the limited synthetic member through the actual admin form.
  phase='company user administration';await go(page,'/admin/users');const add=page.getByRole('button',{name:'Add Company User',exact:true});await add.click();const dialog=page.getByRole('dialog');
  await dialog.locator('#user_name').fill('Synthetic Browser Limited Admin');await dialog.locator('#user_username').fill(qaUsername);await dialog.locator('#user_email').fill(qaUsername+'@example.test');
  await dialog.locator('#user_password').fill(qaPassword);await dialog.locator('#role_id').selectOption(String(setup.role_id));
  await dialog.locator('#role_id').focus();await page.keyboard.press('Tab');await page.keyboard.press('Tab');await page.keyboard.press('Tab');
  assert.equal(await page.evaluate(()=>document.querySelector('[role="dialog"]').contains(document.activeElement)),true);check('modal Tab remains inside dialog');
  await page.keyboard.press('Escape');await dialog.waitFor({state:'hidden'});assert.equal(await add.evaluate(el=>el===document.activeElement),true);check('modal Escape restores invoking control focus');
  await add.click();await mutation(page,()=>page.getByRole('dialog').getByRole('button',{name:'Create User',exact:true}).click());await success(page,'User created.');check('company user creation with limited non-owner role');
  const memberPage=await currentProps(page,'/admin/users');if(memberPage.users.last_page>1)await go(page,'/admin/users?page='+memberPage.users.last_page);
  await status(page,'suspended');check('company member suspension');await shot(page,'member-suspended.png');await status(page,'active');check('company member reactivation');

  phase='limited user permissions';limited=await browser.newContext({viewport:{width:390,height:844}});limited.setDefaultTimeout(45000);limited.setDefaultNavigationTimeout(60000);const limitedPage=await limited.newPage();activePage=limitedPage;limitedPage.on('pageerror',error=>pageErrors.push(safeError(error)));await login(limitedPage,qaUsername,qaPassword);
  await go(limitedPage,'/transactions');assert.equal(await limitedPage.locator('#amount').count(),0);check('view-only transactions hide posting form');
  await go(limitedPage,'/contacts');assert.equal(await limitedPage.getByRole('button',{name:'Add Contact',exact:true}).count(),0);check('view-only contacts hide write controls');
  assert.equal(await limitedPage.getByRole('navigation',{name:'Mobile Navigation',exact:true}).getByRole('link',{name:'Reports',exact:true}).count(),0);check('mobile navigation respects permissions');
  const forbidden=await limitedPage.request.get(base+'/reports/management.csv',{headers:{Accept:'application/json'}});assert.equal(forbidden.status(),403);check('limited user report export denied by server');
  if(fixture.privacy_other_company_id){const forbiddenCompany=await limitedPage.evaluate(async id=>{const cookie=document.cookie.split('; ').find(value=>value.startsWith('XSRF-TOKEN='));const response=await fetch('/companies/'+id+'/switch',{method:'POST',headers:{Accept:'application/json','X-XSRF-TOKEN':decodeURIComponent(cookie.slice('XSRF-TOKEN='.length))}});return response.status;},fixture.privacy_other_company_id);assert.equal(forbiddenCompany,403);check('unrelated company switch denied');}
  await shot(limitedPage,'limited-mobile.png');await limited.close();limited=null;activePage=page;

  phase='general settings';await go(page,'/admin/settings');const settingProps=await currentProps(page,'/admin/settings');
  await page.getByRole('button',{name:'Appearance & Accessibility',exact:true}).click();
  const savedDefault=settingProps.settings.default_theme || 'system';await page.getByLabel('Default Theme',{exact:true}).selectOption('system');
  await mutation(page,()=>page.getByRole('button',{name:'Save Appearance Settings',exact:true}).click());await success(page,'Settings saved.');
  await page.getByLabel('Default Theme',{exact:true}).selectOption(savedDefault);await mutation(page,()=>page.getByRole('button',{name:'Save Appearance Settings',exact:true}).click());await success(page,'Settings saved.');
  check('general settings save and restoration',{smtp:'not modified'});

  // The first disposable historical year exercises all nine actual UI checklist reviews.
  phase='historical fiscal year and checklist';const firstYear=setup.years[0],firstName=`SYNTHETIC Admin UI ${stamp}`;
  await go(page,'/accounting');await page.getByRole('button',{name:/^Fiscal Periods/}).click();await page.getByRole('button',{name:'Create Fiscal Year',exact:true}).first().click();
  const yearDialog=page.getByRole('dialog');await yearDialog.locator('#fy_name').fill(firstName);await yearDialog.locator('#starts_on').fill(`${firstYear}-01-01`);await yearDialog.locator('#ends_on').fill(`${firstYear}-12-31`);
  await mutation(page,()=>yearDialog.getByRole('button',{name:'Create Fiscal Year',exact:true}).click());await success(page,'Fiscal year and accounting periods created.');check('historical fiscal year creation through UI');
  await go(page,'/accounting/close');await page.getByRole('button').filter({hasText:new RegExp(`Jan ${firstYear}`)}).first().click();
  const labels=['Bank accounts reconciled','Receivables reviewed','Payables reviewed','Accruals and prepayments reviewed','Depreciation posted','Tax reviewed','Trial balance reviewed','Management review complete','Reporting complete'];
  for(const label of labels){const task=page.getByRole('button').filter({has:page.getByText(label,{exact:true})});await task.focus();await page.keyboard.press('Enter');const review=page.getByRole('dialog');await review.locator('#evidence').fill(`SYNTHETIC UI evidence ${stamp}: ${label}`);await mutation(page,()=>review.getByRole('button',{name:'Save & Mark Complete',exact:true}).click());await review.waitFor({state:'hidden'});}
  check('nine mandatory close reviews completed by keyboard and real UI');
  await page.getByRole('button',{name:'Lock Period',exact:true}).click();await mutation(page,()=>page.getByRole('dialog').getByRole('button',{name:'Lock Period',exact:true}).click());await success(page,'Period locked.');check('period lock through confirmation');await shot(page,'locked-historical-period.png');
  await page.getByRole('button',{name:'Reopen Period',exact:true}).click();await mutation(page,()=>page.getByRole('dialog').getByRole('button',{name:'Reopen Period',exact:true}).click());await success(page,'Period reopened. Review the close checklist again.');await page.getByText('0 / 9 Completed',{exact:true}).waitFor();check('period reopen invalidates all nine checklist attestations');

  // A separate year is prepared with disclosed server assistance; the final close is UI-driven.
  phase='separate fiscal year close';const secondYear=setup.years[1];const closeSetup=assistance('prepare_close',{year:secondYear,name:`SYNTHETIC FY CLOSE ${stamp}`});check('server-assisted FY-close prerequisites',{periods:closeSetup.periods,scope:'second synthetic historical year; nine evidence reviews per period plus locks'});
  await go(page,'/accounting/close');await page.getByRole('button').filter({hasText:new RegExp(`Jan ${secondYear}`)}).first().click();await page.getByRole('button',{name:`Close Fiscal Year #${closeSetup.id}`,exact:true}).click();
  const closeDialog=page.getByRole('dialog');await closeDialog.locator('#fy_confirm').fill('CLOSE FISCAL YEAR');await mutation(page,()=>closeDialog.locator('button[type=submit]').click());await success(page,'Fiscal year closed. The close report is available for review.');
  assert.equal(await page.getByRole('button',{name:'Reopen Period',exact:true}).isDisabled(),true);await page.getByRole('link',{name:'Download JSON Close Report',exact:true}).waitFor();check('closed fiscal-year controls and report availability use server status');
  const reportResponse=await page.request.get(base+`/accounting/fiscal-years/${closeSetup.id}/close-report`);assert.equal(reportResponse.status(),200);const report=await reportResponse.json();assert.equal(report.period_count,12);assert.match(report.trial_balance_sha256,/^[a-f0-9]{64}$/);check('UI fiscal-year close and reproducible JSON snapshot download');await writeFile(new URL('synthetic-fiscal-close.json',folder),JSON.stringify(report,null,2));
  await shot(page,'fiscal-year-close.png');
} catch(error) {
  checks.push({flow:'admin browser execution',phase,status:'FAIL',error:safeError(error)});
  if(activePage)await shot(activePage,'failure.png').catch(()=>{});
  process.exitCode=1;
} finally {
  if(pageErrors.length){checks.push({flow:'browser runtime exceptions',status:'FAIL',count:pageErrors.length});process.exitCode=1;}
  const sourcePaths=['resources/js/Components/UI.tsx','resources/js/Layouts/AppLayout.tsx','resources/js/Pages/Accounting/Close.tsx','resources/js/Pages/Admin/Users.tsx','resources/js/Pages/Admin/Settings.tsx','scripts/browser_admin_acceptance.mjs'];
  const hashes={};for(const path of sourcePaths)hashes[path]=createHash('sha256').update(await readFile(new URL('../'+path,import.meta.url))).digest('hex');
  const commit=execFileSync('git',['rev-parse','HEAD'],{cwd:root,encoding:'utf8'}).trim();
  await writeFile(new URL('results.json',folder),JSON.stringify({environment:'isolated Chrome, real local Laravel/MySQL, synthetic company only',commit,source_sha256:hashes,checks,pageErrors,networkErrors,limitations:['Real production, SMTP delivery, genuine FY2023 workbook and complete UI parity are outside this harness.','Server-assisted role and second-year close setup are explicitly labeled.']},null,2));
  if(limited)await limited.close();if(owner)await owner.close();if(browser)await browser.close();
  console.log(JSON.stringify({checks,pageErrorCount:pageErrors.length,networkErrorCount:networkErrors.length}));
}
