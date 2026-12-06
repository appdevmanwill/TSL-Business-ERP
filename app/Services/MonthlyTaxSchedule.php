<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\Company;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MonthlyTaxSchedule
{
    public const VAT_SOURCES = ['business_document', 'quick_transaction', 'quick_transaction_reversal'];

    public function dates(Company $company, array $filters): array
    {
        $today = $company->localNow()->toDateString();
        $month = $filters['month'] ?? substr($today, 0, 7);
        $start = $month.'-01';
        $asOf = $filters['as_of'] ?? $today;
        if ($start > $today || $asOf < $start || $asOf > $today) {
            throw ValidationException::withMessages(['month' => 'Choose a month through today and a reconciliation date between its start and today.']);
        }
        $end = CarbonImmutable::parse($start)->endOfMonth()->toDateString();

        return ['month' => $month, 'start' => $start, 'end' => $end, 'through' => min($asOf, $end), 'as_of' => $asOf, 'today' => $today];
    }

    public function vatControls(int $company): EloquentBuilder
    {
        $withholding = DB::table('withholding_rules')->where('company_id', $company)->select('account_id');
        $taxCodes = DB::table('tax_codes')->where('company_id', $company);
        $postedVat = $this->ledger($company)->whereIn('j.source_type', self::VAT_SOURCES)->select('l.account_id');

        return Account::where('company_id', $company)->where('subtype', 'tax')->whereIn('type', ['liability', 'asset'])
            ->whereNotIn('id', $withholding)->where(fn ($query) => $query->whereIn('code', ['1150', '2100'])
            ->orWhereIn('id', (clone $taxCodes)->whereNotNull('input_account_id')->select('input_account_id'))
            ->orWhereIn('id', $taxCodes->whereNotNull('output_account_id')->select('output_account_id'))
            ->orWhereIn('id', $postedVat));
    }

    public function build(Company $company, array $dates): array
    {
        $vat = $this->vat($company->id, $dates);
        $wht = $this->withholding($company->id, $dates);

        return $dates + ['currency' => $company->base_currency, 'vat' => $vat, 'withholding' => $wht];
    }

    private function vat(int $company, array $dates): array
    {
        $accounts = $this->vatControls($company)->orderBy('code')->get(['id', 'code', 'name', 'type'])->keyBy('id');
        $values = $this->ledger($company)->whereIn('l.account_id', $accounts->modelKeys())->where('j.entry_date', '<=', $dates['through'])
            ->leftJoin('vat_remittance_reviews as direct', fn ($join) => $join->on('direct.claimed_journal_id', '=', 'j.id')
                ->where('direct.company_id', $company)->where('direct.status', 'confirmed'))
            ->leftJoin('vat_remittance_reviews as reversal', fn ($join) => $join->on('reversal.claimed_journal_id', '=', 'j.reverses_entry_id')
                ->where('reversal.company_id', $company)->where('reversal.status', 'confirmed'))
            ->selectRaw('l.account_id, j.source_type, CASE WHEN j.entry_date < ? THEN 1 ELSE 0 END AS before_month,
                CASE WHEN direct.id IS NOT NULL OR reversal.id IS NOT NULL THEN 1 ELSE 0 END AS remittance,
                SUM(l.debit_minor - l.credit_minor) AS movement, COUNT(*) AS line_count', [$dates['start']])
            ->groupBy('l.account_id', 'j.source_type', 'before_month', 'remittance')->get()->groupBy('account_id');
        $rows = $accounts->map(function ($account) use ($values) {
            $totals = ['opening_minor' => 0, 'trade_minor' => 0, 'confirmed_remittances_minor' => 0, 'other_minor' => 0, 'other_lines' => 0];
            foreach ($values->get($account->id, []) as $row) {
                $normal = SupportedMinor::amount($row->movement) * ($account->type === 'asset' ? 1 : -1);
                $key = match (true) {
                    (bool) $row->before_month => 'opening_minor',
                    (bool) $row->remittance => 'confirmed_remittances_minor',
                    in_array($row->source_type, self::VAT_SOURCES, true) => 'trade_minor',
                    default => 'other_minor',
                };
                $totals[$key] = SupportedMinor::sum([$totals[$key], $key === 'confirmed_remittances_minor' ? -$normal : $normal]);
                if ($key === 'other_minor') {
                    $totals['other_lines'] += (int) $row->line_count;
                }
            }

            return $account->toArray() + $totals + ['closing_minor' => SupportedMinor::sum([
                $totals['opening_minor'], $totals['trade_minor'], -$totals['confirmed_remittances_minor'], $totals['other_minor'],
            ])];
        })->values()->all();
        $input = array_values(array_filter($rows, fn ($row) => $row['type'] === 'asset'));
        $output = array_values(array_filter($rows, fn ($row) => $row['type'] === 'liability'));
        $receipts = DB::table('vat_remittance_reviews as r')->where('r.company_id', $company)
            ->where('r.status', 'confirmed')->where('r.period_start', $dates['start'])->where('r.paid_on', '<=', $dates['as_of'])
            ->whereNotExists(fn ($q) => $q->from('journal_entries as reversal')->whereColumn('reversal.reverses_entry_id', 'r.journal_entry_id')
                ->where('reversal.company_id', $company)->where('reversal.status', 'posted')->where('reversal.entry_date', '<=', $dates['as_of']))
            ->sum('r.amount_minor');

        return ['accounts' => $rows, 'input_minor' => SupportedMinor::sum(array_column($input, 'trade_minor')),
            'output_minor' => SupportedMinor::sum(array_column($output, 'trade_minor')),
            'linked_to_month_minor' => SupportedMinor::amount($receipts)];
    }

    private function withholding(int $company, array $dates): array
    {
        $settlements = app(CurrentTaxSettlements::class);
        $history = app(WithholdingRemittanceHistory::class);
        $rows = DB::table('withholding_entries as e')->where('e.company_id', $company)
            ->whereDate('e.deducted_on', '>=', $dates['start'])->whereDate('e.deducted_on', '<=', $dates['through'])
            ->leftJoinSub($history->active($company, $dates['as_of']), 'r', 'r.deduction_id', '=', 'e.id')
            ->leftJoinSub($settlements->creditApplications($company, $dates['as_of']), 'credit', 'credit.withholding_entry_id', '=', 'e.id')
            ->selectRaw('e.direction, e.authority, e.currency, SUM(e.amount_minor) AS recorded_minor, SUM(e.base_amount_minor) AS recorded_base_minor,
                SUM(COALESCE(r.amount_minor, 0)) AS remitted_minor,
                SUM(COALESCE(r.base_amount_minor, 0)) AS remitted_carrying_minor,
                SUM(COALESCE(credit.applied_minor, 0)) AS applied_minor, SUM(COALESCE(credit.applied_base_minor, 0)) AS applied_base_minor')
            ->groupBy('e.direction', 'e.authority', 'e.currency')->orderBy('e.direction')->orderBy('e.authority')->orderBy('e.currency')
            ->get()->map(function ($row) {
                $amounts = array_map(SupportedMinor::amount(...), array_intersect_key((array) $row, array_flip([
                    'recorded_minor', 'recorded_base_minor', 'remitted_minor', 'remitted_carrying_minor', 'applied_minor', 'applied_base_minor',
                ])));

                return array_replace((array) $row, $amounts, [
                    'open_minor' => SupportedMinor::sum([$amounts['recorded_minor'], -$amounts['remitted_minor'], -$amounts['applied_minor']]),
                ]);
            })->all();
        $cash = DB::table('withholding_remittances')->where('company_id', $company)->whereBetween('remittance_date', [$dates['start'], $dates['through']])
            ->groupBy('authority', 'currency')->orderBy('authority')->orderBy('currency')
            ->get(['authority', 'currency', DB::raw('SUM(amount_minor) AS amount_minor'), DB::raw('SUM(base_amount_minor) AS base_amount_minor')])
            ->map(fn ($row) => array_replace((array) $row, ['amount_minor' => SupportedMinor::amount($row->amount_minor), 'base_amount_minor' => SupportedMinor::amount($row->base_amount_minor)]))->all();
        $returned = $history->returns($company, $dates['start'], $dates['through'])
            ->groupBy('receipt.authority', 'receipt.currency')->orderBy('receipt.authority')->orderBy('receipt.currency')
            ->selectRaw('receipt.authority AS authority, receipt.currency AS currency,
                SUM(COALESCE(reversal.deduction_minor, receipt.amount_minor)) AS amount_minor,
                SUM(COALESCE(reversal.rate_base_minor, receipt.base_amount_minor)) AS base_amount_minor')
            ->get()->map(fn ($row) => array_replace((array) $row, ['amount_minor' => SupportedMinor::amount($row->amount_minor),
                'base_amount_minor' => SupportedMinor::amount($row->base_amount_minor)]))->all();
        $controls = Account::where('company_id', $company)->whereIn('id', DB::table('withholding_rules')->where('company_id', $company)->select('account_id'))
            ->orderBy('code')->get(['id', 'code', 'name', 'type']);
        $expect = DB::table('withholding_entries as e')->where('e.company_id', $company)->whereDate('e.deducted_on', '<=', $dates['through'])
            ->leftJoinSub($history->active($company, $dates['through']), 'r', 'r.deduction_id', '=', 'e.id')
            ->leftJoinSub($settlements->creditApplications($company, $dates['through']), 'credit', 'credit.withholding_entry_id', '=', 'e.id')
            ->groupBy('e.account_id')->selectRaw('e.account_id, SUM(e.base_amount_minor - COALESCE(r.base_amount_minor, 0)
                - COALESCE(credit.applied_base_minor, 0)) AS balance')->pluck('balance', 'account_id');
        $actual = $this->ledger($company)->whereIn('l.account_id', $controls->modelKeys())->where('j.entry_date', '<=', $dates['through'])
            ->groupBy('l.account_id')->selectRaw('l.account_id, SUM(l.debit_minor - l.credit_minor) AS balance')->pluck('balance', 'account_id');
        $reconciliation = $controls->map(function ($account) use ($expect, $actual) {
            $recorded = SupportedMinor::amount($expect[$account->id] ?? 0);
            $ledger = SupportedMinor::amount($actual[$account->id] ?? 0) * ($account->type === 'asset' ? 1 : -1);

            return $account->toArray() + ['recorded_minor' => $recorded, 'ledger_minor' => $ledger, 'difference_minor' => SupportedMinor::difference($ledger, $recorded)];
        })->all();

        return ['deductions' => $rows, 'cash_remittances' => $cash, 'cash_returns' => $returned, 'reconciliation' => $reconciliation];
    }

    private function ledger(int $company): Builder
    {
        return DB::table('journal_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('j.company_id', $company)->where('j.status', 'posted');
    }
}
