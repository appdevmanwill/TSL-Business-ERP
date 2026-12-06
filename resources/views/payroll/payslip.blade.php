<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Payslip</title>
    <style>
        @page { margin: 2cm; }
        body { color: #14243a; font: 11pt "DejaVu Sans", sans-serif; }
        h1 { font-size: 22pt; margin-bottom: .25em; }
        p { margin: .5em 0; }
        table { width: 100%; border-collapse: collapse; margin: 1.4em 0; }
        th, td { border-bottom: 1px solid #d7dfe9; padding: .55em; text-align: left; }
        td:last-child, th:last-child { text-align: right; }
        .total { background: #ecf3f9; font-weight: bold; }
        .status { font-weight: bold; color: #8d351c; }
    </style>
</head>
<body>
    <h1>Payslip</h1>
    <p>{{ $company->name }}</p>
    <p>{{ $line->breakdown['employee']['name'] }} · {{ $line->breakdown['employee']['employee_no'] }}</p>
    <p>Pay period {{ $run->period_start }} to {{ $run->period_end }}</p>
    @if($run->status === 'reversed')
        <p class="status">Reversed on {{ $run->reversal_on }}</p>
    @elseif($run->status === 'reversal_pending')
        <p class="status">A correction is awaiting review.</p>
    @endif
    @php($amounts = $line->breakdown['amounts'])
    <table>
        <thead><tr><th>Pay and employee deductions</th><th>NGN</th></tr></thead>
        <tbody>
        @if($line->breakdown['method'] === 'calculated')
            @foreach(['basic_salary_minor' => 'Basic pay', 'housing_minor' => 'Housing', 'transport_minor' => 'Transport', 'allowance_minor' => 'Fixed allowances'] as $key => $label)
                @if($line->breakdown['structure'][$key])
                    <tr><td>{{ $label }}</td><td>{{ \App\Services\Money::toDecimal($line->breakdown['structure'][$key]) }}</td></tr>
                @endif
            @endforeach
            @if($line->breakdown['extra_earnings_minor'])
                <tr><td>Extra cash earnings</td><td>{{ \App\Services\Money::toDecimal($line->breakdown['extra_earnings_minor']) }}</td></tr>
            @endif
        @endif
        <tr><td>Gross pay</td><td>{{ \App\Services\Money::toDecimal($line->gross_minor) }}</td></tr>
        @foreach(['paye' => 'PAYE', 'pension_employee' => 'Employee pension', 'nhf' => 'National Housing Fund'] as $key => $label)
            <tr><td>{{ $label }}</td><td>{{ \App\Services\Money::toDecimal($amounts[$key]) }}</td></tr>
        @endforeach
        <tr><td>Total deductions</td><td>{{ \App\Services\Money::toDecimal($line->deductions_minor) }}</td></tr>
        <tr class="total"><td>Net pay accrued</td><td>{{ \App\Services\Money::toDecimal($line->net_minor) }}</td></tr>
        </tbody>
    </table>
    <p>Payroll statement. Payment confirmation is issued separately.</p>
</body>
</html>
