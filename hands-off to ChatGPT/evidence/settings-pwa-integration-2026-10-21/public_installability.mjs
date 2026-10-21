/** Public-only regular isolated Chrome; never signs in or installs an application. */
import {createRequire} from 'node:module';
import {mkdtemp,readFile,writeFile} from 'node:fs/promises';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import {createHash} from 'node:crypto';
import assert from 'node:assert/strict';
const require=createRequire(import.meta.url);
const {chromium}=require('C:/Users/NTK/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root=fileURLToPath(new URL('../../../',import.meta.url));
const directory=await mkdtemp(root+'storage/framework/testing/public-installability-');
const context=await chromium.launchPersistentContext(directory,{channel:'chrome',headless:true,viewport:{width:1440,height:1000}});
const page=context.pages()[0] || await context.newPage();
let result;
try {
    await page.goto('http://127.0.0.1:8017/login');
    await page.evaluate(async()=>Promise.race([navigator.serviceWorker.ready,new Promise((_,reject)=>setTimeout(()=>reject(new Error('Public worker readiness timed out')),30000))]));
    await page.reload();
    await page.waitForFunction(()=>Boolean(navigator.serviceWorker.controller));
    const session=await context.newCDPSession(page);
    await session.send('Page.enable');
    const manifest=await session.send('Page.getAppManifest');
    const installability=await session.send('Page.getInstallabilityErrors');
    assert.equal(JSON.parse(manifest.data).name,'TSL Business');
    assert.deepEqual(manifest.errors,[]);
    assert.deepEqual(installability.installabilityErrors,[]);
    result={status:'PASS',source_revision:execFileSync('git',['rev-parse','HEAD'],{cwd:root,encoding:'utf8'}).trim(),
        build_manifest_sha256:createHash('sha256').update(await readFile(root+'public/build/manifest.json')).digest('hex'),
        browser:await context.browser().version(),manifest_errors:manifest.errors,installability_errors:installability.installabilityErrors,
        scope:'Fresh regular persistent test profile, public login only; no sign-in, native installation, personal profile or private books. Owner physical-device installation remains separate.',
        synthetic_public_profile_retained:directory.replace(root,'')};
} finally {
    await context.close();
}
await writeFile(new URL('./public-installability.json',import.meta.url),JSON.stringify(result,null,2));
console.log(JSON.stringify(result,null,2));
