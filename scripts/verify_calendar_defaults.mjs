import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import vm from 'node:vm';

const require = createRequire(import.meta.url);
const ts = require('typescript');
const source = readFileSync(new URL('../resources/js/calendar.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, {compilerOptions:{module:ts.ModuleKind.CommonJS,target:ts.ScriptTarget.ES2022}}).outputText;
const exports = {};
vm.runInNewContext(compiled, {exports,Intl,Date,RangeError});
const today = (zone, instant) => exports.companyToday(zone, new Date(instant));
assert.equal(today('Africa/Lagos','2026-10-20T23:30:00Z'),'2026-10-21');
assert.equal(today('America/Los_Angeles','2026-10-21T00:30:00Z'),'2026-10-20');
assert.equal(today('Pacific/Kiritimati','2026-12-31T12:30:00Z'),'2027-01-01');
assert.equal(today('America/New_York','2026-11-01T05:30:00Z'),'2026-11-01');
assert.equal(today('America/New_York','2026-11-01T06:30:00Z'),'2026-11-01');
assert.equal(today(undefined,'2026-10-20T23:30:00Z'),'2026-10-21');
assert.equal(today('invalid/legacy-zone','2026-10-20T23:30:00Z'),'2026-10-21');
for(const name of ['Accounting/Index','Assets/Index','Documents/Form','Migration/Show','Payments/Index','Transactions/Index']){
  const page=readFileSync(new URL('../resources/js/Pages/'+name+'.tsx',import.meta.url),'utf8');
  assert(page.includes('companyToday(company?.timezone)'),name+' must use selected company zone');
  assert(!/toISOString\(\)\.slice\(0,\s*10\)/.test(page),name+' must not default financial dates from UTC');
}
console.log('PASS: seven calendar boundary/fallback cases and all six financial form callers.');
