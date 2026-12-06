<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Company;
use App\Models\ContractAmendment;
use App\Models\Project;
use App\Models\ServiceContract;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ContractAmendments
{
    public const KINDS = [
        'separate' => 'Separate contract for a distinct addition',
        'prospective' => 'Prospective change to remaining distinct services',
        'catch_up' => 'Cumulative catch-up for an existing obligation',
    ];

    public function __construct(private ContractAccounting $accounting, private PeriodLockService $periods, private AuditService $audit) {}

    public function prepare(Company $company, User $actor, ServiceContract $contract, array $data): ContractAmendment
    {
        abort_unless($this->accounting->canPrepare($company, $actor), 403);
        abort_unless($contract->company_id === $company->id, 404);

        return DB::transaction(function () use ($company, $actor, $contract, $data) {
            [$project, $contract, $obligations] = $this->lockAgreement($company->id, $contract);
            if (ContractAmendment::where('pending_contract_id', $contract->id)->exists()) {
                throw new DomainException('Decide the existing contract amendment before submitting another.');
            }
            $date = $data['effective_on'];
            if (! isset(self::KINDS[$data['kind']])) {
                throw new DomainException('Choose a supported contract modification treatment.');
            }
            $this->assertEffective($company, $project, $contract, $date, $data['ends_on'] ?? null, $data['kind']);
            $lines = $this->lines($obligations, $data);
            $price = 0;
            $adjustment = 0;
            foreach ($lines as $line) {
                $price = SupportedMinor::sum([$price, $line['price_minor'], -($line['before_price_minor'] ?? 0)]);
                if ($line['operation'] === 'reprice') {
                    $adjustment = SupportedMinor::sum([$adjustment, Money::proportion($line['price_minor'], $line['earned_bps'], 10000),
                        -$line['before_earned_minor']]);
                }
            }
            if ($data['kind'] !== 'separate') {
                $price = SupportedMinor::sum([$contract->price_minor, $price]);
                if ($price <= 0 || $price < SupportedMinor::sum([$contract->billed_minor, $contract->advance_minor])
                    || $price < SupportedMinor::sum([$contract->earned_minor, $adjustment])) {
                    throw new DomainException('The revised consideration must cover posted billing and earned revenue. Review any required credit first.');
                }
            }
            $amendment = ContractAmendment::create(['company_id' => $company->id, 'service_contract_id' => $contract->id,
                'pending_contract_id' => $contract->id, 'prepared_by' => $actor->id, 'kind' => $data['kind'], 'status' => 'pending',
                'reference' => $data['reference'], 'basis' => $data['basis'], 'effective_on' => $date, 'ends_on' => $data['ends_on'] ?? null,
                'before_price_minor' => $contract->price_minor, 'before_billed_minor' => $contract->billed_minor,
                'before_earned_minor' => $contract->earned_minor, 'result_price_minor' => $price,
                'adjustment_minor' => $adjustment, 'review_digest' => $this->digest($project, $contract, $obligations)]);
            $amendment->lines()->createMany($lines);
            $this->record($amendment, $actor);

            return $amendment;
        }, 3);
    }

    public function review(Company $company, User $actor, ServiceContract $contract, ContractAmendment $amendment, bool $approve, ?string $note): void
    {
        abort_unless($this->accounting->canReview($company, $actor), 403);
        abort_unless($contract->company_id === $company->id && $amendment->service_contract_id === $contract->id, 404);
        DB::transaction(function () use ($company, $actor, $contract, $amendment, $approve, $note) {
            if ($approve) {
                $this->periods->assertOpen($company->id, $amendment->effective_on->toDateString());
            }
            [$project, $contract, $obligations] = $this->lockAgreement($company->id, $contract);
            $amendment = ContractAmendment::where('company_id', $company->id)->where('service_contract_id', $contract->id)
                ->lockForUpdate()->findOrFail($amendment->id);
            abort_if(! $amendment->prepared_by || $amendment->prepared_by === $actor->id, 403, 'Another Finance user must review the contract amendment.');
            if ($amendment->status !== 'pending') {
                throw new DomainException('This contract amendment already has a decision.');
            }
            $result = null;
            if ($approve) {
                $date = $amendment->effective_on->toDateString();
                $this->assertEffective($company, $project, $contract, $date, $amendment->ends_on?->toDateString(), $amendment->kind);
                if (! hash_equals($amendment->review_digest, $this->digest($project, $contract, $obligations))) {
                    throw new DomainException('The contract, billing or performance changed. Decline this amendment and prepare a new one.');
                }
                $result = $this->apply($company, $actor, $contract, $amendment, $obligations);
            }
            $amendment->update(['status' => $approve ? 'approved' : 'declined', 'pending_contract_id' => null,
                'result_contract_id' => $result?->id, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note]);
            $this->record($amendment, $actor);
        }, 3);
    }

    private function apply(Company $company, User $actor, ServiceContract $contract, ContractAmendment $amendment, Collection $obligations): ServiceContract
    {
        $date = $amendment->effective_on->toDateString();
        if ($amendment->kind === 'separate') {
            $result = ServiceContract::create($contract->only(['company_id', 'policy_id', 'project_id', 'customer_id', 'income_account_id', ...FinancialDimensions::FIELDS]) + [
                'parent_contract_id' => $contract->id, 'reference' => $amendment->reference, 'allocation_basis' => $amendment->basis,
                'agreed_on' => $date, 'starts_on' => $date, 'ends_on' => $amendment->ends_on?->toDateString() ?? max($date, $contract->ends_on->toDateString()),
                'price_minor' => $amendment->result_price_minor, 'status' => 'active', 'prepared_by' => $amendment->prepared_by,
                'reviewed_by' => $actor->id, 'reviewed_at' => now(),
            ]);
        } else {
            $result = $contract;
            if ($amendment->adjustment_minor !== 0) {
                $this->accounting->postAmendmentRecognition($company, $actor, $contract, $amendment);
            }
            $contract->update(['price_minor' => $amendment->result_price_minor,
                'earned_minor' => SupportedMinor::sum([$contract->earned_minor, $amendment->adjustment_minor]),
                'ends_on' => $amendment->ends_on?->toDateString() ?? $contract->ends_on->toDateString(), 'last_posted_on' => $date]);
        }
        foreach ($amendment->lines()->get() as $line) {
            if ($line->operation === 'add') {
                $obligation = $result->obligations()->create($line->only(['description', 'method', 'basis', 'price_minor']));
                $line->update(['contract_obligation_id' => $obligation->id]);
            } elseif ($line->operation === 'retire') {
                $obligations[$line->contract_obligation_id]->update(['closed_on' => $date]);
            } else {
                $obligations[$line->contract_obligation_id]->update(['price_minor' => $line->price_minor,
                    'earned_minor' => Money::proportion($line->price_minor, $line->earned_bps, 10000)]);
            }
        }

        return $result;
    }

    private function lines(Collection $obligations, array $data): array
    {
        $kind = $data['kind'];
        $lines = [];
        $targets = match ($kind) {
            'catch_up' => collect($data['changes'] ?? [])->pluck('amount', 'obligation_id'),
            'prospective' => collect($data['close_obligations'] ?? [])->mapWithKeys(fn ($id) => [$id => null]),
            default => collect(),
        };
        foreach ($targets as $id => $amount) {
            $line = $obligations->get($id);
            if (! $line || $line->closed_on || ($kind === 'prospective' && $line->earned_bps === 10000)) {
                throw new DomainException('Choose eligible obligations on the current agreement.');
            }
            $price = $kind === 'catch_up' ? Money::fromDecimal($amount) : (int) $line->earned_minor;
            if ($kind === 'catch_up' && ($price < 0 || $price === (int) $line->price_minor)) {
                throw new DomainException('Enter a changed non-negative allocated price for each catch-up obligation.');
            }
            $lines[] = ['contract_obligation_id' => $line->id, 'operation' => $kind === 'catch_up' ? 'reprice' : 'retire',
                'description' => $line->description, 'method' => $line->method, 'basis' => $line->basis,
                'before_price_minor' => (int) $line->price_minor, 'before_earned_minor' => (int) $line->earned_minor,
                'earned_bps' => (int) $line->earned_bps, 'price_minor' => $price];
        }
        if ($kind !== 'separate' && $lines === []) {
            throw new DomainException('Choose the existing obligations covered by this amendment.');
        }
        if ($kind !== 'catch_up') {
            foreach ($data['obligations'] ?? [] as $line) {
                $price = Money::fromDecimal($line['amount']);
                if ($price <= 0) {
                    throw new DomainException('Allocate a positive amount to every new obligation.');
                }
                $lines[] = ['operation' => 'add', 'description' => $line['description'], 'method' => $line['method'],
                    'basis' => $line['basis'], 'price_minor' => $price];
            }
        }
        if ($lines === []) {
            throw new DomainException('Allocate the separately priced addition to its own obligations.');
        }

        return $lines;
    }

    private function lockAgreement(int $companyId, ServiceContract $contract): array
    {
        $project = Project::where('company_id', $companyId)->lockForUpdate()->findOrFail($contract->project_id);
        $contract = ServiceContract::where('company_id', $companyId)->where('status', 'active')->lockForUpdate()->findOrFail($contract->id);

        return [$project, $contract, $contract->obligations()->lockForUpdate()->get()->keyBy('id')];
    }

    private function assertEffective(Company $company, Project $project, ServiceContract $contract, string $date, ?string $endsOn, string $kind): void
    {
        if ($project->status !== 'active' || $project->contact_id !== $contract->customer_id || $project->currency !== $company->base_currency) {
            throw new DomainException('Use an active project with the original contract customer and company currency.');
        }
        if ($date < $contract->agreed_on->toDateString() || $date > $company->localNow()->toDateString()
            || ($contract->last_posted_on && $date < $contract->last_posted_on->toDateString()) || ($endsOn && $endsOn < $date)) {
            throw new DomainException('Use a date through today on or after the latest contract posting and agreement. Any revised end date must be on or after the amendment.');
        }
        if ($endsOn && $kind !== 'separate' && $endsOn < $contract->starts_on->toDateString()) {
            throw new DomainException('The revised end date must be on or after the original service starts.');
        }
        if ($contract->movements()->where('kind', 'recognition')->where('status', 'pending')->exists()) {
            throw new DomainException('Decide the pending performance review before amending the agreement.');
        }
    }

    private function digest(Project $project, ServiceContract $contract, Collection $obligations): string
    {
        return hash('sha256', json_encode([
            $project->only(['id', 'contact_id', 'status', 'currency']),
            $contract->only(['id', 'project_id', 'customer_id', 'policy_id', 'income_account_id', 'agreed_on', 'starts_on', 'ends_on',
                'last_posted_on', 'price_minor', 'billed_minor', 'earned_minor', ...FinancialDimensions::FIELDS]),
            $obligations->map(fn ($line) => $line->only(['id', 'method', 'description', 'basis', 'price_minor', 'earned_bps', 'earned_minor', 'closed_on']))->values(),
            ...($contract->advance_minor ? [(int) $contract->advance_minor] : []),
        ], JSON_THROW_ON_ERROR));
    }

    private function record(ContractAmendment $amendment, User $actor): void
    {
        $this->audit->record('contract.amendment_'.$amendment->status, $amendment,
            after: $amendment->only(['status', 'kind', 'reference', 'before_price_minor', 'result_price_minor', 'adjustment_minor', 'result_contract_id']),
            companyId: $amendment->company_id, userId: $actor->id);
    }
}
