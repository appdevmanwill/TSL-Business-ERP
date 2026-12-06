<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Transaction register — {{ $company->name }}</title>
<style>
@page{margin:16mm 12mm 17mm}body{font-family:DejaVu Sans,sans-serif;font-size:8px;line-height:1.5;color:#23344a}h1{font-size:21px;color:#12385e;margin:0 0 4px}h2{font-size:13px;margin:18px 0 8px}.muted{color:#627186}.scope{font-size:9px;margin-bottom:14px}.summary,.transactions{width:100%;border-collapse:collapse;table-layout:fixed}.summary th,.transactions th{background:#12385e;color:white;padding:6px;text-align:left;font-size:8px}.summary td,.transactions td{padding:6px;border-bottom:1px solid #dce3ed;vertical-align:top;word-wrap:break-word}.transactions thead{display:table-header-group}.transactions tr,.summary tr{page-break-inside:avoid}.numeric{text-align:right!important}.detail{font-size:7px;color:#627186}.description{white-space:pre-line}.notice{background:#f2f6fa;padding:9px;margin:12px 0;font-size:8px}.footer{position:fixed;bottom:-10mm;left:0;right:0;border-top:1px solid #dce3ed;padding-top:4px;font-size:7px;color:#627186}.page:after{content:counter(page)}
</style></head><body>
<footer class="footer">{{ $company->name }} · Transaction register · Generated {{ $generatedAt }} <span style="float:right">Page <span class="page"></span></span></footer>
<h1>Income &amp; expense transaction register</h1><strong>{{ $company->name }}</strong>
<div class="scope">Generated {{ $generatedAt }} · {{ count($rows) }} transactions<br>
@foreach($filterLabels as $label => $value)<strong>{{ $label }}:</strong> {{ $value }}{{ !$loop->last ? ' · ' : '' }}@endforeach
</div>
<h2>Cash movements by original currency</h2>
<table class="summary"><thead><tr><th>Currency</th><th>Transactions</th><th class="numeric">Income incl. tax</th><th class="numeric">Expense incl. tax</th><th class="numeric">Net movement</th></tr></thead><tbody>
@forelse($summary as $group)<tr><td>{{ $group['currency'] }}</td><td>{{ $group['count'] }}</td><td class="numeric">{{ $money($group['income_minor']) }}</td><td class="numeric">{{ $money($group['expense_minor']) }}</td><td class="numeric">{{ $money($group['net_minor']) }}</td></tr>@empty<tr><td colspan="5">No transactions match these filters.</td></tr>@endforelse
</tbody></table>
<div class="notice">Original currencies are summarized separately. Amounts include tax and show the original transaction movement, not profit. Base totals use the saved exchange rate; later default rates do not change them. This register covers quick income and expense entries. Invoices, bills, payments and separate journal reversals are not netted into it. Account/contact/project names reflect current company records.</div>
<h2>Transaction detail</h2>
<table class="transactions"><thead><tr><th style="width:10%">Date / number</th><th style="width:26%">Description / classification</th><th style="width:5%">Type</th><th style="width:5%">Currency</th><th style="width:9%" class="numeric">Subtotal</th><th style="width:7%" class="numeric">Tax</th><th style="width:10%" class="numeric">Total incl. tax</th><th style="width:11%" class="numeric">Saved rate</th><th style="width:17%" class="numeric">Total {{ $company->base_currency }}</th></tr></thead><tbody>
@forelse($rows as $row)<tr><td>{{ $row['date'] }}<br><strong>{{ $row['number'] }}</strong><br><span class="detail">{{ $row['status'] }}</span></td>
<td><strong class="description">{{ $row['description'] }}</strong>
@if($row['reference'])<div>Ref: {{ $row['reference'] }}</div>@endif
<div class="detail">Category: {{ $row['category'] }}<br>Cash/bank: {{ $row['cash_account'] }}
@if($row['contact'])<br>Contact: {{ $row['contact'] }}@endif
@if($row['project'])<br>Project: {{ $row['project'] }}@endif
<br>Source: {{ $row['source'] }}
@if($showCreators && $row['creator'])<br>Created by: {{ $row['creator'] }}@endif
@if($showJournals && $row['journal'])<br>Original journal: {{ $row['journal'] }}@endif
</div></td><td>{{ ucfirst($row['type']) }}</td><td>{{ $row['currency'] }}</td>
<td class="numeric">{{ $money($row['subtotal_minor']) }}</td><td class="numeric">{{ $money($row['tax_minor']) }}</td><td class="numeric">{{ $money($row['total_minor']) }}</td><td class="numeric">{{ $row['rate'] }}</td><td class="numeric">{{ $money($row['base_total_minor']) }}</td></tr>
@empty<tr><td colspan="9">No transactions match these filters.</td></tr>@endforelse
</tbody></table>
</body></html>
