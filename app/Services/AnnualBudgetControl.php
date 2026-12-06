<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Company;
use App\Models\FinancialBudgetVersion;
use App\Models\FiscalYear;
use App\Models\PurchaseRequest;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

final class AnnualBudgetControl
{
    public const CONFIRMATION_RULES = ['budget_acknowledged' => 'sometimes|boolean', 'budget_reason' => 'nullable|string|max:500'];

    public function __construct(private AnnualFinancialBudget $budgets, private PurchaseCommitments $purchases, private AuditService $audit) {}

    public function requestWarnings(Company $company, PurchaseRequest $request, bool $lock = false): array
    {
        $date = $company->localNow()->toDateString();
        [$year, $limits] = $this->limits($company, $date, $request->only(AnnualFinancialBudget::SCOPE_FIELDS), $lock);
        if ($limits->isEmpty()) {
            return [];
        }
        if ($lock) {
            $request->load(['lines' => fn ($query) => $query->sharedLock()]);
        } else {
            $request->loadMissing('lines');
        }
        $expenseIds = $this->budgets->expenseAccountIds($company->id, $lock);
        $approved = $request->annual_budget_exceptions ?? [];
        $warnings = [];
        foreach ($limits as $limit) {
            $amount = $this->purchases->requestValue($request, $limit->account_id ? [(int) $limit->account_id] : $expenseIds);
            if ($amount <= 0) {
                continue;
            }
            $warning = $this->projectedOverrun($company, $year, $limit, $request->status === 'submitted' ? $amount : 0, $lock, $request);
            if ($warning && ($approved[$limit->id] ?? 0) < $warning['overrun_minor']) {
                $warnings[] = $warning;
            }
        }

        return $warnings;
    }

    public function warningsRevision(array $warnings): ?string
    {
        if ($warnings === []) {
            return null;
        }
        $amounts = array_column($warnings, 'overrun_minor', 'id');
        ksort($amounts);

        return hash('sha256', json_encode($amounts, JSON_THROW_ON_ERROR));
    }

    public function authorizeRequest(Company $company, User $actor, PurchaseRequest $request, string $action, bool $acknowledged, ?string $reason, ?string $expected = null): array
    {
        $warnings = $this->requestWarnings($company, $request, lock: true);
        if ($warnings === []) {
            return [];
        }
        if (collect($warnings)->contains('mode', 'enforce')
            && ($actor->id === $request->requested_by || ! $actor->hasPermission($company->id, 'procurement.override_budget'))) {
            throw new DomainException('This purchase exceeds an annual budget. An independent Finance exception is required.');
        }
        $reason = $this->confirmedReason($company, $warnings, $acknowledged, $reason);
        if (! $expected || ! hash_equals($this->warningsRevision($warnings), $expected)) {
            throw ValidationException::withMessages(['budget' => 'The annual budget projection changed. Review the current amounts and confirm again.']);
        }
        $approved = $request->annual_budget_exceptions ?? [];
        foreach ($warnings as $warning) {
            $approved[$warning['id']] = $warning['overrun_minor'];
        }
        $this->audit->record('financial_budget.purchase_overrun_authorized', $request, after: ['overruns' => $warnings],
            meta: ['action' => $action, 'reason' => $reason], companyId: $company->id, userId: $actor->id);

        return ['annual_budget_exceptions' => $approved];
    }

    public function authorizePosting(Company $company, Model $source, string $date, array $lines, ?int $userId, bool $acknowledged, ?string $reason): void
    {
        [$year, $limits] = $this->limits($company, $date, $source->only(AnnualFinancialBudget::SCOPE_FIELDS), lock: true);
        if ($limits->isEmpty()) {
            return;
        }
        $detail = [];
        $expenseIds = $this->budgets->expenseAccountIds($company->id, lock: true);
        foreach ($lines as $line) {
            $account = (int) $line['account_id'];
            if (in_array($account, $expenseIds, true)) {
                $detail[$account][] = SupportedMinor::difference($line['debit_minor'] ?? 0, $line['credit_minor'] ?? 0);
            }
        }
        $amounts = array_map(SupportedMinor::sum(...), $detail);
        $warnings = [];
        foreach ($limits as $limit) {
            $amount = $limit->account_id ? ($amounts[$limit->account_id] ?? 0) : SupportedMinor::sum($amounts);
            if ($amount > 0 && ($warning = $this->projectedOverrun($company, $year, $limit, $amount, lock: true))) {
                if ($limit->mode === 'enforce') {
                    throw new DomainException('This posting would exceed an approved annual budget. Ask Finance to review the budget or use an authorized purchase order.');
                }
                $warnings[] = $warning;
            }
        }
        if ($warnings) {
            $reason = $this->confirmedReason($company, $warnings, $acknowledged, $reason);
            if ($userId === null) {
                throw new DomainException('An authorized user must confirm this annual budget warning.');
            }
            $this->audit->record('financial_budget.posting_overrun_acknowledged', $source, after: ['overruns' => $warnings],
                meta: ['reason' => $reason], companyId: $company->id, userId: $userId);
        }
    }

    private function confirmedReason(Company $company, array $warnings, bool $acknowledged, ?string $reason): string
    {
        $reason = trim($reason ?? '');
        if (! $acknowledged || mb_strlen($reason) < 8 || mb_strlen($reason) > 500) {
            $maximum = Money::toDecimal(max(array_column($warnings, 'overrun_minor')));
            throw ValidationException::withMessages(['budget' => "This would exceed an annual budget by up to {$company->base_currency} {$maximum}. Confirm the overrun and enter a reason to proceed."]);
        }

        return $reason;
    }

    private function limits(Company $company, string $date, array $scope, bool $lock): array
    {
        $year = FiscalYear::where('company_id', $company->id)->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)
            ->when($lock, fn ($query) => $query->sharedLock())->first();
        if (! $year) {
            return [null, collect()];
        }
        $versions = FinancialBudgetVersion::where('company_id', $company->id)->where('fiscal_year_id', $year->id)
            ->where('effective_on', '<=', $company->localNow()->toDateString());
        foreach (AnnualFinancialBudget::SCOPE_FIELDS as $field) {
            $versions->where(fn ($query) => $query->whereNull($field)->orWhere($field, $scope[$field] ?? null));
        }
        if ($lock) {
            // Locking reads see current committed values inside the idempotency transaction on MySQL.
            $limits = $versions->sharedLock()->latest('id')->get()->unique('scope_key');
        } else {
            $latest = (clone $versions)->groupBy('scope_key')->selectRaw('MAX(id)');
            $limits = $versions->whereIn('id', $latest)->get();
        }

        return [$year, $limits->filter(fn ($limit) => in_array($limit->mode, ['warn', 'enforce'], true))];
    }

    private function projectedOverrun(Company $company, FiscalYear $year, FinancialBudgetVersion $limit, int $pending, bool $lock, ?PurchaseRequest $replacement = null): ?array
    {
        $end = $year->ends_on->toDateString();
        $usage = $this->budgets->usage($company, $limit, $year->starts_on->toDateString(), $end,
            min($end, $company->localNow()->toDateString()), lock: $lock, replacement: $replacement);
        $projected = SupportedMinor::sum([$usage['used_minor'], $usage['replacement_adjustment_minor'] ?? $pending]);
        $overrun = SupportedMinor::difference($projected, $limit->amount_minor);

        return $overrun > 0 ? $limit->only(['id', 'mode', 'amount_minor', 'version', 'reference']) +
            ['projected_minor' => $projected, 'overrun_minor' => $overrun] : null;
    }
}
