<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\FiscalYear;
use App\Models\JournalLine;
use Illuminate\Support\Facades\DB;

class FinancialStatementService
{
    public function trialBalance(int $companyId, string $to, ?string $from = null): array
    {
        $query = JournalLine::join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.company_id', $companyId)->where('accounts.company_id', $companyId)
            ->where('journal_entries.status', 'posted')->whereDate('journal_entries.entry_date', '<=', $to);
        if ($from) {
            $query->whereDate('journal_entries.entry_date', '>=', $from);
        }

        $rows = $query->groupBy('accounts.id', 'accounts.code', 'accounts.name', 'accounts.type', 'accounts.subtype', 'accounts.normal_balance')
            ->orderBy('accounts.code')->get([
                'accounts.id', 'accounts.code', 'accounts.name', 'accounts.type', 'accounts.subtype', 'accounts.normal_balance',
                DB::raw('SUM(journal_lines.debit_minor) debit_minor'), DB::raw('SUM(journal_lines.credit_minor) credit_minor'),
            ])->map(fn ($row) => [
                'account_id' => $row->id, 'code' => $row->code, 'name' => $row->name, 'type' => $row->type, 'subtype' => $row->subtype,
                'normal_balance' => $row->normal_balance,
                'debit_minor' => SupportedMinor::amount($row->debit_minor), 'credit_minor' => SupportedMinor::amount($row->credit_minor),
                'balance_minor' => $row->normal_balance === 'debit' ? SupportedMinor::difference($row->debit_minor, $row->credit_minor) : SupportedMinor::difference($row->credit_minor, $row->debit_minor),
            ])->all();
        // The UI and exported trial balance also total gross columns across accounts.
        SupportedMinor::sum(array_column($rows, 'debit_minor'));
        SupportedMinor::sum(array_column($rows, 'credit_minor'));

        return $rows;
    }

    public function incomeStatement(int $companyId, string $from, string $to): array
    {
        $trialBalance = $this->trialBalance($companyId, $to, $from);
        $revenueRows = array_values(array_map(function ($row) {
            $row['balance_minor'] = SupportedMinor::difference($row['credit_minor'], $row['debit_minor']);

            return $row;
        }, array_filter($trialBalance, fn ($row) => in_array($row['type'], ['income', 'other_income'], true))));
        $expenseRows = array_values(array_map(function ($row) {
            $row['balance_minor'] = SupportedMinor::difference($row['debit_minor'], $row['credit_minor']);

            return $row;
        }, array_filter($trialBalance, fn ($row) => in_array($row['type'], ['expense', 'cost_of_sales'], true))));
        // Report signs follow the statement category, including contra accounts.
        $revenue = SupportedMinor::sum(array_column($revenueRows, 'balance_minor'));
        $expenses = SupportedMinor::sum(array_column($expenseRows, 'balance_minor'));
        $profit = SupportedMinor::difference($revenue, $expenses);
        $taxRows = array_values(array_filter($expenseRows, fn ($row) => $row['subtype'] === CurrentTaxPostings::ACCOUNTS['expense']));
        $deferredRows = array_values(array_filter($expenseRows, fn ($row) => $row['subtype'] === DeferredTaxReviews::ACCOUNTS['expense']));
        $operatingRows = array_values(array_filter($expenseRows, fn ($row) => ! in_array($row['subtype'],
            [CurrentTaxPostings::ACCOUNTS['expense'], DeferredTaxReviews::ACCOUNTS['expense']], true)));
        $incomeTax = SupportedMinor::sum(array_column($taxRows, 'balance_minor'));
        $deferredTax = SupportedMinor::sum(array_column($deferredRows, 'balance_minor'));
        $beforeTax = SupportedMinor::sum([$profit, $incomeTax, $deferredTax]);
        $sections = [];
        foreach ([
            'sales' => ['Sales revenue', 'income', $revenueRows],
            'cost_of_sales' => ['Cost of sales', 'cost_of_sales', $expenseRows],
            'gross_profit' => ['Gross profit', null, []],
            'other_income' => ['Other income', 'other_income', $revenueRows],
            'operating_expenses' => ['Operating and other expenses', 'expense', $operatingRows],
            'net_profit' => ['Net profit (loss)', null, []],
        ] as $key => [$label, $type, $rows]) {
            $rows = array_values(array_filter($rows, fn ($row) => $row['type'] === $type));
            $sections[$key] = ['label' => $label, 'rows' => $rows, 'total_minor' => SupportedMinor::sum(array_column($rows, 'balance_minor'))];
        }
        $sales = $sections['sales']['total_minor'];
        $gross = SupportedMinor::difference($sales, $sections['cost_of_sales']['total_minor']);
        $sections['gross_profit']['total_minor'] = $gross;
        $sections['net_profit']['total_minor'] = $profit;
        if ($taxRows !== [] || $deferredRows !== []) {
            $net = $sections['net_profit'];
            unset($sections['net_profit']);
            $sections['profit_before_tax'] = ['label' => 'Profit before income tax', 'rows' => [], 'total_minor' => $beforeTax];
            if ($taxRows !== []) {
                $sections['current_tax'] = ['label' => 'Current income tax and levy', 'rows' => $taxRows, 'total_minor' => $incomeTax];
            }
            if ($deferredRows !== []) {
                $sections['deferred_tax'] = ['label' => 'Deferred tax expense or benefit', 'rows' => $deferredRows, 'total_minor' => $deferredTax];
            }
            $sections['net_profit'] = $net;
        }
        $oci = array_values(array_filter($trialBalance, fn ($row) => $row['subtype'] === DeferredTaxReviews::ACCOUNTS['oci']));
        if ($oci !== []) {
            $sections['deferred_tax_oci'] = ['label' => 'Deferred tax recognised in other comprehensive income',
                'rows' => $oci, 'total_minor' => SupportedMinor::sum(array_column($oci, 'balance_minor'))];
        }

        return [
            'rev' => $revenueRows, 'exp' => $expenseRows, 'revenue' => $revenue, 'expenses' => $expenses, 'profit_minor' => $profit,
            'profit_before_tax_minor' => $beforeTax,
            'sections' => $sections, 'gross_margin_percent' => $sales > 0 ? round(100 * ($gross / $sales), 1) : null,
        ];
    }

