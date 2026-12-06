<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class BankCloseValuations
{
    public function __construct(private NativeBankLedger $native, private BankOperations $banks, private PeriodLockService $periods) {}

    public function assess(Company $company, AccountingPeriod $period, bool $lock = false): array
    {
        $date = $period->ends_on->toDateString();
        if ($lock) {
            // Use the posting order: period, then affected ledger accounts, then profiles.
            app(BankCarryingReplay::class)->lockScope($company);
        }
        $profiles = BankAccount::profilesWithLedger($company->id)->where('currency', '<>', $company->base_currency);
        $rows = [];
        foreach ($profiles as $bank) {
            $row = ['bank_id' => $bank->id, 'name' => $bank->name, 'currency' => $bank->currency];
            try {
                $position = $this->native->position($bank, $date, $lock);
                if (! $position['untracked'] && $position['native'] === 0 && $position['functional'] === 0) {
                    continue;
                }
                $row += ['native_minor' => $position['native'], 'carrying_minor' => $position['functional']];
                if ($bank->shared_ledger) {
                    throw new DomainException('Resolve the shared ledger mapping before valuing its foreign bank balances.');
                }
                if ($date > $company->localNow()->toDateString()) {
                    throw new DomainException('Review the closing rate on or after the period end date.');
                }
                $preview = $this->banks->closingValue($company, $bank, $date, $position, $lock);
                if ($preview['difference_minor'] !== 0 && ($blocker = $bank->reconciliationBlocker(false))) {
                    throw new DomainException($blocker);
                }
                if (isset($preview['carrying_plan'])) {
                    $rows[] = $row + ['status' => 'blocked', 'preview' => $preview,
                        'message' => 'Review this valuation and its dated carrying adjustments on the bank account before locking the period.'];

                    continue;
                }
                $rows[] = $row + ['status' => $preview['difference_minor'] === 0 ? 'matched' : 'needs_posting', 'preview' => $preview];
            } catch (DomainException $error) {
                $rows[] = $row + ['status' => 'blocked', 'message' => $error->getMessage()];
            }
        }
        $unresolved = collect($rows)->where('status', '!=', 'matched');

        return [
            'date' => $date, 'currency' => $company->base_currency, 'rows' => $rows,
            'unresolved' => $unresolved->count(), 'postable' => $unresolved->where('status', 'needs_posting')->count(),
            'revision' => hash('sha256', json_encode([$period->id, $date, $company->base_currency, $rows], JSON_THROW_ON_ERROR)),
        ];
    }

    public function post(Company $company, AccountingPeriod $period, User $actor, string $revision): int
    {
        abort_unless($period->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, 'periods.manage')
            && $actor->hasPermission($company->id, 'banking.reconcile') && $actor->hasPermission($company->id, 'journals.post'), 403);

        return DB::transaction(function () use ($company, $period, $actor, $revision) {
            $date = $period->ends_on->toDateString();
            $this->periods->assertOpen($company->id, $date);
            $period = AccountingPeriod::where('company_id', $company->id)->lockForUpdate()->findOrFail($period->id);
            if ($period->status !== 'open' || $period->ends_on->toDateString() !== $date) {
                throw new DomainException('The selected period changed. Reload Financial Close before posting.');
            }
            $close = $this->assess($company, $period, lock: true);
            if (! hash_equals($close['revision'], $revision)) {
                throw new DomainException('Bank balances, rates or review status changed. Reload Financial Close and confirm the updated amounts.');
            }
            $posted = 0;
            foreach ($close['rows'] as $row) {
                if ($row['status'] === 'needs_posting') {
                    $this->banks->revalue($company, $row['bank_id'], $date, $row['preview']['revision'], $actor->id);
                    $posted++;
                }
            }

            return $posted;
        }, 3);
    }
}
