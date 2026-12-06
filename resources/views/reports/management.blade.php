<!doctype html>
<html><head><meta charset="utf-8"><style>
body{font-family:DejaVu Sans;color:#10213d;font-size:10px}h1{color:#12385e}table{width:100%;border-collapse:collapse;margin-bottom:18px}th{background:#12385e;color:white}th,td{padding:6px;border-bottom:1px solid #dbe5f1}tr{page-break-inside:avoid}.right{text-align:right}.page{page-break-before:always}.total{font-weight:bold;background:#f0f5fa}.note{color:#53657a}
</style></head><body>
<h1>TSL Business — Management Accounts</h1><h2>{{ $company->name }}</h2><p>{{ $from }} to {{ $to }} · {{ $company->base_currency }}</p><p class="note">Derived from posted journals. Prepared for management review; AI is not used for these computations.</p>
<h2>Income Statement</h2><table><thead><tr><th>Account</th><th>Amount</th></tr></thead><tbody>
@foreach($income['sections'] as $key => $section)
@foreach($section['rows'] as $row)
<tr><td>{{ $row['code'] }} · {{ $row['name'] }}</td><td class="right">{{ \App\Services\Money::toDecimal($row['balance_minor']) }}</td></tr>
@endforeach
<tr class="total"><td>{{ $section['label'] }}</td><td class="right">{{ \App\Services\Money::toDecimal($section['total_minor']) }}</td></tr>
@if($key === 'gross_profit')
<tr><td>Gross margin</td><td class="right">{{ $income['gross_margin_percent'] === null ? 'Unavailable' : number_format($income['gross_margin_percent'], 1, '.', '').'%' }}</td></tr>
@endif
@endforeach
</tbody></table>
<section class="page"><h2>Balance Sheet as at {{ $to }}</h2><table><thead><tr><th>Category / Account</th><th>Amount</th></tr></thead><tbody>
@foreach(['asset','liability','equity'] as $type)@foreach($balance[$type] as $x)<tr><td>{{ ucfirst($type) }}: {{ $x['name'] }}</td><td class="right">{{ \App\Services\Money::toDecimal($x['balance_minor']) }}</td></tr>@endforeach @endforeach
@foreach(['assets_minor'=>'Total assets','liabilities_minor'=>'Total liabilities','current_earnings_minor'=>'Current earnings','prior_earnings_minor'=>'Prior unclosed earnings','equity_minor'=>'Total equity including earnings'] as $key=>$label)<tr class="total"><td>{{ $label }}</td><td class="right">{{ \App\Services\Money::toDecimal($balance[$key]) }}</td></tr>@endforeach
</tbody></table><p>Balance check: {{ $balance['balanced'] ? 'PASS' : 'FAIL — review required' }}</p></section>
<section class="page"><h2>Cash Flow</h2><table><thead><tr><th>Movement</th><th>Amount</th></tr></thead><tbody>
@foreach(['opening_cash_minor'=>'Opening cash','operating'=>'Operating','investing'=>'Investing','financing'=>'Financing','unclassified'=>'Unclassified — review required','net_cash_flows_minor'=>'Net cash flows','exchange_effect_minor'=>'Effect of exchange rates on cash','net_change_minor'=>'Net change','closing_cash_minor'=>'Closing cash'] as $key=>$label)<tr><td>{{ $label }}</td><td class="right">{{ \App\Services\Money::toDecimal($cashflow[$key]) }}</td></tr>@endforeach
</tbody></table><p>Cash movement reconciliation: {{ $cashflow['reconciled'] ? 'PASS' : 'FAIL' }}.</p><p class="note">{{ $cashflow['classification_complete'] ? 'Classification follows the chart of accounts.' : 'Mixed or unclassified entries require accountant review before category acceptance.' }}</p></section>
<section class="page"><h2>Trial Balance</h2><table><thead><tr><th>Code</th><th>Account</th><th>Debit</th><th>Credit</th></tr></thead><tbody>
@foreach($trial_balance as $x)<tr><td>{{ $x['code'] }}</td><td>{{ $x['name'] }}</td><td class="right">{{ \App\Services\Money::toDecimal($x['debit_minor']) }}</td><td class="right">{{ \App\Services\Money::toDecimal($x['credit_minor']) }}</td></tr>@endforeach
<tr class="total"><td colspan="2">Totals</td><td class="right">{{ \App\Services\Money::toDecimal(\App\Domain\Accounting\SupportedMinor::sum(array_column($trial_balance,'debit_minor'))) }}</td><td class="right">{{ \App\Services\Money::toDecimal(\App\Domain\Accounting\SupportedMinor::sum(array_column($trial_balance,'credit_minor'))) }}</td></tr>
</tbody></table></section></body></html>
