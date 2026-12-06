<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Company;
use App\Models\CostCode;
use App\Models\LabourAllocation;
use App\Models\Project;
use App\Models\Timesheet;
use App\Models\User;
use App\Services\AnnualFinancialBudget;
use App\Services\CompanyContext;
use App\Services\LabourAllocations;
use App\Services\TimesheetWorkflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class TimesheetController extends Controller
{
    private const DATE = 'date_format:Y-m-d|after_or_equal:1000-01-01';

    private const DECISION = ['decision' => 'required|in:approve,decline', 'confirmed' => 'accepted', 'note' => 'nullable|required_if:decision,decline|string|min:8|max:500'];

    public function index(Request $request, CompanyContext $context, LabourAllocations $labour)
    {
        $company = $context->current($request);
        $actor = $request->user();
        $canReview = $actor->hasPermission($company->id, 'timesheets.review');
        $canRecord = $actor->hasPermission($company->id, 'timesheets.record');
        $scope = $canReview && $request->query('scope') === 'team' ? 'team' : 'mine';
        $sheets = Timesheet::where('company_id', $company->id)->when($scope === 'mine', fn ($q) => $q->where('user_id', $actor->id))
            ->with(['worker:id,name', 'lines.project:id,code,name', 'lines.costCode:id,code,name'])->latest('worked_on')->latest('id')->paginate(15)->withQueryString();

        return Inertia::render('Timesheets/Index', ['sheets' => $sheets, 'actorId' => $actor->id, 'canRecord' => $canRecord, 'canReview' => $canReview,
            'scope' => $scope, 'today' => $company->localNow()->toDateString(), 'canFinance' => $labour->canPrepare($company, $actor) || $labour->canPost($company, $actor),
            'projects' => $canRecord ? Project::where('company_id', $company->id)->where('status', 'active')->orderBy('code')->get(['id', 'code', 'name']) : [],
            'costCodes' => $canRecord ? CostCode::where('company_id', $company->id)->where('active', true)->orderBy('code')->get(['id', 'code', 'name']) : []]);
    }

    public function submit(Request $request, CompanyContext $context, TimesheetWorkflow $workflow)
    {
        $data = $request->validate(['worked_on' => 'required|'.self::DATE, 'lines' => 'required|array|min:1|max:40',
            'lines.*.project_id' => 'nullable|integer|min:1', 'lines.*.cost_code_id' => 'nullable|integer|min:1',
            'lines.*.activity' => 'required|string|max:240', 'lines.*.minutes' => 'required|integer|min:1|max:1440',
            'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid']);
        $workflow->submit($context->current($request), $request->user(), $data);

        return back()->with('success', 'Timesheet submitted for review.');
    }

    public function review(Request $request, CompanyContext $context, Timesheet $timesheet, TimesheetWorkflow $workflow)
    {
        $company = $context->current($request);
        abort_unless($timesheet->company_id === $company->id, 404);
        $data = $request->validate(self::DECISION);
        $workflow->review($company, $request->user(), $timesheet, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Timesheet review recorded.');
    }

    public function allocations(Request $request, CompanyContext $context, LabourAllocations $labour)
    {
        $company = $context->current($request);
        $actor = $request->user();
        $canPrepare = $labour->canPrepare($company, $actor);
        $canPost = $labour->canPost($company, $actor);
        abort_unless($canPrepare || $canPost, 403);
        $data = $request->validate(['starts_on' => 'nullable|'.self::DATE, 'ends_on' => 'nullable|'.self::DATE.'|after_or_equal:starts_on']);
        $today = $company->localNow();
        $start = $data['starts_on'] ?? $today->copy()->startOfMonth()->toDateString();
        $end = $data['ends_on'] ?? $today->toDateString();
        $workers = $canPrepare ? $labour->workers($company, $start, $end)->join('users as worker', 'worker.id', '=', 'sheet.user_id')
            ->groupBy('worker.id', 'worker.name')->orderBy('worker.name')
            ->selectRaw('worker.id, worker.name, SUM(time.minutes) as minutes, SUM(CASE WHEN time.labour_allocation_id IS NULL THEN 0 ELSE 1 END) as allocated')->get() : [];
        $payrollView = $actor->hasPermission($company->id, 'payroll.view');
        $sources = $canPrepare ? $labour->sources($company, $payrollView)->where(function ($query) use ($start, $end, $payrollView) {
            $query->where('journal.entry_date', '>=', $end);
            if ($payrollView) {
                $query->orWhereExists(fn ($run) => $run->selectRaw('1')->from('payroll_runs as period_run')
                    ->whereColumn('period_run.journal_entry_id', 'journal.id')->where('period_run.period_start', $start)->where('period_run.period_end', $end));
            }
        })
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('labour_allocations as used')->whereColumn('used.claimed_line_id', 'line.id'))
            ->orderByDesc('journal.entry_date')->orderByDesc('line.id')->limit(100)->get(['line.id', 'journal.entry_no', 'journal.entry_date', 'account.code', 'account.name', 'line.debit_minor']) : [];
        $records = LabourAllocation::where('company_id', $company->id)
            ->when(! $payrollView, fn ($query) => $query->whereNotIn('source_line_id', LabourAllocations::nativeSourceLines($company->id)))
            ->latest('id')->paginate(10)->withQueryString()
            ->through(fn (LabourAllocation $batch) => $this->viewAllocation($company, $actor, $batch, $canPrepare, $canPost));

        return Inertia::render('Timesheets/Allocations', ['allocations' => $records, 'workers' => $workers, 'sources' => $sources,
            'accounts' => $canPrepare ? Account::where('company_id', $company->id)->where('active', true)->whereIn('type', AnnualFinancialBudget::EXPENSES)
                ->orderBy('code')->get(['id', 'code', 'name']) : [],
            'startsOn' => $start, 'endsOn' => $end, 'today' => $today->toDateString(), 'currency' => $company->base_currency, 'canPrepare' => $canPrepare]);
    }

    public function prepareAllocation(Request $request, CompanyContext $context, LabourAllocations $labour)
    {
        $data = $request->validate(['source_line_id' => 'required|integer|min:1', 'expense_account_id' => 'required|integer|min:1',
            'starts_on' => 'required|'.self::DATE, 'ends_on' => 'required|'.self::DATE.'|after_or_equal:starts_on',
            'posting_on' => 'required|'.self::DATE.'|after_or_equal:ends_on', 'reference' => 'required|string|min:3|max:160',
            'workers' => 'required|array|min:1|max:300', 'workers.*.user_id' => 'required|integer|min:1|distinct',
            'workers.*.cost' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'], 'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid']);
        $labour->prepare($context->current($request), $request->user(), $data);

        return back()->with('success', 'Labour allocation submitted for review.');
    }

    public function reviewAllocation(Request $request, CompanyContext $context, LabourAllocation $allocation, LabourAllocations $labour)
    {
        $company = $context->current($request);
        abort_unless($allocation->company_id === $company->id, 404);
        $data = $request->validate(self::DECISION);
        $labour->review($company, $request->user(), $allocation, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Labour allocation review recorded.');
    }

    public function requestReversal(Request $request, CompanyContext $context, LabourAllocation $allocation, LabourAllocations $labour)
    {
        $company = $context->current($request);
        abort_unless($allocation->company_id === $company->id, 404);
        $data = $request->validate(['date' => 'required|'.self::DATE, 'reason' => 'required|string|min:8|max:500', 'confirmed' => 'accepted']);
        $labour->requestReversal($company, $request->user(), $allocation, $data['date'], $data['reason']);

        return back()->with('success', 'Labour allocation reversal requested.');
    }

    public function reviewReversal(Request $request, CompanyContext $context, LabourAllocation $allocation, LabourAllocations $labour)
    {
        $company = $context->current($request);
        abort_unless($allocation->company_id === $company->id, 404);
        $data = $request->validate(self::DECISION);
        $labour->reviewReversal($company, $request->user(), $allocation, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Labour allocation reversal review recorded.');
    }

    private function viewAllocation(Company $company, User $actor, LabourAllocation $batch, bool $canPrepare, bool $canPost): array
    {
        $plan = $batch->worker_plan;
        $projectNames = Project::where('company_id', $company->id)->whereIn('id', array_column($plan['projects'], 'project_id'))->pluck('name', 'id');
        $codeNames = CostCode::where('company_id', $company->id)->whereIn('id', array_column($plan['projects'], 'cost_code_id'))->pluck('code', 'id');
        $people = User::whereIn('id', array_column($plan['workers'], 'user_id'))->pluck('name', 'id');
        $entryNo = DB::table('journal_lines as line')->join('journal_entries as journal', 'journal.id', '=', 'line.journal_entry_id')
            ->where('journal.company_id', $company->id)->where('line.id', $batch->source_line_id)->value('journal.entry_no');

        return $batch->toArray() + ['sourceEntry' => $entryNo, 'canReview' => $canPost && $batch->status === 'pending' && $batch->prepared_by !== $actor->id,
            'canRequestReversal' => $canPrepare && $batch->status === 'posted' && ! $batch->reversal_requested_by,
            'canReviewReversal' => $canPost && $batch->status === 'posted' && $batch->reversal_requested_by && $batch->reversal_requested_by !== $actor->id,
            'projects' => array_map(fn ($row) => $row + ['project' => $projectNames[$row['project_id']] ?? null, 'cost_code' => $codeNames[$row['cost_code_id']] ?? null], $plan['projects']),
            'workers' => array_map(fn ($row) => $row + ['name' => $people[$row['user_id']] ?? 'Former staff member'], $plan['workers'])];
    }
}
