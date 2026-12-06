<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\Employee;
use App\Models\PayrollBankFile;
use App\Models\PayrollBankLayout;
use App\Models\PayrollRun;
use App\Models\PayrollSettlement;
use App\Services\CompanyContext;
use App\Services\PayrollBankFiles;
use App\Services\PayrollSettlements;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

final class PayrollBankFileController extends Controller
{
    private const PATH = '/payroll/bank-files';

    private const DECISION = ['decision' => 'required|in:approve,decline', 'confirmed' => 'accepted',
        'note' => 'nullable|required_if:decision,decline|string|min:8|max:500'];

    public function index(Request $request, CompanyContext $context, PayrollBankFiles $service)
    {
        $company = $context->current($request);
        $user = $request->user();
        $canConfigure = $service->canConfigure($company, $user);
        $canPrepare = $service->canPrepare($company, $user);
        $canManage = $service->canManageBeneficiaries($company, $user);
        $filters = $request->validate(['run' => 'nullable|integer|min:1', 'employee' => 'nullable|integer|min:1']);
        $selected = isset($filters['run']) ? (int) $filters['run'] : null;
        $selectedEmployee = $canManage && isset($filters['employee']) ? (int) $filters['employee'] : null;
        $layouts = PayrollBankLayout::where('company_id', $company->id)->whereNotNull('active_bank_id')->with('bank:id,name')->orderBy('id')->get();
        $files = PayrollBankFile::where('company_id', $company->id)->with(['layout.bank:id,name', 'run:id,period_start'])->latest('id')->paginate(20)->withQueryString();

        return Inertia::render('Payroll/BankFiles', ['files' => $files->through(fn (PayrollBankFile $file) => Arr::only($file->toArray(), ['id', 'reference', 'status', 'amount_minor', 'run', 'layout'])),
            'canConfigure' => $canConfigure, 'canPrepare' => $canPrepare, 'canManage' => $canManage,
            'columns' => PayrollBankFiles::COLUMNS, 'layouts' => $layouts, 'selected' => $selected, 'selectedEmployee' => $selectedEmployee,
            'banks' => $canConfigure ? BankAccount::profilesWithLedger($company->id)
                ->filter(fn ($bank) => $bank->currency === 'NGN' && ! $bank->reconciliationBlocker($bank->shared_ledger))
                ->values()->map(fn ($bank) => $bank->only(['id', 'name'])) : [],
            'people' => $canManage ? Employee::where('company_id', $company->id)->orderBy('employee_no')->limit(500)
                ->when($selectedEmployee, fn ($query) => $query->whereKey($selectedEmployee))
                ->get(['id', 'name', 'employee_no', 'payroll_beneficiary'])->map(fn (Employee $employee) => $employee->only(['id', 'employee_no', 'name']) + ['ending' => $employee->payroll_beneficiary ? substr($employee->payroll_beneficiary['number'], -4) : null]) : [],
            'runs' => $canPrepare ? app(PayrollSettlements::class)->postedRuns($company->id)->where('status', 'posted')->where('net_minor', '>', 0)
                ->when($selected, fn ($query) => $query->whereKey($selected))->latest('period_start')->limit(36)->get(['id', 'period_start', 'net_minor']) : [],
        ]);
    }

    public function configure(Request $request, CompanyContext $context, PayrollBankFiles $service)
    {
        $data = $request->validate(['bank_account_id' => 'required|integer|min:1', 'reference' => 'required|string|min:8|max:150', 'confirmed' => 'accepted',
            'with_header' => 'required|boolean', 'columns' => 'required|array|min:4|max:6', 'columns.*.label' => 'nullable|string|max:80',
            'columns.*.key' => ['required', Rule::in(array_keys(PayrollBankFiles::COLUMNS))]]);
        $service->configure($context->current($request), $request->user(), $data);

        return back()->with('success', 'Bank file layout saved.');
    }

    public function saveBeneficiary(Request $request, CompanyContext $context, PayrollBankFiles $service, Employee $employee)
    {
        $company = $context->current($request);
        abort_unless($employee->company_id === $company->id, 404);
        $input = $request->validate(['beneficiary' => 'required|array:name,number,bank,code,reference',
            'beneficiary.name' => 'required|string|min:2|max:120', 'beneficiary.number' => 'required|string|regex:/^[0-9]{10}$/D',
            'beneficiary.bank' => 'required|string|min:2|max:100', 'beneficiary.code' => 'required|string|regex:/^[0-9]{3,6}$/D',
            'beneficiary.reference' => 'required|string|min:8|max:160', 'confirmed' => 'accepted']);
        $service->saveBeneficiary($company, $request->user(), $employee, $input['beneficiary']);

        return back()->with('success', 'Verified beneficiary saved.');
    }

