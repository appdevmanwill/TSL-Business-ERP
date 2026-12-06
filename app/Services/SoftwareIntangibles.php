<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\SoftwareIntangible;
use App\Models\SoftwareIntangibleCost;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class SoftwareIntangibles
{
    public const RECOGNITION = 'software_recognition';

    public const AMORTISATION = 'software_amortisation';

    public const ACCOUNT_ROLES = [
        'asset_account_id' => ['software_asset', 'asset', 'debit', 'Software intangible cost'],
        'contra_account_id' => ['software_accum_amortisation', 'asset', 'credit', 'Accumulated software amortisation'],
        'expense_account_id' => ['software_amortisation', 'expense', 'debit', 'Software amortisation expense'],
        'wip_account_id' => ['software_wip', 'asset', 'debit', 'Software development in progress'],
    ];

    public const DEVELOPMENT_CRITERIA = [
        'feasibility' => 'Technical feasibility of completion',
        'intention' => 'Intention to complete and use or sell',
        'ability' => 'Ability to use or sell the completed software',
        'benefits' => 'Evidence of probable future economic benefits',
        'resources' => 'Adequate technical, financial and other resources',
        'measurement' => 'Reliable measurement of attributable development costs',
    ];

    public function __construct(private JournalService $journals, private AuditService $audit) {}

    public function prepare(Company $company, User $actor, array $input): SoftwareIntangible
    {
        abort_unless($actor->hasPermission($company->id, 'assets.manage') && $actor->hasPermission($company->id, 'accounting.view'), 403);
        $developed = ($input['origin'] ?? null) === 'developed';
        $data = validator($input, [
            'origin' => 'required|in:purchased,developed',
            'name' => 'required|string|max:150',
            'reference' => 'required|string|max:160',
            'recognition_basis' => 'required|string|min:16|max:2000',
            'available_on' => 'required|date_format:Y-m-d',
            'criteria_met_on' => $developed ? 'required|date_format:Y-m-d|before_or_equal:available_on' : 'prohibited',
            'useful_life_months' => 'required|integer|min:1|max:1200',
            'asset_account_id' => 'required|integer|min:1',
            'contra_account_id' => 'required|integer|min:1',
            'expense_account_id' => 'required|integer|min:1',
            'wip_account_id' => $developed ? 'required|integer|min:1' : 'prohibited',
            'source_line_ids' => 'required|array|min:1|max:50',
            'source_line_ids.*' => 'required|integer|min:1|distinct',
            'cost_confirmed' => 'required|accepted',
            'development_criteria' => $developed ? 'required|array:'.implode(',', array_keys(self::DEVELOPMENT_CRITERIA)) : 'prohibited',
        ] + ($developed ? array_fill_keys(array_map(fn ($key) => 'development_criteria.'.$key, array_keys(self::DEVELOPMENT_CRITERIA)), 'required|accepted') : []))->validate();
        if ($data['available_on'] > $company->localNow()->toDateString()) {
            throw new DomainException('Register the software once it is available for use.');
        }

        return DB::transaction(function () use ($company, $actor, $data, $developed) {
            $this->checkAccounts($company->id, $data, $developed);
            $sources = $this->sources($company->id, $data['source_line_ids'], $developed ? $data['wip_account_id'] : $data['asset_account_id'],
                $data['available_on'], $data['criteria_met_on'] ?? null);
            $values = collect($data)->only(['origin', 'name', 'reference', 'recognition_basis', 'available_on', 'criteria_met_on',
                'useful_life_months', 'asset_account_id', 'contra_account_id', 'expense_account_id', 'wip_account_id'])->all();
            $asset = SoftwareIntangible::create($values + [
                'company_id' => $company->id, 'prepared_by' => $actor->id, 'status' => 'pending',
                'cost_minor' => SupportedMinor::sum(array_column($sources, 'amount_minor')),
            ]);
            $asset->costs()->createMany($sources);
            $this->audit->record('software_intangible.submitted', $asset, after: ['origin' => $asset->origin, 'cost_minor' => $asset->cost_minor],
                companyId: $company->id, userId: $actor->id);

            return $asset;
        });
    }

    public function review(Company $company, SoftwareIntangible $asset, User $actor, array $input): void
    {
        $this->authorizePosting($company, $asset, $actor);
        $data = validator($input, [
            'decision' => 'required|in:approve,decline',
            'review_reference' => 'required|string|min:8|max:500',
            'confirmed' => 'required|accepted',
        ])->validate();
        DB::transaction(function () use ($company, $asset, $actor, $data) {
            $asset = SoftwareIntangible::where('company_id', $company->id)->lockForUpdate()->findOrFail($asset->id);
            if ($asset->status !== 'pending' || ! $asset->prepared_by || $asset->prepared_by === $actor->id) {
                throw new DomainException('A different reviewer must decide a pending software recognition.');
            }
            $approved = $data['decision'] === 'approve';
            $recognition = null;
            if ($approved) {
                $developed = $asset->origin === 'developed';
                $this->checkAccounts($company->id, $asset->getAttributes(), $developed);
                $costs = $asset->costs()->orderBy('source_line_id')->get();
                $sources = $this->sources($company->id, $costs->pluck('source_line_id')->all(),
                    $developed ? $asset->wip_account_id : $asset->asset_account_id, $asset->available_on->toDateString(),
                    $asset->criteria_met_on?->toDateString(), lock: true);
                foreach ($costs as $cost) {
                    $source = $sources[$cost->source_line_id];
                    if ($cost->amount_minor !== $source['amount_minor'] || $cost->incurred_on->toDateString() !== $source['incurred_on']) {
                        throw new DomainException('The original cost evidence no longer matches the proposal.');
                    }
                    $cost->update(['claimed_line_id' => $cost->source_line_id]);
                }
                if ($developed) {
                    $recognition = $this->journals->post($company->id, $asset->available_on->toDateString(), 'Recognise software: '.$asset->name, [
                        ['account_id' => $asset->asset_account_id, 'debit_minor' => $asset->cost_minor],
                        ['account_id' => $asset->wip_account_id, 'credit_minor' => $asset->cost_minor],
                    ], self::RECOGNITION, $asset->id, $actor->id);
                }
            }
            $asset->update(['status' => $approved ? 'active' : 'declined', 'reviewed_by' => $actor->id,
                'reviewed_at' => now(), 'review_reference' => $data['review_reference'], 'recognition_journal_id' => $recognition?->id]);
            $this->audit->record('software_intangible.reviewed', $asset, after: ['status' => $asset->status, 'recognition_journal_id' => $recognition?->id],
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function amortise(Company $company, SoftwareIntangible $asset, User $actor, array $input): int
    {
        $this->authorizePosting($company, $asset, $actor);
        $data = validator($input, ['posting_on' => 'required|date_format:Y-m-d', 'confirmed' => 'required|accepted'])->validate();
        $date = $data['posting_on'];

        return DB::transaction(function () use ($company, $asset, $actor, $date) {
            $asset = SoftwareIntangible::where('company_id', $company->id)->lockForUpdate()->findOrFail($asset->id);
            if ($asset->status !== 'active' || $date < $asset->available_on->toDateString() || $date > $company->localNow()->toDateString()
                || $asset->amortisations()->where('posting_on', '>', $date)->exists()) {
                throw new DomainException('Choose an active software asset and a date from its availability through today, on or after its last amortisation.');
            }
            $basis = $asset->lifecycleActions()->where('status', 'applied')->latest('id')->first();
            if (($basis && $date < $basis->effective_on->toDateString())
                || $asset->lifecycleActions()->where('status', 'pending')->where('effective_on', '<=', $date)->exists()) {
                throw new DomainException('Use the current approved schedule and resolve any action that takes effect on or before the posting date.');
            }
            $target = SoftwareAssetSchedule::targetAt($asset, CarbonImmutable::parse($date)->addDay(), $basis);
            $amount = max(0, $target - $asset->amortised_minor);
            if ($amount === 0) {
                return 0;
            }
            $this->checkAccounts($company->id, $asset->getAttributes(), $asset->origin === 'developed');
            $movement = $asset->amortisations()->create(['posting_on' => $date, 'amount_minor' => $amount]);
            $journal = $this->journals->post($company->id, $date, 'Amortise software: '.$asset->name, [
                ['account_id' => $asset->expense_account_id, 'debit_minor' => $amount],
                ['account_id' => $asset->contra_account_id, 'credit_minor' => $amount],
            ], self::AMORTISATION, $movement->id, $actor->id);
            $movement->update(['journal_entry_id' => $journal->id]);
            $asset->update(['amortised_minor' => $target]);
            $this->audit->record('software_intangible.amortised', $asset, after: ['journal_entry_id' => $journal->id, 'amount_minor' => $amount],
                companyId: $company->id, userId: $actor->id);

            return $amount;
        }, 3);
    }

    private function authorizePosting(Company $company, SoftwareIntangible $asset, User $actor): void
    {
        abort_unless($asset->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, 'assets.post') && $actor->hasPermission($company->id, 'accounting.view'), 403);
    }

    private function checkAccounts(int $company, array $data, bool $developed): void
    {
        $roles = self::ACCOUNT_ROLES;
        if (! $developed) {
            unset($roles['wip_account_id']);
        }
        $accounts = Account::where('company_id', $company)->where('active', true)
            ->whereKey(array_map(fn ($field) => $data[$field], array_keys($roles)))->get()->keyBy('id');
        foreach ($roles as $field => [$subtype, $type, $normal, $label]) {
            $account = $accounts->get($data[$field]);
            if (! $account || $account->subtype !== $subtype || $account->type !== $type || $account->normal_balance !== $normal) {
                throw new DomainException('Choose an active account in this company for '.$label.'.');
            }
        }
    }

    private function sources(int $company, array $ids, int $account, string $available, ?string $eligibleFrom, bool $lock = false): array
    {
        $lines = JournalLine::where('account_id', $account)->whereKey($ids)->orderBy('id')->get();
        $entries = JournalEntry::where('company_id', $company)->whereKey($lines->pluck('journal_entry_id')->unique()->all())
            ->where('status', 'posted')->where('source_type', 'manual_journal')->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('id');
        $reversed = JournalEntry::where('company_id', $company)->whereIn('reverses_entry_id', $entries->keys())
            ->where('status', 'posted')->when($lock, fn ($query) => $query->lockForUpdate())->pluck('reverses_entry_id');
        $claimed = SoftwareIntangibleCost::whereIn('claimed_line_id', $ids)
            ->when($lock, fn ($query) => $query->lockForUpdate())->pluck('claimed_line_id');
        if ($lines->count() !== count($ids) || $claimed->isNotEmpty()) {
            throw new DomainException('Choose valid unused debits from the selected software cost account.');
        }
        $snapshots = [];
        foreach ($lines as $line) {
            $entry = $entries->get($line->journal_entry_id);
            $date = $entry?->entry_date->toDateString();
            if (! $entry || $reversed->contains($entry->id) || $line->debit_minor <= 0 || $line->credit_minor != 0
                || $date > $available || ($eligibleFrom !== null && $date < $eligibleFrom)) {
                throw new DomainException('Use an unreversed posted source on or before availability. Development costs must also be incurred on or after meeting the recognition criteria.');
            }
            $snapshots[$line->id] = ['source_line_id' => $line->id, 'incurred_on' => $date,
                'amount_minor' => SupportedMinor::amount($line->debit_minor)];
        }

        return $snapshots;
    }

    public static function assertSourceReversible(JournalEntry $entry): void
    {
        if ($entry->source_type === 'manual_journal' && SoftwareIntangibleCost::whereIn('claimed_line_id', $entry->lines()->select('id'))
            ->lockForUpdate()->first(['id'])) {
            throw new DomainException('A software asset uses this cost. Reversing the journal would break its recognition history.');
        }
    }

    public static function assertPosting(array $lines, Collection $accounts, ?string $source): void
    {
        foreach ($lines as $line) {
            $subtype = $accounts->get($line['account_id'])->subtype;
            $permitted = match ($subtype) {
                'software_asset' => ($line['debit_minor'] > 0 && in_array($source, ['manual_journal', self::RECOGNITION], true))
                    || ($line['credit_minor'] > 0 && in_array($source, ['journal_reversal', SoftwareAssetLifecycle::DISPOSAL], true)),
                'software_wip' => ($line['debit_minor'] > 0 && $source === 'manual_journal')
                    || ($line['credit_minor'] > 0 && in_array($source, ['journal_reversal', self::RECOGNITION], true)),
                'software_accum_amortisation' => ($line['credit_minor'] > 0 && $source === self::AMORTISATION)
                    || ($line['debit_minor'] > 0 && $source === SoftwareAssetLifecycle::DISPOSAL),
                'software_amortisation' => $line['debit_minor'] > 0 && $source === self::AMORTISATION,
                'software_accum_impairment' => ($line['credit_minor'] > 0 && $source === SoftwareAssetLifecycle::IMPAIRMENT)
                    || ($line['debit_minor'] > 0 && in_array($source, [SoftwareAssetLifecycle::REVERSAL, SoftwareAssetLifecycle::DISPOSAL], true)),
                'software_impairment' => ($line['debit_minor'] > 0 && $source === SoftwareAssetLifecycle::IMPAIRMENT)
                    || ($line['credit_minor'] > 0 && $source === SoftwareAssetLifecycle::REVERSAL),
                default => true,
            };
            if (! $permitted) {
                throw new DomainException('Use the authorised software asset or cost journal workflow for this account.');
            }
        }
    }
}
