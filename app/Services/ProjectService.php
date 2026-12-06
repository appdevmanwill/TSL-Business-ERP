<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ProjectService
{
    public const STATUSES = ['draft', 'active', 'on_hold', 'completed', 'cancelled', 'archived'];

    public function save(Company $company, User $actor, array $input, ?Project $project = null, bool $recordedHistory = false): Project
    {
        abort_unless($actor->hasPermission($company->id, 'projects.manage'), 403);
        if ($project) {
            abort_unless($project->company_id === $company->id, 404);
        }
        $currency = $input['currency'] ?? '';
        $defaultRate = $project && $currency === $project->currency ? $project->budget_exchange_rate : ($currency === $company->base_currency ? '1' : '');
        $input += ['status' => $project?->status ?? 'draft', 'budget' => Money::toDecimal((int) ($project?->budget_minor ?? 0)),
            'contract_value' => Money::toDecimal((int) ($project?->contract_value_minor ?? 0)), 'budget_exchange_rate' => $defaultRate];
        $data = validator($input, ['code' => ['required', 'string', 'max:80', Rule::unique('projects')->where('company_id', $company->id)->ignore($project?->id)],
            'name' => 'required|string|max:255', 'description' => 'nullable|string|max:4000', 'contact_id' => 'nullable|integer', 'manager_id' => 'nullable|integer',
            'currency' => ['required', Rule::in(DocumentSettingsService::CURRENCIES)], 'budget' => 'required|numeric|min:0', 'contract_value' => 'required|numeric|min:0',
            'budget_exchange_rate' => ($recordedHistory || $project?->termsAreLocked() ? 'nullable' : 'required').'|numeric|min:0.00000001',
            'starts_on' => 'nullable|date_format:Y-m-d', 'ends_on' => 'nullable|date_format:Y-m-d|after_or_equal:starts_on',
            'notes' => 'nullable|string|max:4000', 'status' => ['required', Rule::in(self::STATUSES)], 'company_id' => 'prohibited'])->validate();
        if (! empty($data['contact_id'])) {
            Contact::where('company_id', $company->id)->whereIn('type', ['customer', 'both'])->findOrFail($data['contact_id']);
        }
        if (! empty($data['manager_id'])) {
            $manager = User::where('status', 'active')->find($data['manager_id']);
            abort_unless($manager?->isCompanyMember($company->id), 422, 'Choose an active manager in this company.');
        }
        if (! empty($data['budget_exchange_rate'])) {
            Money::assertCurrencyRate($company->base_currency, $data['currency'], $data['budget_exchange_rate']);
        } else {
            $data['budget_exchange_rate'] = null;
        }
        $data['budget_minor'] = Money::fromDecimal($data['budget']);
        $data['contract_value_minor'] = Money::fromDecimal($data['contract_value']);
        unset($data['budget'], $data['contract_value']);
        if (! $recordedHistory && $data['status'] === 'active') {
            $errors = [];
            if (empty($data['contact_id'])) {
                $errors['contact_id'] = 'Choose a customer before activating the project.';
            }
            if (empty($data['manager_id'])) {
                $errors['manager_id'] = 'Choose an active manager before activating the project.';
            }
            if ($data['budget_minor'] <= 0) {
                $errors['budget'] = 'Enter a positive budget before activating the project.';
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
        }

        $recordedLock = $recordedHistory && (bool) ($input['terms_locked'] ?? false);

        return DB::transaction(function () use ($company, $actor, $project, $data, $recordedLock) {
            if ($project) {
                $project = Project::where('company_id', $company->id)->lockForUpdate()->findOrFail($project->id);
                $beforeTerms = ProjectChangeOrders::snapshot($project);
                $afterTerms = ProjectChangeOrders::snapshot((clone $project)->fill($data));
                $budgetFields = array_flip(['budget_minor', 'currency', 'budget_exchange_rate']);
                if ($project->budget_mode !== 'off' && array_intersect_key($beforeTerms, $budgetFields) !== array_intersect_key($afterTerms, $budgetFields)) {
                    abort_unless(app(FinanceReviewSettings::class)->canManage($company, $actor), 403, 'An authorized Finance owner must revise the controlled project budget.');
                }
                if ($project->termsAreLocked() && $beforeTerms !== $afterTerms) {
                    throw ValidationException::withMessages(['terms' => 'Use a reviewed project change order to revise the locked contract, budget or dates.']);
                }
                if (array_key_exists('contact_id', $data) && (int) $data['contact_id'] !== (int) $project->contact_id
                    && DB::table('service_contracts')->where('company_id', $company->id)->where('claimed_project_id', $project->id)->where('status', 'active')->exists()) {
                    throw ValidationException::withMessages(['contact_id' => 'The approved service contract fixes the customer for this project.']);
                }
                $transitions = ['draft' => ['active', 'cancelled', 'archived'], 'active' => ['on_hold', 'completed', 'cancelled', 'archived'],
                    'on_hold' => ['active', 'completed', 'cancelled', 'archived'], 'completed' => ['active', 'archived'], 'cancelled' => ['draft', 'archived'], 'archived' => ['active']];
                if ($data['status'] !== $project->status && ! in_array($data['status'], $transitions[$project->status] ?? [], true)) {
                    throw new DomainException('That project status transition is not permitted. Review or reactivate it before making this change.');
                }
            }
            $before = $project?->getAttributes() ?? [];
            $data['terms_locked'] = $recordedLock || $data['status'] !== 'draft' || ($project?->termsAreLocked() ?? false);
            $data['completed_on'] = $data['status'] === 'completed' ? ($project?->completed_on ?? $company->localNow()->toDateString()) : null;
            if ($project) {
                $project->update($data);
            } else {
                $project = Project::create($data + ['company_id' => $company->id]);
            }
            app(AuditService::class)->record('project.'.($before === [] ? 'created' : 'updated'), $project, $before, $project->getAttributes(), [], $company->id, $actor->id);

            return $project;
        });
    }

    public function deleteUnused(Project $project, User $actor): void
    {
        abort_unless($actor->hasPermission($project->company_id, 'projects.manage'), 403);
        DB::transaction(function () use ($project, $actor) {
            $project = Project::where('company_id', $project->company_id)->lockForUpdate()->findOrFail($project->id);
            if ($project->status !== 'draft' || DB::table('business_documents')->where('company_id', $project->company_id)->where('project_id', $project->id)->exists()
                || DB::table('quick_transactions')->where('company_id', $project->company_id)->where('project_id', $project->id)->exists()
                || DB::table('purchase_requests')->where('company_id', $project->company_id)->where('project_id', $project->id)->exists()
                || DB::table('procurement_rfqs')->where('company_id', $project->company_id)->where('project_id', $project->id)->exists()
                || DB::table('financial_budget_versions')->where('company_id', $project->company_id)->where('project_id', $project->id)->exists()
                || $project->changeOrders()->exists()
                || DB::table('timesheet_lines')->where('project_id', $project->id)->exists()
                || DB::table('service_contracts')->where('project_id', $project->id)->exists()
                || $project->attachments()->exists() || DB::table('record_annotations')->where('company_id', $project->company_id)->where('record_type', 'projects')->where('record_id', $project->id)->exists()) {
                throw new DomainException('Only an unused draft project can be deleted. Archive projects with activity or financial history.');
            }
            app(AuditService::class)->record('project.deleted_unused_draft', $project, $project->getAttributes(), [], [], $project->company_id, $actor->id);
            $project->delete();
        });
    }

    public function journalIds(Project $project, string $asOf, bool $lock = false): Builder
    {
        $sources = $this->journalSources($project->company_id, $project->id, $lock);

        return DB::table('journal_entries as j')->where('j.company_id', $project->company_id)
            ->where('j.status', 'posted')->whereDate('j.entry_date', '<=', $asOf)
            ->where(function (Builder $scope) use ($sources) {
                foreach ($sources as [$query, $sourceTypes, $sourceId]) {
                    $scope->orWhere(fn (Builder $branch) => $branch
                        ->when($sourceTypes, fn (Builder $item) => $item->whereIn('j.source_type', $sourceTypes))
                        ->whereIn($sourceTypes ? 'j.source_id' : 'j.id', $query->select($sourceId)));
                }
            })->select('j.id')->when($lock, fn (Builder $query) => $query->sharedLock());
    }

    public function journalAttributions(int $companyId, string $from, string $to): Builder
    {
        $queries = [];
        foreach ($this->journalSources($companyId) as [$query, $sourceTypes, $sourceId, $project, $customer]) {
            $queries[] = $query->join('journal_entries as posted', function ($join) use ($sourceTypes, $sourceId) {
                $join->on($sourceTypes ? 'posted.source_id' : 'posted.id', '=', $sourceId)
                    ->when($sourceTypes, fn ($item) => $item->whereIn('posted.source_type', $sourceTypes));
            })->where('posted.company_id', $companyId)->where('posted.status', 'posted')->whereBetween('posted.entry_date', [$from, $to])
                ->selectRaw("posted.id as journal_id, {$project} as project_id, {$customer} as customer_id");
        }
        $union = array_shift($queries);
        foreach ($queries as $query) {
            $union->unionAll($query);
        }

        return $union;
    }

    private function journalSources(int $company, ?int $project = null, bool $lock = false): array
    {
        $scoped = fn (Builder $query, string $field) => $query
            ->when($project !== null, fn (Builder $query) => $query->where($field, $project))
            ->when($lock, fn (Builder $query) => $query->sharedLock());

        $documents = DB::table('business_documents as source')->where('source.company_id', $company);
        $cash = DB::table('quick_transactions as source')->where('source.company_id', $company);
        $staff = DB::table('staff_expenses as source')->where('source.company_id', $company);
        $stockSales = DB::table('inventory_dispatch_releases as release')->join('business_documents as invoice', 'invoice.id', '=', 'release.business_document_id')
            ->where('release.company_id', $company)->where('invoice.company_id', $company);
        $stockReturns = DB::table('inventory_valuations as returned')
            ->join('inventory_operations as movement', 'movement.id', '=', 'returned.inventory_operation_id')
            ->join('inventory_valuations as dispatch', 'dispatch.inventory_operation_id', '=', 'movement.original_issue_id')
            ->join('inventory_dispatch_releases as release', 'release.inventory_valuation_id', '=', 'dispatch.id')
            ->join('business_documents as invoice', 'invoice.id', '=', 'release.business_document_id')
            ->join('inventory_accounting_policies as inventory', 'inventory.company_id', '=', 'returned.company_id')
            ->where('returned.kind', 'return')->where('returned.company_id', $company)->where('movement.company_id', $company)
            ->where('dispatch.company_id', $company)->where('release.company_id', $company)->where('invoice.company_id', $company)
            ->whereColumn('returned.offset_account_id', 'inventory.cost_of_sales_account_id');
        $recognized = DB::table('contract_movements as change')->join('service_contracts as contract', 'contract.id', '=', 'change.service_contract_id')
            ->where('contract.company_id', $company)->where('change.kind', 'recognition')->where('change.status', 'posted');
        $fulfilled = DB::table('contract_fulfilment_reviews as change')->join('service_contracts as contract', 'contract.id', '=', 'change.service_contract_id')
            ->where('contract.company_id', $company)->where('change.company_id', $company)->where('change.status', 'posted');

        // Source types describe keys stored in journal_entries.source_id. Dedicated sources carry the journal id directly.
        return [
            [$scoped($documents, 'source.project_id'), ['business_document'], 'source.id', 'source.project_id',
                "CASE WHEN source.type IN ('invoice', 'sales_credit') THEN source.contact_id END"],
            [$scoped($cash, 'source.project_id'), ['quick_transaction', 'quick_transaction_reversal'], 'source.id', 'source.project_id',
                "CASE WHEN source.type = 'income' THEN source.contact_id END"],
            [$scoped($staff, 'source.project_id'), ['staff_expense'], 'source.id', 'source.project_id', 'NULL'],
            [$scoped($stockSales, 'invoice.project_id'), [], 'release.journal_entry_id', 'invoice.project_id', 'invoice.contact_id'],
            [$scoped($stockReturns, 'invoice.project_id'), [], 'returned.journal_entry_id', 'invoice.project_id', 'invoice.contact_id'],
            [$scoped($recognized, 'contract.project_id'), [], 'change.journal_entry_id', 'contract.project_id', 'contract.customer_id'],
            [$scoped($fulfilled, 'contract.project_id'), [], 'change.journal_entry_id', 'contract.project_id', 'contract.customer_id'],
        ];
    }

    public function actuals(Project $project, string $asOf): array
    {
        $company = Company::findOrFail($project->company_id);
        $ledger = $this->ledgerLines(DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('a.company_id', $company->id), $project, $asOf, 'l');
        $accounts = (clone $ledger)
            ->groupBy('a.type')->get(['a.type', DB::raw('SUM(l.debit_minor) debit'), DB::raw('SUM(l.credit_minor) credit')]);
        $revenue = $cost = 0;
        foreach ($accounts as $row) {
            if (in_array($row->type, ['income', 'other_income'], true)) {
                $revenue = SupportedMinor::sum([$revenue, SupportedMinor::difference($row->credit, $row->debit)]);
            }
            if (in_array($row->type, ['expense', 'cost_of_sales'], true)) {
                $cost = SupportedMinor::sum([$cost, SupportedMinor::difference($row->debit, $row->credit)]);
            }
        }
        $collected = SupportedMinor::amount(DB::table('payment_allocations as a')->join('payments as p', 'p.id', '=', 'a.payment_id')
            ->join('business_documents as d', 'd.id', '=', 'a.business_document_id')->where('p.company_id', $company->id)->where('d.company_id', $company->id)->where('d.project_id', $project->id)
            ->where('p.status', 'posted')->where('p.direction', 'receipt')->whereDate('p.payment_date', '<=', $asOf)->sum(DB::raw('a.base_allocated_minor+a.fx_gain_loss_minor')));
        $directCash = DB::table('journal_entries as j')->join('journal_lines as l', 'l.journal_entry_id', '=', 'j.id')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('j.company_id', $company->id)->where('a.company_id', $company->id)->where('j.status', 'posted')->whereDate('j.entry_date', '<=', $asOf)->whereIn('a.subtype', ['cash', 'bank'])
            ->whereIn('j.source_type', ['quick_transaction', 'quick_transaction_reversal'])->whereIn('j.source_id', DB::table('quick_transactions')->where('company_id', $company->id)->where('project_id', $project->id)->where('type', 'income')->select('id'))->sum(DB::raw('l.debit_minor-l.credit_minor'));
        $advanceCash = DB::table('contract_advance_reviews as advance')->join('service_contracts as contract', 'contract.id', '=', 'advance.service_contract_id')
            ->where('advance.company_id', $company->id)->where('contract.company_id', $company->id)->where('contract.project_id', $project->id)
            ->where('advance.status', 'posted')->where('advance.posting_on', '<=', $asOf)
            ->selectRaw("COALESCE(SUM(CASE WHEN advance.kind IN ('assign', 'settle') THEN advance.amount_minor
                WHEN advance.kind IN ('release', 'reverse') THEN -advance.amount_minor ELSE 0 END), 0) AS net")->value('net');
        $collected = SupportedMinor::sum([$collected, $directCash, $advanceCash]);
        $native = [];
        $docs = DB::table('business_documents')->where('company_id', $company->id)->where('project_id', $project->id)->whereIn('status', ['posted', 'paid'])->whereDate('issue_date', '<=', $asOf)->whereIn('type', ['invoice', 'bill', 'sales_credit', 'purchase_credit'])->orderBy('id')->cursor();
        foreach ($docs as $doc) {
            $native[$doc->currency] ??= ['currency' => $doc->currency, 'invoiced_minor' => 0, 'collected_minor' => 0];
            if (in_array($doc->type, ['invoice', 'sales_credit'], true)) {
                $native[$doc->currency]['invoiced_minor'] = SupportedMinor::sum([$native[$doc->currency]['invoiced_minor'], ($doc->type === 'sales_credit' ? -1 : 1) * $doc->total_minor]);
            }
        }
        $allocations = DB::table('payment_allocations as a')->join('payments as p', 'p.id', '=', 'a.payment_id')->join('business_documents as d', 'd.id', '=', 'a.business_document_id')->where('d.company_id', $company->id)->where('p.company_id', $company->id)->where('d.project_id', $project->id)->where('p.status', 'posted')->where('p.direction', 'receipt')->whereDate('p.payment_date', '<=', $asOf)->groupBy('d.currency')->get(['d.currency', DB::raw('SUM(a.document_amount_minor) amount')]);
        foreach ($allocations as $row) {
            $native[$row->currency] ??= ['currency' => $row->currency, 'invoiced_minor' => 0, 'collected_minor' => 0];
            $native[$row->currency]['collected_minor'] = SupportedMinor::amount($row->amount);
        }
        if ($advanceCash) {
            $native[$company->base_currency] ??= ['currency' => $company->base_currency, 'invoiced_minor' => 0, 'collected_minor' => 0];
            $native[$company->base_currency]['collected_minor'] = SupportedMinor::sum([$native[$company->base_currency]['collected_minor'], $advanceCash]);
        }
        $terms = app(ProjectChangeOrders::class)->termsAsOf($project, $asOf);
        $purchasingBudget = app(ProjectPurchaseBudget::class)->position($company, $project, $asOf, terms: $terms);
        $costCodes = (clone $ledger)
            ->leftJoin('cost_codes as code', fn ($join) => $join->on('code.id', '=', 'l.cost_code_id')->where('code.company_id', $company->id))
            ->whereIn('a.type', ['expense', 'cost_of_sales'])
            ->groupBy('code.id', 'code.code', 'code.name')->orderBy('code.code')
            ->selectRaw('code.id, code.code, code.name, SUM(l.debit_minor - l.credit_minor) AS amount')->get()
            ->map(fn ($row) => ['id' => $row->id, 'code' => $row->code, 'name' => $row->name ?? 'Unclassified', 'amount_minor' => SupportedMinor::amount($row->amount)]);
        $budgetBase = $purchasingBudget['ceiling_minor'];
        $contractBase = ProjectChangeOrders::baseValue($company, $terms, 'contract_value_minor');
        $days = $terms['ends_on'] ? (int) CarbonImmutable::parse($asOf)->diffInDays(CarbonImmutable::parse($terms['ends_on']), false) : null;

        return ['as_of' => $asOf, 'base_currency' => $company->base_currency, 'revenue_minor' => $revenue, 'cost_minor' => $cost, 'profit_minor' => SupportedMinor::difference($revenue, $cost),
            'native_activity' => array_values($native), 'collected_base_minor' => $collected, 'budget_base_minor' => $budgetBase, 'contract_base_minor' => $contractBase,
            'remaining_budget_base_minor' => $budgetBase === null ? null : SupportedMinor::difference($budgetBase, $cost), 'over_budget' => $budgetBase !== null && $cost > $budgetBase,
            'purchasing_budget' => $purchasingBudget, 'terms' => $terms,
            'cost_codes' => $costCodes,
            'margin_percent' => $revenue > 0 ? round(($revenue - $cost) * 100 / $revenue, 1) : null,
            'collection_percent' => $contractBase > 0 ? round($collected * 100 / $contractBase, 1) : null, 'days_remaining' => $days,
            'overdue' => $days !== null && $days < 0 && ! in_array($project->status, ['completed', 'cancelled', 'archived'], true),
            'receivables' => app(BusinessAnalysisService::class)->aging($company->id, $asOf, 'invoice', $project->id),
            'pipeline' => app(BusinessAnalysisService::class)->pipeline($company->id, $asOf, $project->id),
            'policy' => 'Revenue and costs come from posted source journals. Collections use recorded payment carrying value plus settlement FX. The selected date uses the applicable reviewed project terms and their saved planning rate. Reports before the first change use the original recorded terms.'];
    }

    public function ledgerLines(Builder $query, Project $project, string $asOf, string $line, bool $lock = false): Builder
    {
        $allocation = $line.'.purchase_bill_match_order_id';
        return $query->where(fn ($scope) => $scope
            ->where(fn ($legacy) => $legacy->whereNull($allocation)
                ->whereIn($line.'.journal_entry_id', $this->journalIds($project, $asOf, $lock)))
            ->orWhereIn($line.'.id', LabourAllocations::projectLines($project, $asOf, $lock))
            ->orWhere(fn ($classified) => $classified->whereIn($allocation, DB::table('purchase_bill_match_orders')
                ->where('company_id', $project->company_id)->where('project_id', $project->id)->select('id'))
                ->whereIn($line.'.journal_entry_id', DB::table('journal_entries')->where('company_id', $project->company_id)
                    ->where('status', 'posted')->where('entry_date', '<=', $asOf)->select('id'))));
    }
}
