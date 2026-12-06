<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\InventoryOperation;
use App\Models\Product;
use App\Models\Project;
use App\Models\PurchaseBillMatch;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceiptCorrection;
use App\Models\PurchaseRequest;
use App\Models\Role;
use App\Models\TaxCode;
use App\Services\AnnualBudgetControl;
use App\Services\BilledSupplierReturns;
use App\Services\CompanyContext;
use App\Services\DocumentSettingsService;
use App\Services\FinanceReviewSettings;
use App\Services\FinancialDimensions;
use App\Services\Money;
use App\Services\ProcurementBillMatcher;
use App\Services\ProcurementService;
use App\Services\ProjectPurchaseBudget;
use App\Services\PurchaseReceiptCorrections;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class ProcurementController extends Controller
{
    private const REQUEST_FIELDS = [
        'purpose' => 'required|string|max:500', 'currency' => 'required|string|size:3', 'exchange_rate' => ['required', 'regex:/^\d{1,10}(?:\.\d{1,8})?$/D'],
        'lines' => 'required|array|min:1|max:100', 'lines.*.description' => 'required|string|max:400', 'lines.*.uom' => 'nullable|string|max:24',
        'lines.*.quantity' => ['required', 'regex:/^\d{1,12}(?:\.\d{1,4})?$/D'], 'lines.*.unit_price' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
        'lines.*.product_id' => 'nullable|integer', 'lines.*.tax_code_id' => 'nullable|integer', 'lines.*.account_id' => 'required|integer',
        'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid',
    ];

    public function index(Request $r, CompanyContext $context, ProcurementService $procurement)
    {
        $company = $context->current($r);
        $canRequest = $r->user()->hasPermission($company->id, 'procurement.request');
        $canConfigure = app(FinanceReviewSettings::class)->canManage($company, $r->user());
        $query = $r->validate(['amend_order' => 'nullable|integer|min:1']);
        $amendment = null;
        if (isset($query['amend_order'])) {
            abort_unless($canRequest, 403);
            $original = PurchaseOrder::where('company_id', $company->id)->with('requisition.supplier:id,name')->findOrFail($query['amend_order']);
            if ($original->amendments()->where('company_id', $company->id)->whereNotNull('claimed_order_id')->exists()) {
                return redirect('/procurement/orders/'.$original->id)->with('info', 'An amendment is already on record for this order.');
            }
            $amendment = ['order' => $original->only(['id', 'number']), 'supplier' => $original->requisition->supplier->name,
                'currency' => $original->requisition->currency, 'exchange_rate' => $original->requisition->exchange_rate] + $procurement->amendmentBasis($original);
        }

        return Inertia::render('Procurement/Index', [
            'amendment' => $amendment,
            'requests' => PurchaseRequest::where('company_id', $company->id)->with(['supplier:id,name', 'order:id,purchase_request_id,number'])
                ->latest('id')->paginate(25),
            'suppliers' => $canRequest ? Contact::where('company_id', $company->id)->whereIn('type', ['supplier', 'both'])
                ->orderBy('name')->get(['id', 'name']) : [],
            'projects' => $canRequest ? Project::where('company_id', $company->id)->whereNotIn('status', ['cancelled', 'archived'])
                ->orderBy('name')->get(['id', 'code', 'name']) : [],
            'products' => $canRequest ? Product::where('company_id', $company->id)->where('active', true)
                ->orderBy('sku')->get(['id', 'sku', 'name', 'purchase_price_minor']) : [],
            'accounts' => $canRequest ? $procurement->detailAccounts($company->id)->orderBy('code')->get(['id', 'code', 'name']) : [],
            'taxCodes' => $canRequest ? TaxCode::where('company_id', $company->id)->where('active', true)->whereIn('usage', ['both', 'purchase'])
                ->orderBy('code')->get(['id', 'code', 'name', 'rate']) : [],
            'currencies' => app(DocumentSettingsService::class)->enabledCurrencies($company->id),
            'matchingRequired' => $procurement->matchingRequired($company->id),
            'canConfigure' => $canConfigure,
            'dimensionOptions' => $canRequest ? app(FinancialDimensions::class)->options($company->id) : null,
            'limits' => $canConfigure ? Role::where('roles.company_id', $company->id)->whereHas('permissions', fn ($q) => $q->where('slug', 'procurement.approve'))
                ->leftJoin('purchase_limits', fn ($join) => $join->on('purchase_limits.role_id', 'roles.id')->on('purchase_limits.company_id', 'roles.company_id'))
                ->orderBy('roles.name')->get(['roles.id', 'roles.name', 'purchase_limits.limit_minor']) : [],
        ]);
    }

    public function showRequest(Request $r, CompanyContext $context, PurchaseRequest $requisition, ProjectPurchaseBudget $budget)
    {
        $company = $context->current($r);
        abort_unless($requisition->company_id === $company->id, 404);
        $actor = $r->user();
        $canReview = $requisition->status === 'submitted' && $requisition->requested_by !== $actor->id
            && $actor->hasPermission($company->id, 'procurement.approve');
        $canOrder = $actor->hasPermission($company->id, 'procurement.order') && ! $requisition->order;
        $quote = $requisition->quote;
        $quoteExpired = $quote?->hasExpired($company->localNow()->toDateString()) ?? false;
        $canIssue = $requisition->status === 'approved' && $canOrder && ! $quoteExpired;
        $project = ($canReview || $canIssue) && $requisition->project_id
            ? Project::where('company_id', $company->id)->find($requisition->project_id) : null;
        $position = $project ? $budget->projection($company, $project, $requisition) : null;
        $annual = app(AnnualBudgetControl::class);
        $warnings = $canReview || $canIssue ? $annual->requestWarnings($company, $requisition) : [];
        $requisition->setAttribute('classification', app(FinancialDimensions::class)->labels($requisition));
        $rfq = $quote?->rfq;

        return Inertia::render('Procurement/Request', [
            'requisition' => $requisition->unsetRelation('quote')->load(['supplier:id,name', 'lines.account:id,code,name', 'order:id,purchase_request_id,number']),
            'quoteSource' => $rfq && $rfq->company_id === $company->id && $rfq->canView($actor)
                ? ['id' => $rfq->id, 'number' => $rfq->number, 'reference' => $quote->reference] : null,
            'replacedOrder' => $requisition->replacedOrder()->where('company_id', $company->id)->first(['id', 'number', 'closed_at']),
            'canReview' => $canReview, 'canIssue' => $canIssue,
            'quoteExpired' => $canOrder && $requisition->status === 'approved' && $quoteExpired,
            'canWithdraw' => $canOrder && in_array($requisition->status, ['submitted', 'approved'], true),
            'budget' => $position, 'canOverrideBudget' => $actor->id !== $requisition->requested_by && $actor->hasPermission($company->id, 'procurement.override_budget'),
            'annualWarnings' => $warnings, 'annualBudgetRevision' => $annual->warningsRevision($warnings),
        ]);
    }

    public function showOrder(Request $r, CompanyContext $context, PurchaseOrder $order, ProcurementService $procurement, ProcurementBillMatcher $matcher, PurchaseReceiptCorrections $corrections)
    {
        $company = $context->current($r);
        abort_unless($order->company_id === $company->id, 404);
        $actor = $r->user();
        $order->load(['requisition.supplier:id,name', 'requisition.lines.account:id,code,name']);
        $order->requisition->setAttribute('classification', app(FinancialDimensions::class)->labels($order->requisition));
        $matched = $matcher->matchedQuantities($order);
        $received = $procurement->receivedQuantities($order);
        $lines = $matcher->receivedRows($order)->orderBy('purchase_receipt_lines.id')->get()->keyBy('id');
        $correctable = $corrections->correctableUnits($order, $lines, $matched);
        $history = PurchaseReceiptCorrection::where('company_id', $company->id)->whereIn('purchase_receipt_line_id', $lines->modelKeys())
            ->with(['preparer:id,name', 'reviewer:id,name'])->latest('id')->get();
        $pending = $history->where('status', 'pending')->pluck('purchase_receipt_line_id')->flip();
        $canPrepareCorrection = $order->issued_by && $order->issued_by !== $actor->id && $actor->hasPermission($company->id, 'procurement.receive');
        $hasAmendment = $order->amendments()->where('company_id', $company->id)->whereNotNull('claimed_order_id')->exists();

        return Inertia::render('Procurement/Order', [
            'order' => $order, 'receivedQuantities' => $received, 'canPrepareCorrection' => $canPrepareCorrection,
            'canAmend' => ! $order->closed_at && ! $hasAmendment && $actor->hasPermission($company->id, 'procurement.request'),
            'replacedOrder' => $order->requisition->replacedOrder()->where('company_id', $company->id)->first(['id', 'number']),
            'amendments' => $order->amendments()->where('company_id', $company->id)->with('order:id,purchase_request_id,number')->latest('id')->paginate(10,
                ['id', 'number', 'requested_on', 'status', 'amendment_reference'], 'amendments_page'),
            'receiptLines' => $lines->values()->map(fn ($line) => $line->getAttributes() + [
                'confirmed_units' => $line->confirmedUnits(),
                'available_units' => $line->confirmedUnits() - ($matched[$line->id] ?? 0),
                'correctable_units' => $pending->has($line->id) ? 0 : $correctable[$line->id],
            ]),
            'receiptCorrections' => $history->map(fn (PurchaseReceiptCorrection $correction) => $correction->toArray() + [
                'canReview' => $correction->canReview($actor, $lines[$correction->purchase_receipt_line_id]),
            ]),
            'supplierReturns' => $actor->hasPermission($company->id, 'inventory.view')
                ? InventoryOperation::where('company_id', $company->id)->where('status', 'posted')->whereIn('kind', ['supplier_return', BilledSupplierReturns::KIND])
                    ->whereIn('purchase_receipt_line_id', $lines->modelKeys())->latest('id')->get(['id', 'number', 'movement_date', 'completed_on', 'quantity_units'])
                : [],
            'bills' => $actor->hasPermission($company->id, 'documents.view') ? PurchaseBillMatch::forOrder($order)
                ->with('bill:id,number,status,total_minor')->orderByDesc('id')->get([
                    'id', 'business_document_id', 'invoice_reference', 'supplier_invoice_date',
                ]) : [],
            'today' => $company->localNow()->toDateString(), 'actorId' => $actor->id,
            'canReceive' => ! $order->closed_at && $order->issued_by !== $actor->id && $actor->hasPermission($company->id, 'procurement.receive'),
            'canMatch' => $actor->hasPermission($company->id, 'procurement.match') && $actor->hasPermission($company->id, 'documents.create')
                && $actor->hasPermission($company->id, 'documents.view'),
            'canClose' => ! $order->closed_at && ! $hasAmendment && $actor->hasPermission($company->id, 'procurement.order'),
        ]);
    }

    public function prepareReceiptCorrection(Request $r, CompanyContext $context, PurchaseOrder $order, PurchaseReceiptCorrections $corrections)
    {
        $company = $context->current($r);
        abort_unless($order->company_id === $company->id, 404);
        $data = $r->validate([
            'line_id' => 'required|integer|min:1', 'quantity' => ['required', 'regex:/^\d{1,12}(?:\.\d{1,4})?$/D'],
            'reference' => 'required|string|max:160', 'reason' => 'required|string|min:8|max:500',
            'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid',
        ]);
        $corrections->prepare($company, $r->user(), $order, $data);

        return back()->with('success', 'Receipt correction submitted for review.');
    }

    public function reviewReceiptCorrection(Request $r, CompanyContext $context, PurchaseOrder $order, PurchaseReceiptCorrection $correction, PurchaseReceiptCorrections $corrections)
    {
        $company = $context->current($r);
        abort_unless($order->company_id === $company->id, 404);
        $data = $r->validate(['decision' => 'required|in:approve,decline', 'note' => 'nullable|required_if:decision,decline|string|min:8|max:500', 'confirmed' => 'accepted']);
        $corrections->review($company, $r->user(), $order, $correction, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Receipt correction review recorded.');
    }

    public function submit(Request $r, CompanyContext $context, ProcurementService $procurement)
    {
        $data = $r->validate(self::REQUEST_FIELDS + ['supplier_id' => 'required|integer', 'project_id' => 'nullable|integer']
            + array_fill_keys(FinancialDimensions::FIELDS, 'nullable|integer|min:1'));
        $requisition = $procurement->submit($context->current($r), $r->user(), $data);

        return redirect('/procurement/requests/'.$requisition->id)->with('success', 'Purchase requisition submitted for approval.');
    }

    public function amend(Request $r, CompanyContext $context, ProcurementService $procurement, PurchaseOrder $order)
    {
        $company = $context->current($r);
        abort_unless($order->company_id === $company->id, 404);
        $data = $r->validate(array_replace(self::REQUEST_FIELDS, ['purpose' => 'required|string|min:8|max:500',
            'amendment_reference' => 'required|string|min:6|max:160', 'amendment_basis' => ['required', 'regex:/\A[a-f0-9]{64}\z/D']]));
        $requisition = $procurement->submit($company, $r->user(), $data, amending: $order);

        return redirect('/procurement/requests/'.$requisition->id)->with('success', 'Purchase order amendment submitted for independent approval.');
    }

    public function review(Request $r, CompanyContext $context, ProcurementService $procurement, PurchaseRequest $requisition)
    {
        $company = $context->current($r);
        abort_unless($requisition->company_id === $company->id, 404);
        $data = $r->validate(['decision' => 'required|in:approve,decline', 'note' => 'nullable|string|max:500', 'confirmed' => 'accepted',
            'annual_budget_revision' => 'nullable|string|size:64'] + AnnualBudgetControl::CONFIRMATION_RULES);
        $procurement->review($company, $r->user(), $requisition, $data['decision'] === 'approve', $data['note'] ?? null,
            (bool) ($data['budget_acknowledged'] ?? false), $data['budget_reason'] ?? null, $data['annual_budget_revision'] ?? null);

        return back()->with('success', 'Requisition review recorded.');
    }

    public function issue(Request $r, CompanyContext $context, ProcurementService $procurement, PurchaseRequest $requisition)
    {
        $company = $context->current($r);
        abort_unless($requisition->company_id === $company->id, 404);
        $data = $r->validate(['confirmed' => 'accepted', 'idempotency_key' => 'required|uuid',
            'annual_budget_revision' => 'nullable|string|size:64'] + AnnualBudgetControl::CONFIRMATION_RULES);
        $order = $procurement->issue($company, $r->user(), $requisition, (bool) ($data['budget_acknowledged'] ?? false),
            $data['budget_reason'] ?? null, $data['annual_budget_revision'] ?? null);

        return redirect('/procurement/orders/'.$order->id)->with('success', 'Purchase order issued.');
    }

    public function withdraw(Request $r, CompanyContext $context, ProcurementService $procurement, PurchaseRequest $requisition)
    {
        $company = $context->current($r);
        abort_unless($requisition->company_id === $company->id, 404);
        $data = $r->validate(['reason' => 'required|string|min:8|max:500', 'confirmed' => 'accepted']);
        $procurement->withdraw($company, $r->user(), $requisition, $data['reason']);

        return back()->with('success', 'Purchase requisition withdrawn.');
    }

    public function receive(Request $r, CompanyContext $context, ProcurementService $procurement, PurchaseOrder $order)
    {
        $company = $context->current($r);
        abort_unless($order->company_id === $company->id, 404);
        $data = $r->validate([
            'received_on' => 'required|date_format:Y-m-d', 'reference' => 'required|string|max:160',
            'lines' => 'required|array|min:1|max:100', 'lines.*.line_id' => 'required|integer|distinct',
            'lines.*.quantity' => ['required', 'regex:/^\d{1,12}(?:\.\d{1,4})?$/D'],
            'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid',
        ]);
        $procurement->receive($company, $r->user(), $order, $data);

        return back()->with('success', 'Delivery receipt recorded.');
    }

    public function match(Request $r, CompanyContext $context, ProcurementBillMatcher $matcher, PurchaseOrder $order)
    {
        $company = $context->current($r);
        abort_unless($order->company_id === $company->id, 404);
        $data = $r->validate([
            'supplier_invoice_date' => 'required|date_format:Y-m-d', 'posting_date' => 'required|date_format:Y-m-d',
            'invoice_reference' => 'required|string|max:160', 'exchange_rate' => ['required', 'regex:/^\d{1,10}(?:\.\d{1,8})?$/D'],
            'invoice_total' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'invoice_tax' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'additional_order_ids' => 'sometimes|array|max:99', 'additional_order_ids.*' => 'required|integer|min:1|distinct',
            'lines' => 'required|array|min:1|max:100', 'lines.*.receipt_line_id' => 'required|integer|distinct',
            'lines.*.quantity' => ['required', 'regex:/^\d{1,12}(?:\.\d{1,4})?$/D'],
            'lines.*.unit_price' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid',
        ]);
        $bill = $matcher->createForOrders($company, $r->user(),
            [$order->id, ...($data['additional_order_ids'] ?? [])], $data);

        return redirect('/documents/view/'.$bill->id)->with('success', 'Matched bill draft created. Review the bill before posting.');
    }

    public function matchInvoice(Request $r, CompanyContext $context, ProcurementBillMatcher $matcher, PurchaseOrder $order)
    {
        $company = $context->current($r);
        abort_unless($order->company_id === $company->id, 404);
        $input = $r->validate(['additional_order_ids' => 'sometimes|array|max:99', 'additional_order_ids.*' => 'required|integer|min:1|distinct']);
        $actor = $r->user();
        $terms = $order->requisition()->with('supplier:id,name')->firstOrFail();
        $orders = PurchaseOrder::where('company_id', $company->id)
            ->whereHas('requisition', fn ($q) => $q->where('company_id', $company->id)->where('status', 'approved')
                ->where('supplier_id', $terms->supplier_id)->where('currency', $terms->currency))
            ->where(fn ($query) => $query->whereKey($order->id)->orWhereHas('receipts', fn ($receipts) => $receipts
                ->where('company_id', $company->id)->where('received_by', '!=', $actor->id)))
            ->orderByDesc('id')->get(['id', 'company_id', 'purchase_request_id', 'number']);
        $ids = [$order->id, ...array_map('intval', $input['additional_order_ids'] ?? [])];
        $selected = $orders->whereIn('id', $ids);
        abort_unless($selected->count() === count($ids), 404);
        $groups = $selected->sortBy('id')->map(function (PurchaseOrder $selectedOrder) use ($matcher, $actor) {
            $claims = $matcher->matchedQuantities($selectedOrder);
            $names = $selectedOrder->requisition->lines()->pluck('description', 'id');
            $receipts = $matcher->receivedRows($selectedOrder)->where('purchase_receipts.received_by', '!=', $actor->id)
                ->orderBy('purchase_receipts.received_on')->orderBy('purchase_receipt_lines.id')->get()
                ->map(fn ($line) => ['id' => $line->id, 'receipt' => $line->number, 'received_on' => $line->received_on,
                    'description' => $names[$line->purchase_request_line_id], 'available_units' => $line->confirmedUnits() - ($claims[$line->id] ?? 0)])
                ->where('available_units', '>', 0)->values();

            return $selectedOrder->only(['id', 'number']) + ['receipts' => $receipts];
        })->values();

        return Inertia::render('Procurement/MatchInvoice', [
            'anchor' => $order->only(['id', 'number']), 'supplier' => $terms->supplier->name,
            'currency' => $terms->currency, 'baseCurrency' => $company->base_currency, 'today' => $company->localNow()->toDateString(),
            'groups' => $groups, 'choices' => $orders->whereNotIn('id', $ids)->map(fn ($choice) => $choice->only(['id', 'number']))->values(),
        ]);
    }

    public function close(Request $r, CompanyContext $context, ProcurementService $procurement, PurchaseOrder $order)
    {
        $company = $context->current($r);
        abort_unless($order->company_id === $company->id, 404);
        $data = $r->validate(['reason' => 'required|string|min:8|max:500', 'confirmed' => 'accepted']);
        $procurement->close($company, $r->user(), $order, $data['reason']);

        return back()->with('success', 'Order closed for further deliveries.');
    }

    public function policy(Request $r, CompanyContext $context, ProcurementService $procurement)
    {
        $data = $r->validate(['required' => 'present|boolean', 'confirmed' => 'accepted']);
        $procurement->requireMatching($context->current($r), $r->user(), (bool) $data['required']);

        return back()->with('success', 'Bill matching policy saved.');
    }

    public function limit(Request $r, CompanyContext $context, ProcurementService $procurement, Role $role)
    {
        $data = $r->validate(['limit' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'], 'confirmed' => 'accepted']);
        $procurement->setLimit($context->current($r), $r->user(), $role, Money::fromDecimal($data['limit']));

        return back()->with('success', 'Procurement approval limit saved.');
    }
}
