<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Request for quotation {{ $rfq->number }}</title>
    <style>
        body { max-width: 52rem; margin: 2rem auto; padding: 0 1rem; font: 1rem/1.5 system-ui, sans-serif; }
        h1 { line-height: 1.2; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border-bottom: 1px solid #888; padding: .5rem; text-align: left; vertical-align: top; }
        .description { overflow-wrap: anywhere; }
        @media print { button { display: none; } tr { break-inside: avoid; } }
    </style>
</head>
<body>
    <p>{{ $company->name }}</p>
    <h1>Request for quotation {{ $rfq->number }}</h1>
    <p>Issued {{ $rfq->requested_on->toDateString() }}@if($rfq->responses_due_on) · Responses due {{ $rfq->responses_due_on->toDateString() }}@endif</p>
    <table>
        <thead><tr><th scope="col">Item or service</th><th scope="col">Quantity</th><th scope="col">Unit</th></tr></thead>
        <tbody>
            @foreach($rfq->lines as $line)
                <tr>
                    <td class="description">{{ $line->description }}</td>
                    <td>{{ rtrim(rtrim(\App\Services\Money::toDecimal($line->quantity_units, 4), '0'), '.') }}</td>
                    <td>{{ $line->uom }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <p>Include your quote reference, currency, unit prices, taxes, validity and estimated delivery date. Reference {{ $rfq->number }} in your response.</p>
</body>
</html>
