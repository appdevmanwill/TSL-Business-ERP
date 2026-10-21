import fs from 'node:fs';
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';

const require = createRequire(import.meta.url);
const ts = require('typescript');

function actualExports(file, start, end) {
  const source = fs.readFileSync(new URL(file, import.meta.url), 'utf8');
  const text = source.slice(source.indexOf(start), source.indexOf(end));
  assert.ok(text.length > 0);
  const compiled = ts.transpileModule(text, {compilerOptions:{module:ts.ModuleKind.CommonJS,target:ts.ScriptTarget.ES2022}}).outputText;
  const exports = {};
  new Function('exports', compiled)(exports);
  return exports;
}

const {summarizeAssetTotals} = actualExports('../resources/js/Pages/Assets/Index.tsx', 'export const summarizeAssetTotals', 'export default function');
const {formatMoney} = actualExports('../resources/js/Components/UI.tsx', 'export const minorToDecimal', 'export const Money:');
const maximum = Number.MAX_SAFE_INTEGER;
const totals = summarizeAssetTotals([
  {cost_minor: maximum, accumulated_depreciation_minor: maximum},
  {cost_minor: 2, accumulated_depreciation_minor: 0},
]);
assert.deepEqual(totals, {totalCost:'9007199254740993',totalDepr:'9007199254740991',netBookValue:'2'});
assert.match(formatMoney(totals.totalCost), /90,071,992,547,409\.93/);
assert.match(formatMoney(totals.totalDepr), /90,071,992,547,409\.91/);
assert.equal(formatMoney(totals.netBookValue), '₦0.02');
assert.deepEqual(summarizeAssetTotals([]), {totalCost:'0',totalDepr:'0',netBookValue:'0'});
assert.throws(() => summarizeAssetTotals([{cost_minor:maximum+1, accumulated_depreciation_minor:0}]));
console.log('PASS: exact asset register totals, cancellation, formatting, empty register and unsafe JSON input refusal.');
