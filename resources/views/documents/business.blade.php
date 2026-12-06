@php($layout['blocks'] = app(\App\Services\DocumentPresentationService::class)->ensureAcceptanceSection($layout['blocks'] ?? []))
@php($documentType = \App\Services\DocumentPresentationService::TITLES[$document->type] ?? 'Business Document')
@php($isDraft = $document->status === 'draft')
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $document->number }} · {{ $documentType }}</title>
<style>
@if(empty($pdf))
@font-face{font-family:'DejaVu Sans';font-style:normal;font-weight:normal;font-display:block;src:url('/fonts/DejaVuSans.ttf') format('truetype')}
@font-face{font-family:'DejaVu Sans';font-style:normal;font-weight:bold;font-display:block;src:url('/fonts/DejaVuSans-Bold.ttf') format('truetype')}
@endif
@page{margin:10mm 10mm 11mm}
*{box-sizing:border-box}body{font-family:DejaVu Sans,Arial,sans-serif;font-size:9px;line-height:1.35;color:#23344a;margin:0;background:white}
.document{width:190mm;margin:0 auto}.letterhead-wrap{text-align:center;line-height:0;margin-bottom:7px}.letterhead{max-width:100%;max-height:30mm;width:auto;height:auto;display:inline-block;vertical-align:top}
.letterhead-left{text-align:left}.letterhead-right{text-align:right}.document-type{font-size:14px;font-weight:bold}
.identity{width:100%;border-collapse:collapse;margin-bottom:8px}.identity td{vertical-align:top}.logo{max-width:120px;max-height:48px;object-fit:contain;margin-bottom:4px}
.company-name{font-size:16px;font-weight:bold;color:{{ $layout['theme_color'] }}}h1{font-size:16px;line-height:1.2;margin:9px 0 6px;color:{{ $layout['theme_color'] }};page-break-after:avoid;text-align:center;white-space:pre-line;overflow-wrap:break-word;word-wrap:break-word}
.muted{color:#627186}.right{text-align:right}.preline{white-space:pre-line;overflow-wrap:break-word;word-wrap:break-word}.meta{font-size:9px}
.customer{width:100%;border-collapse:collapse;margin:0 0 8px}.customer td{width:50%;vertical-align:top;padding:7px;background:#f3f6fa;border-bottom:2px solid {{ $layout['theme_color'] }}}
.label{font-size:8px;text-transform:uppercase;letter-spacing:.6px;color:#627186;margin-bottom:3px}
.items{width:100%;table-layout:fixed;border-collapse:collapse;margin-bottom:8px}.items thead{display:table-header-group}.items th{background:{{ $layout['theme_color'] }};color:white;font-size:8px;text-align:left;padding:5px;word-wrap:break-word}.items td{padding:3.5px 5px;border-bottom:1px solid #dce3ed;vertical-align:top;word-wrap:break-word}.items tr{page-break-inside:avoid}.items .numeric{text-align:right}.items .next-sheet{page-break-before:always}
.summary{width:47%;margin-left:auto;border-collapse:collapse;margin-bottom:7px;page-break-inside:avoid}.summary td{padding:3px 6px}.summary .grand td{border-top:2px solid {{ $layout['theme_color'] }};background:#f3f6fa;font-size:11px;font-weight:bold;padding:5px 6px}
.words{font-size:9px;border-top:1px solid #dce3ed;padding-top:5px;margin-bottom:7px;page-break-inside:avoid}.block{margin:5px 0;page-break-inside:avoid}.block h2{font-size:10px;color:{{ $layout['theme_color'] }};margin:0 0 3px}.block p{margin:2px 0}.payment-terms-label{font-weight:bold;color:{{ $layout['theme_color'] }}}
.banks{width:100%;border-collapse:collapse}.banks td{padding:5px;border:1px solid #dce3ed;vertical-align:top}.signature{display:inline-block;width:45%;vertical-align:top;margin:4px 3% 2px 0}.signature-image{width:26.2mm;height:10.6mm;object-fit:contain;display:block}.signature-space{height:10.6mm}.signature-line{border-top:1px solid #a3afbf;padding-top:4px;margin-top:4px}.footer{border-top:1px solid #dce3ed;color:#627186;font-size:7px;margin-top:6px;padding-top:4px;page-break-inside:avoid}.draft{font-size:9px;font-weight:bold;color:#946514;margin:3px 0}.legacy{border:1px solid #e2b94f;padding:6px;color:#71500c;margin-bottom:8px}
@if(empty($pdf))
@media screen{body{width:210mm;padding:10mm 10mm 11mm;margin:0 auto}}
@endif
@media print{body{padding:0}.document{max-width:none}}
</style></head><body><main class="document">
@if(!empty($warnings) && str_starts_with($warnings[0], 'Legacy document:'))<div class="legacy">{{ $warnings[0] }}</div>@endif
@php($artworkReplacesHeader = $layout['header_mode'] === 'artwork_replace' && $layout['letterhead_visible'] && !empty($snapshot['letterhead_data']))
@if($layout['letterhead_visible'] && !empty($snapshot['letterhead_data']))<div class="letterhead-wrap letterhead-{{ $layout['letterhead_align'] ?? 'center' }}"><img class="letterhead" src="{{ $snapshot['letterhead_data'] }}" alt="Company header artwork"></div>@endif
<table class="identity"><tr><td style="width:64%">
@if(!$artworkReplacesHeader)
@if($layout['logo_visible'] && !empty($snapshot['logo_data']))<img class="logo" src="{{ $snapshot['logo_data'] }}" alt="Company logo"><br>@endif
@if($layout['company_name_visible'])<div class="company-name">{{ $snapshot['company']['legal_name'] ?: $snapshot['company']['name'] }}</div>@endif
@if($layout['address_visible'])<div class="preline">{{ $snapshot['company']['address'] ?? '' }}</div>@endif
@if($layout['email_visible'] && !empty($snapshot['company']['email']))<div>{{ $snapshot['company']['email'] }}</div>@endif
@endif
@if($layout['phone_visible'] && !empty($snapshot['company']['phone']))<div>{{ $snapshot['company']['phone'] }}</div>@endif
@if($layout['tin_visible'] && !empty($snapshot['company']['tin']))<div>TIN: {{ $snapshot['company']['tin'] }}</div>@endif
@if($layout['vat_visible'] && !empty($snapshot['company']['vat_number']))<div>VAT No: {{ $snapshot['company']['vat_number'] }}</div>@endif
</td><td class="right"><strong>{{ $document->number }}</strong>
@if($isDraft)<div class="draft">DRAFT · FOR REVIEW</div>@endif
@if($document->status === 'cancelled')<div class="draft">CANCELLED</div>@endif
@if(($document->revision_number ?? 1) > 1)<div class="meta">Revision {{ $document->revision_number }}</div>@endif
<div class="meta">Issued: {{ $document->issue_date->format('d M Y') }}</div>
@if($document->due_date)<div class="meta">Due: {{ $document->due_date->format('d M Y') }}</div>@endif
<div class="meta">Currency: {{ $document->currency }}</div>
@if($document->reference && ($layout['reference_visible'] ?? true))<div class="meta">PO / Reference: {{ $document->reference }}</div>@endif
</td></tr></table>
<table class="customer"><tr><td><div class="label">{{ in_array($document->type, ['bill','purchase_credit']) ? 'Supplier' : 'Prepared for' }}</div>
<strong>{{ $snapshot['customer']['name'] ?? 'Walk-in / Unassigned customer' }}</strong>
@if(!empty($snapshot['customer']['contact_person']))<div>Attention: {{ $snapshot['customer']['contact_person'] }}</div>@endif
@if(!empty($snapshot['customer']['address']))<div class="preline">{{ $snapshot['customer']['address'] }}</div>@endif
@if(!empty($snapshot['customer']['email']))<div>{{ $snapshot['customer']['email'] }}</div>@endif
@if(!empty($snapshot['customer']['phone']))<div>{{ $snapshot['customer']['phone'] }}</div>@endif
@if($layout['tax_identity_visible'] && !empty($snapshot['customer']['tax_id']))<div>Customer Tax ID: {{ $snapshot['customer']['tax_id'] }}</div>@endif
</td><td class="right">
<div class="document-type">{{ $documentType }}</div>
@if($isDraft && in_array($document->type, ['quote','proforma']))<div class="muted">{{ $document->type === 'quote' ? 'Quotation for acceptance' : 'Proforma for payment planning' }}<br>No revenue posted by this document.</div>@endif

</td></tr></table>
@if(trim((string) $layout['title']) !== '')<h1>{{ $layout['title'] }}</h1>@endif
@php($columns = array_values(array_filter($layout['columns'], fn($column) => $column['visible'])))
@php($taxColumn = in_array('tax', array_column($columns, 'key'), true))
@php($lineVat = \App\Services\DocumentLineVat::applies($document))
<table class="items"><thead><tr>@foreach($columns as $column)<th class="{{ in_array($column['key'], ['quantity','unit_price','discount','tax','amount']) ? 'numeric' : '' }}" @if($column['key']==='description')style="width:{{ count($columns) > 6 ? '27' : '36' }}%"@endif>{{ $column['label'] }}</th>@endforeach</tr></thead><tbody>
@foreach($render_rows as $renderRow)@php($line = $renderRow['line'])<tr @if($renderRow['page_break'])class="next-sheet"@endif>@foreach($columns as $column)<td class="{{ in_array($column['key'], ['quantity','unit_price','discount','tax','amount']) ? 'numeric' : '' }}">
@if($renderRow['continuation'] && $column['key'] !== 'description')<span aria-hidden="true">-</span>@else
@switch($column['key'])
@case('description')@if($renderRow['continuation'])<span class="muted">Item continued</span><br>@endif<span class="preline">{{ $renderRow['description'] }}</span>@if(!$taxColumn && !$renderRow['continuation'] && ($lineVat || $line->source_line_id))<br><small>{{ $line->metadata['tax']['code'] ?? 'No VAT' }}</small>@endif @break
@case('brand'){{ $line->brand }}@break
@case('uom'){{ $line->uom }}@break
@case('quantity'){{ rtrim(rtrim($line->quantity, '0'), '.') }}@break
@case('unit_price'){{ $money($line->unit_price_minor) }}@break
@case('discount'){{ \App\Services\Money::toDecimal(\App\Services\Money::multiply(10000, $line->discount_rate)) }}%@break
@case('tax'){{ $money($line->tax_minor) }}@if($lineVat || $line->source_line_id)<br><small>{{ $line->metadata['tax']['code'] ?? 'No VAT' }}</small>@endif @break
@case('amount'){{ $money($line->subtotal_minor) }}@break
@default{{ $line->metadata['custom_values'][substr($column['key'], 7)] ?? '' }}
@endswitch
@endif
</td>@endforeach</tr>@endforeach
</tbody></table>
@php($adjustments = $document->metadata['document_adjustments'] ?? [])
<table class="summary">
<tr><td>Subtotal</td><td class="right">{{ $money((int)($adjustments['gross_subtotal_minor'] ?? $document->subtotal_minor)) }}</td></tr>
@if(($adjustments['discount_minor'] ?? 0) > 0)<tr><td>Discount</td><td class="right">-{{ $money((int)$adjustments['discount_minor']) }}</td></tr>@endif
<tr><td>VAT / Tax</td><td class="right">{{ $money($document->tax_minor) }}</td></tr>
<tr class="grand"><td>Grand total · {{ $document->currency }}</td><td class="right">{{ $money($document->total_minor) }}</td></tr>
@if(in_array($document->type, ['invoice', 'bill']) && in_array($document->status, ['posted', 'paid']))
@php($paidMinor = (int) ($payment_status['paid_minor'] ?? 0))
<tr><td>Amount paid</td><td class="right">{{ $money($paidMinor) }}</td></tr>
<tr><td>Outstanding</td><td class="right">{{ $money($document->balance_minor) }}</td></tr>
<tr><td colspan="2" class="right">{{ $payment_status['paid_percentage'] ?? '0.00' }}% Paid · {{ $payment_status['outstanding_percentage'] ?? '100.00' }}% Outstanding</td></tr>
@if(($payment_status['credited_minor'] ?? 0) > 0)<tr><td>Credit applied</td><td class="right">{{ $money((int)$payment_status['credited_minor']) }}</td></tr>@endif
@endif
</table>
@if($layout['amount_words_visible'])<div class="words"><strong>Amount in words:</strong> {{ $amount_words }}</div>@endif
@foreach($layout['blocks'] as $block)@if($block['visible'])<section class="block" style="text-align:{{ $block['align'] }}">
@switch($block['key'])
@case('payment_terms')@if($payment_schedule || !empty($snapshot['payment_terms']['text']))<p class="preline"><span class="payment-terms-label">Payment Terms:</span> {{ $snapshot['payment_terms']['text'] }}@if($payment_schedule) @foreach($payment_schedule as $stage){{ $stage['label'] }}: {{ $stage['percentage'] }}% · {{ $document->currency }} {{ $money($stage['amount_minor']) }}{{ !$loop->last ? '; ' : '' }}@endforeach @endif</p>@endif @break
@case('banks')@if(!empty($snapshot['banks']))<h2>Payment bank details</h2><table class="banks"><tr>@foreach($snapshot['banks'] as $bank)<td><strong>{{ $bank['bank_name'] ?: $bank['name'] }}</strong><br>{{ $bank['name'] }}<br>Account: {{ $bank['account_number'] ?: 'Contact us for account details' }}<br>Currency: {{ $bank['currency'] }}</td>@endforeach</tr></table>@endif @break
@case('notes')@if($document->notes)<h2>Notes</h2><p class="preline">{{ $document->notes }}</p>@endif @break
@case('terms')@if($document->terms)<h2>Terms &amp; conditions</h2><p class="preline">{{ $document->terms }}</p>@endif @break
@case('signatories')<h2>Acceptance &amp; authorised signature</h2>
@if(in_array($document->type, ['quote','proforma']))<div class="signature"><div class="signature-space"></div><div class="signature-line"><strong>Client’s representative</strong><br>Name / date</div></div>@endif
@if($document->signature_confirmation && !empty($snapshot['signatories']))
@foreach($snapshot['signatories'] as $signatory)<div class="signature">@if(!empty($signatory['signature_data']))<img class="signature-image" src="{{ $signatory['signature_data'] }}" alt="Authorised signature">@else<div class="signature-space"></div>@endif<div class="signature-line"><strong>{{ $signatory['name'] }}</strong>@if(!empty($signatory['title']))<br>{{ $signatory['title'] }}@endif<br>Signed {{ \Carbon\CarbonImmutable::parse($document->signature_confirmation['signed_at'] ?? $document->signature_confirmation['confirmed_at'])->format('d M Y H:i') }}</div></div>@endforeach
@else<div class="signature"><div class="signature-space"></div><div class="signature-line"><strong>Authorised signature</strong>@if($isDraft)<br>Pending Signature @endif</div></div>@endif @break
@endswitch</section>@endif @endforeach
<footer class="footer">@if($layout['company_name_visible'] && !$artworkReplacesHeader){{ $snapshot['company']['name'] }} · @endif{{ $document->number }} · {{ $documentType }} @if($document->status === 'draft') · Draft for review @endif</footer>
</main></body></html>
