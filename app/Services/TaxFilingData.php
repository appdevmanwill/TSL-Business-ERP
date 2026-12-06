<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Company;
use App\Models\CurrentTaxPosting;
use App\Models\TaxReturn;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class TaxFilingData
{
    private const MAX_DETAIL_ROWS = 5000;

    public function __construct(private MonthlyTaxSchedule $monthly, private CurrentTaxPostings $provisions, private CurrentTaxSettlements $settlements) {}

    public function build(Company $company, array $scope): array
    {
        $sheets = $scope['kind'] === 'company_tax'
            ? $this->companyTax($company, $scope)
            : $this->monthlyTax($company, $scope);

        return ['version' => 1, 'taxpayer' => $company->legal_name ?: $company->name, 'tin' => $company->tin,
            'vat_number' => $company->vat_number, 'functional_currency' => $company->base_currency, 'scope' => $scope, 'sheets' => $sheets];
    }

    private function monthlyTax(Company $company, array $scope): array
    {
        $dates = $this->monthly->dates($company, ['month' => substr($scope['period_start'], 0, 7), 'as_of' => $scope['as_of']]);
        $schedule = $this->monthly->build($company, $dates);

        return $scope['kind'] === 'vat' ? $this->vat($company, $dates, $schedule['vat']) : $this->withholding($company, $dates, $schedule['withholding'], $scope['authority']);
    }

    private function vat(Company $company, array $dates, array $vat): array
    {
        $ledger = $this->rows(DB::table('journal_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', fn ($join) => $join->on('a.id', '=', 'l.account_id')->where('a.company_id', $company->id))
            ->where('j.company_id', $company->id)->where('j.status', 'posted')->whereBetween('j.entry_date', [$dates['start'], $dates['end']])
            ->whereIn('l.account_id', array_column($vat['accounts'], 'id'))
            ->leftJoin('business_documents as d', fn ($join) => $join->on('d.id', '=', 'j.source_id')->where('j.source_type', 'business_document')->where('d.company_id', $company->id))
            ->leftJoin('quick_transactions as q', fn ($join) => $join->on('q.id', '=', 'j.source_id')->whereIn('j.source_type', ['quick_transaction', 'quick_transaction_reversal'])->where('q.company_id', $company->id))
            ->orderBy('j.entry_date')->orderBy('j.id')->orderBy('l.id'), [
                'j.entry_no', 'j.entry_date', 'j.source_type', 'j.source_id', 'j.reverses_entry_id', 'j.description', 'l.memo',
                'a.code', 'l.debit_minor', 'l.credit_minor', 'd.number', 'q.transaction_no',
            ]);
        $documents = $this->rows(DB::table('business_document_lines as l')->join('business_documents as d', 'd.id', '=', 'l.business_document_id')
            ->where('d.company_id', $company->id)->whereIn('d.type', ['invoice', 'bill', 'sales_credit', 'purchase_credit'])
            ->whereExists(fn ($query) => $query->from('journal_entries as j')->where('j.company_id', $company->id)
                ->where('j.status', 'posted')->where('j.source_type', 'business_document')->whereColumn('j.source_id', 'd.id')
                ->whereBetween('j.entry_date', [$dates['start'], $dates['end']]))
            ->orderBy('d.issue_date')->orderBy('d.id')->orderBy('l.id'), [
                'd.number', 'd.type', 'd.issue_date', 'd.customer_snapshot', 'd.currency', 'd.tax_minor as document_vat_minor',
                'l.id', 'l.description', 'l.source_line_id', 'l.subtotal_minor', 'l.tax_minor', 'l.metadata',
            ]);
        $receipts = $this->rows(DB::table('vat_remittance_reviews as r')->join('journal_entries as j', fn ($join) => $join->on('j.id', '=', 'r.journal_entry_id')->where('j.company_id', $company->id)->where('j.status', 'posted'))
            ->leftJoin('journal_entries as reversal', fn ($join) => $join->on('reversal.reverses_entry_id', '=', 'j.id')->where('reversal.company_id', $company->id)
                ->where('reversal.status', 'posted')->where('reversal.entry_date', '<=', $dates['as_of']))
            ->where('r.company_id', $company->id)->where('r.status', 'confirmed')->where('r.paid_on', '<=', $dates['as_of'])
            ->where(fn ($query) => $query->where('r.period_start', $dates['start'])->orWhereBetween('r.paid_on', [$dates['start'], $dates['end']]))
            ->orderBy('r.paid_on')->orderBy('r.id'), ['r.period_start', 'r.paid_on', 'r.authority', 'r.receipt_reference', 'r.amount_minor', 'j.entry_no', 'reversal.entry_no as return_number']);

        return [
            $this->sheet('VAT summary', ['Measure', $company->base_currency], [
                ['Output VAT recorded on trade', $this->money($vat['output_minor'])], ['Input VAT recorded on trade', $this->money($vat['input_minor'])],
                ['Net recorded trade VAT', $this->money(SupportedMinor::difference($vat['output_minor'], $vat['input_minor']))],
                ['Net confirmed payments linked to this month through the evidence date', $this->money($vat['linked_to_month_minor'])],
            ]),
            $this->sheet('VAT controls', ['Account', 'Name', 'Type', 'Opening', 'Trade', 'Confirmed payments', 'Other movement', 'Other lines', 'Closing'],
                array_map(fn ($r) => [$r['code'], $r['name'], $r['type'], $this->money($r['opening_minor']), $this->money($r['trade_minor']),
                    $this->money($r['confirmed_remittances_minor']), $this->money($r['other_minor']), $r['other_lines'], $this->money($r['closing_minor'])], $vat['accounts'])),
            $this->sheet('VAT ledger', ['Journal', 'Date', 'Source', 'Source ID', 'Reverses journal ID', 'Account', 'Debit', 'Credit', 'Document or transaction', 'Description', 'Line memo'],
                $ledger->map(fn ($r) => [$r->entry_no, $r->entry_date, $r->source_type, $r->source_id, $r->reverses_entry_id, $r->code,
                    $this->money($r->debit_minor), $this->money($r->credit_minor), $r->number ?? $r->transaction_no, $r->description, $r->memo])->all()),
            $this->sheet('Trade lines', ['Document', 'Type', 'Issue date', 'Counterparty as issued', 'Tax ID as issued', 'Currency', 'Line ID', 'Source line ID',
                'Item', 'Line subtotal before document-wide adjustment', 'Line VAT recorded', 'Document VAT repeated per line', 'Posted line net in books', 'Posted line VAT in books'],
                $documents->map(function ($r) {
                    $contact = json_decode($r->customer_snapshot ?? 'null', true, flags: JSON_THROW_ON_ERROR) ?? [];
                    $posted = (json_decode($r->metadata ?? 'null', true, flags: JSON_THROW_ON_ERROR) ?? [])['vat_posting'] ?? [];

                    return [$r->number, $r->type, $r->issue_date, $contact['name'] ?? null, $contact['tax_id'] ?? null, $r->currency, $r->id, $r->source_line_id,
                        $r->description, $this->money($r->subtotal_minor), $this->money($r->tax_minor), $this->money($r->document_vat_minor),
                        isset($posted['base_subtotal_minor']) ? $this->money($posted['base_subtotal_minor']) : null,
                        isset($posted['base_tax_minor']) ? $this->money($posted['base_tax_minor']) : null];
                })->all()),
            $this->sheet('VAT payment evidence', ['Return month', 'Paid on', 'Recorded authority', 'Receipt reference', 'Payment in books', 'Journal', 'Bank return journal'],
                $receipts->map(fn ($r) => [$r->period_start, $r->paid_on, $r->authority, $r->receipt_reference, $this->money($r->amount_minor), $r->entry_no, $r->return_number])->all()),
        ];
    }

    private function withholding(Company $company, array $dates, array $wht, string $authority): array
    {
        $key = mb_strtolower($authority);
        $history = app(WithholdingRemittanceHistory::class);
        if (! DB::table('withholding_rules')->where('company_id', $company->id)->whereRaw('LOWER(authority) = ?', [$key])->exists()) {
            throw new DomainException('Use the authority name recorded on a withholding rule for this company.');
        }
        $detail = $this->rows(DB::table('withholding_entries as e')->where('e.company_id', $company->id)
            ->whereRaw('LOWER(e.authority) = ?', [$key])->whereBetween('e.deducted_on', [$dates['start'], $dates['end']])
            ->join('payment_allocations as a', 'a.id', '=', 'e.payment_allocation_id')
            ->join('payments as p', fn ($join) => $join->on('p.id', '=', 'a.payment_id')->where('p.company_id', $company->id))
            ->join('business_documents as d', fn ($join) => $join->on('d.id', '=', 'a.business_document_id')->where('d.company_id', $company->id))
            ->leftJoinSub($history->active($company->id, $dates['as_of']), 'r', 'r.deduction_id', '=', 'e.id')
            ->leftJoinSub($this->settlements->creditApplications($company->id, $dates['as_of']), 'credits', 'credits.withholding_entry_id', '=', 'e.id')
            ->orderBy('e.deducted_on')->orderBy('e.id'), [
                'e.id', 'e.direction', 'e.authority', 'e.deducted_on', 'e.currency', 'e.basis_minor', 'e.amount_minor', 'e.base_amount_minor', 'e.evidence_reference',
                'p.id as payment_id', 'd.number', 'd.customer_snapshot', 'r.remittance_date', 'r.evidence_reference as remittance_reference', 'credits.applied_minor',
                'r.amount_minor as remitted_minor', 'r.receipt_count',
            ]);
        $showRemittedShare = $detail->contains(fn ($row) => $row->receipt_count > 1 || ($row->remitted_minor > 0 && $row->remitted_minor < $row->amount_minor));
        $cash = $this->rows(DB::table('withholding_remittances')->where('company_id', $company->id)
            ->whereRaw('LOWER(authority) = ?', [$key])->whereBetween('remittance_date', [$dates['start'], $dates['end']])->orderBy('remittance_date')->orderBy('id'),
            ['id', 'authority', 'evidence_reference', 'currency', 'amount_minor', 'base_amount_minor', 'remittance_date']);
        $returns = $this->rows($history->returns($company->id, $dates['start'], $dates['through'])
            ->whereRaw('LOWER(receipt.authority) = ?', [$key])->orderBy('reversal.returned_on')->orderBy('reversal.id'),
            ['receipt.id', 'receipt.authority', 'receipt.evidence_reference AS receipt_reference', 'reversal.returned_on',
                'reversal.evidence_reference', 'reversal.cash_currency', 'reversal.cash_minor']);

        return [
            $this->sheet('Withholding summary', ['Direction', 'Authority', 'Currency', 'Deducted', 'Deducted in books', 'Remitted by evidence date', 'Credit used by evidence date', 'Open from these deductions'],
                collect($wht['deductions'])->filter(fn ($r) => mb_strtolower($r['authority']) === $key)->map(fn ($r) => [
                    $r['direction'], $r['authority'], $r['currency'], $this->money($r['recorded_minor']), $this->money($r['recorded_base_minor']),
                    $this->money($r['remitted_minor']), $this->money($r['applied_minor']), $this->money($r['open_minor']),
                ])->values()->all()),
            $this->sheet('Withholding detail', ['Deduction ID', 'Direction', 'Authority', 'Deducted on', 'Document', 'Payment ID', 'Counterparty as issued', 'Tax ID as issued',
                'Currency', 'Basis', 'Deducted', 'Deducted in books', 'Evidence', $showRemittedShare ? 'Latest remittance date' : 'Remitted on',
                $showRemittedShare ? 'Latest remittance receipt' : 'Remittance receipt', 'Credit used by evidence date',
                ...($showRemittedShare ? ['Remitted by evidence date'] : [])],
                $detail->map(function ($r) use ($showRemittedShare) {
                    $contact = json_decode($r->customer_snapshot ?? 'null', true, flags: JSON_THROW_ON_ERROR) ?? [];

                    return [$r->id, $r->direction, $r->authority, $r->deducted_on, $r->number, $r->payment_id, $contact['name'] ?? null, $contact['tax_id'] ?? null,
                        $r->currency, $this->money($r->basis_minor), $this->money($r->amount_minor), $this->money($r->base_amount_minor),
                        $r->evidence_reference, $r->remittance_date, $r->remittance_reference, $this->money($r->applied_minor ?? 0),
                        ...($showRemittedShare ? [$this->money($r->remitted_minor ?? 0)] : [])];
                })->all()),
            $this->sheet('Cash remitted in month', ['Remittance ID', 'Date', 'Authority', 'Receipt', 'Currency', 'Amount', 'Amount in books'],
                $cash->map(fn ($r) => [$r->id, $r->remittance_date, $r->authority, $r->evidence_reference, $r->currency,
                    $this->money($r->amount_minor), $this->money($r->base_amount_minor)])->all()),
            ...($returns->isNotEmpty() ? [$this->sheet('Cash returned in month',
                ['Remittance ID', 'Returned on', 'Authority', 'Original receipt', 'Return evidence', 'Cash currency', 'Cash returned'],
                $returns->map(fn ($row) => [$row->id, $row->returned_on, $row->authority, $row->receipt_reference,
                    $row->evidence_reference, $row->cash_currency, $this->money($row->cash_minor)])->all())] : []),
            $this->sheet('Controls all authorities', ['Account', 'Name', 'Type', 'Register at month end', 'Ledger at month end', 'Difference'],
                array_map(fn ($r) => [$r['code'], $r['name'], $r['type'], $this->money($r['recorded_minor']), $this->money($r['ledger_minor']),
                    $this->money($r['difference_minor'])], $wht['reconciliation'])),
        ];
    }

    private function companyTax(Company $company, array $scope): array
    {
        $record = TaxReturn::where('company_id', $company->id)->findOrFail($scope['tax_return_id']);
        $report = $this->provisions->freshCalculation($company, $record);
        $provision = CurrentTaxPosting::where('company_id', $company->id)->where('tax_return_id', $record->id)
            ->where('status', 'posted')->whereNull('corrects_id')->where('posting_on', '<=', $scope['as_of'])
            ->whereNotExists(fn ($query) => $query->from('current_tax_postings as correction')->whereColumn('correction.corrects_id', 'current_tax_postings.id')
                ->where('correction.company_id', $company->id)->where('correction.status', 'posted')->where('correction.posting_on', '<=', $scope['as_of']))
            ->latest('id')->first();
        if (! $provision || ! $provision->reviewed_by
            || ($provision->journal_entry_id && ! $provision->journal()->where('company_id', $company->id)->where('status', 'posted')
                ->where('source_type', CurrentTaxPostings::PROVISION)->where('source_id', $provision->id)->exists())
            || (! $provision->journal_entry_id && $report['tax_total_minor'] !== 0)) {
            throw new DomainException('Choose a calculation with an approved, unreversed current-tax provision by the evidence date.');
        }
        $moves = $this->rows(DB::table('current_tax_settlements as s')->where('s.company_id', $company->id)
            ->where('s.current_tax_posting_id', $provision->id)->where('s.status', 'posted')->where('s.settled_on', '<=', $scope['as_of'])
            ->join('journal_entries as j', fn ($join) => $join->on('j.id', '=', 's.journal_entry_id')->where('j.company_id', $company->id)->where('j.status', 'posted'))
            ->orderBy('s.settled_on')->orderBy('s.id'),
            ['s.id', 'j.entry_no', 's.settled_on', 's.corrects_id', 's.kind', 's.authority', 's.reference', 's.withholding_entry_id',
                'cit_minor', 'levy_minor', 'top_up_minor', 'cit_base_minor', 'levy_base_minor', 'top_up_base_minor']);
        $amounts = [
            'Accounting profit' => 'accounting_profit_minor', 'Depreciation add-back' => 'depreciation_add_back_minor', 'Other add-backs' => 'other_add_back_minor',
            'Deductions' => 'deductions_minor', 'Adjusted profit' => 'adjusted_profit_minor', 'Assessable profit' => 'assessable_profit_minor',
            'Loss used' => 'loss_used_minor', 'Loss carried forward' => 'loss_carried_forward_minor', 'Allowance available' => 'allowance_available_minor',
            'Allowance used' => 'allowance_used_minor', 'Allowance carried forward' => 'allowance_carried_forward_minor', 'Taxable profit' => 'taxable_profit_minor',
            'Company income tax' => 'cit_minor', 'Development levy' => 'development_levy_minor', 'Minimum effective top-up' => 'minimum_top_up_minor', 'Total' => 'tax_total_minor',
        ];
        $positions = collect(CurrentTaxPostings::COMPONENTS)->map(function ($calculationKey, $part) use ($provision, $moves) {
            $amount = $part.'_minor';
            $base = $part.'_base_minor';
            $net = fn ($field) => SupportedMinor::sum($moves->map(fn ($row) => SupportedMinor::amount($row->{$field}) * ($row->corrects_id ? -1 : 1))->all());

            return [$part, $this->money($provision->{$amount}), $this->money($provision->{$base}), $this->money($net($amount)),
                $this->money(SupportedMinor::difference($provision->{$amount}, $net($amount))), $this->money(SupportedMinor::difference($provision->{$base}, $net($base)))];
        })->values()->all();

        return [
            $this->sheet('Reviewed calculation', ['Measure', 'Value'], [
                ['Saved calculation ID', $record->id], ['Policy version', $report['policy_version']], ['Policy SHA-256', $report['policy_sha256']],
                ['Source SHA-256', $report['source_fingerprint']], ['Currency', $report['currency']], ['Classification', $report['classification']],
                ...collect($amounts)->map(fn ($field, $label) => [$label, $this->money($report[$field])])->values()->all(),
            ]),
            $this->sheet('Capital allowances', ['Item', 'Class', 'Rate', 'Cost', 'Prior allowances', 'Opening residue', 'Annual allowance', 'Closing residue', 'Treatment'],
                array_map(fn ($r) => [$r['name'], $r['class'], $r['rate'], $this->money($r['cost_minor']), $this->money($r['prior_allowances_minor']),
                    $this->money($r['opening_residue_minor']), $this->money($r['annual_allowance_minor']), $this->money($r['closing_residue_minor']), $r['reason']], $report['capital_allowances'])),
            $this->sheet('Provision evidence', ['Field', 'Value'], [['Provision ID', $provision->id], ['Posting date', $provision->posting_on->toDateString()],
                ['Journal', $provision->journal?->entry_no], ['Reviewer ID', $provision->reviewed_by], ['Workpaper reference', $provision->reference],
                ['Review reference', $provision->review_reference], ['Basis currency', $provision->currency], ['Functional currency', $company->base_currency]]),
            $this->sheet('Tax liability', ['Component', 'Provision', 'Provision in books', 'Net applied', 'Remaining', 'Remaining in books'], $positions),
            $this->sheet('Posted tax settlements', ['ID', 'Journal', 'Date', 'Reverses ID', 'Kind', 'Authority', 'Evidence', 'Withholding credit ID', 'CIT', 'Levy', 'Top-up'],
                $moves->map(fn ($r) => [$r->id, $r->entry_no, $r->settled_on, $r->corrects_id, $r->kind, $r->authority, $r->reference, $r->withholding_entry_id,
                    $this->money($r->cit_minor * ($r->corrects_id ? -1 : 1)), $this->money($r->levy_minor * ($r->corrects_id ? -1 : 1)), $this->money($r->top_up_minor * ($r->corrects_id ? -1 : 1))])->all()),
        ];
    }

    private function rows(Builder $query, array $fields): Collection
    {
        $rows = $query->limit(self::MAX_DETAIL_ROWS + 1)->get($fields);
        if ($rows->count() > self::MAX_DETAIL_ROWS) {
            throw new DomainException('This workbook exceeds 5,000 lines in one detail sheet. Use the source reports with Finance for this period.');
        }

        return $rows;
    }

    private function sheet(string $name, array $columns, array $rows): array
    {
        return ['name' => $name, 'columns' => $columns, 'rows' => $rows];
    }

    private function money(int|string $minor): string
    {
        return Money::toDecimal(SupportedMinor::amount($minor));
    }
}
