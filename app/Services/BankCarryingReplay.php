<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use DomainException;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

#[Singleton]
final class BankCarryingReplay
{
    public const ADJUSTMENT = 'bank_carrying_adjustment';

    private ?array $posting = null;

    public function __construct(private NativeBankLedger $native) {}

    public function lockScope(Company $company): void
    {
        $ledgers = BankAccount::where('company_id', $company->id)->where('currency', '<>', $company->base_currency)->pluck('ledger_account_id');
        Account::where('company_id', $company->id)->whereIn('id', $ledgers)->orderBy('id')->lockForUpdate()->pluck('id');
        BankAccount::where('company_id', $company->id)->whereIn('ledger_account_id', $ledgers)
            ->orderBy('ledger_account_id')->orderBy('id')->lockForUpdate()->pluck('id');
    }

    public function plan(Company $company, BankAccount $selected, string $date, int $difference, bool $lock): ?array
    {
        $protected = $this->protectedDates($company->id, $date, $lock);
        $later = $this->native->hasDependentMovements($selected, $date, $lock);
        if (! $later && $protected === []) {
            return null;
        }

        $banks = BankAccount::profilesWithLedger($company->id)->where('currency', '<>', $company->base_currency)
            ->unique('ledger_account_id')->keyBy('ledger_account_id');
        $positions = $banks->map(fn ($bank) => $this->native->position($bank, $date, $lock))->all();
        $rows = DB::table('journal_lines as line')->join('journal_entries as entry', 'entry.id', '=', 'line.journal_entry_id')
            ->where('entry.company_id', $company->id)->where('entry.status', 'posted')->where('entry.entry_date', '>', $date)
            ->whereIn('line.account_id', $banks->keys())->orderBy('entry.entry_date')->orderBy('entry.id')->orderBy('line.id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['entry.id', 'entry.entry_no', 'entry.entry_date', 'entry.source_type', 'entry.source_id', 'entry.reverses_entry_id', 'entry.metadata',
                'line.account_id', 'line.native_currency', 'line.native_amount_minor', 'line.debit_minor', 'line.credit_minor']);
        // Attribute a previous carrying adjustment to its original movement before replaying later activity.
        $attached = $rows->where('source_type', self::ADJUSTMENT)->groupBy(fn ($line) => (json_decode($line->metadata, true))['original_journal_id'] ?? null)
            ->map(fn ($lines) => $lines->groupBy('account_id')
                ->map(fn ($accountLines) => SupportedMinor::sum($accountLines->map(self::net(...)))));
        $days = $rows->where('source_type', '!=', self::ADJUSTMENT)->groupBy(fn ($line) => substr($line->entry_date, 0, 10));
        $shifts = [$selected->ledger_account_id => $difference];
        $steps = [];
        $reversalChanges = [];
        $dates = array_unique([...$days->keys(), ...$protected]);
        sort($dates);
        foreach ($dates as $day) {
            foreach (($days[$day] ?? collect())->groupBy('id') as $id => $lines) {
                $entry = $lines->first();
                $metadata = json_decode($entry->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $reversal = in_array($entry->source_type, ['bank_transfer_reversal', 'quick_transaction_reversal'], true);
                $changes = $reversalChanges[$id] ?? [];
                unset($reversalChanges[$id]);
                if ($reversal && ($changes || $lines->contains(fn ($line) => ! empty($shifts[$line->account_id])))) {
                    $this->assertRecordedReversal($company->id, $entry, $metadata, $lines, $banks, $lock);
                }
                foreach ($lines as $line) {
                    $account = $line->account_id;
                    if (empty($shifts[$account]) && ! isset($changes[$account])) {
                        continue;
                    }
                    $this->assertMovement($banks[$account], $positions[$account], $line);
                    if ($reversal) {
                        continue;
                    }
                    $actual = SupportedMinor::sum([self::net($line), $attached[$id][$account] ?? 0]);
                    if ((int) $line->native_amount_minor === 0) {
                        if ($entry->source_type !== 'bank_revaluation' || ($metadata['closing_minor'] ?? null) !== $positions[$account]['functional'] + $actual) {
                            throw new DomainException('A later valuation needs its verified closing value before this earlier adjustment can post.');
                        }
                        $changes[$account] = -$shifts[$account];
                    } elseif ($line->native_amount_minor < 0) {
                        $changes[$account] = $this->withdrawal($positions[$account], $shifts[$account], -(int) $line->native_amount_minor, $actual);
                        if ($changes[$account] !== 0 && $entry->source_type === 'bank_transfer' && ($metadata['same_currency'] ?? false)) {
                            $destination = $lines->first(fn ($leg) => $leg->native_amount_minor > 0);
                            if ($lines->count() !== 2 || ! $destination || $destination->native_currency !== $line->native_currency
                                || $destination->native_amount_minor !== -$line->native_amount_minor
                                || SupportedMinor::sum([self::net($destination), $attached[$id][$destination->account_id] ?? 0]) !== -$actual) {
                                throw new DomainException('Review both recorded legs of the later same-currency bank transfer.');
                            }
                            $this->assertMovement($banks[$destination->account_id], $positions[$destination->account_id], $destination);
                            $changes[$destination->account_id] = -$changes[$account];
                        }
                    }
                }
                foreach ($lines as $line) {
                    $account = $line->account_id;
                    $position = &$positions[$account];
                    $position['native'] = SupportedMinor::sum([$position['native'], $line->native_amount_minor ?? 0]);
                    $position['functional'] = SupportedMinor::sum([$position['functional'], self::net($line), $attached[$id][$account] ?? 0]);
                    $position['untracked'] = $position['untracked'] || $line->native_amount_minor === null || $line->native_currency !== $banks[$account]->currency;
                    $shifts[$account] = SupportedMinor::sum([$shifts[$account] ?? 0, $changes[$account] ?? 0]);
                    if (isset($changes[$account]) || $shifts[$account] !== 0) {
                        $corrected = SupportedMinor::sum([$position['functional'], $shifts[$account]]);
                        if ($corrected < 0 || $position['native'] < 0 || ($position['native'] === 0 && $corrected !== 0)) {
                            throw new DomainException('A later movement would leave an inconsistent foreign-bank carrying balance.');
                        }
                    }
                    unset($position);
                }
                $changes = array_filter($changes);
                if ($changes !== []) {
                    $reversalId = $this->recordedReversalId($company->id, $entry, $lock);
                    if ($reversalId !== null) {
                        $reversalChanges[$reversalId] = array_map(fn ($amount) => -$amount, $changes);
                    }
                    $steps[] = ['journal_id' => $id, 'journal_no' => $entry->entry_no, 'date' => $day,
                        'kind' => $reversal ? 'reversal' : ($entry->source_type === 'bank_revaluation' ? 'valuation' : 'withdrawal'),
                        'banks' => collect($changes)->map(fn ($amount, $account) => ['account_id' => $account,
                            'name' => $banks[$account]->name, 'currency' => $banks[$account]->currency, 'amount_minor' => $amount])->values()->all(),
                        'fx_minor' => -SupportedMinor::sum($changes)];
                }
            }
            if (in_array($day, $protected, true) && array_filter($shifts)) {
                throw new DomainException('This adjustment changes the closing bank value of a locked period ending '.$day.'. Review the approved reopening workflow first.');
            }
        }
        if ($reversalChanges) {
            throw new DomainException('A later movement has a reversal outside its recorded bank history. Review both journals before adjusting this earlier close.');
        }
        $this->assertOpenDates($company->id, array_column($steps, 'date'), $lock);

        return $later ? ['steps' => $steps] : null;
    }

