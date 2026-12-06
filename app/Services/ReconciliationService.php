<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\JournalLine;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReconciliationService
{
    public function __construct(private NativeBankLedger $nativeBanks) {}

    public function profiles(Company $company, string $asOf): Collection
    {
        return BankAccount::profilesWithLedger($company->id)->each(function (BankAccount $profile) use ($company, $asOf) {
            $blocker = $profile->reconciliationBlocker($profile->shared_ledger);
            if ($profile->ledger_opened_on && $asOf < $profile->ledger_opened_on->toDateString()) {
                $blocker = 'This dedicated ledger opened on '.$profile->ledger_opened_on->toDateString().'. Earlier saved reconciliations retain their original values.';
            }
            $balance = $functional = null;
            if ($blocker === null) {
                if ($profile->currency === $company->base_currency) {
                    $balance = $this->ledgerBalance($profile, $asOf);
                } else {
                    $position = $this->nativeBanks->position($profile, $asOf);
                    $functional = $position['functional'];
                    if ($position['untracked']) {
                        $blocker = NativeBankLedger::MISSING_HISTORY;
                    } else {
                        $balance = $position['native'];
                    }
                }
            }
            $profile->setAttribute('reconciliation_blocker', $blocker);
            $profile->setAttribute('ledger_balance_minor', $balance);
            $profile->setAttribute('functional_ledger_balance_minor', $functional);
            $profile->unsetRelation('ledgerAccount');
        });
    }

    private function ledgerBalance(BankAccount $b, string $asOf): int
    {
        return SupportedMinor::amount(JournalLine::join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->where('journal_entries.company_id', $b->company_id)->where('journal_entries.status', 'posted')->whereDate('journal_entries.entry_date', '<=', $asOf)->where('journal_lines.account_id', $b->ledger_account_id)->selectRaw('COALESCE(SUM(debit_minor-credit_minor),0) balance')->value('balance'));
    }

    public function reconcile(BankAccount $b, string $end, int $statement, ?int $u = null): BankReconciliation
    {
        return DB::transaction(function () use ($b, $end, $statement, $u) {
            $b = BankAccount::lockDedicated($b->company_id, [$b->id])[$b->id];
            if ($b->ledger_opened_on && $end < $b->ledger_opened_on->toDateString()) {
                throw new DomainException('Reconcile this dedicated ledger on or after its opening date.');
            }
            $baseCurrency = Company::findOrFail($b->company_id)->base_currency;
            if ($b->currency === $baseCurrency) {
                $ledger = $this->ledgerBalance($b, $end);
            } else {
                $position = $this->nativeBanks->position($b, $end, lock: true);
                if ($position['untracked']) {
                    throw new DomainException(NativeBankLedger::MISSING_HISTORY);
                }
                $ledger = $position['native'];
            }
            $statement = SupportedMinor::amount($statement);
            $diff = SupportedMinor::difference($statement, $ledger);

            return BankReconciliation::updateOrCreate(['bank_account_id' => $b->id, 'period_end' => $end], ['statement_balance_minor' => $statement, 'ledger_balance_minor' => $ledger, 'difference_minor' => $diff, 'status' => $diff === 0 ? 'completed' : 'draft', 'completed_by' => $diff === 0 ? $u : null, 'completed_at' => $diff === 0 ? now() : null, 'currency' => $b->currency]);
        }, 3);
    }
}
