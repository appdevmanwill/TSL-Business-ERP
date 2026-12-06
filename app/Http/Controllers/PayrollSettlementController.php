<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\PayrollBankFile;
use App\Models\PayrollSettlement;
use App\Models\User;
use App\Services\CompanyContext;
use App\Services\Money;
use App\Services\PayrollBankFiles;
use App\Services\PayrollSettlements;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

final class PayrollSettlementController extends Controller
{
    private const EVIDENCE = ['settled_on' => 'required|date_format:Y-m-d|after_or_equal:1000-01-01',
        'bank_reference' => 'required|string|min:3|max:160', 'evidence_reference' => 'required|string|min:6|max:200',
        'statement_id' => 'nullable|integer|min:1', 'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid'];

    public function index(Request $request, CompanyContext $context, PayrollSettlements $service)
    {
        $company = $context->current($request);
        $actor = $request->user();
        $data = $request->validate(['month' => 'nullable|date_format:Y-m', 'run' => 'nullable|integer|min:1', 'file' => 'nullable|integer|min:1']);
        $canPrepare = $service->canPrepare($company, $actor);
        abort_if(isset($data['file']) && (! $canPrepare || ! $actor->hasPermission($company->id, 'payroll.bank')), 403);
        $file = $canPrepare && isset($data['file']) ? PayrollBankFile::where('company_id', $company->id)->where('status', 'approved')
            ->whereNotNull('downloaded_at')->with('layout:id,bank_account_id')->findOrFail($data['file']) : null;
        $runs = collect();
        if ($canPrepare) {
            $runs = $service->postedRuns($company->id)->where('status', 'posted')->orderByDesc('period_start')
                ->when(isset($data['month']), fn ($query) => $query->where('period_start', $data['month'].'-01'))
                ->when($file || isset($data['run']), fn ($query) => $query->whereKey($file?->payroll_run_id ?? $data['run']))
                ->limit(120)->get(['id', 'period_start', 'posting_on', 'summary']);
            $balances = $service->balances($company->id, $runs);
            $runs = $runs->map(fn ($run) => $run->only(['id', 'period_start', 'posting_on']) + ['balances' => $balances[$run->id]]);
        }
        $banks = $canPrepare ? BankAccount::profilesWithLedger($company->id)
            ->filter(fn (BankAccount $item) => $item->currency === 'NGN' && ! $item->reconciliationBlocker($item->shared_ledger))->values() : collect();
        $history = PayrollSettlement::where('company_id', $company->id)->with('bank:id,name')->latest('settled_on')->latest('id')->paginate(25)->withQueryString();

        return Inertia::render('Payroll/Settlements', ['reconciliation' => $service->reconciliation($company->id),
            'history' => $history->through(fn (PayrollSettlement $item) => Arr::only($item->toArray(), ['id', 'settled_on', 'kind', 'status', 'liability', 'amount_minor', 'bank'])),
            'liabilities' => PayrollSettlements::LIABILITIES, 'runs' => $runs, 'canPrepare' => $canPrepare,
            'today' => $company->localNow()->toDateString(), 'month' => $data['month'] ?? '', 'selected' => $file?->payroll_run_id ?? $data['run'] ?? null,
            'bankFile' => $file ? ['id' => $file->id, 'bank_id' => $file->layout->bank_account_id, 'amount' => Money::toDecimal($file->amount_minor)] : null,
            'banks' => $banks->map(fn ($bank) => $bank->only(['id', 'name'])),
            'statements' => $this->statements($company, $actor, $banks, false)]);
    }