    private static function net(object $line): int
    {
        return SupportedMinor::difference($line->debit_minor, $line->credit_minor);
    }

    private function recordedReversalId(int $company, object $entry, bool $lock): ?int
    {
        $source = match ($entry->source_type) {
            'bank_transfer' => ['bank_transfer_reversal', $entry->id],
            'quick_transaction' => ['quick_transaction_reversal', $entry->source_id],
            default => null,
        };

        return $source ? JournalEntry::where('company_id', $company)->where('status', 'posted')
            ->where('source_type', $source[0])->where('source_id', $source[1])
            ->when($lock, fn ($query) => $query->sharedLock())->value('id') : null;
    }

    private function assertRecordedReversal(int $company, object $entry, array $metadata, SupportCollection $lines, SupportCollection $banks, bool $lock): void
    {
        $transfer = $entry->source_type === 'bank_transfer_reversal';
        $originalId = $transfer ? $entry->reverses_entry_id : ($metadata['original_journal_id'] ?? null);
        $message = 'A later reversal needs a verified original bank movement and matching reversal amounts before this earlier adjustment can post.';
        if ($originalId === null) {
            throw new DomainException($message);
        }
        $original = JournalEntry::where('company_id', $company)->where('status', 'posted')
            ->where('source_type', $transfer ? 'bank_transfer' : 'quick_transaction')
            ->when($lock, fn ($query) => $query->sharedLock())->with('lines')->find($originalId);
        $day = substr($entry->entry_date, 0, 10);
        if (! $original || $entry->source_id !== ($transfer ? $original->id : $original->source_id)
            || [$original->entry_date->toDateString(), $original->id] >= [$day, $entry->id]) {
            throw new DomainException($message);
        }

        $originalLegs = $original->lines->filter(fn ($line) => $banks->has($line->account_id))->groupBy('account_id');
        if ($originalLegs->count() !== $lines->count()) {
            throw new DomainException($message);
        }
        foreach ($lines->groupBy('account_id') as $account => $legs) {
            $source = $originalLegs[$account] ?? collect();
            $line = $legs->first();
            if ($legs->count() !== 1 || $source->count() !== 1 || $line->native_amount_minor === null
                || $source->first()->native_amount_minor === null || $line->native_amount_minor !== -$source->first()->native_amount_minor
                || $line->native_currency !== $source->first()->native_currency) {
                throw new DomainException($message);
            }
        }

        $posted = JournalEntry::with('lines')->findOrFail($entry->id);
        // Use the effective journals so a later review also checks earlier approved adjustments.
        $net = $this->effectiveLines($original, $lock)->concat($this->effectiveLines($posted, $lock))->groupBy('account_id');
        if ($net->contains(fn ($amounts) => SupportedMinor::sum($amounts->map(self::net(...))) !== 0)) {
            throw new DomainException($message);
        }
    }

