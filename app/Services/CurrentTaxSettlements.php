<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\CurrentTaxPosting;
use App\Models\CurrentTaxSettlement;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\WithholdingEntry;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class CurrentTaxSettlements
{
    public const POSTING = 'current_tax_settlement';

    public const REVERSAL = 'current_tax_settlement_reversal';

    public const SOURCES = [self::POSTING, self::REVERSAL];

    public function __construct(
        private JournalService $journals,
        private NativeBankLedger $banks,
        private PeriodLockService $periods,
        private AuditService $audit,
    ) {}

    public function prepare(Company $company, User $actor, CurrentTaxPosting $provision, array $data): CurrentTaxSettlement
    {
        abort_unless($provision->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, 'tax.manage'), 403);

        return DB::transaction(function () use ($company, $actor, $provision, $data) {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $provision = CurrentTaxPosting::where('company_id', $company->id)->lockForUpdate()->findOrFail($provision->id);
            $this->periods->assertOpen($company->id, $data['settled_on']);
            $this->assertActive($company, $provision, $data['settled_on']);
            $settlement = new CurrentTaxSettlement([
                'company_id' => $company->id, 'current_tax_posting_id' => $provision->id, 'prepared_by' => $actor->id,
                'settled_on' => $data['settled_on'], 'kind' => $data['kind'], 'status' => 'pending',
                'authority' => trim($data['authority']), 'reference' => trim($data['reference']),
                'source_currency' => strtoupper($data['source_currency']), 'functional_currency' => $company->base_currency,
                'withholding_entry_id' => $data['kind'] === 'credit' ? ($data['withholding_entry_id'] ?? null) : null,
                'offset_account_id' => $data['kind'] === 'cash' ? ($data['cash_account_id'] ?? null) : null,
                'exchange_rate' => $data['kind'] === 'cash' ? ($data['exchange_rate'] ?? null) : null,
                'source_minor' => Money::fromDecimal($data['source_amount']),
            ]);
            foreach (array_keys(CurrentTaxPostings::COMPONENTS) as $part) {
                $settlement->{$part.'_minor'} = Money::fromDecimal($data[$part.'_amount'] ?? '0');
            }
            $settlement->reference_key = hash('sha256', json_encode([
                mb_strtolower($settlement->authority),
                mb_strtolower($settlement->reference),
                $settlement->kind,
                $settlement->kind === 'credit' ? (int) $settlement->withholding_entry_id : null,
            ], JSON_THROW_ON_ERROR));
            if ($this->query($company->id)->where('reference_key', $settlement->reference_key)->exists()) {
                throw new DomainException('This cash receipt or authority reference for the selected credit is already recorded.');
            }
            $basis = $this->newBasis($company, $provision, $settlement);
            $settlement->fill($basis['amounts'] + ['review_basis' => $basis])->save();
            $this->record($settlement, $actor, 'tax.current_settlement_prepared');

            return $settlement;
        }, 3);
    }

    public function correct(Company $company, User $actor, CurrentTaxSettlement $original, array $data): CurrentTaxSettlement
    {
        abort_unless($original->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, 'tax.manage'), 403);

        return DB::transaction(function () use ($company, $actor, $original, $data) {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $original = $this->query($company->id)->lockForUpdate()->findOrFail($original->id);
            $provision = CurrentTaxPosting::where('company_id', $company->id)->lockForUpdate()->findOrFail($original->current_tax_posting_id);
            $this->periods->assertOpen($company->id, $data['settled_on']);
            $this->assertActive($company, $provision, $data['settled_on']);
            $this->assertCorrectable($original, $data['settled_on']);
            if ($this->query($company->id)->where('corrects_id', $original->id)->where('status', 'pending')->exists()) {
                throw new DomainException('A correction for this settlement is already awaiting review.');
            }
            $correction = new CurrentTaxSettlement(array_replace($original->only($original->getFillable()), [
                'corrects_id' => $original->id, 'settled_on' => $data['settled_on'], 'prepared_by' => $actor->id, 'status' => 'pending',
                'reference' => $data['reference'], 'reference_key' => null, 'journal_entry_id' => null,
                'reviewed_by' => null, 'reviewed_at' => null, 'review_reference' => null,
            ]));
            $correction->review_basis = $this->reversalBasis($provision, $correction, $original);
            $correction->save();
            $this->record($correction, $actor, 'tax.current_settlement_correction_prepared');

            return $correction;
        }, 3);
    }

    public function review(Company $company, User $actor, CurrentTaxSettlement $settlement, array $data): void
    {
        abort_unless($settlement->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, 'tax.manage') && $actor->hasPermission($company->id, 'journals.post'), 403);
        DB::transaction(function () use ($company, $actor, $settlement, $data) {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $settlement = $this->query($company->id)->lockForUpdate()->findOrFail($settlement->id);
            $provision = CurrentTaxPosting::where('company_id', $company->id)->lockForUpdate()->findOrFail($settlement->current_tax_posting_id);
            $original = $settlement->corrects_id ? $this->query($company->id)->lockForUpdate()->findOrFail($settlement->corrects_id) : null;
            if ($settlement->status !== 'pending' || in_array($actor->id, [$settlement->prepared_by, $original?->prepared_by], true)) {
                throw new DomainException('A different authorised reviewer must decide this pending settlement.');
            }
            $approve = $data['decision'] === 'approve';
            $journal = null;
            if ($approve) {
                if (! $settlement->prepared_by || $settlement->functional_currency !== $company->base_currency) {
                    throw new DomainException('Confirm an attributable preparer and the original functional currency.');
                }
                $date = $settlement->settled_on->toDateString();
                $this->periods->assertOpen($company->id, $date);
                $this->assertActive($company, $provision, $date);
                if ($original) {
                    $this->assertCorrectable($original, $date);
                }
                $basis = $original ? $this->reversalBasis($provision, $settlement, $original) : $this->newBasis($company, $provision, $settlement);
                if (! $this->sameBasis($basis, $settlement->review_basis)) {
                    throw new DomainException('A reviewed balance or bank carrying value changed. Decline and prepare a fresh settlement.');
                }
                $source = $original ? self::REVERSAL : self::POSTING;
                $metadata = $original ? ['corrects_journal_id' => $original->journal_entry_id,
                    'cash_fx_minor' => -SupportedMinor::amount($original->journal->metadata['cash_fx_minor'] ?? 0)] : [];
                $journal = $this->journals->post($company->id, $date,
                    $original ? 'Correct current tax settlement' : 'Settle current tax · '.$settlement->authority,
                    $basis['lines'], $source, $settlement->id, $actor->id, $metadata,
                    bankMovements: $this->bankMovements($settlement), expectedBankLines: $basis['projected']);
            }
            $settlement->update(['status' => $approve ? 'posted' : 'declined', 'journal_entry_id' => $journal?->id,
                'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_reference' => $data['review_reference'],
                'reference_key' => $approve ? $settlement->reference_key : null]);
            $this->record($settlement, $actor, 'tax.current_settlement_reviewed');
        }, 3);
    }

    public function query(int $company): Builder
    {
        return CurrentTaxSettlement::where('company_id', $company);
    }

    public function balance(CurrentTaxPosting $provision): array
    {
        $query = $this->query($provision->company_id)->where('current_tax_posting_id', $provision->id)->where('status', 'posted');
        $remaining = [];
        foreach (array_keys(CurrentTaxPostings::COMPONENTS) as $part) {
            $remaining[$part] = [
                'minor' => SupportedMinor::difference($provision->{$part.'_minor'}, $this->net($query, $part.'_minor')),
                'base_minor' => SupportedMinor::difference($provision->{$part.'_base_minor'}, $this->net($query, $part.'_base_minor')),
            ];
        }

        return $remaining;
    }

    public function creditBalance(WithholdingEntry $entry): array
    {
        $query = $this->query($entry->company_id)->where('withholding_entry_id', $entry->id)->where('status', 'posted');

        return ['minor' => SupportedMinor::difference(SupportedMinor::amount($entry->amount_minor), $this->net($query, 'source_minor')),
            'base_minor' => SupportedMinor::difference(SupportedMinor::amount($entry->base_amount_minor), $this->net($query, 'source_base_minor'))];
    }

    public function creditApplications(int $company, string $date): \Illuminate\Database\Query\Builder
    {
        return $this->query($company)->whereNotNull('withholding_entry_id')->where('status', 'posted')->whereDate('settled_on', '<=', $date)
            ->groupBy('withholding_entry_id')->selectRaw('withholding_entry_id,
                SUM(CASE WHEN corrects_id IS NULL THEN source_minor ELSE -CAST(source_minor AS SIGNED) END) AS applied_minor,
                SUM(CASE WHEN corrects_id IS NULL THEN source_base_minor ELSE -CAST(source_base_minor AS SIGNED) END) AS applied_base_minor')->toBase();
    }

    public function assertProvisionCorrection(CurrentTaxPosting $provision, string $date): void
    {
        $query = $this->query($provision->company_id)->where('current_tax_posting_id', $provision->id);
        if ((clone $query)->where('status', 'pending')->exists()
            || (clone $query)->where('status', 'posted')->whereDate('settled_on', '>', $date)->exists()
            || collect(array_keys(CurrentTaxPostings::COMPONENTS))->contains(fn ($part) => $this->net((clone $query)->where('status', 'posted'), $part.'_minor') !== 0)) {
            throw new DomainException('Resolve settlement reviews and reverse applied settlements before correcting the provision.');
        }
    }

    public function assertJournal(int $company, string $date, array $lines, string $source, ?int $id, array $meta, array $movements, ?array $expected): void
    {
        $settlement = $this->query($company)->where('status', 'pending')->find($id);
        $original = $settlement?->corrects_id ? $this->query($company)->find($settlement->corrects_id) : null;
        if (! $settlement || $date !== $settlement->settled_on->toDateString() || ($source === self::REVERSAL) !== (bool) $original
            || ($meta['corrects_journal_id'] ?? null) !== $original?->journal_entry_id || $this->bankMovements($settlement) !== $movements
            || ! $this->sameBasis($expected ?? [], $settlement->review_basis['projected'])
            || NativeBankLedger::bookedAmounts($lines) !== NativeBankLedger::bookedAmounts($settlement->review_basis['lines'])) {
            throw new DomainException('The current tax settlement journal does not match its reviewed accounting basis.');
        }
    }

    private function newBasis(Company $company, CurrentTaxPosting $provision, CurrentTaxSettlement $settlement): array
    {
        $date = $settlement->settled_on->toDateString();
        $native = $settlement->only(['cit_minor', 'levy_minor', 'top_up_minor']);
        if ($settlement->source_minor <= 0 || SupportedMinor::sum($native) <= 0 || min($native) < 0) {
            throw new DomainException('Enter positive settlement and source amounts.');
        }
        if ($settlement->source_currency === 'NGN' && $settlement->source_minor !== SupportedMinor::sum($native)) {
            throw new DomainException('The NGN source amount must equal the tax amount being settled.');
        }
        $remaining = $this->balance($provision);
        $lines = $amounts = [];
        foreach (array_keys(CurrentTaxPostings::COMPONENTS) as $part) {
            $amount = $native[$part.'_minor'];
            $base = $amount > 0 ? $this->share($remaining[$part], $amount) : 0;
            $amounts[$part.'_base_minor'] = $base;
            if ($amount > 0) {
                $id = $provision->{$part.'_account_id'};
                if (! Account::where('company_id', $company->id)->where('type', 'liability')->where('active', true)
                    ->where('subtype', CurrentTaxPostings::ACCOUNTS[$part])->sharedLock()->find($id)) {
                    throw new DomainException('The original current-tax liability account must be active and correctly classified.');
                }
                $lines[] = ['account_id' => (int) $id, 'debit_minor' => $base, 'credit_minor' => 0];
            }
        }
        $liabilityBase = SupportedMinor::sum($amounts);
        $creditRemaining = null;
        if ($settlement->kind === 'credit') {
            if ($settlement->levy_minor || $settlement->top_up_minor) {
                throw new DomainException('Apply eligible customer withholding only to company income tax.');
            }
            $credit = $this->customerCredit($company, $settlement);
            $creditRemaining = $this->creditBalance($credit);
            $sourceBase = $this->share($creditRemaining, $settlement->source_minor);
            $accountId = (int) $credit->account_id;
        } else {
            $accountId = (int) $this->cashSource($company, $settlement)->id;
            Money::assertCurrencyRate($company->base_currency, $settlement->source_currency, $settlement->exchange_rate ?? '0');
            $sourceBase = Money::baseAmount($settlement->source_minor, $settlement->exchange_rate);
            if ($sourceBase <= 0) {
                throw new DomainException('The payment conversion must produce a positive amount in functional currency.');
            }
        }
        $lines[] = ['account_id' => $accountId, 'debit_minor' => 0, 'credit_minor' => $sourceBase];
        $difference = SupportedMinor::difference($sourceBase, $liabilityBase);
        $fx = $difference === 0 ? null : $this->banks->fxAccount($company->id)->id;
        if ($fx) {
            $lines[] = ['account_id' => $fx, 'debit_minor' => max(0, $difference), 'credit_minor' => max(0, -$difference)];
        }
        $amounts += ['offset_account_id' => $accountId, 'fx_account_id' => $fx, 'source_base_minor' => $sourceBase];
        $projected = $this->banks->project($company->id, $date, $lines, $this->bankMovements($settlement), lock: true, sourceType: self::POSTING);

        return ['remaining' => $remaining, 'credit_remaining' => $creditRemaining, 'amounts' => $amounts,
            'lines' => $lines, 'projected' => NativeBankLedger::bookedAmounts($projected)];
    }

    private function reversalBasis(CurrentTaxPosting $provision, CurrentTaxSettlement $correction, CurrentTaxSettlement $original): array
    {
        $entry = $original->journal()->with('lines')->sole();
        $lines = $entry->lines->map(fn ($line) => ['account_id' => (int) $line->account_id,
            'debit_minor' => (int) $line->credit_minor, 'credit_minor' => (int) $line->debit_minor])->all();
        $projected = $this->banks->project($original->company_id, $correction->settled_on->toDateString(),
            $lines, $this->bankMovements($correction), lock: true, sourceType: self::REVERSAL);

        return ['remaining' => $this->balance($provision), 'lines' => $lines, 'projected' => NativeBankLedger::bookedAmounts($projected)];
    }

    private function customerCredit(Company $company, CurrentTaxSettlement $settlement): WithholdingEntry
    {
        $credit = WithholdingEntry::where('company_id', $company->id)->where('direction', 'receipt')
            ->with(['allocation.payment', 'allocation.document'])->lockForUpdate()->find($settlement->withholding_entry_id);
        $payment = $credit?->allocation?->payment;
        $date = $settlement->settled_on->toDateString();
        if (! $credit || $credit->deducted_on->toDateString() > $date || $credit->currency !== $settlement->source_currency
            || strcasecmp(trim($credit->authority), $settlement->authority) !== 0 || $payment?->status !== 'posted'
            || $payment->company_id !== $company->id || $credit->allocation->document?->company_id !== $company->id
            || ! JournalEntry::where('company_id', $company->id)->where('status', 'posted')->where('source_type', 'payment')->where('source_id', $payment->id)->exists()
            || ! app(WithholdingTax::class)->controls($company->id)->where('type', 'asset')->sharedLock()->find($credit->account_id)) {
            throw new DomainException('Choose a posted customer credit in the same company, currency and authority, dated through the settlement.');
        }
        $this->assertChronology($this->query($company->id)->where('withholding_entry_id', $credit->id), $date);

        return $credit;
    }

    private function cashSource(Company $company, CurrentTaxSettlement $settlement): Account
    {
        $account = Account::where('company_id', $company->id)->where('type', 'asset')->whereIn('subtype', ['cash', 'bank'])
            ->where('active', true)->lockForUpdate()->find($settlement->offset_account_id);
        if (! $account) {
            throw new DomainException('Select an active company cash or bank account.');
        }
        $profiles = BankAccount::forLedger($company->id, $account->id)->lockForUpdate()->get();
        if ($profiles->count() > 1 || ($profiles->isNotEmpty() && ! $profiles->first()->active)
            || ($profiles->first()?->currency ?? $company->base_currency) !== $settlement->source_currency) {
            throw new DomainException('Choose a dedicated cash or bank ledger in the recorded payment currency.');
        }

        return $account;
    }

    private function assertActive(Company $company, CurrentTaxPosting $provision, string $date): void
    {
        if ($provision->status !== 'posted' || ! $provision->journal_entry_id || $provision->corrects_id
            || $date < $provision->posting_on->toDateString() || $date > $company->localNow()->toDateString()
            || CurrentTaxPosting::where('company_id', $company->id)->where('corrects_id', $provision->id)->whereIn('status', ['pending', 'posted'])->exists()) {
            throw new DomainException('Choose a posted, uncorrected provision and a settlement date from its posting through today.');
        }
        $this->assertChronology($this->query($company->id)->where('current_tax_posting_id', $provision->id), $date);
    }

    private function assertCorrectable(CurrentTaxSettlement $original, string $date): void
    {
        if ($original->status !== 'posted' || ! $original->journal_entry_id || $original->corrects_id || $date < $original->settled_on->toDateString()
            || $this->query($original->company_id)->where('corrects_id', $original->id)->where('status', 'posted')->exists()) {
            throw new DomainException('Choose a posted, unreversed settlement and a date from its original posting.');
        }
        if ($original->withholding_entry_id) {
            $this->assertChronology($this->query($original->company_id)->where('withholding_entry_id', $original->withholding_entry_id), $date);
        }
    }

    private function assertChronology(Builder $query, string $date): void
    {
        if ($query->where('status', 'posted')->whereDate('settled_on', '>', $date)->exists()) {
            throw new DomainException('The settlement date must be on or after the later activity already recorded for this balance.');
        }
    }

    private function share(array $balance, int $amount): int
    {
        if ($amount <= 0 || $amount > $balance['minor'] || $balance['base_minor'] <= 0) {
            throw new DomainException('The settlement exceeds the remaining tax or credit amount.');
        }
        $base = Money::proportion($balance['base_minor'], $amount, $balance['minor']);
        if ($base === 0 || ($amount < $balance['minor'] && $base === $balance['base_minor'])) {
            throw new DomainException('This partial settlement cannot leave a supported functional balance. Review the amount or settle the remainder together.');
        }

        return $base;
    }

    private function net(Builder $query, string $field): int
    {
        return SupportedMinor::amount((clone $query)->toBase()
            ->selectRaw("COALESCE(SUM(CASE WHEN corrects_id IS NULL THEN {$field} ELSE -CAST({$field} AS SIGNED) END), 0) AS total")->value('total'));
    }

    private function bankMovements(CurrentTaxSettlement $settlement): array
    {
        return $settlement->kind === 'cash' ? [(int) $settlement->offset_account_id => ['currency' => $settlement->source_currency,
            'amount_minor' => $settlement->corrects_id ? $settlement->source_minor : -$settlement->source_minor]] : [];
    }

    private function sameBasis(array $left, array $right): bool
    {
        // MySQL JSON can reorder object keys. Array order still defines the journal line sequence.
        $sort = function (array $value) use (&$sort): array {
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map(fn ($item) => is_array($item) ? $sort($item) : $item, $value);
        };

        return $sort($left) === $sort($right);
    }

    private function record(CurrentTaxSettlement $settlement, User $actor, string $event): void
    {
        $this->audit->record($event, $settlement, after: $settlement->only(['kind', 'status', 'current_tax_posting_id',
            'withholding_entry_id', 'journal_entry_id', 'corrects_id', 'settled_on']), companyId: $settlement->company_id, userId: $actor->id);
    }
}
