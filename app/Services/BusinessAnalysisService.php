<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\JournalEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Posted ledger and dated allocation facts remain the sole financial authority. */
final class BusinessAnalysisService
{
    public const BUCKETS = ['current', '1_30', '31_60', '61_90', '91_120', 'over_120'];

    public function aging(int $company, string $asOf, string $type = 'invoice', ?int $project = null, int $page = 1): array
    {
        $query = $this->outstandingDocuments($company, $asOf, $type, $project);
        $groups = [];
        $rows = [];
        $count = 0;
        foreach ($query->orderBy('d.id')->select('d.id', 'd.number', 'd.currency', 'd.due_date', 'd.total_minor', 'd.customer_snapshot',
            'settlements.settled', 'credits.credited')->cursor() as $document) {
            $balance = SupportedMinor::difference($document->total_minor, SupportedMinor::sum([$document->settled ?? 0, $document->credited ?? 0]));
            if ($balance <= 0) {
                continue;
            }
            $days = $document->due_date ? max(0, (int) CarbonImmutable::parse($document->due_date)->diffInDays(CarbonImmutable::parse($asOf), false)) : 0;
            $bucket = match (true) {
                $days === 0 => 'current', $days <= 30 => '1_30', $days <= 60 => '31_60', $days <= 90 => '61_90',
                $days <= 120 => '91_120', default => 'over_120',
            };
            $currency = $document->currency;
            $groups[$currency] ??= ['currency' => $currency, 'buckets' => array_fill_keys(self::BUCKETS, 0), 'total_minor' => 0];
            $groups[$currency]['buckets'][$bucket] = SupportedMinor::sum([$groups[$currency]['buckets'][$bucket], $balance]);
            $groups[$currency]['total_minor'] = SupportedMinor::sum([$groups[$currency]['total_minor'], $balance]);
            $count++;
            if ($count > (max(1, $page) - 1) * 50 && count($rows) < 50) {
                $customer = json_decode($document->customer_snapshot ?? '{}', true);
                $rows[] = ['id' => $document->id, 'number' => $document->number, 'customer' => $customer['name'] ?? 'Historical party', 'currency' => $currency,
                    'due_date' => $document->due_date, 'days_overdue' => $days, 'bucket' => $bucket, 'balance_minor' => $balance];
            }
        }

        $last = max(1, (int) ceil($count / 50));
        if ($page > $last) {
            return $this->aging($company, $asOf, $type, $project, $last);
        }

        return ['as_of' => $asOf, 'type' => $type, 'currencies' => array_values($groups), 'rows' => $rows, 'row_count' => $count, 'current_page' => max(1, $page), 'last_page' => $last,
            'policy' => 'Issue/payment/credit dates are evaluated as of this date. No due date is treated as current. Native currencies are separate. Detail pages contain 50 records; totals cover the whole scope.'];
    }

    public function outstandingDocuments(int $company, ?string $asOf, string $type, ?int $project = null): Builder
    {
        $payments = DB::table('payment_allocations as pa')->join('payments as p', 'p.id', '=', 'pa.payment_id')
            ->where('p.company_id', $company)->where('p.status', 'posted')->when($asOf, fn (Builder $query) => $query->whereDate('p.payment_date', '<=', $asOf))
            ->where('p.direction', $type === 'invoice' ? 'receipt' : 'payment')->groupBy('pa.business_document_id')
            ->selectRaw('pa.business_document_id, SUM(pa.document_amount_minor) settled, SUM(pa.base_allocated_minor) base_settled');
        $credits = DB::table('business_documents as cr')->where('cr.company_id', $company)->where('cr.status', 'posted')
            ->where('cr.type', $type === 'invoice' ? 'sales_credit' : 'purchase_credit')->when($asOf, fn (Builder $query) => $query->whereDate('cr.issue_date', '<=', $asOf))
            ->groupBy('cr.source_document_id')->selectRaw('cr.source_document_id, SUM(cr.total_minor) credited');
        $query = DB::table('business_documents as d')->leftJoinSub($payments, 'settlements', 'settlements.business_document_id', '=', 'd.id')
            ->leftJoinSub($credits, 'credits', 'credits.source_document_id', '=', 'd.id')->where('d.company_id', $company)
            ->where('d.type', $type)->whereIn('d.status', ['posted', 'paid'])->when($asOf, fn (Builder $query) => $query->whereDate('d.issue_date', '<=', $asOf));
        if ($project !== null) {
            $query->where('d.project_id', $project);
        }

        return $query;
    }

