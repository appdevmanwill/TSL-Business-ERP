<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Employee;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Services\AuditService;
use App\Services\CompanyContext;
use App\Services\FinanceReviewSettings;
use App\Services\PayrollCalculation;
use App\Services\PayrollRegister;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class PayrollController extends Controller
{
    private const AMOUNT = 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D';

    private const DATE = 'date_format:Y-m-d|after_or_equal:1000-01-01|before_or_equal:9998-12-31';

    private const REVIEW = ['decision' => 'required|in:approve,decline', 'confirmed' => 'accepted', 'note' => 'nullable|required_if:decision,decline|string|min:8|max:500'];

    private const SLIP_STATES = ['posted', 'reversal_pending', 'reversed'];

    public function index(Request $request, CompanyContext $context, PayrollRegister $payroll)
    {
        $company = $context->current($request);
        $actor = $request->user();
        $today = $company->localNow();
        $controls = $payroll->controls($company->id);
        $people = Employee::where('company_id', $company->id);
        $canPrepare = $payroll->canPrepare($company, $actor);

        return Inertia::render('Payroll/Index', [
            'today' => $today->toDateString(), 'month' => $today->format('Y-m'),
            'controls' => (bool) $controls, 'canPrepare' => $canPrepare,
            'canConfigure' => ! $controls && $company->base_currency === 'NGN' && app(FinanceReviewSettings::class)->canManage($company, $actor),
            'canManage' => $payroll->canManageEmployees($company, $actor),
            'activeEmployees' => $canPrepare ? (clone $people)->where('active', true)->orderBy('employee_no')
                ->get(['id', 'employee_no', 'name', ...PayrollCalculation::STRUCTURE]) : [],
            'runs' => PayrollRun::where('company_id', $company->id)->latest('period_start')->latest('id')->paginate(20)
                ->through(fn (PayrollRun $run) => $run->only(['id', 'period_start', 'period_end', 'status', 'gross_minor', 'net_minor', 'reference'])),
        ]);
    }

    public function employees(Request $request, CompanyContext $context, PayrollRegister $payroll)
    {
        $company = $context->current($request);
        $canManage = $payroll->canManageEmployees($company, $request->user());
        $people = Employee::where('company_id', $company->id)->orderBy('employee_no')->orderBy('id')->paginate(25);
        $members = $canManage ? $company->users()->wherePivot('status', 'active')->where('users.status', 'active')
            ->orderBy('name')->get(['users.id', 'users.name'])->map(fn ($user) => $user->only(['id', 'name'])) : [];

        return Inertia::render('Payroll/Employees', ['people' => $people, 'canManage' => $canManage, 'members' => $members]);
    }

    public function saveEmployee(Request $request, CompanyContext $context, PayrollRegister $payroll, ?Employee $employee = null)
    {
        $company = $context->current($request);
        abort_if($employee && $employee->company_id !== $company->id, 404);
        $input = $request->validate(['employee_no' => 'required|regex:/^[A-Za-z0-9._-]{1,40}$/D', 'name' => 'required|string|max:140',
            'email' => 'nullable|email|max:200', 'active' => 'required|boolean', 'user_id' => 'nullable|integer|min:1']
            + array_fill_keys(PayrollCalculation::STRUCTURE, ['required', self::AMOUNT]));
        $payroll->saveEmployee($company, $request->user(), $input, $employee);

        return back()->with('success', 'Employee record saved.');
    }

    public function configure(Request $request, CompanyContext $context, PayrollRegister $payroll)
    {
        $input = $request->validate(['prefix' => 'required|regex:/^[A-Za-z0-9]{2,12}$/D', 'reference' => 'required|string|min:8|max:160', 'confirmed' => 'accepted']);
        $payroll->configure($context->current($request), $request->user(), strtoupper($input['prefix']), $input['reference']);

        return back()->with('success', 'Dedicated payroll accounts configured.');
    }

    public function submit(Request $request, CompanyContext $context, PayrollRegister $payroll)
    {
        $values = ['gross', ...PayrollCalculation::DEDUCTIONS, ...PayrollCalculation::CONTRIBUTIONS,
            'extra_earnings', 'annual_chargeable', 'outside_paye', 'pension_basis', 'nhf_basis', 'nsitf_basis', 'itf_basis'];
        $data = $request->validate(['month' => 'required|date_format:Y-m', 'posting_on' => 'required|'.self::DATE, 'reference' => 'required|string|min:8|max:160',
            'rates' => 'nullable|array:nhf,nsitf,itf', 'rates.*' => 'integer|min:0|max:10000', 'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid',
            'lines' => 'required|array|min:1|max:250', 'lines.*.employee_id' => 'required|integer|min:1|distinct',
            'lines.*.method' => 'required|in:recorded,calculated'] + array_fill_keys(array_map(fn ($field) => 'lines.*.'.$field, $values), ['nullable', self::AMOUNT]));
        $run = $payroll->prepare($context->current($request), $request->user(), $data);

        return redirect('/payroll/runs/'.$run->id)->with('success', 'Payroll submitted for independent review.');
    }

    public function show(Request $request, CompanyContext $context, PayrollRegister $payroll, PayrollRun $run)
    {
        $company = $context->current($request);
        abort_unless($run->company_id === $company->id, 404);
        $actor = $request->user();
        $controls = $payroll->controls($company->id);
        $canPost = $payroll->canPost($company, $actor);
        $staff = $run->lines()->leftJoin('employees as employee', 'employee.id', '=', 'payroll_lines.employee_id')->orderBy('payroll_lines.id')
            ->paginate(20, ['payroll_lines.*', 'employee.name as current_name', 'employee.employee_no as current_number']);

        return Inertia::render('Payroll/Show', ['run' => $run, 'lines' => $staff, 'today' => $company->localNow()->toDateString(),
            'accounts' => $controls && $run->payroll_control_id ? Account::where('company_id', $company->id)
                ->whereIn('id', array_values(array_filter((array) $controls, fn ($name) => str_ends_with($name, '_account_id'), ARRAY_FILTER_USE_KEY)))
                ->orderBy('code')->get(['code', 'name']) : [],
            'canReview' => $canPost && $run->status === 'pending' && $run->prepared_by && $run->prepared_by !== $actor->id,
            'canRequestReversal' => $run->payroll_control_id && $run->status === 'posted' && $payroll->canPrepare($company, $actor),
            'canReviewReversal' => $canPost && $run->status === 'reversal_pending' && $run->reversal_requested_by !== $actor->id]);
    }

    public function decide(Request $request, CompanyContext $context, PayrollRegister $payroll, PayrollRun $run)
    {
        $company = $context->current($request);
        abort_unless($run->company_id === $company->id && $run->payroll_control_id, 404);
        $data = $request->validate(self::REVIEW);
        $payroll->decide($company, $run, $request->user(), $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Payroll review recorded.');
    }

    public function requestReversal(Request $request, CompanyContext $context, PayrollRegister $payroll, PayrollRun $run)
    {
        $company = $context->current($request);
        abort_unless($run->company_id === $company->id && $run->payroll_control_id, 404);
        $data = $request->validate(['date' => 'required|'.self::DATE, 'reason' => 'required|string|min:8|max:500', 'confirmed' => 'accepted']);
        $payroll->requestReversal($company, $run, $request->user(), $data['date'], $data['reason']);

        return back()->with('success', 'Payroll reversal submitted for review.');
    }

    public function decideReversal(Request $request, CompanyContext $context, PayrollRegister $payroll, PayrollRun $run)
    {
        $company = $context->current($request);
        abort_unless($run->company_id === $company->id && $run->payroll_control_id, 404);
        $data = $request->validate(self::REVIEW);
        $payroll->decideReversal($company, $run, $request->user(), $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Payroll reversal review recorded.');
    }

    public function payslips(Request $request, CompanyContext $context)
    {
        $company = $context->current($request);
        $slips = PayrollLine::where('employee_user_id', $request->user()->id)
            ->whereHas('run', fn ($run) => $run->where('company_id', $company->id)->whereNotNull('payroll_control_id')->whereIn('status', self::SLIP_STATES))
            ->with('run:id,period_start,period_end,status')->latest('payroll_run_id')->paginate(20, ['id', 'payroll_run_id', 'net_minor']);

        return Inertia::render('Payroll/Payslips', ['slips' => $slips]);
    }

    public function payslip(Request $request, CompanyContext $context, AuditService $audit, PayrollLine $line)
    {
        $company = $context->current($request);
        $user = $request->user();
        $run = $line->run;
        abort_unless($run && $run->company_id === $company->id && $run->payroll_control_id && in_array($run->status, self::SLIP_STATES, true)
            && ($line->employee_user_id === $user->id || $user->hasPermission($company->id, 'payroll.view')), 404);
        $response = Pdf::loadView('payroll.payslip', ['company' => $company, 'run' => $run, 'line' => $line])
            ->setPaper('a4')->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false])
            ->download('payslip-'.substr($run->period_start, 0, 7).'-'.$line->id.'.pdf');
        $audit->record('payroll.payslip_downloaded', $line, companyId: $company->id, userId: $user->id);

        return $response;
    }
}
