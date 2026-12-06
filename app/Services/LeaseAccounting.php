<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyLease;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\LeaseInitialCost;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class LeaseAccounting
{
    public const RECOGNITION = 'lease_recognition';

    public const ACCRUAL = 'lease_accrual';

    public const PAYMENT = 'lease_payment';

    public const ACCOUNT_ROLES = [
        'rou_account_id' => ['lease_rou', 'asset', 'debit', 'Right-of-use asset'],
        'contra_account_id' => ['lease_rou_accum', 'asset', 'credit', 'Accumulated right-of-use depreciation'],
        'liability_account_id' => ['lease_liability', 'liability', 'credit', 'Lease liability'],
        'interest_account_id' => ['lease_interest', 'expense', 'debit', 'Lease interest expense'],
        'depreciation_account_id' => ['lease_depreciation', 'expense', 'debit', 'Right-of-use depreciation expense'],
        'clearing_account_id' => ['lease_initial_clearing', 'asset', 'debit', 'Lease initial cost clearing'],
    ];

    public function __construct(private JournalService $journals, private AuditService $audit) {}

    public function prepare(Company $company, User $actor, array $input): CompanyLease
    {
        $this->authorize($company, $actor, 'assets.manage');
        $data = validator($input, [
            'supplier_id' => 'required|integer|min:1',
            'name' => 'required|string|max:150',
            'category' => 'required|in:office,colocation',
            'reference' => 'required|string|min:3|max:160',
            'assessment' => 'required|string|min:16|max:2000',
            'discount_basis' => 'required|string|min:8|max:255',
            'discount_percent' => ['required', 'regex:/^\d{1,3}(?:\.\d{1,6})?$/D', 'numeric', 'min:0', 'max:100'],
            'interest_cash_class' => 'required|in:operating,financing',
            'commences_on' => 'required|date_format:Y-m-d',
            'expires_on' => 'required|date_format:Y-m-d|after:commences_on',
            'payments' => 'required|array|min:1|max:360',
            'payments.*' => 'required|array:due_on,amount',
            'payments.*.due_on' => 'required|date_format:Y-m-d|distinct',
            'payments.*.amount' => ['required', 'regex:/^\d+(?:\.\d{1,2})?$/D'],
            'opening_lines' => 'sometimes|array|max:50',
            'opening_lines.*' => 'required|integer|min:1|distinct',
            'eligibility_confirmed' => 'required|accepted',
        ] + array_fill_keys(array_slice(array_keys(self::ACCOUNT_ROLES), 0, 5), 'required|integer|min:1')
            + ['clearing_account_id' => 'nullable|integer|min:1'])->validate();
        $monthsLimit = CarbonImmutable::parse($data['commences_on'])->addYearsNoOverflow(30)->toDateString();
        if ($data['expires_on'] > $monthsLimit) {
            throw new DomainException('The schedule supports up to thirty years from commencement.');
        }
        $periods = [];
        foreach ($data['payments'] as $row) {
            $minor = Money::fromDecimal($row['amount']);
            if ($row['due_on'] <= $data['commences_on'] || $row['due_on'] > $data['expires_on'] || $minor <= 0) {
                throw new DomainException('Enter positive unpaid instalments strictly after commencement through the end of the lease. Use posted clearing evidence for amounts paid by commencement.');
            }
            $periods[$row['due_on']] = $minor;
        }
        ksort($periods);
        SupportedMinor::sum($periods);
        $plan = LeaseSchedule::build($data['commences_on'], (string) $data['discount_percent'], $periods);

        return DB::transaction(function () use ($company, $actor, $data, $plan) {
            $company = Company::lockForUpdate()->findOrFail($company->id);
            Contact::where('company_id', $company->id)->whereIn('type', ['supplier', 'both'])->findOrFail($data['supplier_id']);
            if (CompanyLease::where('company_id', $company->id)->whereIn('status', ['pending', 'active'])
                ->where('supplier_id', $data['supplier_id'])->whereRaw('LOWER(reference) = ?', [mb_strtolower($data['reference'])])->exists()) {
                throw new DomainException('This supplier and contract reference already has a lease awaiting review or in the register.');
            }
            if (CompanyLease::where('company_id', $company->id)->whereIn('status', ['pending', 'active'])
                ->where('interest_cash_class', '<>', $data['interest_cash_class'])->exists()) {
                throw new DomainException('Use the company’s existing lease interest cash-flow classification.');
            }
            $opening = $data['opening_lines'] ?? [];
            if (($opening === []) !== empty($data['clearing_account_id'])) {
                throw new DomainException('Choose a clearing account together with its posted opening evidence.');
            }
            $this->checkAccounts($company, $data);
            $costs = $this->openingCosts($company->id, $opening, $data['clearing_account_id'] ?? null, $data['commences_on']);
            $adjustment = SupportedMinor::sum(array_column($costs, 'amount_minor'));
            $rou = SupportedMinor::sum([$plan['initial_liability_minor'], $adjustment]);
            if ($plan['initial_liability_minor'] <= 0 || $rou < 0) {
                throw new DomainException('The opening liability must be positive and the right-of-use cost cannot be negative.');
            }
            $lease = CompanyLease::create(collect($data)->except(['payments', 'opening_lines', 'eligibility_confirmed'])->all() + [
                'company_id' => $company->id, 'currency' => $company->base_currency, 'status' => 'pending', 'prepared_by' => $actor->id,
                'initial_liability_minor' => $plan['initial_liability_minor'], 'initial_adjustment_minor' => $adjustment, 'rou_cost_minor' => $rou,
            ]);
            $lease->periods()->createMany($plan['periods']);
            $lease->initialCosts()->createMany($costs);
            $this->audit->record('lease.submitted', $lease, after: ['initial_liability_minor' => $lease->initial_liability_minor,
                'rou_cost_minor' => $lease->rou_cost_minor], companyId: $company->id, userId: $actor->id);

            return $lease;
        }, 3);
    }

    public function review(Company $company, CompanyLease $lease, User $actor, array $input): void
    {
        $this->authorize($company, $actor, 'assets.post', $lease);
        $data = self::decision($input);
        DB::transaction(function () use ($company, $lease, $actor, $data) {
            $lease = $this->lock($company, $lease);
            self::assertReviewer($lease->status, $lease->prepared_by, $actor);
            $approved = $data['decision'] === 'approve';
            $journal = null;
            if ($approved) {
                $this->assertCurrency($company, $lease);
                if ($lease->commences_on->toDateString() > $company->localNow()->toDateString()) {
                    throw new DomainException('Recognise the lease on or after its actual commencement.');
                }
                $this->checkAccounts($company, $lease->getAttributes());
                $costs = $lease->initialCosts()->orderBy('id')->get();
                $current = $this->openingCosts($company->id, $costs->pluck('source_line_id')->all(), $lease->clearing_account_id,
                    $lease->commences_on->toDateString(), lock: true);
                foreach ($costs as $cost) {
                    $snapshot = $current[$cost->source_line_id];
                    if ($cost->amount_minor !== $snapshot['amount_minor'] || $cost->incurred_on->toDateString() !== $snapshot['incurred_on']) {
                        throw new DomainException('The recorded cost evidence changed. Review the proposal again.');
                    }
                    $cost->update(['claimed_line_id' => $cost->source_line_id]);
                }
                $lines = [self::line($lease->rou_account_id, $lease->rou_cost_minor),
                    self::line($lease->liability_account_id, -$lease->initial_liability_minor)];
                if ($lease->initial_adjustment_minor) {
                    $lines[] = self::line($lease->clearing_account_id, -$lease->initial_adjustment_minor);
                }
                $journal = $this->journals->post($company->id, $lease->commences_on->toDateString(), 'Recognise lease: '.$lease->name,
                    self::nonzero($lines), self::RECOGNITION, $lease->id, $actor->id);
            }
            $lease->update(['status' => $approved ? 'active' : 'declined', 'recognition_journal_id' => $journal?->id,
                'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_reference' => $data['review_reference']]);
            $this->audit->record('lease.reviewed', $lease, after: ['status' => $lease->status, 'journal_entry_id' => $journal?->id],
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function accrue(Company $company, CompanyLease $lease, User $actor, array $input): bool
    {
        $this->authorize($company, $actor, 'assets.post', $lease);
        $date = validator($input, ['posting_on' => 'required|date_format:Y-m-d', 'confirmed' => 'required|accepted'])->validate()['posting_on'];

        return DB::transaction(function () use ($company, $lease, $actor, $date) {
            $lease = $this->lock($company, $lease);
            $this->assertCurrency($company, $lease);
            if ($lease->status !== 'active' || $date < $lease->commences_on->toDateString() || $date > $company->localNow()->toDateString()
                || ($lease->accrued_through && $date < $lease->accrued_through->toDateString())) {
                throw new DomainException('Choose an active lease and a date from commencement through today, on or after the latest accrual.');
            }
            $interest = $this->interestAt($lease, $date);
            $depreciation = LeaseSchedule::depreciationThrough($lease->rou_cost_minor, $lease->commences_on->toDateString(), $lease->expires_on->toDateString(), $date);
            $interestDue = $interest - $lease->accrued_interest_minor;
            $depreciationDue = $depreciation - $lease->depreciation_minor;
            if ($interestDue === 0 && $depreciationDue === 0) {
                return false;
            }
            if (min($interestDue, $depreciationDue) < 0) {
                throw new DomainException('Lease accruals exceed the approved schedule.');
            }
            $this->checkAccounts($company, $lease->getAttributes());
            $movement = $lease->accruals()->create(['posting_on' => $date, 'interest_minor' => $interestDue, 'depreciation_minor' => $depreciationDue]);
            $journal = $this->journals->post($company->id, $date, 'Accrue lease: '.$lease->name, self::nonzero([
                self::line($lease->interest_account_id, $interestDue), self::line($lease->liability_account_id, -$interestDue),
                self::line($lease->depreciation_account_id, $depreciationDue), self::line($lease->contra_account_id, -$depreciationDue),
            ]), self::ACCRUAL, $movement->id, $actor->id);
            $movement->update(['journal_entry_id' => $journal->id]);
            $lease->update(['accrued_interest_minor' => $interest, 'depreciation_minor' => $depreciation, 'accrued_through' => $date]);

            return true;
        }, 3);
    }

    public function interestAt(CompanyLease $lease, string $date): int
    {
        return LeaseSchedule::interestThrough($lease->commences_on->toDateString(), $lease->discount_percent,
            $lease->periods()->orderBy('due_on')->get()->map(fn ($row) => $row->getAttributes())->all(), $date);
    }

    public function authorize(Company $company, User $actor, string $permission, ?CompanyLease $lease = null): void
    {
        abort_if($lease && $lease->company_id !== $company->id, 404);
        abort_unless($actor->hasPermission($company->id, $permission) && $actor->hasPermission($company->id, 'accounting.view'), 403);
    }

    public function lock(Company $company, CompanyLease $lease): CompanyLease
    {
        return CompanyLease::where('company_id', $company->id)->lockForUpdate()->findOrFail($lease->id);
    }

    public function assertCurrency(Company $company, CompanyLease $lease): void
    {
        if ($company->base_currency !== $lease->currency) {
            throw new DomainException('The lease currency must match the company functional currency recorded at recognition.');
        }
    }

    private function checkAccounts(Company $company, array $data): void
    {
        $accounts = Account::where('company_id', $company->id)->where('active', true)->whereKey(array_values(array_intersect_key($data, self::ACCOUNT_ROLES)))
            ->get()->keyBy('id');
        foreach (self::ACCOUNT_ROLES as $field => [$subtype, $type, $balance, $label]) {
            if ($field === 'clearing_account_id' && empty($data[$field])) {
                continue;
            }
            $account = $accounts->get($data[$field]);
            if (! $account || $account->type !== $type || $account->subtype !== $subtype || $account->normal_balance !== $balance) {
                throw new DomainException('Choose an active, correctly classified account for '.$label.'.');
            }
        }
    }

    private function openingCosts(int $company, array $ids, ?int $account, string $commencement, bool $lock = false): array
    {
        if ($ids === []) {
            return [];
        }
        $lines = JournalLine::where('account_id', $account)->whereKey($ids)->orderBy('id')->get();
        $entries = JournalEntry::where('company_id', $company)->whereKey($lines->pluck('journal_entry_id')->unique()->all())
            ->where('status', 'posted')->where('source_type', 'manual_journal')->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('id');
        $reversed = JournalEntry::where('company_id', $company)->whereIn('reverses_entry_id', $entries->keys())->where('status', 'posted')
            ->when($lock, fn ($query) => $query->lockForUpdate())->pluck('reverses_entry_id');
        $claimed = LeaseInitialCost::whereIn('claimed_line_id', $ids)->when($lock, fn ($query) => $query->lockForUpdate())->pluck('claimed_line_id');
        if ($lines->count() !== count($ids) || $claimed->isNotEmpty()) {
            throw new DomainException('Choose unused evidence from the lease clearing account.');
        }
        $result = [];
        foreach ($lines as $line) {
            $entry = $entries->get($line->journal_entry_id);
            $date = $entry?->entry_date->toDateString();
            $amount = SupportedMinor::difference($line->debit_minor, $line->credit_minor);
            if (! $entry || $date > $commencement || $amount === 0 || $reversed->contains($entry->id)) {
                throw new DomainException('Opening evidence must be posted, unreversed and dated on or before commencement.');
            }
            $result[$line->id] = ['source_line_id' => $line->id, 'amount_minor' => $amount, 'incurred_on' => $date];
        }

        return $result;
    }

    public static function decision(array $input): array
    {
        return validator($input, ['decision' => 'required|in:approve,decline', 'review_reference' => 'required|string|min:8|max:500',
            'confirmed' => 'required|accepted'])->validate();
    }

    public static function assertReviewer(string $status, ?int $preparer, User $actor): void
    {
        if ($status !== 'pending' || ! $preparer || $preparer === $actor->id) {
            throw new DomainException('A different reviewer must decide the pending lease record.');
        }
    }

    public static function line(int $account, int $debit): array
    {
        return ['account_id' => $account, 'debit_minor' => max(0, $debit), 'credit_minor' => max(0, -$debit)];
    }

    public static function cashComponents(int $movement, array $metadata): ?array
    {
        $interest = $metadata['lease_cash_interest_minor'] ?? null;
        $classification = $metadata['lease_interest_cash_class'] ?? null;
        if ($movement >= 0 || ! is_int($interest) || $interest < 0 || $interest > -$movement
            || ! in_array($classification, ['operating', 'financing'], true)) {
            return null;
        }

        return $classification === 'operating'
            ? ['operating' => -$interest, 'financing' => $movement + $interest]
            : ['operating' => 0, 'financing' => $movement];
    }

    private static function nonzero(array $lines): array
    {
        return array_values(array_filter($lines, fn ($line) => $line['debit_minor'] || $line['credit_minor']));
    }

    public static function assertPosting(array $lines, Collection $accounts, ?string $source): void
    {
        foreach ($lines as $line) {
            $subtype = $accounts->get($line['account_id'])->subtype;
            $allowed = match ($subtype) {
                'lease_rou' => $line['debit_minor'] > 0 && $source === self::RECOGNITION,
                'lease_rou_accum' => $line['credit_minor'] > 0 && $source === self::ACCRUAL,
                'lease_liability' => ($line['credit_minor'] > 0 && in_array($source, [self::RECOGNITION, self::ACCRUAL], true))
                    || ($line['debit_minor'] > 0 && $source === self::PAYMENT),
                'lease_interest', 'lease_depreciation' => $line['debit_minor'] > 0 && $source === self::ACCRUAL,
                'lease_initial_clearing' => in_array($source, ['manual_journal', 'journal_reversal', self::RECOGNITION], true),
                default => true,
            };
            if (! $allowed) {
                throw new DomainException('Use the authorised lease workflow for this account.');
            }
        }
    }

    public static function assertSourceReversible(JournalEntry $entry): void
    {
        if ($entry->source_type === 'manual_journal' && LeaseInitialCost::whereIn('claimed_line_id', $entry->lines()->select('id'))
            ->lockForUpdate()->first(['id'])) {
            throw new DomainException('This journal supplies claimed lease commencement evidence.');
        }
    }
}
