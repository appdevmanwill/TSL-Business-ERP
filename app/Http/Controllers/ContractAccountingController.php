<?php

namespace App\Http\Controllers;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\ContractAmendment;
use App\Models\ContractMovement;
use App\Models\Project;
use App\Models\ServiceContract;
use App\Services\CompanyContext;
use App\Services\ContractAccounting;
use App\Services\ContractAdvances;
use App\Services\ContractAmendments;
use App\Services\FinanceReviewSettings;
use App\Services\FinancialDimensions;
use App\Services\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class ContractAccountingController extends Controller
{
    private const DATE = 'required|date_format:Y-m-d|after_or_equal:1000-01-01';

    private const DECISION = ['decision' => 'required|in:approve,decline', 'confirmed' => 'accepted', 'note' => 'nullable|required_if:decision,decline|string|min:8|max:500'];

    public function index(Request $request, CompanyContext $context, ContractAccounting $accounting)
    {
        $company = $context->current($request);
        $actor = $request->user();
        $policy = $accounting->policy($company->id);
        $canPrepare = $policy && $accounting->canPrepare($company, $actor);
        $contracts = ServiceContract::where('company_id', $company->id);
        $position = null;
        if ($policy) {
            $subledger = (clone $contracts)->where('status', 'active')->selectRaw('COALESCE(SUM(CASE WHEN earned_minor > billed_minor + advance_minor THEN earned_minor - billed_minor - advance_minor ELSE 0 END), 0) AS assets,
                COALESCE(SUM(CASE WHEN billed_minor + advance_minor > earned_minor THEN billed_minor + advance_minor - earned_minor ELSE 0 END), 0) AS liabilities')->first();
            $ledger = DB::table('journal_lines as lines')->join('journal_entries as j', 'j.id', '=', 'lines.journal_entry_id')
                ->where('j.company_id', $company->id)->where('j.status', 'posted')->whereIn('lines.account_id', [$policy->asset_account_id, $policy->liability_account_id])
                ->selectRaw('lines.account_id, SUM(lines.debit_minor - lines.credit_minor) as net')->groupBy('lines.account_id')->pluck('net', 'lines.account_id');
            $position = ['asset' => SupportedMinor::amount($subledger->assets), 'liability' => SupportedMinor::amount($subledger->liabilities),
                'asset_ledger' => SupportedMinor::amount($ledger[$policy->asset_account_id] ?? 0),
                'liability_ledger' => -SupportedMinor::amount($ledger[$policy->liability_account_id] ?? 0)];
        }
        $projects = $canPrepare ? Project::where('company_id', $company->id)->where('status', 'active')->where('currency', $company->base_currency)
            ->whereNotNull('contact_id')->whereNotIn('id', (clone $contracts)->whereNotNull('claimed_project_id')->select('claimed_project_id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('business_documents as bill')->whereColumn('bill.project_id', 'projects.id')
                ->whereIn('bill.type', ['invoice', 'sales_credit'])->whereIn('bill.status', ['posted', 'paid']))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('quick_transactions as direct')->whereColumn('direct.project_id', 'projects.id')
                ->where('direct.type', 'income')->whereIn('direct.status', ['posted', 'reversed']))->orderBy('code')->get(['id', 'code', 'name']) : [];

        return Inertia::render('Contracts/Index', ['contracts' => $contracts->with(['project:id,code,name', 'customer:id,name'])->latest('id')->paginate(20),
            'configured' => (bool) $policy, 'position' => $position, 'canConfigure' => ! $policy && app(FinanceReviewSettings::class)->canManage($company, $actor),
            'canPrepare' => $canPrepare, 'today' => $company->localNow()->toDateString(), 'currency' => $company->base_currency, 'projects' => $projects,
            'dimensions' => $canPrepare ? app(FinancialDimensions::class)->options($company->id) : null,
            'accounts' => $canPrepare ? Account::where('company_id', $company->id)->where('type', 'income')->where('active', true)->orderBy('code')->get(['id', 'code', 'name']) : []]);
    }

    public function show(Request $request, CompanyContext $context, ServiceContract $contract, ContractAccounting $accounting)
    {
        $company = $context->current($request);
        abort_unless($contract->company_id === $company->id, 404);
        $actor = $request->user();
        $data = $request->validate(['as_of' => 'nullable|date_format:Y-m-d']);
        $today = $company->localNow()->toDateString();
        $date = $data['as_of'] ?? $today;
        $posted = $contract->movements()->where('status', 'posted')->where('posting_on', '<=', $date)
            ->selectRaw("COALESCE(SUM(CASE WHEN kind = 'recognition' THEN amount_minor ELSE 0 END), 0) AS earned,
                COALESCE(SUM(CASE WHEN kind IN ('invoice', 'credit') THEN amount_minor ELSE 0 END), 0) AS billed,
                COALESCE(SUM(CASE WHEN kind = 'advance' THEN amount_minor ELSE 0 END), 0) AS advance,
                COALESCE(SUM(asset_delta_minor), 0) AS asset, COALESCE(SUM(liability_delta_minor), 0) AS liability")->toBase()->first();
        $position = array_map(SupportedMinor::amount(...), (array) $posted);
        $canReview = $accounting->canReview($company, $actor);
        $pendingAmendment = ContractAmendment::where('company_id', $company->id)->where('pending_contract_id', $contract->id)->exists();
        $pendingPerformance = $contract->movements()->where('status', 'pending')->exists();
        $amendments = ContractAmendment::where('company_id', $company->id)->where('service_contract_id', $contract->id)
            ->with('lines')->latest('id')->paginate(8, pageName: 'amendment_page')->withQueryString()
            ->through(fn (ContractAmendment $row) => $row->toArray() + [
                'canReview' => $canReview && $row->status === 'pending' && $row->prepared_by && $row->prepared_by !== $actor->id,
            ]);
        $canPrepareChanges = $contract->status === 'active' && $accounting->canPrepare($company, $actor) && ! $pendingPerformance && ! $pendingAmendment;

        return Inertia::render('Contracts/Show', ['contract' => $contract->load(['project:id,name,code', 'customer:id,name', 'obligations']),
            'dimensions' => app(FinancialDimensions::class)->labels($contract),
            'movements' => $contract->movements()->latest('posting_on')->latest('id')->paginate(15)->withQueryString()
                ->through(fn (ContractMovement $row) => $row->toArray() + ['canReview' => $canReview && $row->kind === 'recognition' && $row->status === 'pending' && $row->prepared_by && $row->prepared_by !== $actor->id]),
            'position' => $position, 'today' => $today, 'currency' => $company->base_currency, 'asOf' => $date,
            'canReviewContract' => $canReview && $contract->status === 'pending' && $contract->prepared_by && $contract->prepared_by !== $actor->id,
            'canRecognize' => $canPrepareChanges, 'canAmend' => $canPrepareChanges, 'amendments' => $amendments,
            'amendmentKinds' => ContractAmendments::KINDS,
            'canViewAdvances' => $actor->hasPermission($company->id, 'payments.view') || app(ContractAdvances::class)->canReview($company, $actor),
            'canCreateInvoice' => $contract->status === 'active' && $actor->hasPermission($company->id, 'documents.create'),
            'canViewDocuments' => $actor->hasPermission($company->id, 'documents.view')]);
    }

    public function amend(Request $request, CompanyContext $context, ServiceContract $contract, ContractAmendments $amendments)
    {
        $company = $context->current($request);
        abort_unless($contract->company_id === $company->id, 404);
        $amount = ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'];
        $data = $request->validate(['kind' => 'required|in:'.implode(',', array_keys(ContractAmendments::KINDS)), 'effective_on' => self::DATE,
            'ends_on' => 'nullable|date_format:Y-m-d|after_or_equal:effective_on', 'reference' => 'required|string|min:3|max:160',
            'basis' => 'required|string|min:8|max:500', 'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid',
            'changes' => 'array|max:50', 'changes.*' => 'array:obligation_id,amount', 'changes.*.obligation_id' => 'required|integer|min:1|distinct',
            'changes.*.amount' => $amount, 'close_obligations' => 'array|max:50', 'close_obligations.*' => 'required|integer|min:1|distinct',
            'obligations' => 'array|max:50', 'obligations.*' => 'array:description,method,basis,amount',
            'obligations.*.description' => 'required|string|max:240', 'obligations.*.basis' => 'required|string|min:8|max:500',
            'obligations.*.method' => 'required|in:milestone,progress', 'obligations.*.amount' => $amount]);
        $amendments->prepare($company, $request->user(), $contract, $data);

        return back()->with('success', 'Contract amendment submitted for independent review.');
    }

    public function reviewAmendment(Request $request, CompanyContext $context, ServiceContract $contract, ContractAmendment $amendment, ContractAmendments $amendments)
    {
        $company = $context->current($request);
        abort_unless($contract->company_id === $company->id && $amendment->service_contract_id === $contract->id, 404);
        $data = $request->validate(self::DECISION);
        $amendments->review($company, $request->user(), $contract, $amendment, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Contract amendment decision recorded.');
    }

    public function configure(Request $request, CompanyContext $context, ContractAccounting $accounting)
    {
        $accounting->configure($context->current($request), $request->user(), $request->validate([
            'asset_code' => 'required|regex:/^[A-Za-z0-9-]{2,24}$/D', 'liability_code' => 'required|different:asset_code|regex:/^[A-Za-z0-9-]{2,24}$/D',
            'reference' => 'required|string|min:8|max:160', 'confirmed' => 'accepted',
        ]));

        return back()->with('success', 'Dedicated contract accounts configured.');
    }

    public function store(Request $request, CompanyContext $context, ContractAccounting $accounting)
    {
        $amount = ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'];
        $data = $request->validate(['project_id' => 'required|integer|min:1', 'income_account_id' => 'required|integer|min:1',
            'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid', 'reference' => 'required|string|min:3|max:160', 'allocation_basis' => 'required|string|min:8|max:500',
            'agreed_on' => self::DATE, 'starts_on' => self::DATE, 'ends_on' => self::DATE.'|after_or_equal:starts_on', 'price' => $amount,
            'obligations' => 'required|array|min:1|max:50', 'obligations.*.description' => 'required|string|max:240', 'obligations.*.basis' => 'required|string|min:8|max:500',
            'obligations.*.method' => 'required|in:milestone,progress', 'obligations.*.amount' => $amount] + array_fill_keys(FinancialDimensions::FIELDS, 'nullable|integer|min:1'));
        $contract = $accounting->prepare($context->current($request), $request->user(), $data);

        return redirect('/service-contracts/'.$contract->id)->with('success', 'Service contract submitted for review.');
    }

    public function review(Request $request, CompanyContext $context, ServiceContract $contract, ContractAccounting $accounting)
    {
        $company = $context->current($request);
        abort_unless($contract->company_id === $company->id, 404);
        $data = $request->validate(self::DECISION);
        $accounting->review($company, $request->user(), $contract, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Contract review recorded.');
    }

    public function performance(Request $request, CompanyContext $context, ServiceContract $contract, ContractAccounting $accounting)
    {
        $company = $context->current($request);
        abort_unless($contract->company_id === $company->id, 404);
        $data = $request->validate(['obligation_id' => 'required|integer|min:1', 'posting_on' => self::DATE, 'evidence' => 'required|string|min:8|max:240',
            'percent' => ['required', 'regex:/^\d{1,3}(?:\.\d{1,2})?$/D', 'numeric', 'min:0', 'max:100'],
            'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid']);
        $data['target_bps'] = Money::fromDecimal($data['percent']);
        $accounting->prepareRecognition($company, $request->user(), $contract, $data);

        return back()->with('success', 'Performance submitted for independent review.');
    }

    public function reviewPerformance(Request $request, CompanyContext $context, ServiceContract $contract, ContractMovement $movement, ContractAccounting $accounting)
    {
        $company = $context->current($request);
        abort_unless($contract->company_id === $company->id && $movement->service_contract_id === $contract->id, 404);
        $data = $request->validate(self::DECISION);
        $accounting->reviewRecognition($company, $request->user(), $contract, $movement, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Performance review recorded.');
    }
}
