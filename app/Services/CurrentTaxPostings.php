<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\CurrentTaxPosting;
use App\Models\FiscalYear;
use App\Models\TaxReturn;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class CurrentTaxPostings
{
    public const PROVISION = 'current_tax_provision';

    public const REVERSAL = 'current_tax_reversal';

    public const ACCOUNTS = [
        'expense' => 'current_tax_expense',
        'cit' => 'current_cit_payable',
        'levy' => 'development_levy_payable',
        'top_up' => 'effective_tax_payable',
    ];

    public const COMPONENTS = ['cit' => 'cit_minor', 'levy' => 'development_levy_minor', 'top_up' => 'minimum_top_up_minor'];

    public function __construct(private StatutoryTaxService $tax, private AuditService $audit, private JournalService $journals) {}

    public function author(TaxReturn $return): ?int
    {
        $actor = AuditEvent::where('company_id', $return->company_id)->where('event', 'tax.calculation_saved')
            ->where('auditable_type', TaxReturn::class)->where('auditable_id', $return->id)->oldest('id')->value('user_id');

        return $actor === null ? null : (int) $actor;
    }

    public function accounts(Company $company): Builder
    {
        return Account::where('company_id', $company->id)->where('active', true)->whereIn('subtype', self::ACCOUNTS);
    }

    public function prepare(Company $company, User $actor, TaxReturn $return, array $data): CurrentTaxPosting
    {
        abort_unless($return->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, 'tax.manage'), 403);

        return DB::transaction(function () use ($company, $actor, $return, $data) {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $return = TaxReturn::where('company_id', $company->id)->lockForUpdate()->findOrFail($return->id);
            $from = $return->period_start->toDateString();
            $to = $return->period_end->toDateString();
            $this->lockBasis($company, $from, $to, $data['posting_on']);
            $report = $this->freshCalculation($company, $return);
            $this->assertNoOverlap($company, $from, $to);
            $rate = $company->base_currency === 'NGN' ? '1' : ($data['exchange_rate'] ?? '0');
            Money::assertCurrencyRate($company->base_currency, 'NGN', $rate);
            $values = ['exchange_rate' => $rate, 'currency' => $company->base_currency];
            foreach (self::COMPONENTS as $component => $key) {
                $native = SupportedMinor::amount($report[$key]);
                $base = Money::multiply($native, $rate);
                if ($native > 0 && $base <= 0) {
                    throw new DomainException('The conversion must produce a positive functional amount for each tax due.');
                }
                $values[$component.'_minor'] = $native;
                $values[$component.'_base_minor'] = $base;
                $values[$component.'_account_id'] = $base ? ($data[$component.'_account_id'] ?? null) : null;
            }
            $values['expense_account_id'] = $return->amount_minor > 0 ? ($data['expense_account_id'] ?? null) : null;
            $posting = new CurrentTaxPosting($values + [
                'company_id' => $company->id, 'tax_return_id' => $return->id, 'basis_start' => $from, 'basis_end' => $to,
                'posting_on' => $data['posting_on'], 'prepared_by' => $actor->id, 'status' => 'pending',
                'snapshot_sha256' => $this->snapshot($return), 'reference' => $data['reference'],
            ]);
            $this->validateAccounts($company, $posting);
            $posting->save();
            $this->record($posting, 'tax.current_posting_prepared', $actor);

            return $posting;
        }, 3);
    }

    public function prepareCorrection(Company $company, User $actor, CurrentTaxPosting $original, array $data): CurrentTaxPosting
    {
        abort_unless($original->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, 'tax.manage'), 403);

        return DB::transaction(function () use ($company, $actor, $original, $data) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $original = CurrentTaxPosting::where('company_id', $company->id)->lockForUpdate()->findOrFail($original->id);
            $this->assertCorrectable($original, $data['posting_on']);
            app(PeriodLockService::class)->assertOpen($company->id, $data['posting_on']);
            if (CurrentTaxPosting::where('company_id', $company->id)->where('corrects_id', $original->id)->where('status', 'pending')->exists()) {
                throw new DomainException('A correction for this provision is already awaiting review.');
            }
            $posting = CurrentTaxPosting::create(array_replace($original->only($original->getFillable()), [
                'corrects_id' => $original->id, 'posting_on' => $data['posting_on'], 'prepared_by' => $actor->id,
                'reference' => $data['reference'], 'status' => 'pending', 'reviewed_by' => null,
                'reviewed_at' => null, 'review_reference' => null, 'journal_entry_id' => null,
            ]));
            $this->record($posting, 'tax.current_correction_prepared', $actor);

            return $posting;
        }, 3);
    }

    public function review(Company $company, User $actor, CurrentTaxPosting $posting, array $data): void
    {
        abort_unless($posting->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, 'tax.manage') && $actor->hasPermission($company->id, 'journals.post'), 403);
        DB::transaction(function () use ($company, $actor, $posting, $data) {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $posting = CurrentTaxPosting::where('company_id', $company->id)->lockForUpdate()->findOrFail($posting->id);
            $return = TaxReturn::where('company_id', $company->id)->lockForUpdate()->findOrFail($posting->tax_return_id);
            $postedOn = $posting->posting_on->toDateString();
            $original = $posting->corrects_id ? CurrentTaxPosting::where('company_id', $company->id)
                ->lockForUpdate()->findOrFail($posting->corrects_id) : null;
            $approve = $data['decision'] === 'approve';
            if ($approve && ! $original && $posting->status === 'pending') {
                $this->lockBasis($company, $posting->basis_start->toDateString(), $posting->basis_end->toDateString(), $postedOn);
            }
            $author = $this->author($return);
            if ($posting->status !== 'pending' || ! $author || ! $posting->prepared_by
                || in_array($actor->id, [$author, $posting->prepared_by, $original?->prepared_by], true)) {
                throw new DomainException('A reviewer independent of the calculation and preparation must decide the pending request.');
            }

            $journal = null;
            if ($approve) {
                if ($original) {
                    $this->assertCorrectable($original, $postedOn);
                    app(PeriodLockService::class)->assertOpen($company->id, $postedOn);
                } else {
                    $from = $posting->basis_start->toDateString();
                    $to = $posting->basis_end->toDateString();
                    $this->freshCalculation($company, $return);
                    $this->assertNoOverlap($company, $from, $to, $posting->id);
                }
                if ($posting->currency !== $company->base_currency || ! hash_equals($posting->snapshot_sha256, $this->snapshot($return))) {
                    throw new DomainException('The reviewed tax or company currency changed. Prepare a fresh decision.');
                }
                $this->validateAccounts($company, $posting);
                $lines = self::lines($posting);
                if ($lines !== []) {
                    $journal = $this->journals->post($company->id, $postedOn,
                        ($original ? 'Reverse current tax provision' : 'Current tax provision').' · '.$posting->basis_end->toDateString(),
                        $lines, $original ? self::REVERSAL : self::PROVISION, $posting->id, $actor->id,
                        $original ? ['corrects_journal_id' => $original->journal_entry_id] : []);
                }
            }
            $posting->update(['status' => $approve ? 'posted' : 'declined', 'journal_entry_id' => $journal?->id,
                'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_reference' => $data['review_reference']]);
            $this->record($posting, 'tax.current_posting_reviewed', $actor);
        }, 3);
    }

    public static function assertJournal(int $company, string $date, array $lines, $accounts, ?string $source, ?int $id, array $metadata): void
    {
        $managed = in_array($source, [self::PROVISION, self::REVERSAL], true);
        if (! $managed && ! $accounts->contains(fn (Account $account) => in_array($account->subtype, self::ACCOUNTS, true))) {
            return;
        }
        if (! $managed) {
            throw new DomainException('Use the reviewed current-tax workflow for these accounts.');
        }
        $posting = CurrentTaxPosting::where('company_id', $company)->where('status', 'pending')->find($id);
        $expected = $posting ? self::lines($posting) : [];
        $actual = array_map(fn ($line) => array_intersect_key($line, array_flip(['account_id', 'debit_minor', 'credit_minor'])), $lines);
        if (! $posting || $posting->posting_on->toDateString() !== $date || $expected === [] || $expected !== $actual
            || ($source === self::REVERSAL) !== (bool) $posting->corrects_id
            || ($posting->corrects_id && CurrentTaxPosting::where('company_id', $company)->whereKey($posting->corrects_id)->value('journal_entry_id')
                !== ($metadata['corrects_journal_id'] ?? null))) {
            throw new DomainException('The current-tax journal must match its reviewed source and accounting date.');
        }
    }

    public function freshCalculation(Company $company, TaxReturn $return): array
    {
        $saved = $return->calculation;
        if ($return->type !== 'CIT / development levy' || $return->status !== 'review_required' || ! isset($saved['inputs'], $saved['source_fingerprint'], $saved['policy_sha256'])
            || ! $this->author($return) || $return->period_end->toDateString() > $company->localNow()->toDateString()) {
            throw new DomainException('Choose a saved current tax calculation with an attributable preparer and a basis period that has ended.');
        }
        $report = $this->tax->calculate($company, $saved['inputs']);
        foreach (array_merge(['source_fingerprint', 'policy_sha256', 'currency', 'ledger_currency', 'tax_total_minor'], array_values(self::COMPONENTS)) as $key) {
            if ($report[$key] !== ($saved[$key] ?? null)) {
                throw new DomainException('The ledger, tax policy or reported amounts changed. Save a fresh calculation before approval.');
            }
        }
        if ($report['tax_total_minor'] !== (int) $return->amount_minor
            || $return->period_start->toDateString() !== $saved['inputs']['period_start']
            || $return->period_end->toDateString() !== $saved['inputs']['period_end']) {
            throw new DomainException('The stored tax calculation is inconsistent. Save a fresh calculation.');
        }

        return $report;
    }

    private function lockBasis(Company $company, string $from, string $to, string $postingOn): void
    {
        if ($postingOn < $to || $postingOn > $company->localNow()->toDateString()) {
            throw new DomainException('Use an open posting date from the end of the tax basis period through today.');
        }
        // Journal posting locks these same year and period rows before writing its evidence.
        foreach ([FiscalYear::class, AccountingPeriod::class] as $calendar) {
            $calendar::where('company_id', $company->id)->whereDate('starts_on', '<=', $postingOn)->whereDate('ends_on', '>=', $from)
                ->orderBy('id')->lockForUpdate()->get(['id']);
        }
        app(PeriodLockService::class)->assertOpen($company->id, $postingOn);
    }

    private function assertNoOverlap(Company $company, string $from, string $to, ?int $ignore = null): void
    {
        if (CurrentTaxPosting::where('company_id', $company->id)->whereNull('corrects_id')
            ->whereIn('status', ['pending', 'posted'])->when($ignore, fn ($query) => $query->whereKeyNot($ignore))
            ->whereDate('basis_start', '<=', $to)->whereDate('basis_end', '>=', $from)
            ->whereNotExists(fn ($query) => $query->from('current_tax_postings as reversal')
                ->whereColumn('reversal.corrects_id', 'current_tax_postings.id')->where('reversal.status', 'posted'))
            ->first(['id'])) {
            throw new DomainException('A pending or posted provision already covers part of this basis period.');
        }
    }

    private function assertCorrectable(CurrentTaxPosting $original, string $date): void
    {
        if ($original->status !== 'posted' || $original->corrects_id || $date < $original->posting_on->toDateString()
            || CurrentTaxPosting::where('company_id', $original->company_id)->where('corrects_id', $original->id)->where('status', 'posted')->exists()) {
            throw new DomainException('Choose an unreversed provision and a correction date from its original posting date.');
        }
        $company = Company::findOrFail($original->company_id);
        if ($date > $company->localNow()->toDateString()) {
            throw new DomainException('Use a correction date through today.');
        }
        app(CurrentTaxSettlements::class)->assertProvisionCorrection($original, $date);
    }

    private function validateAccounts(Company $company, CurrentTaxPosting $posting): void
    {
        $amounts = $posting->only(['cit_base_minor', 'levy_base_minor', 'top_up_base_minor']);
        $total = SupportedMinor::sum($amounts);
        if ($total === 0) {
            return;
        }
        $accounts = $this->accounts($company)->whereIn('id', array_filter($posting->only(array_map(
            fn ($key) => $key.'_account_id', array_keys(self::ACCOUNTS)
        ))))->sharedLock()->get()->keyBy('id');
        foreach (self::ACCOUNTS as $kind => $subtype) {
            if ($kind !== 'expense' && $amounts[$kind.'_base_minor'] === 0) {
                continue;
            }
            $account = $accounts->get($posting->{$kind.'_account_id'});
            if (! $account || $account->subtype !== $subtype || $account->type !== ($kind === 'expense' ? 'expense' : 'liability')
                || $account->normal_balance !== ($kind === 'expense' ? 'debit' : 'credit')) {
                throw new DomainException('Select active, correctly classified tax accounts from this company for each nonzero amount.');
            }
        }
    }

    private static function lines(CurrentTaxPosting $posting): array
    {
        $amounts = $posting->only(['cit_base_minor', 'levy_base_minor', 'top_up_base_minor']);
        $total = SupportedMinor::sum($amounts);
        if ($total === 0) {
            return [];
        }
        $line = fn ($account, $debit, $credit) => ['account_id' => (int) $account,
            'debit_minor' => $posting->corrects_id ? $credit : $debit,
            'credit_minor' => $posting->corrects_id ? $debit : $credit];
        $lines = [$line($posting->expense_account_id, $total, 0)];
        foreach (array_keys(self::COMPONENTS) as $kind) {
            if (($amount = $amounts[$kind.'_base_minor']) > 0) {
                $lines[] = $line($posting->{$kind.'_account_id'}, 0, $amount);
            }
        }

        return $lines;
    }

    private function snapshot(TaxReturn $return): string
    {
        return hash('sha256', $return->getRawOriginal('calculation'));
    }

    private function record(CurrentTaxPosting $posting, string $event, User $actor): void
    {
        $this->audit->record($event, $posting, after: $posting->only(['status', 'tax_return_id', 'journal_entry_id', 'corrects_id', 'posting_on']),
            companyId: $posting->company_id, userId: $actor->id);
    }
}
