<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\ContractAmendment;
use App\Models\ContractMovement;
use App\Models\ContractObligation;
use App\Models\Project;
use App\Models\ServiceContract;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class ContractAccounting
{
    public const RECOGNITION = 'contract_recognition';

    public function __construct(private AuditService $audit, private FinanceReviewSettings $finance) {}

    public function policy(int $company, bool $lock = false): ?object
    {
        return DB::table('contract_accounting_policies')->where('company_id', $company)
            ->when($lock, fn ($query) => $query->sharedLock())->first();
    }

    public function configure(Company $company, User $actor, array $data): void
    {
        abort_unless($this->finance->canManage($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $data) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            if ($this->policy($company->id, lock: true)) {
                throw new DomainException('This company already has dedicated contract accounts.');
            }
            $accounts = [];
            foreach (['asset' => 'Unbilled contract assets', 'liability' => 'Deferred contract revenue'] as $type => $name) {
                $code = trim($data[$type.'_code']);
                if (Account::where('company_id', $company->id)->where('code', $code)->lockForUpdate()->first(['id'])) {
                    throw new DomainException('Use two new account codes for the dedicated contract asset and liability accounts.');
                }
                $accounts[$type.'_account_id'] = Account::create(['company_id' => $company->id, 'code' => $code, 'name' => $name,
                    'type' => $type, 'subtype' => 'contract_'.$type, 'active' => true, 'system' => true, 'normal_balance' => $type === 'asset' ? 'debit' : 'credit'])->id;
            }
            $policy = DB::table('contract_accounting_policies')->insertGetId($accounts + ['company_id' => $company->id, 'configured_by' => $actor->id,
                'reference' => $data['reference'], 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record('contract.control_configured', $company, after: $accounts, meta: ['reference' => $data['reference'], 'policy_id' => $policy],
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function canPrepare(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'contracts.view') && $actor->hasPermission($company->id, 'contracts.prepare');
    }

    public function canReview(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'contracts.view') && $actor->hasPermission($company->id, 'contracts.review')
            && $actor->hasPermission($company->id, 'journals.post');
    }

    public function prepare(Company $company, User $actor, array $data): ServiceContract
    {
        abort_unless($this->canPrepare($company, $actor), 403);

        return DB::transaction(function () use ($company, $actor, $data) {
            $project = $this->lockProject($company->id, (int) $data['project_id']);
            $this->assertNewProject($company, $project);
            $policy = $this->policy($company->id, lock: true);
            if (! $policy || $data['agreed_on'] > $company->localNow()->toDateString()) {
                throw new DomainException('Configure the contract accounts and record an agreement dated through today.');
            }
            if (ServiceContract::where('claimed_project_id', $project->id)->lockForUpdate()->first(['id'])) {
                throw new DomainException('This project already has a submitted or approved service contract.');
            }
            $this->income($company->id, (int) $data['income_account_id']);
            $classification = app(FinancialDimensions::class);
            $dimensions = $classification->attributes($company->id, $data);
            $classification->assertRequired($company->id, $project->id, $dimensions['cost_code_id'], false);
            $lines = array_map(fn ($line) => ['description' => $line['description'], 'method' => $line['method'], 'basis' => $line['basis'],
                'price_minor' => Money::fromDecimal($line['amount'])], $data['obligations']);
            $price = Money::fromDecimal($data['price']);
            if (min(array_column($lines, 'price_minor')) <= 0 || SupportedMinor::sum(array_column($lines, 'price_minor')) !== $price) {
                throw new DomainException('Allocate the complete fixed contract price to positive obligation amounts.');
            }
            $contract = ServiceContract::create(['company_id' => $company->id, 'policy_id' => $policy->id, 'project_id' => $project->id,
                'claimed_project_id' => $project->id, 'customer_id' => $project->contact_id, 'income_account_id' => $data['income_account_id'],
                'reference' => $data['reference'], 'allocation_basis' => $data['allocation_basis'], 'status' => 'pending', 'prepared_by' => $actor->id,
                'agreed_on' => $data['agreed_on'], 'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'], 'price_minor' => $price] + $dimensions);
            $contract->obligations()->createMany($lines);
            $this->event($contract, 'submitted', $actor->id);

            return $contract;
        }, 3);
    }

    public function review(Company $company, User $actor, ServiceContract $contract, bool $approve, ?string $note): void
    {
        abort_unless($this->canReview($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $contract, $approve, $note) {
            $project = $this->lockProject($company->id, $contract->project_id);
            $contract = ServiceContract::where('company_id', $company->id)->lockForUpdate()->findOrFail($contract->id);
            abort_if(! $contract->prepared_by || $contract->prepared_by === $actor->id, 403, 'Another Finance user must review this contract.');
            if ($contract->status !== 'pending') {
                throw new DomainException('This contract has already been reviewed.');
            }
            if ($approve) {
                $this->assertNewProject($company, $project);
                if ($project->contact_id !== $contract->customer_id) {
                    throw new DomainException('The project customer changed. Decline this contract and prepare the correct agreement.');
                }
                $this->income($company->id, $contract->income_account_id);
                app(FinancialDimensions::class)->assertRequired($company->id, $project->id, $contract->cost_code_id, false);
            }
            $status = $approve ? 'active' : 'declined';
            $contract->update(['status' => $status, 'claimed_project_id' => $approve ? $project->id : null,
                'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note]);
            $this->event($contract, $status, $actor->id);
        }, 3);
    }

    public function prepareRecognition(Company $company, User $actor, ServiceContract $contract, array $data): void
    {
        abort_unless($this->canPrepare($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $contract, $data) {
            $contract = $this->contract($company->id, $contract->id);
            if (ContractAmendment::where('pending_contract_id', $contract->id)->exists()) {
                throw new DomainException('Decide the pending contract amendment before recording more performance.');
            }
            $obligation = $contract->obligations()->lockForUpdate()->findOrFail($data['obligation_id']);
            if ($contract->movements()->where('kind', 'recognition')->where('status', 'pending')->lockForUpdate()->first(['id'])) {
                throw new DomainException('Decide the pending recognition before recording another.');
            }
            $plan = $this->recognitionPlan($company, $contract, $obligation, (int) $data['target_bps'], $data['posting_on']);
            $contract->movements()->create($plan + ['kind' => 'recognition', 'status' => 'pending', 'contract_obligation_id' => $obligation->id,
                'prepared_by' => $actor->id, 'evidence' => $data['evidence'], 'posting_on' => $data['posting_on'], 'target_bps' => $data['target_bps']]);
            $this->event($contract, 'performance_submitted', $actor->id);
        }, 3);
    }

    public function reviewRecognition(Company $company, User $actor, ServiceContract $contract, ContractMovement $movement, bool $approve, ?string $note): void
    {
        abort_unless($this->canReview($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $contract, $movement, $approve, $note) {
            if ($approve) {
                app(PeriodLockService::class)->assertOpen($company->id, $movement->posting_on->toDateString());
            }
            $contract = $this->contract($company->id, $contract->id);
            $movement = $contract->movements()->where('kind', 'recognition')->whereNull('contract_amendment_id')->lockForUpdate()->findOrFail($movement->id);
            abort_if(! $movement->prepared_by || $movement->prepared_by === $actor->id, 403, 'Another Finance user must review the performance evidence.');
            if ($movement->status !== 'pending') {
                throw new DomainException('This recognition already has a decision.');
            }
            if (! $approve) {
                $movement->update(['status' => 'declined', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note]);
                $this->event($contract, 'performance_declined', $actor->id);

                return;
            }
            $obligation = $contract->obligations()->lockForUpdate()->findOrFail($movement->contract_obligation_id);
            $date = $movement->posting_on->toDateString();
            $plan = $this->recognitionPlan($company, $contract, $obligation, $movement->target_bps, $date);
            if (! hash_equals($movement->review_digest, $plan['review_digest'])) {
                throw new DomainException('The reviewed billing or recognition split changed. Decline this item and submit a fresh request.');
            }
            $delta = (int) $movement->amount_minor;
            $journalId = $this->postRecognitionJournal($company, $actor, $contract, $movement, 'Service performance · '.$contract->reference);
            $movement->update(['status' => 'posted', 'journal_entry_id' => $journalId, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note]);
            $obligation->update(['earned_bps' => $movement->target_bps, 'earned_minor' => SupportedMinor::sum([$obligation->earned_minor, $delta])]);
            $contract->update(['earned_minor' => SupportedMinor::sum([$contract->earned_minor, $delta]), 'last_posted_on' => $date]);
            $this->event($contract, 'performance_posted', $actor->id);
        }, 3);
    }

    public function postAmendmentRecognition(Company $company, User $actor, ServiceContract $contract, ContractAmendment $amendment): void
    {
        $amount = $amendment->adjustment_minor;
        $movement = $contract->movements()->create($this->deltas($contract, $amount) + [
            'kind' => 'recognition', 'status' => 'pending', 'posting_on' => $amendment->effective_on->toDateString(),
            'contract_amendment_id' => $amendment->id, 'amount_minor' => $amount,
            'prepared_by' => $amendment->prepared_by, 'evidence' => $amendment->reference,
        ]);
        $journalId = $this->postRecognitionJournal($company, $actor, $contract, $movement, 'Service contract amendment · '.$amendment->reference);
        $movement->update(['status' => 'posted', 'journal_entry_id' => $journalId, 'reviewed_by' => $actor->id, 'reviewed_at' => now()]);
    }

    private function postRecognitionJournal(Company $company, User $actor, ServiceContract $contract, ContractMovement $movement, string $memo): int
    {
        $delta = (int) $movement->amount_minor;
        $income = $this->income($company->id, $contract->income_account_id);
        $dimensions = FinancialDimensions::recorded($contract);
        $lines = [...$this->controls($movement, $this->policy($company->id)),
            ['account_id' => $income->id, 'debit_minor' => max(-$delta, 0), 'credit_minor' => max($delta, 0)]];

        return app(JournalService::class)->post($company->id, $movement->posting_on->toDateString(), $memo,
            array_map(fn ($line) => $line + $dimensions, $lines), self::RECOGNITION, $movement->id, $actor->id)->id;
    }

    public function billing(BusinessDocument $document, ?BusinessDocument $origin, int $subtotal, ?int $actor): ?ContractMovement
    {
        $projectId = $origin?->project_id ?? $document->project_id;
        if (! $projectId || ! $this->policy($document->company_id, lock: true)) {
            if (! $origin) {
                app(ContractAdvances::class)->assertNoReservation($document);
            }

            return null;
        }
        $this->lockProject($document->company_id, $projectId);
        $query = ServiceContract::where('company_id', $document->company_id)->where('project_id', $projectId);
        $originContractId = $origin ? ContractMovement::where('business_document_id', $origin->id)->where('kind', 'invoice')
            ->where('status', 'posted')->value('service_contract_id') : null;
        $selected = $origin ? $originContractId : $document->service_contract_id;
        $date = $document->issue_date->toDateString();
        if ($selected) {
            $contract = (clone $query)->lockForUpdate()->findOrFail($selected);
        } else {
            $contract = (clone $query)->where('claimed_project_id', $projectId)->lockForUpdate()->first();
            if (! $origin && $contract && (clone $query)->where('status', 'active')->whereNotNull('parent_contract_id')
                ->where('agreed_on', '<=', $date)->lockForUpdate()->first(['id'])) {
                throw new DomainException('Choose the service contract on this invoice. The project has more than one active agreement.');
            }
        }
        if (! $contract) {
            if (! $origin) {
                app(ContractAdvances::class)->assertNoReservation($document);
            }

            return null;
        }
        if ($contract->status !== 'active') {
            throw new DomainException('Decide the pending service contract before posting project invoices.');
        }
        $company = Company::findOrFail($document->company_id);
        $source = $origin ?? $document;
        if ($source->contact_id !== $contract->customer_id || $document->currency !== $company->base_currency
            || $document->exchange_rate !== '1.00000000' || $subtotal <= 0
            || FinancialDimensions::recorded($source) !== FinancialDimensions::recorded($contract)
            || ($origin && ! $originContractId)) {
            throw new DomainException('Use the contract customer, company currency and recorded classifications. A contract credit must reverse a linked invoice.');
        }
        $this->assertDate($company, $contract, $date, $contract->agreed_on->toDateString());
        $amount = $origin ? -$subtotal : $subtotal;
        $billed = SupportedMinor::sum([$contract->billed_minor, $amount]);
        $reserved = $origin ? 0 : SupportedMinor::sum(app(ContractAdvances::class)->reserved($document, $contract)->pluck('amount_minor'));
        if ($billed < 0 || $reserved > $contract->advance_minor || SupportedMinor::sum([$billed, $contract->advance_minor, -$reserved]) > $contract->price_minor) {
            throw new DomainException('Billing and assigned advances must fit the agreed net consideration. Reserve the applicable advance against this invoice before posting.');
        }

        return $contract->movements()->create($this->deltas($contract, -$amount) + ['kind' => $origin ? 'credit' : 'invoice', 'status' => 'pending',
            'business_document_id' => $document->id, 'prepared_by' => $actor, 'amount_minor' => $amount, 'posting_on' => $date]);
    }

    public function completeBilling(ContractMovement $movement, int $journalId): void
    {
        $contract = ServiceContract::whereKey($movement->service_contract_id)->lockForUpdate()->firstOrFail();
        $movement->update(['status' => 'posted', 'journal_entry_id' => $journalId]);
        $contract->update(['billed_minor' => SupportedMinor::sum([$contract->billed_minor, $movement->amount_minor]), 'last_posted_on' => $movement->posting_on]);
        $this->event($contract, 'billing_posted', $movement->prepared_by);
    }

    public function controls(ContractMovement $movement, object $policy): array
    {
        $lines = [];
        $asset = (int) $movement->asset_delta_minor;
        $liability = (int) $movement->liability_delta_minor;
        if ($asset !== 0) {
            $lines[] = ['account_id' => (int) $policy->asset_account_id, 'debit_minor' => max($asset, 0), 'credit_minor' => max(-$asset, 0)];
        }
        if ($liability !== 0) {
            $lines[] = ['account_id' => (int) $policy->liability_account_id, 'debit_minor' => max(-$liability, 0), 'credit_minor' => max($liability, 0)];
        }

        return $lines;
    }

    public function assertJournal(int $company, array $lines, ?string $kind, ?int $source): void
    {
        $policy = $this->policy($company, lock: true);
        if (! $policy) {
            return;
        }
        $actual = array_values(array_filter($lines, fn ($line) => in_array($line['account_id'], [(int) $policy->asset_account_id, (int) $policy->liability_account_id], true)));
        if ($actual === [] && $kind !== self::RECOGNITION) {
            return;
        }
        $movement = ContractMovement::query()->whereIn('service_contract_id', ServiceContract::where('company_id', $company)->where('policy_id', $policy->id)->select('id'))
            ->where('status', 'pending')->whereNull('journal_entry_id')->when($kind === 'business_document', fn ($q) => $q->whereIn('kind', ['invoice', 'credit'])->where('business_document_id', $source),
                fn ($q) => $kind === ContractAdvances::SOURCE ? $q->where('kind', 'advance')->where('advance_review_id', $source)
                    : $q->where('kind', 'recognition')->whereKey($kind === self::RECOGNITION ? $source : 0))->sharedLock()->first();
        $actual = array_map(fn ($line) => array_intersect_key($line, array_flip(['account_id', 'debit_minor', 'credit_minor'])), $actual);
        if (! $movement || $actual !== $this->controls($movement, $policy)) {
            throw new DomainException('Post to dedicated contract accounts through linked billing or reviewed recognition.');
        }
    }

    public function assertQuickIncomeAllowed(int $company, ?int $project, string $date): void
    {
        if (! $project || ! $this->policy($company, lock: true)) {
            return;
        }
        app(PeriodLockService::class)->assertOpen($company, $date);
        $this->lockProject($company, $project);
        if (ServiceContract::where('company_id', $company)->where('claimed_project_id', $project)->sharedLock()->first(['id'])) {
            throw new DomainException('Use contract billing and recognition for income on this project. Record any collection against its posted invoice.');
        }
    }

    private function recognitionPlan(Company $company, ServiceContract $contract, ContractObligation $line, int $target, string $date): array
    {
        $this->assertDate($company, $contract, $date, max($contract->starts_on->toDateString(), $contract->agreed_on->toDateString()));
        if ($line->closed_on) {
            throw new DomainException('This obligation was closed by a reviewed contract amendment.');
        }
        if ($target < 0 || $target > 10000 || ($line->method === 'milestone' && ! in_array($target, [0, 10000], true))) {
            throw new DomainException('A milestone uses 100% for transfer or 0% for a correction. Measured progress ranges from 0% to 100%.');
        }
        $amount = Money::proportion((int) $line->price_minor, $target, 10000) - (int) $line->earned_minor;
        if ($amount === 0) {
            throw new DomainException('The proposed cumulative progress must change the recognized amount.');
        }
        $split = $this->deltas($contract, $amount);

        return $split + ['amount_minor' => $amount, 'review_digest' => hash('sha256', json_encode([$contract->billed_minor, $contract->earned_minor,
            $contract->last_posted_on?->toDateString(), $line->earned_bps, $line->earned_minor, $target, $date, $split,
            ...($contract->advance_minor ? [(int) $contract->advance_minor] : [])], JSON_THROW_ON_ERROR))];
    }

    public function deltas(ServiceContract $contract, int $change): array
    {
        $before = SupportedMinor::sum([$contract->earned_minor, -$contract->billed_minor, -$contract->advance_minor]);
        $after = SupportedMinor::sum([$before, $change]);

        return ['asset_delta_minor' => max($after, 0) - max($before, 0), 'liability_delta_minor' => max(-$after, 0) - max(-$before, 0)];
    }

    private function assertDate(Company $company, ServiceContract $contract, string $date, string $minimum): void
    {
        if ($date < $minimum || $date > $company->localNow()->toDateString() || ($contract->last_posted_on && $date < $contract->last_posted_on->toDateString())) {
            throw new DomainException('Choose a date through today on or after the applicable contract date and last posted contract movement.');
        }
    }

    private function contract(int $company, int $id): ServiceContract
    {
        return ServiceContract::where('company_id', $company)->where('status', 'active')->lockForUpdate()->findOrFail($id);
    }

    private function income(int $company, int $id): Account
    {
        return Account::where('company_id', $company)->where('active', true)->where('type', 'income')->sharedLock()->findOrFail($id);
    }

    private function lockProject(int $company, int $id): Project
    {
        return Project::where('company_id', $company)->lockForUpdate()->findOrFail($id);
    }

    private function assertNewProject(Company $company, Project $project): void
    {
        if ($project->status !== 'active' || ! $project->contact_id || $project->currency !== $company->base_currency
            || BusinessDocument::where('company_id', $company->id)->where('project_id', $project->id)->whereIn('type', ['invoice', 'sales_credit'])
                ->whereIn('status', ['posted', 'paid'])->sharedLock()->first(['id'])
            || DB::table('quick_transactions')->where('company_id', $company->id)->where('project_id', $project->id)->where('type', 'income')
                ->whereIn('status', ['posted', 'reversed'])->sharedLock()->first(['id'])) {
            throw new DomainException('Choose an active company-currency project with a customer and no prior posted sales or direct income.');
        }
    }

    private function event(ServiceContract $contract, string $event, ?int $actor): void
    {
        $this->audit->record('contract.'.$event, $contract, after: $contract->only(['billed_minor', 'earned_minor', 'status']),
            companyId: $contract->company_id, userId: $actor);
    }
}
