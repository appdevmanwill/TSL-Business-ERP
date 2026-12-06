<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankLedgerCutover;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use DomainException;
use Illuminate\Database\Eloquent\Builder;

final class NativeBankLedger
{
    public const MISSING_HISTORY = 'This bank ledger has entries without verified amounts in the bank currency. Finance must review its opening balance and history.';

    public const REALIZED_MEMOS = ['Realized bank FX gain', 'Realized bank FX loss'];

    public const TRANSFER_PRINCIPAL = 'Bank transfer principal';

    public static function bookedAmounts(array $lines): array
    {
        return array_map(fn (array $line) => [
            $line['account_id'], $line['debit_minor'], $line['credit_minor'], $line['native_currency'] ?? null, $line['native_amount_minor'] ?? null,
        ], $lines);
    }

    public static function inverseMovements(JournalEntry $entry): array
    {
        return $entry->lines->whereNotNull('native_amount_minor')->mapWithKeys(fn (JournalLine $line) => [
            $line->account_id => ['currency' => $line->native_currency, 'amount_minor' => -$line->native_amount_minor],
        ])->all();
    }

    public function fxAccount(int $companyId): Account
    {
        $account = Account::where('company_id', $companyId)->where('code', '6900')->where('active', true)->first();
        if (! $account || $account->type !== 'expense') {
            throw new DomainException('An active FX gain/loss account (6900) is required.');
        }

        return $account;
    }

    public function position(BankAccount $bank, string $asOf, bool $lock = false): array
    {
        $query = $this->postedLines($bank)->where('journal_entries.entry_date', '<=', $asOf);
        $position = $query->selectRaw(
            'COALESCE(SUM(debit_minor - credit_minor), 0) AS functional_balance, '
            .'COALESCE(SUM(native_amount_minor), 0) AS native_balance, '
            .'COALESCE(SUM(CASE WHEN native_currency IS NULL OR native_currency <> ? OR native_amount_minor IS NULL THEN 1 ELSE 0 END), 0) AS untracked, '
            .'MAX(journal_entries.entry_date) AS latest_date',
            [$bank->currency],
        )->when($lock, fn ($query) => $query->lockForUpdate())->first();

        return [
            'functional' => SupportedMinor::amount($position->functional_balance),
            'native' => SupportedMinor::amount($position->native_balance),
            'untracked' => (int) $position->untracked > 0,
            'latest_date' => $position->latest_date,
        ];
    }

    public function verifiedPosition(BankAccount $bank, string $date, bool $lock = false): array
    {
        // Include all postings. A later cost movement depends on the earlier carrying value.
        $position = $this->position($bank, '9999-12-31', $lock);
        $this->assertKnownPosition($position);
        if ($position['latest_date'] !== null && $position['latest_date'] > $date) {
            throw new DomainException('A bank movement cannot precede the latest recorded movement in this account.');
        }

        return $position;
    }

    public function assertKnownPosition(array $position): void
    {
        if ($position['untracked']) {
            throw new DomainException(self::MISSING_HISTORY);
        }
        if ($position['native'] < 0 || $position['functional'] < 0) {
            throw new DomainException('Ask Finance to review the negative foreign-bank balance.');
        }
    }

    public function assertValuationOrder(BankAccount $bank, string $date, bool $lock): void
    {
        if ($this->hasDependentMovements($bank, $date, $lock)) {
            throw new DomainException('Review the later bank movements in Banking before posting this earlier revaluation.');
        }
    }

    public function hasDependentMovements(BankAccount $bank, string $date, bool $lock): bool
    {
        // Later booked inflows add their own functional value. Later withdrawals and
        // valuations consumed this bank's carrying value, so they need a separate review.
        return $this->postedLines($bank)->where('journal_entries.entry_date', '>', $date)
            ->where(fn ($line) => $line->whereNull('journal_lines.native_amount_minor')
                ->orWhere('journal_lines.native_amount_minor', '<=', 0)->orWhereNull('journal_lines.native_currency')
                ->orWhere('journal_lines.native_currency', '<>', $bank->currency)
                ->orWhereColumn('journal_lines.debit_minor', '<=', 'journal_lines.credit_minor'))
            ->when($lock, fn ($query) => $query->lockForUpdate())->first(['journal_lines.id']) !== null;
    }

    private function postedLines(BankAccount $bank): Builder
    {
        return JournalLine::join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.company_id', $bank->company_id)->where('journal_entries.status', 'posted')
            ->where('journal_lines.account_id', $bank->ledger_account_id);
    }