    private function effectiveLines(JournalEntry $entry, bool $lock): SupportCollection
    {
        return $entry->lines->toBase()->concat($this->adjustmentsFor($entry, $lock)->pluck('lines')->collapse());
    }

    private function assertMovement(BankAccount $bank, array $position, object $line): void
    {
        $this->native->assertKnownPosition($position);
        if ($line->native_amount_minor === null || $line->native_currency !== $bank->currency || $bank->reconciliationBlocker($bank->shared_ledger)) {
            throw new DomainException(NativeBankLedger::MISSING_HISTORY);
        }
    }

    private function withdrawal(array $position, int $shift, int $sent, int $actual): int
    {
        $functional = SupportedMinor::sum([$position['functional'], $shift]);
        if ($sent > $position['native'] || $functional <= 0 || -$actual !== Money::proportion($position['functional'], $sent, $position['native'])) {
            throw new DomainException('A later withdrawal needs a verified carrying amount before this adjustment can post.');
        }
        $carrying = Money::proportion($functional, $sent, $position['native']);
        if ($carrying <= 0) {
            throw new DomainException('The corrected carrying amount of a later withdrawal rounds to zero.');
        }

        return SupportedMinor::difference(-$carrying, $actual);
    }

    private function protectedDates(int $company, string $date, bool $lock): array
    {
        $years = FiscalYear::where('company_id', $company)->where('status', '<>', 'open');
        $periods = AccountingPeriod::where('company_id', $company)->whereDate('ends_on', '>=', $date)
            ->where(fn ($query) => $query->where('status', '<>', 'open')->orWhereIn('fiscal_year_id', (clone $years)->select('id')));

        return $periods->when($lock, fn ($query) => $query->sharedLock())->pluck('ends_on')->merge(
            $years->whereDate('ends_on', '>=', $date)->when($lock, fn ($query) => $query->sharedLock())->pluck('ends_on'))
            ->map(fn ($value) => $value->toDateString())->unique()->values()->all();
    }

    private function assertOpenDates(int $company, array $dates, bool $lock): void
    {
        foreach (array_unique($dates) as $date) {
            $year = FiscalYear::where('company_id', $company)->whereDate('starts_on', '<=', $date)->whereDate('ends_on', '>=', $date)
                ->when($lock, fn ($query) => $query->lockForUpdate())->get();
            $period = AccountingPeriod::where('company_id', $company)->whereDate('starts_on', '<=', $date)->whereDate('ends_on', '>=', $date)
                ->when($lock, fn ($query) => $query->lockForUpdate())->get();
            if ($year->count() !== 1 || $year->first()->status !== 'open' || $period->count() !== 1 || $period->first()->status !== 'open'
                || $period->first()->fiscal_year_id !== $year->first()->id) {
                throw new DomainException('Review the accounting period for the carrying adjustment dated '.$date.'.');
            }
        }
    }

