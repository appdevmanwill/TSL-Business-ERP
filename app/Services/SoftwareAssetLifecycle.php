<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\SoftwareAssetAction;
use App\Models\SoftwareIntangible;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

final class SoftwareAssetLifecycle
{
    public const IMPAIRMENT = 'software_impairment';

    public const REVERSAL = 'software_impairment_reversal';

    public const DISPOSAL = 'software_disposal';

    public const IMPAIRMENT_SUBTYPES = ['software_accum_impairment', 'software_impairment'];

    public function __construct(private JournalService $journals, private PeriodLockService $periods, private AuditService $audit) {}

    public function prepare(Company $company, SoftwareIntangible $asset, User $actor, array $input): SoftwareAssetAction
    {
        $this->authorise($company, $asset, $actor, 'assets.manage');
        $kind = $input['kind'] ?? null;
        $data = validator($input, [
            'kind' => 'required|in:life_change,impairment,reversal,disposal',
            'effective_on' => 'required|date_format:Y-m-d',
            'evidence_reference' => 'required|string|min:3|max:160',
            'assessment' => 'required|string|min:16|max:2000',
            'remaining_life_months' => $kind === 'life_change' ? 'required|integer|min:1|max:1200' : 'prohibited',
            'recoverable' => in_array($kind, ['impairment', 'reversal'], true) ? ['required', 'regex:/^\d+(?:\.\d{1,2})?$/D'] : 'prohibited',
            'proceeds' => $kind === 'disposal' ? ['required', 'regex:/^\d+(?:\.\d{1,2})?$/D'] : 'prohibited',
            'impairment_account_id' => $kind === 'impairment' ? 'nullable|integer|min:1' : 'prohibited',
            'impairment_expense_id' => $kind === 'impairment' ? 'nullable|integer|min:1' : 'prohibited',
            'cash_account_id' => $kind === 'disposal' ? 'nullable|integer|min:1' : 'prohibited',
            'gain_account_id' => $kind === 'disposal' ? 'nullable|integer|min:1' : 'prohibited',
            'loss_account_id' => $kind === 'disposal' ? 'nullable|integer|min:1' : 'prohibited',
            'confirmed' => 'required|accepted',
        ])->validate();
        if (isset($data['recoverable'])) {
            $data['recoverable_minor'] = Money::fromDecimal($data['recoverable']);
        }
        if (isset($data['proceeds'])) {
            $data['proceeds_minor'] = Money::fromDecimal($data['proceeds']);
        }
        unset($data['confirmed'], $data['recoverable'], $data['proceeds']);

        return DB::transaction(function () use ($company, $asset, $actor, $data) {
            $asset = $this->lockedAsset($company, $asset);
            if ($asset->lifecycleActions()->where('status', 'pending')->exists()) {
                throw new DomainException('This software already has an action awaiting review.');
            }
            $snapshot = $this->assess($company, $asset, $data);
            $sequence = 1 + (int) $asset->lifecycleActions()->max('sequence');
            $action = $asset->lifecycleActions()->create($snapshot + $data + ['sequence' => $sequence, 'prepared_by' => $actor->id, 'status' => 'pending']);
            $this->audit->record('software_asset.action_submitted', $asset, after: ['action_id' => $action->id, 'kind' => $action->kind],
                companyId: $company->id, userId: $actor->id);

            return $action;
        }, 3);
    }

