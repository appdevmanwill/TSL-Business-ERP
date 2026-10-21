/** Read-only final copy/layout verification; the full financial suites are separate. */
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {readFile,writeFile,mkdir} from 'node:fs/promises';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import {createHash} from 'node:crypto';
const root=fileURLToPath(new URL('../../../',import.meta.url));
const folder=new URL('./final-copy-browser/',import.meta.url);await mkdir(folder,{recursive:true});
const require=createRequire(import.meta.url);
const {chromium}=require('C:/Users/NTK/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture=JSON.parse(await readFile(root+'storage/framework/testing/browser-fixture.json','utf8'));
assert(fixture.username.startsWith('synthetic-qa-'));
const origin='http://127.0.0.1:8017';
const hash=bytes=>createHash('sha256').update(bytes).digest('hex');
const identity=async()=>({source_revision:execFileSync('git',['rev-parse','HEAD'],{cwd:root,encoding:'utf8'}).trim(),
    build_manifest_sha256:hash(await readFile(root+'public/build/manifest.json'))});
const start=await identity();
const browser=await chromium.launch({channel:'chrome',headless:true});
const context=await browser.newContext({viewport:{width:1440,height:1000}});
const page=await context.newPage();page.setDefaultTimeout(45000);
const screenshots=[],errors=[],checks=[];let failure;
page.on('pageerror',error=>errors.push(error.message.replaceAll(fixture.password,'[redacted]')));
const shot=async name=>{
    const path=fileURLToPath(new URL(name+'.png',folder));
    await page.screenshot({path,fullPage:true,mask:[page.locator('input[type=password]')],maskColor:'#cbd5e1'});
    screenshots.push({path:name+'.png',sha256:hash(await readFile(path))});
};
async function go(path){const r=await page.goto(origin+path);assert.equal(r.status(),200);await page.locator('main').waitFor();}
try {
    await page.goto(origin+'/login');await page.locator('#login').fill(fixture.username);await page.locator('#password').fill(fixture.password);
    await page.getByRole('button',{name:'Sign In',exact:true}).click();await page.waitForURL('**/dashboard');
    for(const width of [1440,768,390]) {
        await page.setViewportSize({width,height:width===390?844:1000});
        await go('/dashboard');
        await page.getByText('Project budgets and contract values',{exact:true}).waitFor();
        assert.doesNotMatch(await page.locator('main').innerText(),/Cost and revenue tracking|Track revenue and direct expenses against project contracts/);
        assert.equal(await page.getByRole('button',{name:'Open user menu',exact:true}).count(),1);
        await shot('dashboard-'+width);
        if(width<=1024){
            await page.getByRole('button',{name:'Toggle navigation menu',exact:true}).click();
            await page.locator('.tsl-sidebar.drawer-open').waitFor();await shot('drawer-'+width);
            const focusSelector='a[href],button:not([disabled]),select:not([disabled]),[tabindex]:not([tabindex="-1"])';
            await page.locator('.tsl-sidebar').evaluate((sidebar,selector)=>{
                const items=[...sidebar.querySelectorAll(selector)].filter(el=>el.getBoundingClientRect().width>0&&el.getBoundingClientRect().height>0);
                items.at(-1).focus();
            },focusSelector);
            await page.keyboard.press('Tab');
            assert(await page.locator('.tsl-sidebar').evaluate((sidebar,selector)=>{
                const items=[...sidebar.querySelectorAll(selector)].filter(el=>el.getBoundingClientRect().width>0&&el.getBoundingClientRect().height>0);
                return document.activeElement===items[0];
            },focusSelector),'Drawer forward focus trap');
            await page.keyboard.press('Shift+Tab');
            assert(await page.locator('.tsl-sidebar').evaluate((sidebar,selector)=>{
                const items=[...sidebar.querySelectorAll(selector)].filter(el=>el.getBoundingClientRect().width>0&&el.getBoundingClientRect().height>0);
                return document.activeElement===items.at(-1);
            },focusSelector),'Drawer reverse focus trap');
            await page.keyboard.press('Escape');
            await page.waitForFunction(()=>document.activeElement?.getAttribute('aria-label')==='Toggle navigation menu');
        }
        await go('/admin/settings');
        for(const [index,name]of ['Company Profile & Branding','Appearance & Accessibility','Region & Localization','Installable App / PWA',
            'Email Delivery (SMTP)','AI & Data Governance','Team & User Roles','Account & Security','Integrations & Data Safety'].entries()){
            await page.getByRole('button',{name,exact:true}).click();
            if(name==='Installable App / PWA')await page.getByText(/^Available:/).waitFor();
            assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
            await shot('settings-'+(index+1)+'-'+width);
        }
        await go('/profile');await shot('profile-'+width);
        await go('/reports');
        const props=await page.locator('#app').evaluate(el=>JSON.parse(el.dataset.page).props);
        await page.getByLabel('Report to date',{exact:true}).fill(props.from);
        assert((await page.locator('.card-header p').allTextContents()).includes('Period: '+props.from+' to '+props.to));
        await shot('reports-accepted-period-'+width);
        await go('/documents/invoice/create');
        assert.equal(await page.getByPlaceholder('Notes saved with this document.').count(),1);
        await shot('invoice-'+width);
        checks.push({viewport:width,status:'PASS',scope:'Corrected project/notes copy, all9 Settings tabs, profile, accepted report scope, invoice and navigation; no financial writes'});
    }
    assert.deepEqual(errors,[]);assert.deepEqual(await identity(),start);
} catch(error){failure=String(error.message).replaceAll(fixture.password,'[redacted]');}
finally{await browser.close();}
const result={status:failure?'FAIL':'PASS',failure,...start,checks,screenshots,page_errors:errors,
    script_sha256:hash(await readFile(fileURLToPath(import.meta.url))),scope:'Final source screenshot/copy delta; synthetic login only, no settings or financial writes'};
await writeFile(new URL('results.json',folder),JSON.stringify(result,null,2));console.log(JSON.stringify({status:result.status,failure,checks,screenshots:screenshots.length}));
if(failure)process.exitCode=1;
