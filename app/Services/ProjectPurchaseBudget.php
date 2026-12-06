<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Company;
use App\Models\Project;
use App\Models\PurchaseRequest;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class ProjectPurchaseBudget
{
    public const MODES = ['off' => 'Track only', 'warn' => 'Require an explanation', 'enforce' => 'Require a Finance exception'];

    public function __construct(private PurchaseCommitments $purchases) {}

    public function ceiling(Company $company, Project $project): ?int
    {
        return ProjectChangeOrders::baseValue($company, ProjectChangeOrders::snapshot($project), 'budget_minor');
    }

    public function lockProject(int $companyId, ?int $projectId): ?Project
    {
        return $projectId === null ? null : Project::where('company_id', $companyId)->lockForUpdate()->findOrFail($projectId);
    }

    public function configure(Company $company, User $actor, Project $project, string $mode, string $reference): void
    {
        abort_unless(app(FinanceReviewSettings::class)->canManage($company, $actor) && $actor->hasPermission($company->id, 'projects.manage'), 403);
        if (! isset(self::MODES[$mode]) || mb_strlen(trim($reference)) < 8) {
            throw new DomainException('Choose a budget mode and record the Finance decision reference.');
        }
        DB::transaction(function () use ($company, $actor, $project, $mode, $reference) {
            $project = $this->lockProject($company->id, $project->id);
            if ($mode !== 'off' && ($project->status !== 'active' || ! $project->contact_id || ! $project->manager_id || $this->ceiling($company, $project) <= 0)) {
                throw new DomainException('Activate the project with a customer, manager and positive budget before enforcing purchase controls.');
            }
            $before = $project->only(['budget_mode', 'budget_policy_reference']);
            $project->update(['budget_mode' => $mode, 'budget_policy_reference' => $reference]);
            app(AuditService::class)->record('project.purchase_budget_configured', $project, $before, $project->only(array_keys($before)),
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function position(Company $company, Project $project, string $asOf, bool $lock = false, ?array $terms = null, ?PurchaseRequest $replacement = null): array
    {
        $terms ??= app(ProjectChangeOrders::class)->termsAsOf($project, $asOf, $lock);
        $ceiling = ProjectChangeOrders::baseValue($company, $terms, 'budget_minor');
        $spent = $this->postedSpend($project, $asOf, $lock);
        $commitments = $this->purchases->position($company, $asOf, ['project_id' => $project->id], lock: $lock, replacement: $replacement);
        $used = SupportedMinor::sum([$spent, $commitments['reserved_minor'], $commitments['open_order_minor']]);

        return ['mode' => $project->budget_mode ?? 'off', 'ceiling_minor' => $ceiling, 'posted_spend_minor' => $spent,
            'used_minor' => $used, 'available_minor' => $ceiling === null ? null : SupportedMinor::difference($ceiling, $used)] + $commitments;
    }

    public function projection(Company $company, Project $project, PurchaseRequest $request, bool $lock = false): array
    {
        if ($lock && ($request->status === 'submitted' || $request->replaces_order_id)) {
            $request->load(['lines' => fn ($query) => $query->sharedLock()]);
        }
        $position = $this->position($company, $project, $company->localNow()->toDateString(), $lock, replacement: $request);
        $amount = $position['replacement_adjustment_minor'] ?? ($request->status === 'submitted' ? $this->purchases->requestValue($request) : 0);
        $projected = SupportedMinor::sum([$position['used_minor'], $amount]);
        $overrun = $position['ceiling_minor'] === null ? null : max(0, SupportedMinor::difference($projected, $position['ceiling_minor']));
        $covered = $overrun !== null && $request->budget_exception_mode === $position['mode']
            && $request->budget_exception_ceiling_minor === $position['ceiling_minor'] && $request->budget_exception_minor >= $overrun;

        return $position + ['candidate_minor' => $amount, 'projected_minor' => $projected, 'overrun_minor' => $overrun, 'covered' => $covered];
    }

    public function authorize(Company $company, User $actor, ?Project $project, PurchaseRequest $request, string $action, bool $acknowledged, ?string $reason): array
    {
        $mode = $project?->budget_mode ?? 'off';
        if ($mode === 'off') {
            return [];
        }
        if ($project?->status !== 'active') {
            throw new DomainException('Activate this project before approving or issuing a controlled purchase.');
        }
        // The project row is already locked. Read current obligations even inside an older transaction snapshot.
        $projection = $this->projection($company, $project, $request, lock: true);
        if ($projection['ceiling_minor'] <= 0) {
            throw new DomainException('A controlled project purchase requires a positive approved budget.');
        }
        if ($projection['overrun_minor'] === 0 || $projection['covered']) {
            return [];
        }
        if ($mode === 'enforce' && (! $actor->hasPermission($company->id, 'procurement.override_budget') || $actor->id === $request->requested_by)) {
            throw new DomainException('This purchase exceeds the project budget. An independent Finance exception is required.');
        }
        if (! $acknowledged || mb_strlen(trim($reason ?? '')) < 8) {
            throw new DomainException('Confirm the budget overrun and explain why this purchase should proceed.');
        }
        $approved = ['budget_exception_minor' => $projection['overrun_minor'], 'budget_exception_ceiling_minor' => $projection['ceiling_minor'],
            'budget_exception_mode' => $mode];
        app(AuditService::class)->record($mode === 'enforce' ? 'procurement.budget_exception_approved' : 'procurement.budget_warning_acknowledged',
            $request, after: $approved, meta: ['action' => $action, 'reason' => trim($reason), 'project_id' => $project->id,
                'projected_minor' => $projection['projected_minor']], companyId: $company->id, userId: $actor->id);

        return $approved;
    }

    private function postedSpend(Project $project, string $asOf, bool $lock): int
    {
        $classifiedJournal = fn ($query) => $query->selectRaw('1')->from('journal_lines as classified')
            ->whereColumn('classified.journal_entry_id', 'j.id')->whereNotNull('classified.purchase_bill_match_order_id');
        $billSpend = DB::table('journal_entries as j')->join('business_documents as bill', 'bill.id', '=', 'j.source_id')
            ->join('journal_lines as line', 'line.journal_entry_id', '=', 'j.id')->join('accounts as a', 'a.id', '=', 'line.account_id')
            ->where('j.company_id', $project->company_id)->where('bill.company_id', $project->company_id)->where('a.company_id', $project->company_id)
            ->where('j.source_type', 'business_document')->where('j.status', 'posted')->where('j.entry_date', '<=', $asOf)
            ->where('bill.project_id', $project->id)->whereIn('bill.type', ['bill', 'purchase_credit'])->whereIn('a.code', ['2000', '1150'])
            ->whereNotExists($classifiedJournal)
            ->when($lock, fn ($query) => $query->sharedLock())
            ->selectRaw('COALESCE(SUM(line.credit_minor - line.debit_minor), 0) AS amount')->value('amount');
        $allocatedSpend = DB::table('purchase_bill_match_orders as allocation')
            ->join('purchase_bill_matches as match', 'match.id', '=', 'allocation.purchase_bill_match_id')
            ->join('journal_entries as j', 'j.source_id', '=', 'match.business_document_id')
            ->where('allocation.company_id', $project->company_id)->where('match.company_id', $project->company_id)
            ->where('allocation.project_id', $project->id)->where('j.company_id', $project->company_id)->where('j.source_type', 'business_document')
            ->where('j.status', 'posted')->where('j.entry_date', '<=', $asOf)->whereExists($classifiedJournal)
            ->when($lock, fn ($query) => $query->sharedLock())
            ->selectRaw('COALESCE(SUM(allocation.base_gross_minor - allocation.base_tax_minor), 0) AS amount')->value('amount');
        $allocatedReturns = DB::table('journal_entries as j')->join('business_documents as credit', 'credit.id', '=', 'j.source_id')
            ->join('journal_lines as line', 'line.journal_entry_id', '=', 'j.id')
            ->join('purchase_bill_match_orders as allocation', 'allocation.id', '=', 'line.purchase_bill_match_order_id')
            ->join('inventory_accounting_policies as stock', 'stock.company_id', '=', 'j.company_id')
            ->where('j.company_id', $project->company_id)->where('credit.company_id', $project->company_id)
            ->where('allocation.company_id', $project->company_id)->where('allocation.project_id', $project->id)
            ->where('j.source_type', 'business_document')->where('j.status', 'posted')->where('j.entry_date', '<=', $asOf)
            ->where('credit.type', 'purchase_credit')->whereNotNull('credit.inventory_supplier_return_id')
            ->where(fn ($query) => $query->whereColumn('line.account_id', 'stock.inventory_account_id')
                ->orWhereColumn('line.account_id', 'stock.variance_account_id'))
            ->when($lock, fn ($query) => $query->sharedLock())
            ->selectRaw('COALESCE(SUM(line.debit_minor - line.credit_minor), 0) AS amount')->value('amount');
        $allocatedCredits = DB::table('journal_entries as j')->join('business_documents as credit', 'credit.id', '=', 'j.source_id')
            ->join('journal_lines as line', 'line.journal_entry_id', '=', 'j.id')
            ->join('purchase_bill_match_orders as allocation', 'allocation.id', '=', 'line.purchase_bill_match_order_id')
            ->join('accounts as a', 'a.id', '=', 'line.account_id')
            ->where('j.company_id', $project->company_id)->where('credit.company_id', $project->company_id)->where('a.company_id', $project->company_id)
            ->where('allocation.company_id', $project->company_id)->where('allocation.project_id', $project->id)
            ->where('j.source_type', 'business_document')->where('j.status', 'posted')->where('j.entry_date', '<=', $asOf)
            ->where('credit.type', 'purchase_credit')->whereNull('credit.inventory_supplier_return_id')
            ->where(fn ($query) => $query->whereNull('a.subtype')->orWhere('a.subtype', '<>', 'tax'))
            ->when($lock, fn ($query) => $query->sharedLock())
            ->selectRaw('COALESCE(SUM(line.debit_minor - line.credit_minor), 0) AS amount')->value('amount');
        $cashSpend = DB::table('journal_entries as j')->join('quick_transactions as expense', 'expense.id', '=', 'j.source_id')
            ->join('journal_lines as line', 'line.journal_entry_id', '=', 'j.id')->whereColumn('line.account_id', 'expense.category_account_id')
            ->where('j.company_id', $project->company_id)->where('expense.company_id', $project->company_id)
            ->where('j.source_type', 'quick_transaction')->where('j.status', 'posted')->where('j.entry_date', '<=', $asOf)
            ->where('expense.project_id', $project->id)->where('expense.type', 'expense')
            ->where(fn ($query) => $query->whereNull('line.memo')->orWhereNotIn('line.memo', NativeBankLedger::REALIZED_MEMOS))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('journal_entries as correction')->whereColumn('correction.company_id', 'j.company_id')
                ->whereColumn('correction.source_id', 'j.source_id')->where('correction.source_type', 'quick_transaction_reversal')
                ->where('correction.status', 'posted')->where('correction.entry_date', '<=', $asOf)
                ->when($lock, fn ($q) => $q->sharedLock()))
            ->when($lock, fn ($query) => $query->sharedLock())
            ->selectRaw('COALESCE(SUM(line.debit_minor - line.credit_minor), 0) AS amount')->value('amount');

        $staffSpend = DB::table('staff_expenses as staff')->join('journal_entries as j', 'j.id', '=', 'staff.journal_entry_id')
            ->join('journal_lines as line', 'line.journal_entry_id', '=', 'j.id')->join('accounts as a', 'a.id', '=', 'line.account_id')
            ->where('staff.company_id', $project->company_id)->where('j.company_id', $project->company_id)->where('a.company_id', $project->company_id)
            ->where('staff.project_id', $project->id)->where('j.source_type', 'staff_expense')->where('j.status', 'posted')->where('j.entry_date', '<=', $asOf)
            ->whereIn('a.type', AnnualFinancialBudget::EXPENSES)
            ->when($lock, fn ($query) => $query->sharedLock())
            ->selectRaw('COALESCE(SUM(line.debit_minor - line.credit_minor), 0) AS amount')->value('amount');

        $labour = DB::table('journal_lines as time_cost')->whereIn('time_cost.id', LabourAllocations::projectLines($project, $asOf, $lock))
            ->when($lock, fn ($query) => $query->sharedLock())
            ->selectRaw('COALESCE(SUM(time_cost.debit_minor - time_cost.credit_minor), 0) AS amount')->value('amount');

        return SupportedMinor::sum([$billSpend, $allocatedSpend, $allocatedReturns, $allocatedCredits, $cashSpend, $staffSpend, $labour]);
    }

}
