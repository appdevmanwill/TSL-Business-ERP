<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Project;
use App\Models\ProjectChangeOrder;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class ProjectChangeOrders
{
    public const REVIEW_PERMISSION = 'projects.approve_changes';

    public function __construct(private SequenceService $numbers, private AuditService $audit, private FinanceReviewSettings $finance) {}

    public static function snapshot(Project $project): array
    {
        return ['currency' => $project->currency, 'contract_value_minor' => (int) $project->contract_value_minor, 'budget_minor' => (int) $project->budget_minor,
            'budget_exchange_rate' => $project->budget_exchange_rate, 'starts_on' => $project->starts_on?->toDateString(),
            'ends_on' => $project->ends_on?->toDateString()];
    }

    public static function baseValue(Company $company, array $terms, string $field): ?int
    {
        return $terms['currency'] === $company->base_currency ? $terms[$field]
            : ($terms['budget_exchange_rate'] === null ? null : Money::baseAmount($terms[$field], $terms['budget_exchange_rate']));
    }

    public function termsAsOf(Project $project, string $asOf, bool $lock = false): array
    {
        $approved = $project->changeOrders()->where('status', 'approved')->when($lock, fn ($query) => $query->sharedLock());
        $effective = (clone $approved)->where('effective_on', '<=', $asOf)->orderByDesc('effective_on')->orderByDesc('id')->first(['proposed_terms']);

        return $effective?->proposed_terms
            ?? $approved->orderBy('effective_on')->orderBy('id')->first(['original_terms'])?->original_terms
            ?? self::snapshot($project);
    }

    public function canRequest(Company $company, Project $project, User $actor): bool
    {
        return $project->company_id === $company->id && in_array($project->status, ['active', 'on_hold'], true)
            && $actor->hasPermission($company->id, 'projects.view') && $actor->hasPermission($company->id, 'projects.manage');
    }

    public function canReview(Company $company, User $actor, ProjectChangeOrder $order): bool
    {
        return $order->status === 'pending' && $order->requested_by && $order->requested_by !== $actor->id
            && $actor->hasPermission($company->id, 'projects.view') && $actor->hasPermission($company->id, self::REVIEW_PERMISSION);
    }

    public function canApprove(Company $company, User $actor, ProjectChangeOrder $order): bool
    {
        return $this->canReview($company, $actor, $order) && (! $order->changesBudget() || $this->finance->canManage($company, $actor));
    }

    public function request(Company $company, Project $project, User $actor, array $data): void
    {
        DB::transaction(function () use ($company, $project, $actor, $data) {
            $project = Project::where('company_id', $company->id)->lockForUpdate()->findOrFail($project->id);
            abort_unless($this->canRequest($company, $project, $actor), 403);
            $original = self::snapshot($project);
            if (! hash_equals($this->revision($project, $original, lock: true), $data['terms_revision'])) {
                throw new DomainException('The project terms changed. Reload the current terms before proposing a change.');
            }
            if ($project->changeOrders()->where('status', 'pending')->lockForUpdate()->first(['id'])) {
                throw new DomainException('Review or decline the pending project change before requesting another.');
            }
            $reference = trim($data['reference']);
            $referenceKey = ProcurementService::referenceKey($reference);
            if ($project->changeOrders()->where('active_reference_key', $referenceKey)->lockForUpdate()->first(['id'])) {
                throw new DomainException('This evidence reference is already used on this project.');
            }
            if ($data['evidence_on'] > $company->localNow()->toDateString()) {
                throw new DomainException('The evidence date cannot be in the future.');
            }
            $rate = $data['budget_exchange_rate'] ?? null;
            if ($rate !== null) {
                Money::assertCurrencyRate($company->base_currency, $project->currency, $rate);
            } elseif ($original['budget_exchange_rate'] !== null) {
                throw new DomainException('Keep or update the recorded planning rate.');
            }
            $candidate = new Project([
                'currency' => $project->currency, 'contract_value_minor' => Money::fromDecimal($data['contract_value']),
                'budget_minor' => Money::fromDecimal($data['budget']), 'budget_exchange_rate' => $rate,
                'starts_on' => $data['starts_on'] ?? null, 'ends_on' => $data['ends_on'] ?? null,
            ]);
            $proposed = self::snapshot($candidate);
            if ($proposed['budget_minor'] !== $original['budget_minor'] || $proposed['budget_exchange_rate'] !== $original['budget_exchange_rate']) {
                if (self::baseValue($company, $proposed, 'budget_minor') <= 0) {
                    throw new DomainException('A changed spending budget requires a positive functional amount and a recorded planning rate where applicable.');
                }
            }
            self::baseValue($company, $proposed, 'contract_value_minor');

            $order = $project->changeOrders()->create(['number' => $this->numbers->next($company->id, 'project_change_order', 'CO-'),
                'contact_id' => $project->contact_id, 'requested_by' => $actor->id, 'status' => 'pending', 'reference' => $reference, 'active_reference_key' => $referenceKey,
                'evidence_on' => $data['evidence_on'], 'scope_change' => trim($data['scope_change']), 'original_terms' => $original, 'proposed_terms' => $proposed]);
            $this->audit->record('project.change_requested', $order, $original, $proposed, ['project_id' => $project->id], $company->id, $actor->id);
        }, 3);
    }

    public function review(Company $company, Project $project, ProjectChangeOrder $order, User $actor, bool $approve, ?string $note): void
    {
        DB::transaction(function () use ($company, $project, $order, $actor, $approve, $note) {
            $project = Project::where('company_id', $company->id)->lockForUpdate()->findOrFail($project->id);
            $order = $project->changeOrders()->lockForUpdate()->findOrFail($order->id);
            abort_unless($this->canReview($company, $actor, $order), 403, 'A different user with project change review permission must review the request.');
            $today = $company->localNow()->toDateString();
            if ($approve) {
                abort_unless($this->canApprove($company, $actor, $order), 403, 'An independent Finance owner must review a budget or planning rate change.');
                if (! in_array($project->status, ['active', 'on_hold'], true) || $order->contact_id !== $project->contact_id || $order->original_terms != self::snapshot($project)) {
                    throw new DomainException('The project status, customer or terms changed. Decline this request and prepare it again against the current project.');
                }
                $last = $project->changeOrders()->where('status', 'approved')->orderByDesc('effective_on')->orderByDesc('id')->sharedLock()->first(['effective_on']);
                if ($order->evidence_on->toDateString() > $today || ($last && $last->effective_on->toDateString() > $today)) {
                    throw new DomainException('The company date is earlier than this evidence or the last approved change. Check the company date before approving.');
                }
                $project->update($order->proposed_terms + ['terms_locked' => true]);
            }
            $status = $approve ? 'approved' : 'declined';
            $order->update(['status' => $status, 'effective_on' => $approve ? $today : null, 'review_note' => $note,
                'active_reference_key' => $approve ? $order->active_reference_key : null, 'reviewed_by' => $actor->id, 'reviewed_at' => now()]);
            $this->audit->record('project.change_'.$status, $order, ['status' => 'pending'], ['status' => $status, 'effective_on' => $approve ? $today : null],
                ['project_id' => $project->id], $company->id, $actor->id);
        }, 3);
    }

    public function revision(Project $project, array $terms, bool $lock = false): string
    {
        ksort($terms);
        $latestChange = $project->changeOrders()->where('status', 'approved')->latest('id')
            ->when($lock, fn ($query) => $query->sharedLock())->value('id');

        return hash('sha256', json_encode([$terms, $project->contact_id, $latestChange], JSON_THROW_ON_ERROR));
    }
}
