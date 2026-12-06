<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\FiscalYear;
use App\Models\Project;
use App\Services\AnnualFinancialBudget;
use App\Services\CompanyContext;
use App\Services\FinanceReviewSettings;
use App\Services\FinancialDimensions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class FinancialBudgetController extends Controller
{
    public function index(Request $request, CompanyContext $context, AnnualFinancialBudget $budgets, FinancialDimensions $dimensions)
    {
        $company = $context->current($request);
        $today = $company->localNow()->toDateString();
        $input = $request->validate(['year' => 'nullable|integer|min:1', 'as_of' => 'nullable|date_format:Y-m-d|before_or_equal:'.$today]);
        $years = FiscalYear::where('company_id', $company->id)->latest('starts_on')->get();
        $year = isset($input['year']) ? $years->find($input['year']) : ($years->first(fn ($candidate) => $candidate->starts_on->toDateString() <= $today && $candidate->ends_on->toDateString() >= $today) ?? $years->first());
        abort_if(isset($input['year']) && ! $year, 404);
        $asOf = $input['as_of'] ?? $today;
        $canManage = app(FinanceReviewSettings::class)->canManage($company, $request->user());
        $report = $year ? DB::transaction(fn () => $budgets->report($company, $year, $asOf)) : null;

        return Inertia::render('Accounting/FinancialBudgets', ['years' => $years, 'year' => $year, 'asOf' => $asOf, 'today' => $today,
            'catalog' => $dimensions->options($company->id, includeArchived: true), 'report' => $report, 'canManage' => $canManage,
            'budgetModes' => AnnualFinancialBudget::MODES,
            'required' => $dimensions->policy($company->id) !== null, 'currency' => $company->base_currency,
            'accounts' => $canManage ? Account::where('company_id', $company->id)->where('active', true)
                ->whereIn('type', [...AnnualFinancialBudget::EXPENSES, ...AnnualFinancialBudget::REVENUES])->orderBy('code')->get(['id', 'code', 'name', 'type']) : [],
            'projects' => $canManage ? Project::where('company_id', $company->id)->orderBy('code')->get(['id', 'code', 'name']) : []]);
    }

    public function publish(Request $request, CompanyContext $context, AnnualFinancialBudget $budgets)
    {
        $company = $context->current($request);
        $input = $request->validate([
            'fiscal_year_id' => 'required|integer|min:1', 'account_id' => 'nullable|integer|min:1', 'project_id' => 'nullable|integer|min:1',
            'mode' => 'sometimes|in:'.implode(',', array_keys(AnnualFinancialBudget::MODES)),
            'amount' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'], 'reference' => 'required|string|min:8|max:240', 'confirmed' => 'accepted',
        ] + array_fill_keys(FinancialDimensions::FIELDS, 'nullable|integer|min:1'));
        $budget = $budgets->record($company, $request->user(), $input);

        return redirect('/accounting/budgets?year='.$budget->fiscal_year_id)->with('success', 'Annual budget approved.');
    }

    public function catalog(Request $request, CompanyContext $context, FinancialDimensions $dimensions, string $kind, ?int $id = null)
    {
        $company = $context->current($request);
        $input = $request->validate(['code' => ['required', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]{0,39}$/D'], 'name' => 'required|string|max:120', 'active' => 'required|boolean']);
        $dimensions->saveCatalog($company, $request->user(), $kind, $id, $input);

        return back()->with('success', 'Cost classification saved.');
    }

    public function policy(Request $request, CompanyContext $context, FinancialDimensions $dimensions)
    {
        $input = $request->validate(['required' => 'present|boolean', 'confirmed' => 'accepted']);
        $dimensions->requireCodes($context->current($request), $request->user(), (bool) $input['required']);

        return back()->with('success', 'Project cost code policy saved.');
    }
}