    public function show(Request $request, CompanyContext $context, PayrollSettlements $service, PayrollSettlement $settlement)
    {
        $company = $context->current($request);
        abort_unless($settlement->company_id === $company->id, 404);
        $actor = $request->user();
        $canViewBank = $actor->hasPermission($company->id, 'payroll.bank');
        $canReview = $settlement->status === 'pending' && $settlement->prepared_by !== $actor->id && $service->canReview($company, $actor);
        $payment = $settlement->kind === 'payment' && $settlement->status === 'posted';
        $remaining = $payment ? $service->returnBalances($settlement) : [];
        $totalRemaining = array_sum($remaining);
        $canReturn = $payment && $totalRemaining > 0 && $service->canPrepare($company, $actor)
            && (! $settlement->bank_file_id || $canViewBank || $totalRemaining === $settlement->amount_minor)
            && ! $settlement->returns()->where('company_id', $company->id)->where('status', 'pending')->exists();
        $original = $settlement->returned_settlement_id ? PayrollSettlement::where('company_id', $company->id)
            ->where('kind', 'payment')->findOrFail($settlement->returned_settlement_id) : null;
        $bankRows = [];
        if ($settlement->bank_file_id && $canViewBank && ($payment || $original)) {
            $bankRows = app(PayrollBankFiles::class)->returnableBeneficiaries($company, $original ?? $settlement);
        }
        $recorded = $original && $bankRows ? $settlement->beneficiaryReturns()->get()->map(fn ($line) => [
            'id' => $line->payroll_line_id, 'employee_no' => $bankRows[$line->payroll_line_id]['employee_no'],
            'ending' => $bankRows[$line->payroll_line_id]['ending'], 'amount_minor' => $line->amount_minor,
        ]) : [];
        $settlement->load('bank:id,name');
        $amounts = $settlement->lines()->with('run:id,period_start')->get()->map(fn ($line) => $line->toArray()
            + ['returnable_minor' => $remaining[$line->payroll_run_id] ?? 0]);
        $returns = $payment ? $settlement->returns()->where('company_id', $company->id)->latest('id')->paginate(15,
            ['id', 'settled_on', 'amount_minor', 'status'])->withQueryString()->through(fn (PayrollSettlement $item) => [
                'id' => $item->id, 'settled_on' => $item->settled_on->toDateString(), 'amount_minor' => $item->amount_minor, 'status' => $item->status,
            ]) : null;

        return Inertia::render('Payroll/Settlement', ['settlement' => Arr::only($settlement->toArray(), ['id', 'liability', 'kind', 'status',
            'settled_on', 'amount_minor', 'bank', 'bank_reference', 'evidence_reference', 'recipient', 'statement_id',
            'returned_settlement_id', 'journal_entry_id', 'review_note', 'bank_file_id']),
            'lines' => $amounts, 'label' => PayrollSettlements::LIABILITIES[$settlement->liability],
            'canViewBankFile' => $canViewBank, 'remainingReturnMinor' => $totalRemaining, 'returns' => $returns,
            'returnableBeneficiaries' => $canReturn && $bankRows ? array_values(array_filter($bankRows, fn ($row) => $row['remaining_minor'] > 0)) : [],
            'beneficiaryReturns' => $recorded,
            'canReview' => $canReview, 'canApprove' => (! $settlement->statement_id || $actor->hasPermission($company->id, 'banking.reconcile'))
                && (! $original?->bank_file_id || $canViewBank || $settlement->amount_minor === $original->amount_minor),
            'canReturn' => $canReturn, 'statements' => $canReturn ? $this->statements($company, $actor, collect([$settlement->bank]), true) : [],
            'today' => $company->localNow()->toDateString()]);
    }

    public function store(Request $request, CompanyContext $context, PayrollSettlements $service)
    {
        $data = $request->validate(self::EVIDENCE + ['bank_file_id' => 'nullable|integer|min:1', 'bank_account_id' => 'required|integer|min:1', 'recipient' => 'required|string|min:3|max:140',
            'liability' => ['required', Rule::in(array_keys(PayrollSettlements::LIABILITIES))], 'allocations' => 'required|array|min:1|max:50',
            'allocations.*.payroll_run_id' => 'required|integer|min:1|distinct', 'allocations.*.amount' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D']]);
        $settlement = $service->prepare($context->current($request), $request->user(), $data);

        return redirect('/payroll/settlements/'.$settlement->id)->with('success', 'Bank settlement submitted for independent review.');
    }

    public function recordReturn(Request $request, CompanyContext $context, PayrollSettlements $service, PayrollSettlement $settlement)
    {
        $company = $context->current($request);
        abort_unless($settlement->company_id === $company->id, 404);
        $amount = ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'];
        $data = $request->validate(self::EVIDENCE + [
            'return_mode' => 'sometimes|required|in:remaining,partial',
            'allocations' => 'prohibited_unless:return_mode,partial|array|min:1|max:50',
            'allocations.*' => 'required|array:payroll_run_id,amount',
            'allocations.*.payroll_run_id' => 'required|integer|min:1|distinct', 'allocations.*.amount' => $amount,
            'beneficiary_allocations' => 'prohibited_unless:return_mode,partial|array|min:1|max:1000',
            'beneficiary_allocations.*' => 'required|array:payroll_line_id,amount',
            'beneficiary_allocations.*.payroll_line_id' => 'required|integer|min:1|distinct', 'beneficiary_allocations.*.amount' => $amount,
        ]);
        $correction = $service->prepare($company, $request->user(), $data, $settlement);

        return redirect('/payroll/settlements/'.$correction->id)->with('success', 'Bank return submitted for independent review.');
    }

    public function decide(Request $request, CompanyContext $context, PayrollSettlements $service, PayrollSettlement $settlement)
    {
        $company = $context->current($request);
        abort_unless($settlement->company_id === $company->id, 404);
        $data = $request->validate(['decision' => 'required|in:approve,decline', 'confirmed' => 'accepted',
            'note' => 'nullable|required_if:decision,decline|string|min:8|max:500']);
        $service->decide($company, $request->user(), $settlement, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Settlement decision recorded.');
    }

    private function statements(Company $company, User $actor, Collection $banks, bool $returns): iterable
    {
        if ($banks->isEmpty() || ! $actor->hasPermission($company->id, 'banking.view')) {
            return [];
        }

        return BankTransaction::whereIn('bank_account_id', $banks->pluck('id'))->where('status', 'unmatched')->whereNull('matched_id')
            ->where('amount_minor', $returns ? '>' : '<', 0)->where('currency', 'NGN')
            ->whereNotIn('id', PayrollSettlement::where('company_id', $company->id)->whereNotNull('claimed_statement_id')->select('claimed_statement_id'))
            ->latest('transaction_date')->latest('id')->limit(100)->get(['id', 'bank_account_id', 'transaction_date', 'reference', 'amount_minor']);
    }
}