    public function pipeline(int $company, string $asOf, ?int $project = null, int $page = 1): array
    {
        $query = BusinessDocument::where('company_id', $company)->whereIn('type', ['quote', 'proforma'])->whereIn('status', ['draft', 'approved'])->whereDate('issue_date', '<=', $asOf);
        if ($project !== null) {
            $query->where('project_id', $project);
        }
        $query = app(DocumentStatusService::class)->withFacts($query->select('business_documents.*'), $company);
        $groups = [];
        $rows = [];
        $converted = $eligible = $count = 0;
        foreach ($query->orderBy('business_documents.id')->cursor() as $document) {
            $eligible++;
            if ($document->converted_invoice_id) {
                $converted++;

                continue;
            }
            $groups[$document->currency] = SupportedMinor::sum([$groups[$document->currency] ?? 0, $document->total_minor]);
            $count++;
            if ($count > (max(1, $page) - 1) * 50 && count($rows) < 50) {
                $validity = (int) ($document->presentation['layout']['validity_days'] ?? 0);
                $expires = $validity > 0 ? $document->issue_date->copy()->addDays($validity)->toDateString() : null;
                $rows[] = ['id' => $document->id, 'number' => $document->number, 'type' => $document->type, 'status' => $document->status,
                    'customer' => $document->customer_snapshot['name'] ?? 'Unassigned', 'currency' => $document->currency, 'total_minor' => $document->total_minor,
                    'age_days' => max(0, (int) $document->issue_date->diffInDays(CarbonImmutable::parse($asOf), false)), 'expires_on' => $expires,
                    'next_action' => $expires && $expires < $asOf ? 'Review expired terms before conversion' : ($document->status === 'draft' ? 'Review and approve' : 'Follow up or convert to invoice')];
            }
        }
        $last = max(1, (int) ceil($count / 50));
        if ($page > $last) {
            return $this->pipeline($company, $asOf, $project, $last);
        }

        return ['as_of' => $asOf, 'totals' => $groups, 'rows' => $rows, 'row_count' => $count, 'current_page' => max(1, $page), 'last_page' => $last, 'eligible_count' => $eligible, 'converted_count' => $converted,
            'conversion_percent' => $eligible > 0 ? round($converted * 100 / $eligible, 1) : 0,
            'policy' => 'Quotes and proformas are prospective only. Converted sources are excluded from open pipeline. No pipeline amount is ledger revenue or receivables.'];
    }