    public function balanceSheet(int $companyId, string $asOf): array
    {
        $trialBalance = $this->trialBalance($companyId, $asOf);
        $result = [];
        foreach (['asset', 'liability', 'equity'] as $type) {
            $result[$type] = array_values(array_map(function ($row) use ($type) {
                $row['balance_minor'] = $type === 'asset' ? SupportedMinor::difference($row['debit_minor'], $row['credit_minor']) : SupportedMinor::difference($row['credit_minor'], $row['debit_minor']);

                return $row;
            }, array_filter($trialBalance, fn ($row) => $row['type'] === $type)));
        }
        $fiscalYear = FiscalYear::where('company_id', $companyId)->whereDate('starts_on', '<=', $asOf)->whereDate('ends_on', '>=', $asOf)->first();
        $currentProfit = $this->incomeStatement($companyId, $fiscalYear?->starts_on?->toDateString() ?? '0001-01-01', $asOf)['profit_minor'];
        $totalUnclosedProfit = $this->incomeStatement($companyId, '0001-01-01', $asOf)['profit_minor'];
        $result['current_earnings_minor'] = $currentProfit;
        $result['prior_earnings_minor'] = SupportedMinor::difference($totalUnclosedProfit, $currentProfit);
        $result['unclosed_earnings_minor'] = $totalUnclosedProfit;
        $result['assets_minor'] = SupportedMinor::sum(array_column($result['asset'], 'balance_minor'));
        $result['liabilities_minor'] = SupportedMinor::sum(array_column($result['liability'], 'balance_minor'));
        $result['equity_minor'] = SupportedMinor::sum([SupportedMinor::sum(array_column($result['equity'], 'balance_minor')), $totalUnclosedProfit]);
        $result['balanced'] = $result['assets_minor'] === SupportedMinor::sum([$result['liabilities_minor'], $result['equity_minor']]);

        return $result;
    }

