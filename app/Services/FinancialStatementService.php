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

        $rows = $query->groupBy('accounts.id', 'accounts.code', 'accounts.name', 'accounts.type', 'accounts.normal_balance')
            ->orderBy('accounts.code')->get([
                'accounts.id', 'accounts.code', 'accounts.name', 'accounts.type', 'accounts.normal_balance',
                DB::raw('SUM(journal_lines.debit_minor) debit_minor'), DB::raw('SUM(journal_lines.credit_minor) credit_minor'),
            ])->map(fn ($row) => [
                'account_id' => $row->id, 'code' => $row->code, 'name' => $row->name, 'type' => $row->type,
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

        return ['rev' => $revenueRows, 'exp' => $expenseRows, 'revenue' => $revenue, 'expenses' => $expenses, 'profit_minor' => SupportedMinor::difference($revenue, $expenses)];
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
            ->where('journal_entries.status', 'posted')->whereBetween('journal_entries.entry_date', [$from, $to])
            ->get(['journal_entries.id as entry_id', 'accounts.type', 'accounts.subtype', 'journal_lines.debit_minor', 'journal_lines.credit_minor']);
        $totals = ['operating' => 0, 'investing' => 0, 'financing' => 0, 'unclassified' => 0];
        $cashDebit = $cashCredit = 0;
        $unclassifiedEntries = 0;
        foreach ($lines->groupBy('entry_id') as $entryLines) {
            $cashLines = $entryLines->filter(fn ($line) => $line->type === 'asset' && in_array($line->subtype, ['cash', 'bank'], true));
            if ($cashLines->isEmpty()) {
                continue;
            }
            $cashDebit = SupportedMinor::sum([$cashDebit, SupportedMinor::sum($cashLines->pluck('debit_minor'))]);
            $cashCredit = SupportedMinor::sum([$cashCredit, SupportedMinor::sum($cashLines->pluck('credit_minor'))]);
            $movement = SupportedMinor::sum($cashLines->map(fn ($line) => SupportedMinor::difference($line->debit_minor, $line->credit_minor)));
            if ($movement === 0) {
                continue; // Internal transfers do not create cash flow.
            }
            $categories = [];
            foreach ($entryLines as $line) {
                if ($line->type === 'asset' && in_array($line->subtype, ['cash', 'bank'], true)) {
                    continue;
                }
                $category = match (true) {
                    $line->type === 'equity', in_array($line->subtype, ['loan', 'borrowing', 'debt'], true) => 'financing',
                    in_array($line->subtype, ['fixed_asset', 'investment'], true) => 'investing',
                    in_array($line->type, ['income', 'other_income', 'expense', 'cost_of_sales'], true),
                    in_array($line->subtype, ['receivable', 'payable', 'tax', 'deposit', 'prepayment', 'inventory'], true) => 'operating',
                    default => 'unclassified',
                };
                $categories[$category] = true;
            }
            $category = count($categories) === 1 ? array_key_first($categories) : 'unclassified';
            if ($category === 'unclassified') {
                $unclassifiedEntries++;
            }
            $totals[$category] = SupportedMinor::sum([$totals[$category], $movement]);
        }
        $opening = $this->cashBalance($companyId, $from, true);
        $closing = $this->cashBalance($companyId, $to);
        $net = SupportedMinor::sum($totals);

        return $totals + [
            'net_change_minor' => $net, 'opening_cash_minor' => $opening, 'closing_cash_minor' => $closing,
            'reconciled' => SupportedMinor::difference($closing, $opening) === $net,
            'classification_complete' => $unclassifiedEntries === 0,
            'unclassified_entries' => $unclassifiedEntries,
        ];
    }

    private function cashBalance(int $companyId, string $date, bool $before = false): int
    {
        return SupportedMinor::amount(JournalLine::join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.company_id', $companyId)->where('accounts.company_id', $companyId)
            ->where('journal_entries.status', 'posted')->where('accounts.type', 'asset')->whereIn('accounts.subtype', ['cash', 'bank'])
            ->whereDate('journal_entries.entry_date', $before ? '<' : '<=', $date)
            ->selectRaw('COALESCE(SUM(journal_lines.debit_minor-journal_lines.credit_minor),0) balance')->value('balance'));
    }
}