    public function supplementary(Company $company, string $from, string $to): array
    {
        $statements = app(FinancialStatementService::class);
        $opening = $statements->balanceSheet($company->id, CarbonImmutable::parse($from)->subDay()->toDateString());
        $closing = $statements->balanceSheet($company->id, $to);
        $income = $statements->incomeStatement($company->id, $from, $to);
        $equityRows = array_values(array_filter($statements->trialBalance($company->id, $to, $from), fn ($row) => $row['type'] === 'equity'));
        $movements = SupportedMinor::sum(array_column($equityRows, 'balance_minor'));
        $expected = SupportedMinor::sum([$opening['equity_minor'], $movements, $income['profit_minor']]);
        $cash = $statements->cashFlow($company->id, $from, $to);
        $notes = [];
        $staff = static fn ($row) => in_array($row['subtype'], ['staff', 'payroll', 'salaries', 'wages', 'employee_benefits'], true);
        $ppe = static fn ($row) => in_array($row['subtype'], ['fixed_asset', 'accumulated_depreciation'], true);
        $software = static fn ($row) => in_array($row['subtype'], ['software_asset', 'software_wip', 'software_accum_amortisation', 'software_accum_impairment'], true);
        $rou = static fn ($row) => in_array($row['subtype'], ['lease_rou', 'lease_rou_accum'], true);
        $leaseDebt = static fn ($row) => $row['subtype'] === 'lease_liability';
        foreach (['revenue' => $income['rev'],
            'direct_costs' => $income['sections']['cost_of_sales']['rows'],
            'staff_costs' => array_values(array_filter($income['exp'], fn ($row) => $row['type'] === 'expense' && $staff($row))),
            'operating_costs' => array_values(array_filter($income['exp'], fn ($row) => $row['type'] === 'expense' && ! $staff($row))),
            'property_plant_equipment' => array_values(array_filter($closing['asset'], $ppe)),
            'software_intangibles' => array_values(array_filter($closing['asset'], $software)),
            'right_of_use_assets' => array_values(array_filter($closing['asset'], $rou)),
            'other_assets' => array_values(array_filter($closing['asset'], fn ($row) => ! $ppe($row) && ! $software($row) && ! $rou($row))),
            'lease_liabilities' => array_values(array_filter($closing['liability'], $leaseDebt)),
            'liabilities' => array_values(array_filter($closing['liability'], fn ($row) => ! $leaseDebt($row))),
            'equity' => $closing['equity']] as $name => $items) {
            if (in_array($name, ['software_intangibles', 'right_of_use_assets', 'lease_liabilities'], true) && $items === []) {
                continue;
            }
            $notes[] = ['name' => $name, 'rows' => $items,
                'unclosed_earnings_minor' => $name === 'equity' ? $closing['unclosed_earnings_minor'] : 0,
                'total_minor' => $name === 'equity' ? $closing['equity_minor'] : SupportedMinor::sum(array_column($items, 'balance_minor'))];
        }
        $payments = DB::table('payments')->where('company_id', $company->id)->where('status', 'posted')->whereDate('payment_date', '>=', $from)->whereDate('payment_date', '<=', $to)
            ->selectRaw('currency, direction, amount_minor');
        $direct = DB::table('quick_transactions')->where('company_id', $company->id)->where('status', 'posted')->whereDate('transaction_date', '>=', $from)->whereDate('transaction_date', '<=', $to)
            ->selectRaw("currency, CASE WHEN type = 'income' THEN 'receipt' ELSE 'payment' END direction, total_minor amount_minor");
        $refunds = DB::table('quick_transactions as t')->join('journal_entries as j', fn ($join) => $join->on('j.source_id', '=', 't.id')->where('j.source_type', 'quick_transaction_reversal'))->where('t.company_id', $company->id)->where('j.company_id', $company->id)->where('j.status', 'posted')->whereDate('j.entry_date', '>=', $from)->whereDate('j.entry_date', '<=', $to)->selectRaw("t.currency, CASE WHEN t.type = 'income' THEN 'payment' ELSE 'receipt' END direction, t.total_minor amount_minor");
        $payroll = DB::table('payroll_settlements')->where('company_id', $company->id)->where('status', 'posted')->whereBetween('settled_on', [$from, $to])
            ->selectRaw("'NGN' AS currency, CASE WHEN kind = 'return' THEN 'receipt' ELSE 'payment' END AS direction, amount_minor");
        $leasePayments = DB::table('lease_payments as p')->join('company_leases as l', 'l.id', '=', 'p.company_lease_id')
            ->where('p.company_id', $company->id)->where('l.company_id', $company->id)->where('p.status', 'posted')
            ->whereBetween('p.paid_on', [$from, $to])->selectRaw("l.currency, 'payment' AS direction, p.amount_minor");
        $cashByCurrency = DB::query()->fromSub($payments->unionAll($direct)->unionAll($refunds)->unionAll($payroll)->unionAll($leasePayments), 'cash_sources')->groupBy('currency', 'direction')->get(['currency', 'direction', DB::raw('SUM(amount_minor) amount_minor')])
            ->map(fn ($row) => ['currency' => $row->currency, 'direction' => $row->direction, 'amount_minor' => SupportedMinor::amount($row->amount_minor)])->all();
        $unbacked = [];
        foreach (['business_documents' => 'business_document', 'quick_transactions' => 'quick_transaction', 'payments' => 'payment'] as $table => $type) {
            $query = DB::table($table)->where($table.'.company_id', $company->id)->whereIn($table.'.status', ['posted', 'paid']);
            if ($table === 'business_documents') {
                $query->whereNotIn('type', ['quote', 'proforma'])->where(fn ($q) => $q->whereNull('metadata->ledger_effect')->orWhere('metadata->ledger_effect', '!=', 'zero_functional_value'));
            }
            $unbacked[$table] = $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries')->where('journal_entries.company_id', $company->id)
                ->where('journal_entries.source_type', $type)->whereColumn('journal_entries.source_id', $table.'.id')->where('journal_entries.status', 'posted'))->count();
        }

