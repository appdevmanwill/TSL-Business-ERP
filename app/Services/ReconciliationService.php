<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\JournalLine;

class ReconciliationService
{
    public function ledgerBalance(BankAccount $b, string $asOf): int
    {
        return SupportedMinor::amount(JournalLine::join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->where('journal_entries.company_id', $b->company_id)->where('journal_entries.status', 'posted')->whereDate('journal_entries.entry_date', '<=', $asOf)->where('journal_lines.account_id', $b->ledger_account_id)->selectRaw('COALESCE(SUM(debit_minor-credit_minor),0) balance')->value('balance'));
    }

    public function reconcile(BankAccount $b, string $end, int $statement, ?int $u = null): BankReconciliation
    {
        if ($b->currency !== Company::findOrFail($b->company_id)->base_currency) {
            throw new \DomainException('Foreign-currency reconciliation requires a native-currency subledger.');
        }$ledger = $this->ledgerBalance($b, $end);
        $statement = SupportedMinor::amount($statement);
        $diff = SupportedMinor::difference($statement, $ledger);

        return BankReconciliation::updateOrCreate(['bank_account_id' => $b->id, 'period_end' => $end], ['statement_balance_minor' => $statement, 'ledger_balance_minor' => $ledger, 'difference_minor' => $diff, 'status' => $diff === 0 ? 'completed' : 'draft', 'completed_by' => $diff === 0 ? $u : null, 'completed_at' => $diff === 0 ? now() : null]);
    }
}
