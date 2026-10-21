/** Exercise the actual waiting-worker/reload UI, without editing server source. */
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {readFile,writeFile} from 'node:fs/promises';
import {execFileSync} from 'node:child_process';
import {createHash,randomUUID} from 'node:crypto';
import {fileURLToPath} from 'node:url';
const require=createRequire(import.meta.url);
const {chromium}=require('C:/Users/NTK/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root=fileURLToPath(new URL('../../../',import.meta.url));
const fixture=JSON.parse(await readFile(root+'storage/framework/testing/browser-fixture.json','utf8'));
assert(fixture.username.startsWith('synthetic-qa-'));
const origin='http://127.0.0.1:8017';
const revision=execFileSync('git',['rev-parse','HEAD'],{cwd:root,encoding:'utf8'}).trim();
const buildHash=createHash('sha256').update(await readFile(root+'public/build/manifest.json')).digest('hex');
const browser=await chromium.launch({channel:'chrome',headless:true});
const context=await browser.newContext({viewport:{width:1440,height:1000}});
const page=await context.newPage();page.setDefaultTimeout(45000);
const errors=[];page.on('pageerror',error=>errors.push(error.message.replaceAll(fixture.password,'[redacted]')));
let result;
try {
    await page.goto(origin+'/login');
    await page.locator('#login').fill(fixture.username);await page.locator('#password').fill(fixture.password);
    await page.getByRole('button',{name:'Sign In',exact:true}).click();await page.waitForURL('**/dashboard');
    await page.goto(origin+'/admin/settings');
    await page.evaluate(async()=>navigator.serviceWorker.ready);await page.reload();
    await page.waitForFunction(()=>Boolean(navigator.serviceWorker.controller));
    await page.getByRole('button',{name:'Installable App / PWA',exact:true}).click();
    const originalLabel=await page.locator('#pwa_name').inputValue();
    await page.locator('#pwa_name').fill('UNSAVED SYNTHETIC UPDATE SENTINEL');
    const before=await page.evaluate(()=>navigator.serviceWorker.controller.scriptURL);
    const query='/sw.js?synthetic-update-probe='+randomUUID();
    await page.evaluate(async query=>navigator.serviceWorker.register(query,{scope:'/',updateViaCache:'none'}),query);
    await page.waitForFunction(async()=>Boolean((await navigator.serviceWorker.getRegistration()).waiting));
    assert.equal(await page.evaluate(()=>navigator.serviceWorker.controller.scriptURL),before);
    assert.equal(await page.locator('#pwa_name').inputValue(),'UNSAVED SYNTHETIC UPDATE SENTINEL');
    await page.getByRole('button',{name:'Reload App',exact:true}).waitFor();
    await page.screenshot({path:fileURLToPath(new URL('./pwa-update-waiting.png',import.meta.url)),fullPage:true});
    const confirmations=[];
    page.on('dialog',async dialog=>{confirmations.push(dialog.message());await dialog.accept();});
    await Promise.all([page.waitForEvent('load'),page.getByRole('button',{name:'Reload App',exact:true}).click()]);
    await page.waitForFunction(()=>navigator.serviceWorker.controller.scriptURL.includes('synthetic-update-probe='));
    await page.getByRole('button',{name:'Installable App / PWA',exact:true}).click();
    assert.equal(await page.locator('#pwa_name').inputValue(),originalLabel,'Unsaved edit was never submitted');
    // Restore the ordinary registration URL inside this disposable browser only.
    await page.evaluate(async()=>navigator.serviceWorker.register('/sw.js',{scope:'/',updateViaCache:'none'}));
    await page.waitForFunction(async()=>Boolean((await navigator.serviceWorker.getRegistration()).waiting));
    await page.getByRole('button',{name:'Reload App',exact:true}).waitFor();
    await Promise.all([page.waitForEvent('load'),page.getByRole('button',{name:'Reload App',exact:true}).click()]);
    await page.waitForFunction(()=>navigator.serviceWorker.controller.scriptURL===location.origin+'/sw.js');
    assert.equal(confirmations.length,2);assert(confirmations.every(text=>/Save any open entry first/.test(text)));
    assert.deepEqual(errors,[]);
    result={status:'PASS',source_revision:revision,build_manifest_sha256:buildHash,browser:await browser.version(),
        waiting_worker_did_not_interrupt_unsaved_entry:true,explicit_reload_confirmations:confirmations.length,
        unsaved_label_not_posted:true,normal_worker_restored:true,page_errors:errors,
        scope:'Actual Settings UI and real worker installation/activation; only registration query changes in an isolated context. Server source, stored settings and financial records unchanged.'};
} catch(error) {
    result={status:'FAIL',source_revision:revision,error:String(error.message).replaceAll(fixture.password,'[redacted]'),page_errors:errors};
    await page.screenshot({path:fileURLToPath(new URL('./pwa-update-failure.png',import.meta.url)),fullPage:true}).catch(()=>{});
} finally {
    await browser.close();
}
await writeFile(new URL('./pwa-update-browser.json',import.meta.url),JSON.stringify(result,null,2));
console.log(JSON.stringify(result,null,2));
if(result.status!=='PASS')process.exitCode=1;