    /**
     * Only source services supply movements, using their stored currency and gross amount.
     * Generic journal input cannot attach native amounts or post to a foreign bank.
     */
    public function project(int $companyId, string $date, array $lines, array $movements, bool $lock = false, ?string $sourceType = null, bool $preserveCarrying = false, bool $historicalCarrying = false): array
    {
        $transfer = in_array($sourceType, ['bank_transfer', 'bank_transfer_reversal'], true);
        $valuation = $sourceType === 'bank_revaluation' || $historicalCarrying;
        $accountIds = array_column($lines, 'account_id');
        if ($lock) {
            // Serialize movement with bank assignment, reconciliation and other postings.
            $accountIds = Account::where('company_id', $companyId)->whereIn('id', $accountIds)
                ->where('type', 'asset')->whereIn('subtype', ['bank', 'cash'])->orderBy('id')
                ->lockForUpdate()->pluck('id')->all();
        }
        if ($accountIds !== [] && BankLedgerCutover::where('company_id', $companyId)->whereIn('source_account_id', $accountIds)
            ->where('status', 'approved')->where('effective_on', '>', $date)
            ->when($lock, fn ($query) => $query->sharedLock())->first(['id'])) {
            throw new DomainException('The posting date precedes the reviewed split of the original bank ledger.');
        }
        $profiles = BankAccount::where('company_id', $companyId)->whereIn('ledger_account_id', $accountIds)
            ->orderBy('ledger_account_id')->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->groupBy('ledger_account_id');
        if ($profiles->isEmpty() && ! $transfer && ! $valuation) {
            return $lines;
        }

        $baseCurrency = Company::findOrFail($companyId)->base_currency;
        $seen = [];
        foreach ($lines as $index => $line) {
            $accountId = $line['account_id'];
            $candidates = $profiles->get($accountId);
            $functionalAmount = $line['debit_minor'] - $line['credit_minor'];
            $opened = $candidates?->first()?->ledger_opened_on;
            if ($opened && $date < $opened->toDateString()) {
                throw new DomainException('The posting date precedes the dedicated bank ledger opening.');
            }
            if ($transfer && ($line['memo'] ?? null) === self::TRANSFER_PRINCIPAL) {
                $profile = $candidates?->first();
                if (! $profile?->active || $candidates->count() !== 1) {
                    throw new DomainException('The transfer needs two dedicated, active bank profiles.');
                }
                if ($profile->currency === $baseCurrency && $functionalAmount < 0
                    && $this->position($profile, $date, $lock)['functional'] < -$functionalAmount) {
                    throw new DomainException('The bank ledger balance does not cover this transfer.');
                }
            }
            $bank = $candidates?->first(fn (BankAccount $profile) => $profile->currency !== $baseCurrency);
            if (! $bank) {
                continue;
            }
            if ($candidates->count() !== 1 || ! $bank->active) {
                throw new DomainException('Foreign-bank posting requires a dedicated, active bank profile.');
            }
            $movement = $movements[$accountId] ?? null;
            if (($movement['currency'] ?? null) !== $bank->currency || isset($seen[$accountId])) {
                throw new DomainException('Use a supported bank payment or transaction in '.$bank->currency.' for this account.');
            }
            $seen[$accountId] = true;
            $nativeAmount = SupportedMinor::amount($movement['amount_minor']);
            if ($valuation ? $nativeAmount !== 0 : ($nativeAmount === 0 || ($nativeAmount > 0) !== ($functionalAmount > 0))) {
                throw new DomainException('The bank movement must agree with its journal direction.');
            }

            $position = $valuation ? $this->position($bank, $date, $lock) : $this->verifiedPosition($bank, $date, $lock);
            if ($valuation && ! $historicalCarrying) {
                $this->assertKnownPosition($position);
                $this->assertValuationOrder($bank, $date, $lock);
            }
            $remaining = SupportedMinor::sum([$position['native'], $nativeAmount]);
            if ($remaining < 0) {
                throw new DomainException('The verified foreign-bank balance does not cover this movement.');
            }
            if ($nativeAmount < 0 && ! $preserveCarrying) {
                $carrying = Money::proportion($position['functional'], -$nativeAmount, $position['native']);
                if ($carrying === 0) {
                    throw new DomainException('The foreign-bank withdrawal carrying amount rounds to zero in the functional currency.');
                }
                $lines[$index]['credit_minor'] = $carrying;
                $gain = SupportedMinor::sum([$carrying, $functionalAmount]);
                if ($gain !== 0) {
                    $lines[] = [
                        'account_id' => $this->fxAccount($companyId)->id, 'debit_minor' => max($gain, 0), 'credit_minor' => max(-$gain, 0),
                        'memo' => $gain < 0 ? 'Realized bank FX gain' : 'Realized bank FX loss',
                    ];
                }
                $functionalAmount = -$carrying;
            }
            $functionalRemaining = SupportedMinor::sum([$position['functional'], $functionalAmount]);
            if (! $historicalCarrying && ($functionalRemaining < 0 || ($remaining === 0 && $functionalRemaining !== 0))) {
                throw new DomainException('The bank movement would leave an inconsistent carrying balance. Ask Finance to review the correction.');
            }
            $lines[$index]['native_currency'] = $bank->currency;
            $lines[$index]['native_amount_minor'] = $nativeAmount;
        }

        return $lines;
    }
}
