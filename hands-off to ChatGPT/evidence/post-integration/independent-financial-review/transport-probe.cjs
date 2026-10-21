const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = 'C:/Users/NTK/Projects/TSL-Nsikan/TSL_Business_Laravel';
const ts = require(path.join(source,'node_modules/typescript'));
const dto = JSON.parse(fs.readFileSync(path.join(__dirname,'php-probe.json'),'utf8').replace(/^\uFEFF/,''));
const ui = fs.readFileSync(path.join(source,'resources/js/Components/UI.tsx'),'utf8');
const fragment = ui.slice(ui.indexOf('export const minorToDecimal'),ui.indexOf('export const Money:'));
const js = ts.transpileModule(fragment,{compilerOptions:{target:ts.ScriptTarget.ES2020,module:ts.ModuleKind.CommonJS}}).outputText;
const ctx = {exports:{},Intl,BigInt};
vm.runInNewContext(js,ctx);
const {formatMoney} = ctx.exports;
const p = dto.exact_balance_payload;
const combined = p.liabilities_minor+p.equity_minor;
const findings = {
 probe:'Actual UI formatter loaded from canonical source; numeric JSON parsed by native Node; no browser/server/database',
 unsafeAggregate:{parsedLiabilities:p.liabilities_minor,liabilitiesSafe:Number.isSafeInteger(p.liabilities_minor),individualLiabilityDisplay:formatMoney(p.liabilities_minor),exactCombinedMinor:dto.exact_combined_minor,clientCombinedMinor:combined,clientCombinedIsSafe:Number.isSafeInteger(combined),clientCombinedDisplay:formatMoney(combined),expectedCombinedDisplay:formatMoney(dto.exact_combined_minor),silentWrongCombinedTotal:combined!==dto.exact_combined_minor},
 contraRows:{actualRevenue:dto.contra_statement.revenue,displayedRevenueRow:formatMoney(dto.contra_statement.rev[0].balance_minor),expectedRevenueRow:formatMoney(dto.contra_statement.revenue),actualExpenses:dto.contra_statement.expenses,displayedExpenseRow:formatMoney(dto.contra_statement.exp[0].balance_minor),expectedExpenseRow:formatMoney(dto.contra_statement.expenses)},
};
fs.writeFileSync(path.join(__dirname,'node-probe.json'),JSON.stringify(findings,null,2)+'\n');
console.log(JSON.stringify(findings,null,2));