        return ['equity' => ['opening_minor' => $opening['equity_minor'], 'profit_minor' => $income['profit_minor'], 'movements' => $equityRows,
            'movement_minor' => $movements, 'closing_minor' => $closing['equity_minor'], 'reconciles' => $expected === $closing['equity_minor']],
            'notes' => $notes, 'cash_comparison' => ['revenue_earned_minor' => $income['revenue'], 'accrual_profit_minor' => $income['profit_minor'],
                'operating_cash_movement_minor' => $cash['operating'] ?? 0, 'cashflow' => $cash, 'payment_currencies' => $cashByCurrency,
                'operating_result' => $this->cashOperatingResult($company, $from, $to),
                'policy' => 'Accrual profit recognises earned income and incurred costs. Cash flow shows bank/cash movement, including working capital and tax; it is not profit. A receipt settles receivables and does not create revenue again.'],
            'legacy_reconciliation' => ['missing_source_journals' => $unbacked, 'policy' => 'No automatic backfill or double posting. Review discrepancies in Migration Studio using source hashes, mapping and balanced import.']];
    }

    private function cashOperatingResult(Company $company, string $from, string $to): array
    {
        $income = $expense = $unclassified = 0;
        JournalEntry::where('company_id', $company->id)->where('status', 'posted')->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to)
            ->where(fn ($q) => $q->whereNull('source_type')->orWhereNotIn('source_type', ['payment', 'fixed_asset_disposal', SoftwareAssetLifecycle::DISPOSAL]))
            ->with('lines.account')->orderBy('id')->chunkById(100, function ($entries) use (&$income, &$expense, &$unclassified) {
                foreach ($entries as $entry) {
                    $cash = $entry->lines->filter(fn ($line) => $line->account->type === 'asset' && in_array($line->account->subtype, ['cash', 'bank'], true));
                    if ($cash->isEmpty()) {
                        continue;
                    }
                    if (in_array($entry->source_type, PayrollSettlements::SOURCES, true)) {
                        $expense = SupportedMinor::sum([$expense, ...$cash->map(fn ($line) => SupportedMinor::difference($line->credit_minor, $line->debit_minor))->all()]);

                        continue;
                    }
                    if ($entry->source_type === LeaseAccounting::PAYMENT) {
                        $movement = SupportedMinor::sum($cash->map(fn ($line) => SupportedMinor::difference($line->debit_minor, $line->credit_minor)));
                        $classified = LeaseAccounting::cashComponents($movement, $entry->metadata ?? []);
                        if ($classified === null) {
                            $unclassified++;
                        } else {
                            $expense = SupportedMinor::difference($expense, $classified['operating']);
                        }

                        continue;
                    }
                    $details = $entry->lines->reject(fn ($line) => $cash->contains('id', $line->id));
                    $operating = $details->filter(fn ($line) => in_array($line->account->type, ['income', 'other_income', 'expense', 'cost_of_sales'], true));
                    if ($operating->isEmpty()) {
                        continue;
                    }
                    if ($details->contains(fn ($line) => ! in_array($line->account->type, ['income', 'other_income', 'expense', 'cost_of_sales'], true) && $line->account->subtype !== 'tax')) {
                        $unclassified++;

                        continue;
                    }
                    foreach ($operating as $line) {
                        if (in_array($line->account->type, ['income', 'other_income'], true)) {
                            $income = SupportedMinor::sum([$income, SupportedMinor::difference($line->credit_minor, $line->debit_minor)]);
                        } else {
                            $expense = SupportedMinor::sum([$expense, SupportedMinor::difference($line->debit_minor, $line->credit_minor)]);
                        }
                    }
                }
            });
        $types = DB::table('accounts')->where('company_id', $company->id)->pluck('type', 'id');
        $allocations = DB::table('payment_allocations as a')->join('payments as p', 'p.id', '=', 'a.payment_id')->join('business_documents as d', 'd.id', '=', 'a.business_document_id')
            ->where('p.company_id', $company->id)->where('d.company_id', $company->id)->where('p.status', 'posted')->whereDate('p.payment_date', '>=', $from)->whereDate('p.payment_date', '<=', $to)
            ->orderBy('a.id')->cursor(['p.direction', 'd.type', 'd.total_minor', 'd.exchange_rate', 'd.metadata', 'a.base_allocated_minor', 'a.fx_gain_loss_minor']);
        foreach ($allocations as $allocation) {
            $metadata = json_decode($allocation->metadata ?? '{}', true);
            $baseTotal = (int) ($metadata['base_total_minor'] ?? Money::baseAmount($allocation->total_minor, $allocation->exchange_rate));
            $detail = 0;
            foreach ($metadata['base_details'] ?? [] as $id => $amount) {
                $eligible = $allocation->direction === 'receipt' && $allocation->type === 'invoice' ? ['income', 'other_income'] : ($allocation->direction === 'payment' && $allocation->type === 'bill' ? ['expense', 'cost_of_sales'] : []);
                if (in_array($types[$id] ?? '', $eligible, true)) {
                    $detail = SupportedMinor::sum([$detail, $amount]);
                }
            }
            if ($baseTotal > 0 && $detail > 0) {
                $cash = SupportedMinor::sum([$allocation->base_allocated_minor, $allocation->fx_gain_loss_minor]);
                $portion = Money::proportion($cash, $detail, $baseTotal);
                if ($allocation->direction === 'receipt') {
                    $income = SupportedMinor::sum([$income, $portion]);
                } else {
                    $expense = SupportedMinor::sum([$expense, $portion]);
                }
            }
        }

        return ['income_minor' => $income, 'expense_minor' => $expense, 'result_minor' => SupportedMinor::difference($income, $expense),
            'coverage_complete' => $unclassified === 0, 'unclassified_direct_entries' => $unclassified,
            'policy' => 'Cash operating result includes direct operating cash entries, lease interest classified as operating, reviewed payroll settlements and returns, and allocated invoice/bill receipts/payments net of recorded VAT. Allocation portions use recorded carrying value plus settlement FX. Unallocated advances, financing and capital purchases are excluded. This management view is not a statutory cash-tax computation.'];
    }
}
