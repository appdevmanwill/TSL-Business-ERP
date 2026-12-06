<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Builds a strictly read-only, permission-scoped aggregate financial snapshot for optional advisory AI.
 * Never exposes passwords, API keys, bank account numbers, customer contacts, or payroll bank details.
 */
class AIFinancialContextBuilder
{
    public function __construct(private readonly FinancialStatementService $statements) {}

    public function build(Company $company, User $user): array
    {
        $today = $company->localNow()->toDateString();
        $monthStart = $company->localNow()->startOfMonth()->toDateString();
        $yearStart = $company->localNow()->startOfYear()->toDateString();

        $scopes = [];
        $snapshot = [
            'company_name' => $company->name,
            'currency' => $company->base_currency,
            'as_of_date' => $today,
            'month_period' => $monthStart.' to '.$today,
            'ytd_period' => $yearStart.' to '.$today,
        ];

        if ($user->hasPermission($company->id, 'reports.view') || $user->hasPermission($company->id, 'dashboard.view')) {
            $scopes[] = 'Financial Statements (P&L, Balance Sheet, Cash)';
            try {
                $monthIncome = $this->statements->incomeStatement($company->id, $monthStart, $today);
                $ytdIncome = $this->statements->incomeStatement($company->id, $yearStart, $today);
                $balance = $this->statements->balanceSheet($company->id, $today);

                $cashBalanceMinor = 0;
                foreach ($balance['asset'] ?? [] as $assetRow) {
                    if (($assetRow['subtype'] ?? '') === 'cash' || str_starts_with((string) ($assetRow['code'] ?? ''), '10')) {
                        $cashBalanceMinor += (int) ($assetRow['balance_minor'] ?? 0);
                    }
                }

                $snapshot['this_month'] = [
                    'revenue' => Money::toDecimal((int) ($monthIncome['revenue'] ?? 0)),
                    'expenses' => Money::toDecimal((int) ($monthIncome['expenses'] ?? 0)),
                    'net_profit' => Money::toDecimal((int) ($monthIncome['profit_minor'] ?? 0)),
                    'gross_margin_percent' => $monthIncome['gross_margin_percent'] ?? null,
                ];
                $snapshot['year_to_date'] = [
                    'revenue' => Money::toDecimal((int) ($ytdIncome['revenue'] ?? 0)),
                    'expenses' => Money::toDecimal((int) ($ytdIncome['expenses'] ?? 0)),
                    'net_profit' => Money::toDecimal((int) ($ytdIncome['profit_minor'] ?? 0)),
                ];
                $snapshot['balance_sheet'] = [
                    'cash_and_bank' => Money::toDecimal($cashBalanceMinor),
                    'total_assets' => Money::toDecimal((int) ($balance['assets_minor'] ?? 0)),
                    'total_liabilities' => Money::toDecimal((int) ($balance['liabilities_minor'] ?? 0)),
                    'total_equity' => Money::toDecimal((int) ($balance['equity_minor'] ?? 0)),
                    'balanced' => (bool) ($balance['balanced'] ?? false),
                ];
            } catch (\Throwable) {
                $snapshot['statements_note'] = 'Aggregate statement summary temporarily unavailable.';
            }
        }

        if ($user->hasPermission($company->id, 'documents.view')) {
            $scopes[] = 'Invoices & Bills Summary';
            $openInvoices = BusinessDocument::where('company_id', $company->id)
                ->where('type', 'invoice')
                ->where('status', 'posted')
                ->where('balance_minor', '>', 0)
                ->get(['number', 'currency', 'balance_minor', 'due_date']);

            $overdueInvoices = $openInvoices
                ->filter(fn (BusinessDocument $doc) => $doc->due_date && $doc->due_date->toDateString() < $today)
                ->sortBy('due_date');

            $openBills = BusinessDocument::where('company_id', $company->id)
                ->where('type', 'bill')
                ->where('status', 'posted')
                ->where('balance_minor', '>', 0)
                ->get(['number', 'currency', 'balance_minor', 'due_date']);

            $overdueBills = $openBills
                ->filter(fn (BusinessDocument $doc) => $doc->due_date && $doc->due_date->toDateString() < $today);

            $snapshot['receivables'] = [
                'open_invoice_count' => $openInvoices->count(),
                'overdue_invoice_count' => $overdueInvoices->count(),
                'top_overdue_invoices' => $overdueInvoices->take(5)->values()->map(fn (BusinessDocument $doc) => [
                    'number' => $doc->number,
                    'currency' => $doc->currency,
                    'balance' => Money::toDecimal((int) $doc->balance_minor),
                    'due_date' => $doc->due_date?->toDateString(),
                ])->all(),
            ];
            $snapshot['payables'] = [
                'open_bill_count' => $openBills->count(),
                'overdue_bill_count' => $overdueBills->count(),
            ];
        }

        if ($user->hasPermission($company->id, 'tax.view')) {
            $scopes[] = 'VAT Position';
            $vatAccounts = Account::where('company_id', $company->id)
                ->where('subtype', 'tax')
                ->whereIn('code', ['1150', '2100'])
                ->get(['id', 'code', 'name', 'normal_balance']);
            $vatSummary = [];
            foreach ($vatAccounts as $acct) {
                $row = DB::table('journal_lines')
                    ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                    ->where('journal_entries.company_id', $company->id)
                    ->where('journal_entries.status', 'posted')
                    ->where('journal_lines.account_id', $acct->id)
                    ->selectRaw('COALESCE(SUM(debit_minor), 0) as d, COALESCE(SUM(credit_minor), 0) as c')
                    ->first();
                $net = $acct->normal_balance === 'debit'
                    ? ((int) ($row->d ?? 0) - (int) ($row->c ?? 0))
                    : ((int) ($row->c ?? 0) - (int) ($row->d ?? 0));
                $vatSummary[$acct->code.' '.$acct->name] = Money::toDecimal($net);
            }
            $snapshot['vat_position'] = $vatSummary;
        }

        return [
            'scopes' => $scopes,
            'snapshot' => $snapshot,
        ];
    }
}
