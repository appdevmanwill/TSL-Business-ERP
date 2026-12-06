<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Project;
use App\Models\StaffExpense;
use App\Models\StaffExpensePolicy;
use App\Services\AnnualBudgetControl;
use App\Services\AnnualFinancialBudget;
use App\Services\CompanyContext;
use App\Services\FinanceReviewSettings;
use App\Services\FinancialDimensions;
use App\Services\StaffExpenseWorkflow;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class StaffExpenseController extends Controller
{
    private const AMOUNT = '/^\d{1,14}(?:\.\d{1,2})?$/D';

    public function index(Request $request, CompanyContext $context, FinancialDimensions $dimensions)
    {
        $company = $context->current($request);
        $actor = $request->user();
        $register = StaffExpense::canSeeRegister($actor, $company->id);
        $canPrepare = $actor->hasPermission($company->id, 'staff_expenses.submit');
        $canConfigure = app(FinanceReviewSettings::class)->canManage($company, $actor);
        $scope = $request->validate(['scope' => 'sometimes|in:mine,submitted'])['scope'] ?? ($register ? 'submitted' : 'mine');
        abort_if($scope === 'submitted' && ! $register, 403);
        $list = StaffExpense::where('company_id', $company->id)
            ->when($scope === 'mine', fn ($query) => $query->where('created_by', $actor->id), fn ($query) => $query->whereNotNull('submitted_at'))
            ->orderByRaw("CASE status WHEN 'submitted' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END")->latest('id')
            ->with('preparer:id,name')->paginate(30)->withQueryString();
        $advances = $canPrepare ? StaffExpense::where('company_id', $company->id)->where('created_by', $actor->id)->where('kind', 'advance')
            ->where('status', 'posted')->whereDoesntHave('corrections', fn ($query) => $query->where('company_id', $company->id)->where('status', 'posted'))
            ->withSum(['settlements as cleared_minor' => fn ($query) => $query->where('company_id', $company->id)->where('status', 'posted')], 'applied_minor')
            ->latest('id')->get(['id', 'number', 'project_id', 'amount_minor'])
            ->map(fn ($row) => ['id' => $row->id, 'number' => $row->number, 'project_id' => $row->project_id,
                'available_minor' => $row->amount_minor - (int) $row->cleared_minor])->filter(fn ($row) => $row['available_minor'] > 0)->values() : [];
        $policy = StaffExpensePolicy::where('company_id', $company->id)->with('advanceAccount:id,code,name')->first();

        return Inertia::render('StaffExpenses/Index', ['records' => $list, 'scope' => $scope, 'canSeeRegister' => $register,
            'canPrepare' => $canPrepare, 'canConfigure' => $canConfigure, 'today' => $company->localNow()->toDateString(),
            'currency' => $company->base_currency, 'kinds' => StaffExpenseWorkflow::LABELS, 'advances' => $advances,
            'advanceEnabled' => $policy !== null, 'policy' => $canConfigure ? $policy?->only(['reference', 'advanceAccount']) : null,
            'dimensionOptions' => $canPrepare ? $dimensions->options($company->id) : null,
            'projects' => $canPrepare ? Project::where('company_id', $company->id)->where('status', 'active')->orderBy('code')->get(['id', 'code', 'name']) : [],
            'accounts' => $canPrepare ? Account::where('company_id', $company->id)->where('active', true)
                ->whereIn('type', AnnualFinancialBudget::EXPENSES)->orderBy('code')->get(['id', 'code', 'name']) : []]);
    }

    public function show(Request $request, CompanyContext $context, StaffExpense $expense, StaffExpenseWorkflow $workflow, FinancialDimensions $dimensions)
    {
        $company = $context->current($request);
        $actor = $request->user();
        $this->scope($company, $expense);
        abort_unless($expense->canView($actor), 403);
        $originalOwner = $expense->correction_of_id
            ? StaffExpense::where('company_id', $company->id)->whereKey($expense->correction_of_id)->value('created_by') : null;
        $foreign = $expense->created_by !== $actor->id && $originalOwner !== $actor->id;
        $canPost = $foreign && $expense->status === 'approved' && $actor->hasPermission($company->id, 'staff_expenses.post')
            && $actor->hasPermission($company->id, 'journals.post');
        $expense->load(['lines.account:id,code,name', 'preparer:id,name', 'reviewer:id,name', 'poster:id,name']);
        $attachments = $expense->attachments()->where('company_id', $company->id)->get(['id', 'original_name', 'mime_type', 'size'])->map(fn ($file) => $file->only(['id', 'original_name', 'mime_type', 'size']) + ['download_url' => '/attachments/'.$file->id.'/download']);
        $related = StaffExpense::where('company_id', $company->id)->where('advance_id', $expense->id)->where('status', 'posted')
            ->orderBy('posted_on')->orderBy('id')->get(['id', 'number', 'kind', 'posted_on', 'applied_minor']);
        $correctedBy = $expense->corrections()->where('company_id', $company->id)->where('status', 'posted')->value('id');

        return Inertia::render('StaffExpenses/Show', ['expense' => $expense, 'attachments' => $attachments, 'settlements' => $related,
            'outstanding' => $expense->kind === 'advance' && $expense->status === 'posted' ? $workflow->outstanding($expense) : null,
            'classification' => $dimensions->labels($expense), 'kinds' => StaffExpenseWorkflow::LABELS, 'correctedBy' => $correctedBy,
            'canCorrect' => $expense->status === 'posted' && $expense->kind !== 'correction' && ! $correctedBy
                && $actor->hasPermission($company->id, 'staff_expenses.submit'),
            'today' => $company->localNow()->toDateString(), 'canEdit' => $expense->canAttachEvidence($actor),
            'canReview' => $foreign && $expense->status === 'submitted' && $actor->hasPermission($company->id, 'staff_expenses.review'),
            'canPost' => $canPost, 'canWithdraw' => $expense->created_by === $actor->id && in_array($expense->status, ['draft', 'submitted', 'approved'], true)
                && $actor->hasPermission($company->id, 'staff_expenses.submit'),
            'cashAccounts' => $canPost && $expense->kind !== 'correction' && $expense->cash_change_minor !== 0 ? Account::where('company_id', $company->id)->where('active', true)
                ->where('type', 'asset')->whereIn('subtype', ['cash', 'bank'])->whereNotIn('id', BankAccount::where('company_id', $company->id)
                ->where('currency', '!=', $company->base_currency)->select('ledger_account_id'))->orderBy('code')->get(['id', 'code', 'name']) : []]);
    }

    public function configure(Request $request, CompanyContext $context, StaffExpenseWorkflow $workflow)
    {
        $data = $request->validate(['code' => 'required|alpha_dash:ascii|max:32', 'reference' => 'required|string|min:8|max:240', 'confirmed' => 'accepted']);
        $workflow->configure($context->current($request), $request->user(), strtoupper($data['code']), $data['reference']);

        return back()->with('success', 'Staff advance ledger configured.');
    }

    public function prepare(Request $request, CompanyContext $context, StaffExpenseWorkflow $workflow)
    {
        $data = $request->validate([
            'kind' => 'required|in:'.implode(',', array_keys(StaffExpenseWorkflow::KINDS)),
            'occurred_on' => 'required|date_format:Y-m-d', 'purpose' => 'required|string|min:4|max:500',
            'advance_id' => 'nullable|integer|min:1', 'project_id' => 'nullable|integer|min:1', 'amount' => ['nullable', 'regex:'.self::AMOUNT],
            'lines' => 'sometimes|array|max:50', 'lines.*' => 'array:account_id,description,amount',
            'lines.*.account_id' => 'required|integer|min:1', 'lines.*.description' => 'required|string|max:240',
            'lines.*.amount' => ['required', 'regex:'.self::AMOUNT],
        ] + array_fill_keys(FinancialDimensions::FIELDS, 'nullable|integer|min:1'));
        $expense = $workflow->prepare($context->current($request), $request->user(), $data);

        return redirect('/staff-expenses/'.$expense->id)->with('success', 'Draft saved.');
    }

    public function submit(Request $request, CompanyContext $context, StaffExpenseWorkflow $workflow, StaffExpense $expense)
    {
        $company = $context->current($request);
        $this->scope($company, $expense);
        $request->validate(['confirmed' => 'accepted']);
        $workflow->submit($company, $request->user(), $expense);

        return back()->with('success', 'Submitted for independent review.');
    }

    public function correct(Request $request, CompanyContext $context, StaffExpenseWorkflow $workflow, StaffExpense $expense)
    {
        $company = $context->current($request);
        $this->scope($company, $expense);
        $data = $request->validate(['date' => 'required|date_format:Y-m-d', 'reason' => 'required|string|min:8|max:500', 'confirmed' => 'accepted']);
        $draft = $workflow->prepareCorrection($company, $request->user(), $expense, $data['date'], $data['reason']);

        return redirect('/staff-expenses/'.$draft->id)->with('success', 'Correction draft saved.');
    }

    public function withdraw(Request $request, CompanyContext $context, StaffExpenseWorkflow $workflow, StaffExpense $expense)
    {
        $company = $context->current($request);
        $this->scope($company, $expense);
        $request->validate(['confirmed' => 'accepted']);
        $workflow->withdraw($company, $request->user(), $expense);

        return back()->with('success', 'Request withdrawn.');
    }

    public function review(Request $request, CompanyContext $context, StaffExpenseWorkflow $workflow, StaffExpense $expense)
    {
        $company = $context->current($request);
        $this->scope($company, $expense);
        $data = $request->validate(['decision' => 'required|in:approve,decline', 'note' => 'nullable|string|max:500', 'confirmed' => 'accepted']);
        $workflow->review($company, $request->user(), $expense, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Staff expense review recorded.');
    }

    public function post(Request $request, CompanyContext $context, StaffExpenseWorkflow $workflow, StaffExpense $expense)
    {
        $company = $context->current($request);
        $this->scope($company, $expense);
        $data = $request->validate(['posting_date' => 'required|date_format:Y-m-d', 'cash_account_id' => 'nullable|integer|min:1',
            'cash_reference' => 'nullable|string|max:240', 'confirmed' => 'accepted'] + AnnualBudgetControl::CONFIRMATION_RULES);
        $workflow->post($company, $request->user(), $expense, $data);

        return back()->with('success', 'Staff expense posted to the ledger.');
    }

    private function scope(Company $company, StaffExpense $expense): void
    {
        abort_unless($expense->company_id === $company->id, 404);
    }
}