    public function postApproved(Company $company, BankAccount $bank, string $date, array $preview, int $actor): JournalEntry
    {
        $fx = $this->native->fxAccount($company->id)->id;
        $movement = ['account_id' => $bank->ledger_account_id, 'currency' => $bank->currency, 'amount_minor' => $preview['difference_minor']];
        $root = $this->postStep($company->id, $date, 'Bank revaluation · '.mb_substr($bank->name, 0, 220), 'bank_revaluation',
            [$movement], -$preview['difference_minor'], $fx, 'Closing carrying value adjustment', $actor,
            array_diff_key($preview, ['carrying_plan' => true]) + ['bank_id' => $bank->id, 'currency' => $bank->currency, 'historical_carrying' => true]);
        foreach ($preview['carrying_plan']['steps'] as $step) {
            $this->postStep($company->id, $step['date'], 'Carrying adjustment · '.$step['journal_no'], self::ADJUSTMENT,
                $step['banks'], $step['fx_minor'], $fx, 'Bank carrying value adjustment', $actor,
                ['valuation_journal_id' => $root->id, 'valuation_entry_no' => $root->entry_no, 'original_entry_no' => $step['journal_no'],
                    'original_journal_id' => $step['journal_id'], 'kind' => $step['kind']]);
        }

        return $root;
    }

    private function postStep(int $company, string $date, string $description, string $source, array $banks, int $offset, int $fx,
        string $memo, int $actor, array $metadata): JournalEntry
    {
        $lines = [];
        $movements = [];
        foreach ($banks as $bank) {
            $lines[] = $this->line($bank['account_id'], $bank['amount_minor'], $memo);
            $movements[$bank['account_id']] = ['currency' => $bank['currency'], 'amount_minor' => 0];
        }
        if ($offset !== 0) {
            $lines[] = $this->line($fx, $offset, ($source === 'bank_revaluation' || ($metadata['kind'] ?? null) === 'valuation')
                ? ($offset < 0 ? 'Unrealized bank FX gain' : 'Unrealized bank FX loss')
                : ($offset < 0 ? 'Realized bank FX gain' : 'Realized bank FX loss'));
        }
        $this->posting = [$company, $date, $source, null, $actor, NativeBankLedger::bookedAmounts($lines), $movements];
        try {
            return app(JournalService::class)->post($company, $date, $description, $lines, $source, null, $actor, $metadata, $movements);
        } finally {
            $this->posting = null;
        }
    }

    public function adjustmentsFor(JournalEntry $source, bool $lock = false): Collection
    {
        return JournalEntry::where('company_id', $source->company_id)->where('source_type', self::ADJUSTMENT)
            ->where('status', 'posted')->where('metadata->original_journal_id', $source->id)->orderBy('id')
            ->when($lock, fn ($query) => $query->sharedLock())->with('lines')->get();
    }

    public function applyToReversal(JournalEntry $source, array $lines): array
    {
        $adjustments = $this->adjustmentsFor($source, lock: true);
        $cashEffect = 0;
        if ($adjustments->isNotEmpty()) {
            $bankIndexes = $source->lines->mapWithKeys(fn ($line, $index) => $line->native_amount_minor === null ? [] : [$line->account_id => $index]);
            foreach ($adjustments->pluck('lines')->collapse()->groupBy('account_id') as $account => $extraLines) {
                $extra = SupportedMinor::sum($extraLines->map(self::net(...)));
                if ($extra === 0) {
                    continue;
                }
                if ($bankIndexes->has($account)) {
                    $index = $bankIndexes[$account];
                    $value = SupportedMinor::sum([$lines[$index]['debit_minor'], -$lines[$index]['credit_minor'], -$extra]);
                    $lines[$index]['debit_minor'] = max($value, 0);
                    $lines[$index]['credit_minor'] = max(-$value, 0);
                    $cashEffect = SupportedMinor::sum([$cashEffect, $extra]);
                } else {
                    $lines[] = $this->line($account, -$extra, 'Reverse bank carrying adjustment');
                }
            }
        }

        return ['lines' => $lines, 'cash_effect_minor' => $cashEffect, 'adjustment_ids' => $adjustments->modelKeys()];
    }

    public function assertPosting(int $company, string $date, ?string $source, ?int $id, ?int $actor, array $lines, array $movements): void
    {
        if ($this->posting !== [$company, $date, $source, $id, $actor, NativeBankLedger::bookedAmounts($lines), $movements]) {
            throw new DomainException('Post historical bank carrying adjustments through the reviewed bank valuation.');
        }
    }

    private function line(int $account, int $balance, string $memo): array
    {
        return ['account_id' => $account, 'debit_minor' => max($balance, 0), 'credit_minor' => max(-$balance, 0), 'memo' => $memo];
    }
}
