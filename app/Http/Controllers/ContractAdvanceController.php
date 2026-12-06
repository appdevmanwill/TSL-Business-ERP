<?php

namespace App\Http\Controllers;

use App\Models\BusinessDocument;
use App\Models\ContractAdvanceReview;
use App\Models\Payment;
use App\Models\ServiceContract;
use App\Services\CompanyContext;
use App\Services\ContractAdvances;
use App\Support\SqlLike;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class ContractAdvanceController extends Controller
{
    public function show(Request $request, CompanyContext $context, ServiceContract $contract, ContractAdvances $advances)
    {
        $company = $context->current($request);
        abort_unless($contract->company_id === $company->id, 404);
        $actor = $request->user();
        abort_unless($actor->hasPermission($company->id, 'payments.view') || $advances->canReview($company, $actor), 403);
        $filters = array_filter($request->validate(array_fill_keys(['receipt', 'invoice', 'evidence'], 'nullable|string|max:100')));
        $canReview = $advances->canReview($company, $actor);
        $canPrepare = $contract->status === 'active' && $advances->canPrepare($company, $actor);
        $rows = $advances->reviews($contract);
        $receipts = $canPrepare ? Payment::where('company_id', $company->id)->where('contact_id', $contract->customer_id)->where('direction', 'receipt')
            ->where('status', 'posted')->where('currency', $company->base_currency)->where('unallocated_minor', '>', 0)
            ->when($filters['receipt'] ?? null, fn ($query, $term) => $query->whereRaw("payment_no LIKE ? ESCAPE '!'", [SqlLike::pattern($term)]))
            ->latest('payment_date')->latest('id')->limit(30)->get()->map(fn (Payment $row) => [
                'id' => $row->id, 'number' => $row->payment_no, 'date' => $row->payment_date->toDateString(), 'remaining_minor' => $advances->unused($row),
            ])->where('remaining_minor', '>', 0)->values() : [];
        $parents = $canPrepare ? (clone $rows)->where('status', 'posted')->whereIn('kind', ['assign', 'apply', 'settle'])
            ->when($filters['evidence'] ?? null, fn ($query, $term) => $query->whereRaw("reference LIKE ? ESCAPE '!'", [SqlLike::pattern($term)]))->latest('id')->limit(30)->get()
            ->map(fn (ContractAdvanceReview $row) => $row->only(['id', 'reference', 'kind']) + ['remaining_minor' => $advances->remaining($row)])
            ->where('remaining_minor', '>', 0)->values() : [];
        $invoices = $canPrepare ? BusinessDocument::where('company_id', $company->id)->where('contact_id', $contract->customer_id)
            ->where('currency', $company->base_currency)->where('type', 'invoice')->whereIn('status', ['draft', 'approved', 'posted', 'paid'])
            ->where(fn ($query) => $query->where('service_contract_id', $contract->id)->orWhereIn('id', $contract->movements()->where('kind', 'invoice')
                ->where('status', 'posted')->select('business_document_id')))
            ->when($filters['invoice'] ?? null, fn ($query, $term) => $query->whereRaw("number LIKE ? ESCAPE '!'", [SqlLike::pattern($term)]))->latest('id')->limit(30)
            ->get(['id', 'number', 'issue_date', 'subtotal_minor', 'balance_minor', 'status']) : [];

        return Inertia::render('Contracts/Advances', ['contract' => $contract->only(['id', 'reference', 'agreed_on', 'advance_minor']),
            'currency' => $company->base_currency, 'today' => $company->localNow()->toDateString(), 'kinds' => ContractAdvances::KINDS,
            'canPrepare' => $canPrepare, 'filters' => (object) $filters, 'receipts' => $receipts, 'parents' => $parents, 'invoices' => $invoices,
            'reviews' => $rows->with(['payment:id,payment_no', 'invoice:id,number,status', 'journal:id,entry_no'])->latest('id')->paginate(15)->withQueryString()
                ->through(fn (ContractAdvanceReview $row) => $row->toArray() + ['canReview' => $canReview && $row->status === 'pending' && $row->prepared_by && $row->prepared_by !== $actor->id,
                    'canCancel' => $canReview && $row->status === 'reserved']),
        ]);
    }

    public function store(Request $request, CompanyContext $context, ServiceContract $contract, ContractAdvances $advances)
    {
        $company = $context->current($request);
        abort_unless($contract->company_id === $company->id, 404);
        $data = $request->validate(['kind' => 'required|in:'.implode(',', array_keys(ContractAdvances::KINDS)), 'posting_on' => 'required|date_format:Y-m-d',
            'payment_id' => 'exclude_unless:kind,assign,settle|required|integer|min:1', 'parent_id' => 'exclude_unless:kind,apply,release,reverse|required|integer|min:1',
            'invoice_id' => 'exclude_unless:kind,apply,settle|required|integer|min:1', 'amount' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'reference' => 'required|string|min:3|max:160', 'reason' => 'required|string|min:12|max:500', 'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid']);
        $advances->prepare($company, $contract, $request->user(), $data);

        return back()->with('success', 'Contract advance submitted for independent review.');
    }

    public function review(Request $request, CompanyContext $context, ServiceContract $contract, int $review, ContractAdvances $advances)
    {
        $company = $context->current($request);
        abort_unless($contract->company_id === $company->id, 404);
        $data = $request->validate(['decision' => 'required|in:approve,decline,cancel', 'confirmed' => 'accepted',
            'note' => 'nullable|required_unless:decision,approve|string|min:8|max:500']);
        $advances->review($company, $contract, $request->user(), $review, $data['decision'], $data['note'] ?? null);

        return back()->with('success', 'Contract advance decision recorded.');
    }
}
