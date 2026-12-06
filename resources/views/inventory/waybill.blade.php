<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Delivery waybill {{ $number }}</title>
    <style>
        @page { size: A4; margin: 18mm; }
        body { font: 16px/1.5 system-ui, sans-serif; color: #17283f; margin: 1.5rem auto; max-width: 46rem; padding: 0 1rem; }
        header { border-bottom: 2px solid #17283f; margin: 1.5rem 0; padding-bottom: 1rem; }
        h1 { line-height: 1.2; margin: 0 0 .35rem; }
        p, td { overflow-wrap: anywhere; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border-bottom: 1px solid #b9c4d1; text-align: left; vertical-align: top; padding: .65rem .25rem; }
        td ul { margin: .25rem 0 0; padding-left: 1.25rem; }
        .quantity { text-align: right; }
        .signatures { display: grid; grid-template-columns: 1fr 1fr; gap: 2rem; margin-top: 3rem; }
        .signatures p { border-top: 1px solid #17283f; padding-top: .5rem; }
        @media print {
            body { margin: 0; padding: 0; }
            .screen { display: none; }
            tr, li, .signatures { break-inside: avoid; }
        }
    </style>
</head>
<body>
    <div class="screen">Use your browser’s print menu to print or save this waybill as a PDF.</div>
    <header>
        <h1>Delivery waybill</h1>
        <strong>{{ $company->name }}</strong> · {{ $number }}
    </header>
    <p><strong>Dispatch date</strong> {{ $operation->movement_date->toDateString() }}</p>
    <p><strong>Dispatch from</strong> {{ $operation->item_snapshot['warehouse'] }}</p>
    <p><strong>Recipient and destination</strong> {{ $operation->destination }}</p>
    <p><strong>Delivery reference</strong> {{ $operation->reference }}</p>
    @if ($operation->item_snapshot['invoice_number'])
        <p><strong>Invoice</strong> {{ $operation->item_snapshot['invoice_number'] }}</p>
    @endif
    <table>
        <thead><tr><th scope="col">SKU</th><th scope="col">Item</th><th scope="col" class="quantity">Quantity</th></tr></thead>
        <tbody>
            @foreach ($items as $item)
                <tr>
                    <td>{{ $item->item_snapshot['sku'] }}</td>
                    <td>
                        {{ $item->item_snapshot['name'] }}
                        @if ($item->serial_entries)
                            <div><strong>Serial numbers</strong></div>
                            <ul>
                                @foreach ($item->serial_entries as $unit)
                                    <li>{{ $unit['serial_number'] }}</li>
                                @endforeach
                            </ul>
                        @endif
                    </td>
                    <td class="quantity">{{ rtrim(rtrim(\App\Services\Money::toDecimal($item->quantity_units, 4), '0'), '.') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <div class="signatures"><p>Delivered by</p><p>Received by and date</p></div>
</body>
</html>
