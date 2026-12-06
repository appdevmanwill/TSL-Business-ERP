<?php

namespace App\Http\Controllers;

use App\Domain\Accounting\SupportedMinor;
use App\Models\BankAccount;
use App\Models\BusinessDocument;
use App\Models\SupplierRecovery;
use App\Models\SupplierRecoverySettlement;
use App\Services\CompanyContext;
use App\Services\SupplierRecoveries;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class SupplierRecoveryController extends Controller
{
    public function index(Request $request, CompanyContext $context, SupplierRecoveries $service)
    {
        $company = $context->current($request);
        $policy = $service->policy($company->id);
        $records = SupplierRecovery::where('company_id', $company->id);
        $base = $policy ? SupportedMinor::amount((clone $records)->sum('base_remaining_minor')) : null;
        $ledger = $policy ? SupportedMinor::amount(DB::table('journal_lines as line')->join('journal_entries as entry', 'entry.id', '=', 'line.journal_entry_id')
            ->where('entry.company_id', $company->id)->where('entry.status', 'posted')->where('line.account_id', $policy->account_id)
            ->selectRaw('COALESCE(SUM(line.debit_minor - line.credit_minor), 0) AS balance')->value('balance')) : null;
        $canConfigure = ! $policy && $service->canConfigure($company, $request->user());

        return Inertia::render('Payments/SupplierRecoveries', [
            'items' => $records->with(['supplier:id,name', 'credit:id,number,issue_date'])->latest('id')->paginate(25),
            'policy' => $policy ? ['reference' => $policy->reference, 'outstanding' => $base, 'ledger' => $ledger,
                'difference' => SupportedMinor::difference($ledger, $base)] : null,
            'canConfigure' => $canConfigure,
            'accounts' => $canConfigure ? $service->eligibleAccounts($company->id)->orderBy('code')->get(['id', 'code', 'name']) : [],
        ]);
    }

    public function show(Request $request, CompanyContext $context, SupplierRecovery $recovery, SupplierRecoveries $service)
    {
        $company = $context->current($request);
        abort_unless($recovery->company_id === $company->id, 404);
        $recovery->load(['supplier:id,name', 'credit:id,number,issue_date,source_document_id']);
        $actor = $request->user();
        $canPrepare = $recovery->remaining_minor > 0 && $service->canPrepare($actor, $company->id);
        $canReview = $service->canReview($actor, $company->id);

        return Inertia::render('Payments/SupplierRecovery', [
            'recovery' => $recovery, 'canPrepare' => $canPrepare, 'canSeeDocuments' => $actor->hasPermission($company->id, 'documents.view'),
            'today' => $company->localNow()->toDateString(),
            'settlements' => $recovery->settlements()->where('company_id', $company->id)->with(['targetBill:id,number,currency', 'bank:id,name,currency'])
                ->latest('id')->paginate(25)->through(fn (SupplierRecoverySettlement $item) => [
                    'id' => $item->id, 'kind' => $item->kind, 'status' => $item->status, 'reference' => $item->reference,
                    'settled_on' => $item->settled_on->toDateString(), 'amount_minor' => $item->amount_minor,
                    'target_minor' => $item->target_minor, 'base_amount_minor' => $item->base_amount_minor, 'target_base_minor' => $item->target_base_minor,
                    'review_note' => $item->review_note, 'target' => $item->targetBill ?? $item->bank,
                    'canReview' => $canReview && $item->status === 'pending' && $item->prepared_by && $item->prepared_by !== $actor->id,
                ]),
            'banks' => $canPrepare ? BankAccount::profilesWithLedger($company->id)->filter(fn (BankAccount $bank) => ! $bank->reconciliationBlocker($bank->shared_ledger))
                ->values()->map(fn ($bank) => $bank->only(['id', 'name', 'currency'])) : [],
            'bills' => $canPrepare ? BusinessDocument::where('company_id', $company->id)->where('contact_id', $recovery->contact_id)->where('type', 'bill')
                ->where('status', 'posted')->where('balance_minor', '>', 0)->where('id', '!=', $recovery->credit->source_document_id)
                ->whereDate('issue_date', '>=', $recovery->credit->issue_date->toDateString())->latest('issue_date')->limit(100)
                ->get(['id', 'number', 'issue_date', 'currency', 'balance_minor']) : [],
        ]);
    }

    public function configure(Request $request, CompanyContext $context, SupplierRecoveries $service)
    {
        $data = $request->validate(['account_id' => 'required|integer|min:1', 'reference' => 'required|string|min:8|max:160', 'confirmed' => 'accepted']);
        $service->configure($context->current($request), $request->user(), $data['account_id'], $data['reference']);

        return back()->with('success', 'Supplier recovery ledger activated.');
    }

    public function prepare(Request $request, CompanyContext $context, SupplierRecovery $recovery, SupplierRecoveries $service)
    {
        $company = $context->current($request);
        abort_unless($recovery->company_id === $company->id, 404);
        $money = ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'];
        $data = $request->validate(['kind' => 'required|in:refund,offset', 'reference' => 'required|string|max:160',
            'settled_on' => 'required|date_format:Y-m-d', 'amount' => $money, 'target_amount' => $money,
            'bank_account_id' => 'nullable|required_if:kind,refund|integer|min:1',
            'target_bill_id' => 'nullable|required_if:kind,offset|integer|min:1',
            'exchange_rate' => ['nullable', 'required_if:kind,refund', 'regex:/^\d{1,10}(?:\.\d{1,8})?$/D'],
            'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid']);
        $service->prepare($company, $request->user(), $recovery, $data);

        return redirect('/payments/supplier-recoveries/'.$recovery->id)->with('success', 'Supplier settlement submitted for independent review.');
    }

    public function review(Request $request, CompanyContext $context, SupplierRecovery $recovery, SupplierRecoverySettlement $settlement, SupplierRecoveries $service)
    {
        $company = $context->current($request);
        abort_unless($recovery->company_id === $company->id, 404);
        $data = $request->validate(['decision' => 'required|in:approve,decline', 'note' => 'nullable|required_if:decision,decline|string|min:8|max:500', 'confirmed' => 'accepted']);
        $service->review($company, $request->user(), $recovery, $settlement, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', $data['decision'] === 'approve' ? 'Supplier settlement posted.' : 'Supplier settlement declined.');
    }
}