    public function prepare(Request $request, CompanyContext $context, PayrollBankFiles $service)
    {
        $data = $request->validate(['layout_id' => 'required|integer|min:1', 'run_id' => 'required|integer|min:1', 'reference' => 'required|string|min:8|max:160',
            'idempotency_key' => 'required|uuid', 'confirmed' => 'accepted']);
        $company = $context->current($request);
        $run = PayrollRun::where('company_id', $company->id)->findOrFail($data['run_id']);
        $file = $service->prepare($company, $request->user(), $run, $data['layout_id'], $data['reference']);

        return redirect(self::PATH.'/'.$file->id)->with('success', 'Bank file submitted for independent review.');
    }

    public function show(Request $request, CompanyContext $context, PayrollBankFiles $service, PayrollBankFile $file)
    {
        $company = $context->current($request);
        abort_unless($file->company_id === $company->id, 404);
        $actor = $request->user();
        $reviewer = $service->canReview($company, $actor);
        $preparer = $service->canPrepare($company, $actor);
        $canReview = $file->status === 'pending' && $reviewer && $file->prepared_by && $file->prepared_by !== $actor->id;
        $file->load(['run:id,period_start', 'layout.bank:id,name']);
        $rows = array_map(fn ($row) => ['employee_no' => $row['employee_no'], 'amount_minor' => $row['net_minor'],
            'ending' => substr($row['beneficiary']['number'], -4), 'name' => $row['beneficiary']['name'], 'bank' => $row['beneficiary']['bank'],
            'code' => $row['beneficiary']['code'], 'review_number' => $canReview ? $row['beneficiary']['number'] : null,
            'verification' => $canReview ? $row['beneficiary']['reference'] : null], $file->snapshot['rows']);

        return Inertia::render('Payroll/BankFile', ['file' => Arr::only($file->toArray(), ['id', 'reference', 'status', 'amount_minor',
            'sha256', 'downloaded_at', 'void_evidence', 'review_note', 'run', 'layout']), 'rows' => $rows, 'canReview' => $canReview,
            'canVoid' => $file->status === 'approved' && $preparer,
            'canReviewVoid' => $reviewer && $file->status === 'void_pending' && $file->void_requested_by !== $actor->id,
            'canDownload' => $file->status === 'approved' && ($preparer || $reviewer), 'canRecordResult' => $file->status === 'approved' && $file->downloaded_at && $preparer,
            'csrfToken' => $request->session()->token(),
            'paymentId' => PayrollSettlement::where('company_id', $company->id)->where('bank_file_id', $file->id)
                ->where('kind', 'payment')->where('status', 'posted')->value('id')]);
    }

    public function decide(Request $request, CompanyContext $context, PayrollBankFiles $service, PayrollBankFile $file)
    {
        $company = $context->current($request);
        abort_unless($file->company_id === $company->id, 404);
        $data = $request->validate(self::DECISION);
        $service->decide($company, $request->user(), $file, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Bank file decision recorded.');
    }

    public function download(Request $request, CompanyContext $context, PayrollBankFiles $service, PayrollBankFile $file)
    {
        $company = $context->current($request);
        abort_unless($file->company_id === $company->id, 404);
        $bytes = $service->download($company, $request->user(), $file);

        return response($bytes, 200, ['Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="payroll-bank-file-'.$file->id.'.csv"', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff']);
    }

    public function requestVoid(Request $request, CompanyContext $context, PayrollBankFiles $service, PayrollBankFile $file)
    {
        $company = $context->current($request);
        abort_unless($file->company_id === $company->id, 404);
        $data = $request->validate(['evidence' => 'required|string|min:8|max:500', 'confirmed' => 'accepted']);
        $service->requestVoid($company, $request->user(), $file, $data['evidence']);

        return back()->with('success', 'Voiding submitted for independent review.');
    }

    public function decideVoid(Request $request, CompanyContext $context, PayrollBankFiles $service, PayrollBankFile $file)
    {
        $company = $context->current($request);
        abort_unless($file->company_id === $company->id, 404);
        $data = $request->validate(self::DECISION);
        $service->decideVoid($company, $request->user(), $file, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Void decision recorded.');
    }
}
