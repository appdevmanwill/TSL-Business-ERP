<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\Company;
use App\Models\FinancialBudgetVersion;
use App\Models\FiscalYear;
use App\Models\Project;
use App\Models\PurchaseRequest;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class AnnualFinancialBudget
{
    public const EXPENSES = ['expense', 'cost_of_sales'];

    public const REVENUES = ['income', 'other_income'];

    public const MODES = ['off' => 'Track only', 'warn' => 'Require an explanation', 'enforce' => 'Block excess direct spending'];

    public const SCOPE_FIELDS = ['project_id', ...FinancialDimensions::FIELDS];

    public function __construct(private FinancialDimensions $dimensions, private AuditService $audit, private PurchaseCommitments $purchases) {}

    public static function lockCompany(int $companyId): Company
    {
        // Keep the lock separate from company foreign-key checks made by the posting receipt middleware.
        DB::table('annual_budget_locks')->upsert([['company_id' => $companyId]], ['company_id'], ['company_id']);

        return Company::findOrFail($companyId);
    }

    public function record(Company $company, User $actor, array $values): FinancialBudgetVersion
    {
        abort_unless(app(FinanceReviewSettings::class)->canManage($company, $actor), 403);

        return DB::transaction(function () use ($company, $actor, $values) {
            self::lockCompany($company->id);
            $year = FiscalYear::where('company_id', $company->id)->lockForUpdate()->findOrFail($values['fiscal_year_id']);
            if ($year->status !== 'open') {
                throw new DomainException('Approve new budget versions in an open fiscal year.');
            }
            $project = ! empty($values['project_id']) ? Project::where('company_id', $company->id)->findOrFail($values['project_id']) : null;
            $account = ! empty($values['account_id']) ? Account::where('company_id', $company->id)->where('active', true)
                ->whereIn('type', [...self::EXPENSES, ...self::REVENUES])->findOrFail($values['account_id']) : null;
            $scope = ['fiscal_year_id' => $year->id, 'project_id' => $project?->id, 'account_id' => $account?->id]
                + $this->dimensions->attributes($company->id, $values);
            $key = hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
            $latest = FinancialBudgetVersion::where('company_id', $company->id)->where('scope_key', $key)->orderByDesc('version')->lockForUpdate()->first();
            $date = $company->localNow()->toDateString();
            if ($latest && $latest->effective_on > $date) {
                throw new DomainException('The company date precedes the latest approved budget version.');
            }
            $amount = Money::fromDecimal($values['amount']);
            $reference = trim($values['reference']);
            if ($amount < 0 || mb_strlen($reference) < 8) {
                throw new DomainException('Enter a nonnegative budget and the Finance approval reference.');
            }
            $mode = $values['mode'] ?? $latest?->mode ?? 'off';
            if (! isset(self::MODES[$mode]) || ($mode !== 'off' && in_array($account?->type, self::REVENUES, true))) {
                throw new DomainException('Only expense budgets can control spending.');
            }
            if ($latest && $latest->amount_minor === $amount && $latest->reference === $reference && $latest->mode === $mode) {
                return $latest;
            }
            $next = FinancialBudgetVersion::create($scope + ['company_id' => $company->id, 'scope_key' => $key,
                'version' => ((int) $latest?->version) + 1, 'effective_on' => $date, 'amount_minor' => $amount,
                'reference' => $reference, 'approved_by' => $actor->id, 'mode' => $mode]);
            $this->audit->record('financial_budget.approved', $next, $latest?->only(['amount_minor', 'version', 'reference', 'mode']) ?? [],
                $next->only(['amount_minor', 'version', 'reference', 'effective_on', 'mode']), meta: $scope, companyId: $company->id, userId: $actor->id);

            return $next;
        }, 3);
    }

    public function report(Company $company, FiscalYear $year, string $asOf, int $perPage = 20)
    {
        $versions = FinancialBudgetVersion::where('company_id', $company->id)->where('fiscal_year_id', $year->id)->where('effective_on', '<=', $asOf);
        $latestIds = (clone $versions)->groupBy('scope_key')->selectRaw('MAX(id)');
        $rangeEnd = min($year->ends_on->toDateString(), $asOf);
        $starts = $year->starts_on->toDateString();
        $catalogue = $this->dimensions->options($company->id, includeArchived: true);
        $accounts = Account::where('company_id', $company->id)->whereIn('type', [...self::EXPENSES, ...self::REVENUES])->get(['id', 'code', 'name', 'type'])->keyBy('id');
        $projects = Project::where('company_id', $company->id)->get(['id', 'company_id', 'code', 'name'])->keyBy('id');
        foreach ($catalogue as $kind => $rows) {
            $catalogue[$kind] = $rows->keyBy('id');
        }

        return $versions->whereIn('id', $latestIds)->latest('id')->paginate($perPage)->withQueryString()
            ->through(function (FinancialBudgetVersion $budget) use ($company, $accounts, $projects, $catalogue, $starts, $rangeEnd) {
                $account = $accounts->get($budget->account_id);
                $project = $projects->get($budget->project_id);
                $revenue = $account && in_array($account->type, self::REVENUES, true);
                $scope = [];
                foreach (FinancialDimensions::FIELDS as $field) {
                    $scope[$field] = $catalogue[str_replace('_id', '', $field)]->get($budget->{$field});
                }

                return $budget->only(['id', 'amount_minor', 'version', 'reference', 'effective_on', 'mode']) + [
                    'basis' => $revenue ? 'Revenue' : 'Expenses and cost of sales',
                    'scope' => $scope + ['project_id' => $project?->only(['id', 'code', 'name']), 'account_id' => $account],
                ] + $this->usage($company, $budget, $starts, $rangeEnd, $rangeEnd, $revenue);
            });
    }

    public function expenseAccountIds(int $companyId, bool $lock = false): array
    {
        return Account::where('company_id', $companyId)->whereIn('type', self::EXPENSES)
            ->when($lock, fn ($query) => $query->sharedLock())->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function usage(Company $company, FinancialBudgetVersion $budget, string $starts, string $through, string $commitmentDate, bool $revenue = false, bool $lock = false, ?PurchaseRequest $replacement = null): array
    {
        $scope = array_filter($budget->only(self::SCOPE_FIELDS));
        $journals = DB::table('journal_lines as line')->join('journal_entries as j', 'j.id', '=', 'line.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'line.account_id')->where('j.company_id', $company->id)->where('a.company_id', $company->id)
            ->where('j.status', 'posted')->whereBetween('j.entry_date', [$starts, $through])
            ->where(fn ($query) => $query->whereNull('j.source_type')->orWhere('j.source_type', '<>', ContractFulfilment::SOURCE))
            ->whereIn('a.type', $revenue ? self::REVENUES : self::EXPENSES)
            ->when($budget->account_id, fn ($query) => $query->where('a.id', $budget->account_id))
            ->when($budget->project_id, fn ($query) => app(ProjectService::class)->ledgerLines($query,
                Project::where('company_id', $company->id)->findOrFail($budget->project_id), $through, 'line', $lock));
        foreach (FinancialDimensions::FIELDS as $field) {
            if (isset($scope[$field])) {
                $journals->where('line.'.$field, $scope[$field]);
            }
        }
        $net = $journals->when($lock, fn ($query) => $query->sharedLock())
            ->selectRaw('COALESCE(SUM(line.debit_minor - line.credit_minor), 0) AS amount')->value('amount');
        $actual = SupportedMinor::amount($net) * ($revenue ? -1 : 1);
        $commitments = $revenue || $through < $starts ? ['reserved_minor' => 0, 'open_order_minor' => 0]
            : $this->purchases->position($company, $commitmentDate, $scope,
                $budget->account_id ? [(int) $budget->account_id] : $this->expenseAccountIds($company->id, $lock), $lock, $replacement);
        $used = SupportedMinor::sum([$actual, $commitments['reserved_minor'], $commitments['open_order_minor']]);

        return ['actual_minor' => $actual, 'difference_minor' => SupportedMinor::difference($budget->amount_minor, $actual),
            'used_minor' => $used, 'available_minor' => SupportedMinor::difference($budget->amount_minor, $used)] + $commitments;
    }
}
