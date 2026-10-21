/** Tests the production PWA management module, without a browser or network. */
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
const require = createRequire(import.meta.url);
const ts = require('typescript');
const source = readFileSync(new URL('../resources/js/pwa.ts', import.meta.url), 'utf8');
const js = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText;
const listeners = new Map();
globalThis.window = {
    setTimeout, clearTimeout,
    addEventListener(name, handler) { listeners.set(name, handler); },
    dispatchEvent(event) { listeners.get(event.type)?.(event); },
};
const names = new Set(['tsl-business-public-v2', 'tsl-business-public-v4', 'tsl-business-static-v1', 'other-app-cache', 'tsl-business-private-sentinel']);
globalThis.caches = { async keys() { return [...names]; }, async delete(name) { return names.delete(name); } };
const exports = {};
new Function('exports', js)(exports);
exports.startInstallPromptCapture();
let prevented = false;
const event = { preventDefault() { prevented = true; }, prompt() {}, userChoice: Promise.resolve({ outcome: 'dismissed' }) };
listeners.get('beforeinstallprompt')(event);
assert(prevented); assert.equal(exports.getInstallPrompt(), event);
// A later Inertia Settings visit can retrieve the original native event.
assert.equal(exports.getInstallPrompt().userChoice, event.userChoice);
listeners.get('appinstalled')(); assert.equal(exports.getInstallPrompt(), null);
assert.equal(await exports.cleanSupersededPublicCaches('tsl-business-public-v4'), 2);
assert(names.has('tsl-business-public-v4')); assert(names.has('other-app-cache')); assert(names.has('tsl-business-private-sentinel'));
assert.equal(await exports.cleanSupersededPublicCaches('tsl-business-public-v4'), 0);
const version = await exports.workerCacheName({active:{postMessage(data, ports) {
    assert.equal(data.type, 'PUBLIC_CACHE_STATUS');
    ports[0].postMessage({cache_name:'tsl-business-public-v4'}); ports[0].close();
}}});
assert.equal(version, 'tsl-business-public-v4');
assert.equal(await exports.workerCacheName(), null);
console.log('PASS: native install event retention, installation reset, scoped public-cache cleanup, current/private/unrelated cache preservation, and idempotent cleanup.');