    public function cashFlow(int $companyId, string $from, string $to): array
    {
        $lines = JournalLine::join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.company_id', $companyId)->where('accounts.company_id', $companyId)
            ->where('journal_entries.status', 'posted')->whereDate('journal_entries.entry_date', '>=', $from)->whereDate('journal_entries.entry_date', '<=', $to)
            ->get(['journal_entries.id as entry_id', 'journal_entries.source_type', 'journal_entries.metadata',
                'accounts.code', 'accounts.type', 'accounts.subtype', 'journal_lines.debit_minor', 'journal_lines.credit_minor',
                'journal_lines.native_currency', 'journal_lines.memo']);
        $totals = ['operating' => 0, 'investing' => 0, 'financing' => 0, 'unclassified' => 0];
        $cashDebit = $cashCredit = 0;
        $unclassifiedEntries = 0;
        $exchangeEffect = 0;
        foreach ($lines->groupBy('entry_id') as $entryLines) {
            $cashLines = $entryLines->filter(fn ($line) => $line->type === 'asset' && in_array($line->subtype, ['cash', 'bank'], true));
            if ($cashLines->isEmpty()) {
                continue;
            }
            $cashDebit = SupportedMinor::sum([$cashDebit, SupportedMinor::sum($cashLines->pluck('debit_minor'))]);
            $cashCredit = SupportedMinor::sum([$cashCredit, SupportedMinor::sum($cashLines->pluck('credit_minor'))]);
            $movement = SupportedMinor::sum($cashLines->map(fn ($line) => SupportedMinor::difference($line->debit_minor, $line->credit_minor)));
            $source = $entryLines->first()->source_type;
            if (in_array($source, ['bank_transfer', 'bank_transfer_reversal', 'bank_revaluation', BankCarryingReplay::ADJUSTMENT], true)) {
                $exchangeEffect = SupportedMinor::sum([$exchangeEffect, $movement]);

                continue;
            }
            if (in_array($source, ['payment', 'quick_transaction', 'quick_transaction_reversal', 'withholding_remittance',
                WithholdingRemittanceReturns::SOURCE, ...CurrentTaxSettlements::SOURCES], true)
                && $cashLines->contains(fn ($line) => $line->native_currency !== null)) {
                $metadata = json_decode($entryLines->first()->metadata ?? '{}', true);
                $bankFx = $metadata['cash_fx_minor'] ?? SupportedMinor::sum($entryLines
                    ->filter(fn ($line) => $line->code === '6900' && in_array($line->memo, NativeBankLedger::REALIZED_MEMOS, true))
                    ->map(fn ($line) => SupportedMinor::difference($line->credit_minor, $line->debit_minor)));
                $exchangeEffect = SupportedMinor::sum([$exchangeEffect, $bankFx]);
                $movement = SupportedMinor::difference($movement, $bankFx);
            }
            if ($movement === 0) {
                continue; // Internal transfers do not create cash flow.
            }
            if ($source === LeaseAccounting::PAYMENT) {
                $components = LeaseAccounting::cashComponents($movement, json_decode($entryLines->first()->metadata ?? '{}', true) ?: []);
                foreach ($components ?? ['unclassified' => $movement] as $class => $amount) {
                    $totals[$class] = SupportedMinor::sum([$totals[$class], $amount]);
                }
                $unclassifiedEntries += (int) ($components === null);

                continue;
            }
            $categories = [];
            foreach ($entryLines as $line) {
                if ($line->type === 'asset' && in_array($line->subtype, ['cash', 'bank'], true)) {
                    continue;
                }
                $category = match (true) {
                    $line->type === 'equity', in_array($line->subtype, ['loan', 'borrowing', 'debt'], true) => 'financing',
                    in_array($line->subtype, ['fixed_asset', 'investment', 'software_asset', 'software_wip'], true) => 'investing',
                    in_array($line->type, ['income', 'other_income', 'expense', 'cost_of_sales'], true),
                    in_array($line->subtype, ['receivable', 'payable', 'tax', 'deposit', 'prepayment', 'inventory'], true) => 'operating',
                    default => 'unclassified',
                };
                $categories[$category] = true;
            }
            // A controlled asset disposal includes cost, contra-asset and gain/loss
            // lines, but its cash proceeds are one investing flow.
            $category = match (true) {
                in_array($source, ['fixed_asset_disposal', SoftwareAssetLifecycle::DISPOSAL], true) => 'investing',
                in_array($source, PayrollSettlements::SOURCES, true) => 'operating',
                in_array($source, CurrentTaxSettlements::SOURCES, true) => 'operating',
                count($categories) === 1 => array_key_first($categories),
                default => 'unclassified',
            };
            if ($category === 'unclassified') {
                $unclassifiedEntries++;
            }
            $totals[$category] = SupportedMinor::sum([$totals[$category], $movement]);
        }
        $opening = $this->cashBalance($companyId, $from, true);
        $closing = $this->cashBalance($companyId, $to);
        $cashFlows = SupportedMinor::sum($totals);
        $net = SupportedMinor::sum([$cashFlows, $exchangeEffect]);

        return $totals + [
            'net_cash_flows_minor' => $cashFlows, 'exchange_effect_minor' => $exchangeEffect,
            'net_change_minor' => $net, 'opening_cash_minor' => $opening, 'closing_cash_minor' => $closing,
            'reconciled' => SupportedMinor::difference($closing, $opening) === $net,
            'classification_complete' => $unclassifiedEntries === 0,
            'unclassified_entries' => $unclassifiedEntries,
        ];
    }

    public function cashBalance(int $companyId, string $date, bool $before = false): int
    {
        return SupportedMinor::amount(JournalLine::join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.company_id', $companyId)->where('accounts.company_id', $companyId)
            ->where('journal_entries.status', 'posted')->where('accounts.type', 'asset')->whereIn('accounts.subtype', ['cash', 'bank'])
            ->whereDate('journal_entries.entry_date', $before ? '<' : '<=', $date)
            ->selectRaw('COALESCE(SUM(journal_lines.debit_minor-journal_lines.credit_minor),0) balance')->value('balance'));
    }
}
