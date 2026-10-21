import fs from 'node:fs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';

const require = createRequire(import.meta.url);
const ts = require('typescript');
const React = require('react');
const {renderToStaticMarkup} = require('react-dom/server');
const source = fs.readFileSync(new URL('../resources/js/Components/UI.tsx', import.meta.url), 'utf8');

// Exercise the actual exported implementation without mounting Inertia or booting a database.
function loadSegment(start, end, names = [], values = []) {
  const text = source.slice(source.indexOf(start), source.indexOf(end));
  assert.ok(text.length > 0, 'Expected shared component source was found.');
  const compiled = ts.transpileModule(text, {compilerOptions:{module:ts.ModuleKind.CommonJS,target:ts.ScriptTarget.ES2022,jsx:ts.JsxEmit.React}}).outputText;
  const exports = {};
  new Function('exports', 'React', ...names, compiled)(exports, React, ...values);
  return exports;
}

const money = loadSegment('/** Convert an integer', 'export const Money:');
for (const [input, expected] of [[0,'0.00'],[1,'0.01'],[-1,'-0.01'],['9007199254740991','90071992547409.91'],['-9007199254740991','-90071992547409.91']]) {
  assert.equal(money.minorToDecimal(input), expected);
}
assert.throws(() => money.minorToDecimal(Number.MAX_SAFE_INTEGER + 1));
assert.equal(money.decimalToMinor('90071992547409.91'), 9007199254740991n);
assert.equal(money.decimalToMinor('-0.01'), -1n);
assert.equal(money.decimalToMinor('1e3'), null);
assert.equal(money.decimalToMinor('1.001'), null);
assert.match(money.formatMoney('9007199254740991', 'NGN'), /90,071,992,547,409\.91/);
assert.match(money.formatMoney('-1', 'USD'), /-.*0\.01/);
let localeAssertions = 0;
for (const locale of ['en-NG', 'en-GB', 'en-US']) {
  for (const currency of ['NGN', 'USD', 'GBP']) {
    for (const minor of [0, 123456, -123456]) {
      assert.equal(money.formatMoney(minor, currency, true, locale),
        new Intl.NumberFormat(locale, {style:'currency',currency,minimumFractionDigits:2,maximumFractionDigits:2}).format(minor / 100));
      localeAssertions++;
    }
  }
  assert.match(money.formatMoney('9007199254740991', 'NGN', true, locale), /90,071,992,547,409\.91/);
  assert.match(money.formatMoney('-9007199254740991', 'NGN', true, locale), /-.*90,071,992,547,409\.91/);
  localeAssertions += 2;
}

const iconNames = ['Clock','CheckCircle','XCircle','AlertTriangle','Lock','Unlock','Sparkles'];
const badges = loadSegment('export const StatusBadge:', '/* -------------------------------------------------------------\n * Title', iconNames, iconNames.map(() => () => React.createElement('i')));
for (const [status, expected] of [['active','badge-success'],['inactive','badge-warning'],['balanced','badge-success'],['unbalanced','badge-danger'],['incomplete','badge-warning'],['unmapped','badge-warning']]) {
  assert.match(renderToStaticMarkup(React.createElement(badges.StatusBadge,{value:status})), new RegExp(expected));
}
const pagination = loadSegment('export const Pagination:', '/* -------------------------------------------------------------\n * Accessible Modal', ['Link'], [({children,...props})=>React.createElement('a',props,children)]);
const markup=renderToStaticMarkup(React.createElement(pagination.Pagination,{p:{last_page:2,links:[{url:'/reports?page=2',active:false,label:'<img src=x onerror=alert(1)>'},{url:null,active:false,label:'<script>alert(1)</script>'}]}}));
assert.ok(!markup.includes('<img') && !markup.includes('<script>'));
assert.ok(markup.includes('&lt;img') && markup.includes('&lt;script&gt;'));
console.log(`PASS: ${20 + localeAssertions} monetary-formatting, localization, input-validation, financial-status and plain-text pagination assertions.`);
