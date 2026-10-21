import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import vm from 'node:vm';
import test from 'node:test';

const require = createRequire(import.meta.url);
const ts = require('typescript');
const source = readFileSync(new URL('../resources/js/privacy.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.CommonJS } }).outputText;

function originHarness() {
  const values = new Map();
  const tabs = new Set();
  let serial = 0;
  let writes = 0;
  function openTab(sessionValues = new Map()) {
    const events = new Map();
    const routerEvents = new Map();
    const tab = { reloads: 0, clears: 0, replacements: [], online: true, sessionValues };
    const add = (name, callback) => {
      const callbacks = events.get(name) || new Set();
      callbacks.add(callback);
      events.set(name, callbacks);
    };
    const remove = (name, callback) => events.get(name)?.delete(callback);
    const router = {
      clearHistory: () => tab.clears++,
      on: (name, callback) => { routerEvents.set(name, callback); return () => routerEvents.delete(name); },
    };
    const window = { addEventListener: add, removeEventListener: remove,
      navigator: { get onLine() { return tab.online; } },
      location: { reload: () => tab.reloads++, replace: path => tab.replacements.push(path) } };
    const document = { visibilityState: 'visible', addEventListener: add, removeEventListener: remove };
    const localStorage = {
      getItem: key => values.get(key) ?? null,
      setItem: (key, value) => {
        values.set(key, value); writes++;
        for (const other of tabs) if (other !== tab) other.dispatch('storage', { key, newValue: value });
      },
    };
    const sessionStorage = { getItem: key => sessionValues.get(key) ?? null,
      setItem: (key, value) => sessionValues.set(key, value), removeItem: key => sessionValues.delete(key) };
    const exports = {};
    vm.runInNewContext(compiled, { exports, require: name => {
      assert.equal(name, '@inertiajs/react'); return { router };
    }, window, document, localStorage, sessionStorage, crypto: { randomUUID: () => 'synthetic-nonce-' + (++serial) } });
    Object.assign(tab, {
      start: flags => exports.startPrivacyBoundaryProtection(flags),
      success: clearHistory => routerEvents.get('success')?.({ detail: { page: { clearHistory } } }),
      exception: failure => {
        const event = { detail: { exception: failure }, defaultPrevented: false,
          preventDefault() { this.defaultPrevented = true; } };
        routerEvents.get('exception')?.(event);
        return event.defaultPrevented;
      },
      dispatch: (name, event = {}) => { for (const callback of events.get(name) || []) callback(event); },
      close: () => tabs.delete(tab),
    });
    tabs.add(tab);
    return tab;
  }
  return { openTab, get writes() { return writes; }, values };
}

test('auth/company boundary discards another tab history and reloads once', () => {
  const origin = originHarness();
  const first = origin.openTab(); first.start({ clearHistory: false });
  const second = origin.openTab(); second.start({ clearHistory: false });
  first.success(true);
  assert.equal(second.clears, 1);
  assert.equal(second.reloads, 1);
  assert.equal(first.reloads, 0);
  second.dispatch('storage', { key: 'tsl-privacy-boundary', newValue: origin.values.get('tsl-privacy-boundary') });
  assert.equal(second.reloads, 1);
});

test('reload acknowledgement prevents cross-tab rebroadcast loops', () => {
  const origin = originHarness();
  const first = origin.openTab(); first.start({ clearHistory: false });
  const second = origin.openTab(); const stop = second.start({ clearHistory: false });
  first.success(true);
  const writes = origin.writes;
  stop(); second.close();
  const reloaded = origin.openTab(second.sessionValues);
  reloaded.start({ clearHistory: true });
  assert.equal(origin.writes, writes);
  assert.equal(first.reloads, 0);
});

test('ordinary visits do not invalidate other tabs', () => {
  const origin = originHarness();
  const first = origin.openTab(); first.start({ clearHistory: false });
  const second = origin.openTab(); second.start({ clearHistory: false });
  first.success(false);
  assert.equal(origin.writes, 0);
  assert.equal(second.reloads, 0);
});

test('a frozen page invalidates on pageshow after missing the boundary event', () => {
  const origin = originHarness();
  const first = origin.openTab(); first.start({ clearHistory: false });
  origin.values.set('tsl-privacy-boundary', 'synthetic-unobserved-boundary');
  first.dispatch('pageshow');
  assert.equal(first.clears, 1);
  assert.equal(first.reloads, 1);
});

test('cleanup detaches storage and navigation listeners', () => {
  const origin = originHarness();
  const first = origin.openTab(); const stop = first.start({ clearHistory: false });
  stop();
  first.dispatch('storage', { key: 'tsl-privacy-boundary', newValue: 'synthetic-after-cleanup' });
  first.success(true);
  assert.equal(first.reloads, 0);
  assert.equal(origin.writes, 0);
  first.online = false;
  assert.equal(first.exception({ code: 'ERR_NETWORK' }), false);
  assert.deepEqual(first.replacements, []);
});

test('offline Inertia network rejection clears history and opens only the public offline page', () => {
  const tab = originHarness().openTab(); tab.start({}); tab.online = false;
  assert.equal(tab.exception({ code: 'ERR_NETWORK' }), true);
  assert.equal(tab.clears, 1);
  assert.deepEqual(tab.replacements, ['/offline.html']);
});

test('online network and offline response or programming errors are not suppressed', () => {
  const tab = originHarness().openTab(); tab.start({});
  assert.equal(tab.exception({ code: 'ERR_NETWORK' }), false);
  tab.online = false;
  assert.equal(tab.exception({ code: 'ERR_NETWORK', response: { status: 500 } }), false);
  assert.equal(tab.exception(new TypeError('Synthetic programming error')), false);
  assert.equal(tab.clears, 0);
  assert.deepEqual(tab.replacements, []);
});
