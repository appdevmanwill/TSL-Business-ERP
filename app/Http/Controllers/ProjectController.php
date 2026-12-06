<?php

namespace App\Http\Controllers;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Contact;
use App\Models\Project;
use App\Models\User;
use App\Services\CompanyContext;
use App\Services\DocumentSettingsService;
use App\Services\FinanceReviewSettings;
use App\Services\Money;
use App\Services\ProjectPurchaseBudget;
use App\Services\ProjectService;
use App\Support\SqlLike;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ProjectController extends Controller
{
    public function index(Request $request, CompanyContext $context)
    {
        $company = $context->current($request);
        $data = $request->validate(['search' => 'nullable|string|max:100', 'status' => 'nullable|in:'.implode(',', ProjectService::STATUSES)]);
        $query = Project::where('company_id', $company->id)->with(['contact:id,name', 'manager:id,name']);
        if (! empty($data['search'])) {
            $term = SqlLike::pattern($data['search']);
            $query->where(fn ($q) => $q->whereRaw("name LIKE ? ESCAPE '!'", [$term])->orWhereRaw("code LIKE ? ESCAPE '!'", [$term]));
        }
        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        $totals = (clone $query)->reorder()->selectRaw('currency, SUM(budget_minor) budget_minor, SUM(contract_value_minor) contract_minor')->groupBy('currency')->get()->map(fn ($row) => ['currency' => $row->currency,
            'budget_minor' => SupportedMinor::amount($row->budget_minor), 'contract_minor' => SupportedMinor::amount($row->contract_minor)]);

        return Inertia::render('Projects/Index', ['projects' => $query->latest()->paginate(20)->withQueryString(), 'filters' => $data,
            'totals' => $totals, 'statuses' => ProjectService::STATUSES]);
    }

    public function form(Request $request, CompanyContext $context, ?Project $project = null)
    {
        $company = $context->current($request);
        if ($project) {
            abort_unless($project->company_id === $company->id, 404);
        }

        return Inertia::render('Projects/Form', ['project' => $project ? array_replace($project->toArray(), ['budget' => Money::toDecimal($project->budget_minor),
            'contract_value' => Money::toDecimal($project->contract_value_minor), 'terms_locked' => $project->termsAreLocked()]) : null,
            'customers' => Contact::where('company_id', $company->id)->whereIn('type', ['customer', 'both'])->orderBy('name')->get(['id', 'name']),
            'managers' => User::whereHas('companies', fn ($q) => $q->where('companies.id', $company->id)->where('company_user.status', 'active'))->where('status', 'active')->get(['id', 'name']),
            'statuses' => ProjectService::STATUSES, 'today' => $company->localNow()->toDateString(), 'currencyConfiguration' => app(DocumentSettingsService::class)->currencyConfiguration($company->id)]);
    }

    public function save(Request $request, CompanyContext $context, ProjectService $service, ?Project $project = null)
    {
        $saved = $service->save($context->current($request), $request->user(), $request->all(), $project);

        return redirect('/projects/'.$saved->id)->with('success', 'Project saved. Posted history is unchanged.');
    }

    public function show(Request $request, CompanyContext $context, Project $project, ProjectService $service)
    {
        $company = $context->current($request);
        abort_unless($project->company_id === $company->id, 404);
        $data = $request->validate(['as_of' => 'nullable|date_format:Y-m-d']);
        $actuals = DB::transaction(fn () => $service->actuals($project, $data['as_of'] ?? $company->localNow()->toDateString()));
        $canViewDocuments = $request->user()->hasPermission($company->id, 'documents.view');
        if (! $canViewDocuments) {
            $actuals['receivables']['rows'] = [];
            $actuals['pipeline']['rows'] = [];
        }

        return Inertia::render('Projects/Show', ['project' => $project->load(['contact:id,name', 'manager:id,name']), 'actuals' => $actuals,
            'budgetModes' => ProjectPurchaseBudget::MODES, 'canConfigureBudget' => $request->user()->hasPermission($company->id, 'projects.manage')
                && app(FinanceReviewSettings::class)->canManage($company, $request->user()),
            'documents' => DB::table('business_documents')->when(! $canViewDocuments, fn ($q) => $q->whereRaw('1=0'))->where('company_id', $company->id)->where('project_id', $project->id)->latest('issue_date')->paginate(15)->withQueryString()]);
    }

    public function budgetControl(Request $request, CompanyContext $context, Project $project, ProjectPurchaseBudget $budget)
    {
        $company = $context->current($request);
        abort_unless($project->company_id === $company->id, 404);
        $data = $request->validate(['mode' => ['required', Rule::in(array_keys(ProjectPurchaseBudget::MODES))],
            'reference' => 'required|string|min:8|max:240', 'confirmed' => 'accepted']);
        $budget->configure($company, $request->user(), $project, $data['mode'], $data['reference']);

        return back()->with('success', 'Project purchase budget control saved.');
    }

    public function destroy(Request $request, CompanyContext $context, Project $project, ProjectService $service)
    {
        abort_unless($project->company_id === $context->current($request)->id, 404);
        $request->validate(['confirmed' => 'required|accepted']);
        $service->deleteUnused($project, $request->user());

        return redirect('/projects')->with('success', 'Unused draft project deleted.');
    }
}