    public function review(Company $company, SoftwareIntangible $asset, SoftwareAssetAction $action, User $actor, array $input): void
    {
        $this->authorise($company, $asset, $actor, 'assets.post');
        abort_unless($action->software_intangible_id === $asset->id, 404);
        $data = validator($input, ['decision' => 'required|in:approve,decline', 'review_reference' => 'required|string|min:8|max:500',
            'confirmed' => 'required|accepted'])->validate();

        DB::transaction(function () use ($company, $asset, $action, $actor, $data) {
            $asset = $this->lockedAsset($company, $asset);
            $action = $asset->lifecycleActions()->lockForUpdate()->findOrFail($action->id);
            if ($action->status !== 'pending' || ! $action->prepared_by || $action->prepared_by === $actor->id) {
                throw new DomainException('A different reviewer must decide a pending software asset action.');
            }
            $approved = $data['decision'] === 'approve';
            $journal = null;
            if ($approved) {
                $input = $action->getAttributes();
                $snapshot = $this->assess($company, $asset, $input);
                foreach ($snapshot as $field => $value) {
                    $saved = $input[$field] ?? null;
                    if ($value === null ? $saved !== null : (string) $value !== (string) $saved) {
                        throw new DomainException('The reviewed software balances or accounts have changed. Decline and resubmit the action.');
                    }
                }
                $this->periods->assertOpen($company->id, $input['effective_on']);
                [$source, $lines] = $this->posting($asset, $action);
                if ($lines !== []) {
                    $journal = $this->journals->post($company->id, $input['effective_on'], str_replace('_', ' ', ucfirst($source)).': '.$asset->name,
                        $lines, $source, $action->id, $actor->id);
                }
                $asset->update(['impairment_minor' => $action->impairment_after_minor]
                    + ($action->kind === 'disposal' ? ['status' => 'disposed', 'disposed_on' => $input['effective_on']] : []));
            }
            $action->update(['status' => $approved ? 'applied' : 'declined', 'reviewed_by' => $actor->id, 'reviewed_at' => now(),
                'review_reference' => $data['review_reference'], 'journal_entry_id' => $journal?->id]);
            $this->audit->record('software_asset.action_reviewed', $asset, after: ['action_id' => $action->id, 'status' => $action->status,
                'journal_entry_id' => $journal?->id], companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    private function assess(Company $company, SoftwareIntangible $asset, array $data): array
    {
        $cutoff = CarbonImmutable::parse($data['effective_on']);
        $previous = $asset->lifecycleActions()->where('status', 'applied')->latest('id')->first();
        if ($asset->status !== 'active' || $data['effective_on'] < $asset->available_on->toDateString()
            || $data['effective_on'] > $company->localNow()->toDateString()
            || ($previous && $data['effective_on'] < $previous->effective_on->toDateString())) {
            throw new DomainException('Choose an active asset and an effective date between availability or its last applied action and today.');
        }
        if ($asset->amortisations()->where('posting_on', '>=', $data['effective_on'])->exists()
            || SoftwareAssetSchedule::targetAt($asset, $cutoff, $previous) !== $asset->amortised_minor) {
            throw new DomainException('Record amortisation through the day before the effective date. The action must precede any later amortisation.');
        }
        $carrying = $asset->cost_minor - $asset->amortised_minor - $asset->impairment_minor;
        $unimpaired = SoftwareAssetSchedule::unimpairedAt($asset, $cutoff);
        $ends = SoftwareAssetSchedule::endsOn($asset, $previous);
        $state = [
            'schedule_ends_on' => $ends->toDateString(), 'amortised_before_minor' => $asset->amortised_minor,
            'impairment_before_minor' => $asset->impairment_minor, 'impairment_after_minor' => $asset->impairment_minor,
            'carrying_before_minor' => $carrying, 'carrying_after_minor' => $carrying, 'unimpaired_before_minor' => $unimpaired,
        ];
        if ($data['kind'] === 'life_change') {
            $state['schedule_ends_on'] = $cutoff->addMonthsNoOverflow((int) $data['remaining_life_months'])->toDateString();

            return $state;
        }
        $priorImpairment = $asset->lifecycleActions()->where('status', 'applied')->where('kind', 'impairment')->oldest('id')->first();
        if ($data['kind'] === 'disposal') {
            $state['carrying_after_minor'] = 0;
            $state += ['cash_account_id' => null, 'gain_account_id' => null, 'loss_account_id' => null];
            $state['impairment_account_id'] = $asset->impairment_minor > 0 ? $priorImpairment?->impairment_account_id : null;
            if ($asset->impairment_minor > 0) {
                $this->checkAccount($company, $state['impairment_account_id'], 'asset', 'credit', ['software_accum_impairment']);
            }
            if ($data['proceeds_minor'] > 0) {
                $cash = $this->checkAccount($company, $data['cash_account_id'] ?? null, 'asset', 'debit', ['cash', 'bank']);
                if (BankAccount::forLedger($company->id, $cash->id)->where(fn ($profile) => $profile
                    ->where('currency', '<>', $company->base_currency)->orWhere('active', false))->exists()) {
                    throw new DomainException('Choose cash or an active functional-currency bank ledger for recorded disposal proceeds.');
                }
                $state['cash_account_id'] = $cash->id;
            }
            if ($data['proceeds_minor'] > $carrying) {
                $state['gain_account_id'] = $this->checkAccount($company, $data['gain_account_id'] ?? null, 'other_income', 'credit')->id;
            } elseif ($data['proceeds_minor'] < $carrying) {
                $state['loss_account_id'] = $this->checkAccount($company, $data['loss_account_id'] ?? null, 'expense', 'debit')->id;
            }

            return $state;
        }
        $expense = $priorImpairment?->impairment_expense_id ?? ($data['impairment_expense_id'] ?? null);
        $contra = $priorImpairment?->impairment_account_id ?? ($data['impairment_account_id'] ?? null);
        if ($priorImpairment && ((isset($data['impairment_expense_id']) && (int) $data['impairment_expense_id'] !== $expense)
            || (isset($data['impairment_account_id']) && (int) $data['impairment_account_id'] !== $contra))) {
            throw new DomainException('Retain the impairment accounts already assigned to this software.');
        }
        $state['impairment_account_id'] = $this->checkAccount($company, $contra, 'asset', 'credit', ['software_accum_impairment'])->id;
        $state['impairment_expense_id'] = $this->checkAccount($company, $expense, 'expense', 'debit', ['software_impairment'])->id;
        $target = $data['kind'] === 'impairment' ? $data['recoverable_minor'] : min($data['recoverable_minor'], $unimpaired);
        $movement = $carrying - $target;
        if (($data['kind'] === 'impairment' && $movement <= 0)
            || ($data['kind'] === 'reversal' && ($asset->impairment_minor <= 0 || $movement >= 0 || $movement < -$asset->impairment_minor))) {
            throw new DomainException('The assessed amount does not support this impairment or reversal within the recorded carrying amount limits.');
        }
        $state['carrying_after_minor'] = $target;
        $state['impairment_after_minor'] = $asset->impairment_minor + $movement;

        return $state;
    }

    private function posting(SoftwareIntangible $asset, SoftwareAssetAction $action): array
    {
        $line = fn ($account, int $debit, int $credit) => ['account_id' => $account, 'debit_minor' => $debit, 'credit_minor' => $credit];
        $difference = $action->impairment_after_minor - $action->impairment_before_minor;
        if ($action->kind === 'life_change') {
            return [null, []];
        }
        if ($action->kind === 'impairment') {
            return [self::IMPAIRMENT, [$line($action->impairment_expense_id, $difference, 0), $line($action->impairment_account_id, 0, $difference)]];
        }
        if ($action->kind === 'reversal') {
            return [self::REVERSAL, [$line($action->impairment_account_id, -$difference, 0), $line($action->impairment_expense_id, 0, -$difference)]];
        }
        $gain = $action->proceeds_minor - $action->carrying_before_minor;
        $lines = [
            $line($asset->asset_account_id, 0, $asset->cost_minor),
            $line($asset->contra_account_id, $asset->amortised_minor, 0),
            $line($action->impairment_account_id, $asset->impairment_minor, 0),
            $line($action->cash_account_id, $action->proceeds_minor, 0),
            $line($action->loss_account_id, max(0, -$gain), 0),
            $line($action->gain_account_id, 0, max(0, $gain)),
        ];

        return [self::DISPOSAL, array_values(array_filter($lines, fn ($entry) => $entry['debit_minor'] || $entry['credit_minor']))];
    }

    private function checkAccount(Company $company, mixed $id, string $type, string $normal, ?array $subtypes = null): Account
    {
        $account = Account::where('company_id', $company->id)->where('type', $type)->where('normal_balance', $normal)
            ->where('active', true)->find($id ?? 0);
        if (! $account || ($subtypes !== null && ! in_array($account->subtype, $subtypes, true))
            || ($subtypes === null && in_array($account->subtype, ['depreciation', ...array_column(SoftwareIntangibles::ACCOUNT_ROLES, 0), ...self::IMPAIRMENT_SUBTYPES], true))) {
            throw new DomainException('Choose the active, appropriately classified account for this software action.');
        }

        return $account;
    }

    private function lockedAsset(Company $company, SoftwareIntangible $asset): SoftwareIntangible
    {
        return SoftwareIntangible::where('company_id', $company->id)->lockForUpdate()->findOrFail($asset->id);
    }

    private function authorise(Company $company, SoftwareIntangible $asset, User $actor, string $permission): void
    {
        abort_unless($asset->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, $permission) && $actor->hasPermission($company->id, 'accounting.view'), 403);
    }
}
