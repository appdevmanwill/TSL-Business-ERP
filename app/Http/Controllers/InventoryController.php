<?php

namespace App\Http\Controllers;

use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\InventoryAccountingPolicy;
use App\Models\InventoryOperation;
use App\Models\Product;
use App\Models\PurchaseReceiptLine;
use App\Models\Warehouse;
use App\Services\InventoryCostLedger;
use App\Services\AuditService;
use App\Services\BilledSupplierReturns;
use App\Services\CompanyContext;
use App\Services\InventoryStockService;
use App\Services\SupplierStockReturns;
use App\Services\Money;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

final class InventoryController extends Controller
{
    public function index(Request $request, CompanyContext $context)
    {
        $company = $context->current($request);
        $filters = $request->validate(['q' => 'nullable|string|max:80']);
        $search = $filters['q'] ?? '';
        $unreconciledStock = DB::table('stock_movements as legacy_stock')->where('legacy_stock.company_id', $company->id)
            ->whereColumn('legacy_stock.product_id', 'products.id')->whereNull('legacy_stock.inventory_operation_id')
            ->whereNotExists(fn ($query) => $query->from('stock_movements as confirmed_stock')
                ->whereColumn('confirmed_stock.company_id', 'legacy_stock.company_id')->whereColumn('confirmed_stock.product_id', 'legacy_stock.product_id')
                ->whereColumn('confirmed_stock.warehouse_id', 'legacy_stock.warehouse_id')->whereNotNull('confirmed_stock.inventory_operation_id')->selectRaw('1'))
            ->selectRaw('1')->limit(1);
        $repairLocations = Warehouse::where('company_id', $company->id)->where('repair_only', true)->select('id');
        $confirmedStock = DB::table('stock_movements')->where('company_id', $company->id)
            ->whereColumn('product_id', 'products.id')->whereNotNull('inventory_operation_id')->selectRaw('COALESCE(SUM(quantity_units), 0)');
        $products = Product::where('company_id', $company->id)
            ->addSelect(['legacy_unreconciled' => $unreconciledStock,
                'on_hand' => (clone $confirmedStock)->whereNotIn('warehouse_id', $repairLocations),
                'in_repair' => (clone $confirmedStock)->whereIn('warehouse_id', $repairLocations)])
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q->whereLike('name', '%'.$search.'%')->orWhereLike('sku', '%'.$search.'%')))
            ->orderByDesc('active')->orderBy('sku')->paginate(18, pageName: 'catalog_page')->withQueryString();
        $operations = $this->operations($company)->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->latest('id')->paginate(12, pageName: 'movement_page')->withQueryString()->through($this->summary(...));

        return Inertia::render('Inventory/Index', ['products' => $products, 'operations' => $operations, 'search' => $search,
            'warehouses' => Warehouse::where('company_id', $company->id)->orderBy('name')->get(['id', 'name', 'active', 'repair_only']),
            'kinds' => InventoryStockService::KINDS]);
    }

    public function product(Request $request, CompanyContext $context, InventoryStockService $stock, Product $product, SupplierStockReturns $supplierReturns)
    {
        $company = $context->current($request);
        abort_unless($product->company_id === $company->id, 404);
        $filters = $request->validate(['serial' => 'nullable|string|max:100', 'source' => 'nullable|string|max:40']);
        $search = $filters['serial'] ?? '';
        $source = $filters['source'] ?? '';
        $warehouses = Warehouse::where('company_id', $company->id)->orderBy('name')->get(['id', 'name', 'active', 'repair_only']);
        $balances = $stock->balances($company->id, $product->id)->groupBy('warehouse_id')->selectRaw('warehouse_id, SUM(quantity_units) units')->pluck('units', 'warehouse_id');
        $legacy = DB::table('stock_movements')->where('company_id', $company->id)->where('product_id', $product->id)
            ->whereNull('inventory_operation_id')->whereNotIn('warehouse_id', $balances->keys())->distinct()->pluck('warehouse_id');
        $operations = $this->operations($company)->where('product_id', $product->id);
        $canPrepare = $request->user()->hasPermission($company->id, 'inventory.prepare') && $product->active && $product->track_stock;
        $receipts = [];
        $issues = [];
        $returnSources = [];
        $billedReturnSources = [];
        $repairs = [];
        $stockAccounting = InventoryAccountingPolicy::forCompany($company->id) !== null;
        if ($canPrepare) {
            $posted = (clone $operations)->where('status', 'posted');
            $claimed = $stock->receiptClaims($company->id)->where('product_id', $product->id)->groupBy('purchase_receipt_line_id')
                ->selectRaw('purchase_receipt_line_id, '.InventoryStockService::NET_RECEIPT_UNITS.' AS units');
            $confirmed = PurchaseReceiptLine::confirmedQuantityExpression('lines');
            $receipts = $stock->receiptLines($company->id, $product->id)->leftJoinSub($claimed, 'claimed', 'claimed.purchase_receipt_line_id', '=', 'lines.id')
                ->whereRaw($confirmed.' > COALESCE(claimed.units, 0)')
                ->when($source !== '', fn ($q) => $q->whereLike('receipts.number', '%'.$source.'%'))
                ->selectRaw($confirmed.' - COALESCE(claimed.units, 0) AS available_units')->latest('lines.id')->limit(60)->get();
            $returned = (clone $posted)->whereNotNull('original_issue_id')->groupBy('original_issue_id')->selectRaw('original_issue_id, SUM(quantity_units) AS units');
            $issues = (clone $posted)->where('kind', 'issue')->leftJoinSub($returned, 'returned', 'returned.original_issue_id', '=', 'inventory_operations.id')
                ->whereRaw('inventory_operations.quantity_units > COALESCE(returned.units, 0)')
                ->when($source !== '', fn ($q) => $q->whereLike('inventory_operations.number', '%'.$source.'%'))
                ->select('inventory_operations.id', 'inventory_operations.number', 'inventory_operations.movement_date')
                ->selectRaw('inventory_operations.quantity_units - COALESCE(returned.units, 0) AS available_units')->latest('inventory_operations.id')->limit(60)->get();
            if ($product->track_serials) {
                $heldSerials = DB::table('inventory_serials')->where('company_id', $company->id)->where('product_id', $product->id)
                    ->whereNotNull('warehouse_id')->groupBy('last_operation_id')
                    ->selectRaw('last_operation_id, COUNT(*) * 10000 AS available_units');
                $repairs = (clone $posted)->where('kind', 'repair_send')
                    ->joinSub($heldSerials, 'held', 'held.last_operation_id', '=', 'inventory_operations.id')
                    ->when($source !== '', fn ($q) => $q->whereLike('inventory_operations.number', '%'.$source.'%'))
                    ->select('inventory_operations.id', 'number', 'movement_date', 'destination_warehouse_id', 'reference', 'held.available_units')
                    ->latest('inventory_operations.id')->limit(60)->get();
            }
            $supplierClaims = (clone $posted)->where('kind', 'supplier_return')->groupBy('source_receipt_operation_id')
                ->selectRaw('source_receipt_operation_id, SUM(quantity_units) AS units');
            $bills = DB::table('purchase_bill_match_lines as claim')->join('purchase_bill_matches as bill', 'bill.id', '=', 'claim.purchase_bill_match_id')
                ->where('bill.company_id', $company->id)->whereNotNull('bill.active_invoice_key')
                ->groupBy('claim.purchase_receipt_line_id')->selectRaw('claim.purchase_receipt_line_id, SUM(claim.quantity_units) AS units');
            $billedReturns = (clone $posted)->where('kind', BilledSupplierReturns::KIND)->groupBy('purchase_receipt_line_id')
                ->selectRaw('purchase_receipt_line_id, SUM(quantity_units) AS units');
            $netBilled = '(COALESCE(billed.units, 0) - COALESCE(billed_returned.units, 0))';
            $returnSources = $supplierReturns->sourceQuery($company->id, $product->id)->join('purchase_receipt_lines as lines', 'lines.id', '=', 'inventory_operations.purchase_receipt_line_id')
                ->leftJoinSub($supplierClaims, 'returned', 'returned.source_receipt_operation_id', '=', 'inventory_operations.id')
                ->leftJoinSub($bills, 'billed', 'billed.purchase_receipt_line_id', '=', 'lines.id')
                ->leftJoinSub($billedReturns, 'billed_returned', 'billed_returned.purchase_receipt_line_id', '=', 'lines.id')
                ->when($stockAccounting, fn ($query) => $query->whereExists(fn ($value) => $value->from('inventory_valuations')
                    ->whereColumn('inventory_operation_id', 'inventory_operations.id')->where('kind', 'receipt')))
                ->whereRaw('inventory_operations.quantity_units > COALESCE(returned.units, 0)')
                ->whereRaw($confirmed.' > '.$netBilled)
                ->when($source !== '', fn ($query) => $query->whereLike('inventory_operations.number', '%'.$source.'%'))
                ->select('inventory_operations.id', 'inventory_operations.number', 'inventory_operations.movement_date')
                ->selectRaw('inventory_operations.quantity_units - COALESCE(returned.units, 0) AS unused_units, '.$confirmed.' - '.$netBilled.' AS unbilled_units')
                ->latest('inventory_operations.id')->limit(60)->get()->map(fn ($row) => $row->only(['id', 'number', 'movement_date'])
                    + ['available_units' => min((int) $row->unused_units, (int) $row->unbilled_units)]);
            if ($stockAccounting) {
                $billedReturnSources = $supplierReturns->sourceQuery($company->id, $product->id)->whereExists(fn ($query) => $query
                    ->from('inventory_valuations as origin')->join('inventory_bill_allocations as claim', 'claim.inventory_valuation_id', '=', 'origin.id')
                    ->join('business_documents as bill', 'bill.id', '=', 'claim.business_document_id')
                    ->whereColumn('origin.inventory_operation_id', 'inventory_operations.id')->where('bill.company_id', $company->id)
                    ->whereIn('bill.status', ['posted', 'paid']))
                    ->when($source !== '', fn ($query) => $query->whereLike('inventory_operations.number', '%'.$source.'%'))
                    ->latest('id')->limit(60)->get(['id', 'number', 'movement_date']);
            }
        }
        $showSerialCosts = $product->specific_costing && $request->user()->hasPermission($company->id, 'accounting.view');
        $serials = DB::table('inventory_serials as serial')->where('serial.company_id', $company->id)->where('serial.product_id', $product->id)
            ->when($search !== '', fn ($q) => $q->where(fn ($query) => $query->whereLike('serial.serial_number', '%'.$search.'%')
                ->orWhereLike('serial.license_reference', '%'.$search.'%')));
        $serialFields = ['serial.id', 'serial.serial_number', 'serial.license_reference', 'serial.warranty_until', 'serial.warehouse_id', 'serial.last_operation_id'];
        if ($showSerialCosts) {
            $serials->leftJoin('inventory_identified_units as cost', fn ($join) => $join->on('cost.company_id', '=', 'serial.company_id')
                ->on('cost.product_id', '=', 'serial.product_id')->on('cost.serial_key', '=', 'serial.serial_key')->where('cost.remaining_units', '>', 0));
            $serialFields[] = DB::raw('cost.remaining_minor - cost.remaining_allowance_minor AS carrying_minor');
        }
        $kinds = InventoryStockService::KINDS;
        if (! $stockAccounting) {
            unset($kinds[BilledSupplierReturns::KIND]);
        }
        return Inertia::render('Inventory/Product', [
            'product' => $product, 'warehouses' => $warehouses, 'balances' => $balances, 'legacy' => $legacy,
            'operations' => $operations->latest('id')->paginate(12, pageName: 'movement_page')->withQueryString()->through($this->summary(...)),
            'serials' => $serials->orderBy('serial.serial_number')->paginate(20, $serialFields, 'serial_page')->withQueryString(),
            'showSerialCosts' => $showSerialCosts, 'receipts' => $receipts, 'issues' => $issues, 'returnSources' => $returnSources,
            'billedReturnSources' => $billedReturnSources, 'repairs' => $repairs, 'canPrepare' => $canPrepare,
            'search' => $search, 'source' => $source, 'today' => $company->localNow()->toDateString(),
            'kinds' => $kinds,
            'stockAccounting' => $stockAccounting,
        ]);
    }

    public function movement(Request $request, CompanyContext $context, InventoryOperation $operation)
    {
        $company = $context->current($request);
        abort_unless($operation->company_id === $company->id, 404);
        $operation->load('preparer:id,name', 'reviewer:id,name');
        $receipt = $operation->purchase_receipt_line_id
            ? app(InventoryStockService::class)->receiptLines($company->id, $operation->product_id)
                ->where('lines.id', $operation->purchase_receipt_line_id)->first()?->number : null;
        $original = $operation->original_issue_id ? $this->operations($company)->whereKey($operation->original_issue_id)->value('number') : null;
        $repair = $operation->original_repair_id ? $this->operations($company)->whereKey($operation->original_repair_id)->first(['id', 'number', 'reference']) : null;
        $supplierSource = $operation->source_receipt_operation_id ? $this->operations($company)->whereKey($operation->source_receipt_operation_id)->first(['id', 'number']) : null;
        $canPost = $request->user()->hasPermission($company->id, 'journals.post');
        $billed = $operation->kind === BilledSupplierReturns::KIND;
        $awaiting = $billed && $operation->status === BilledSupplierReturns::AWAITING;
        $credits = app(BilledSupplierReturns::class);
        $linkedCredit = $billed ? $credits->creditQuery($operation)->first(['id', 'number', 'status']) : null;
        $canViewDocuments = $request->user()->hasPermission($company->id, 'documents.view');
        $sourceBill = $billed && $canViewDocuments ? BusinessDocument::where('company_id', $company->id)
            ->find($credits->allocation($operation)->business_document_id, ['id', 'number']) : null;
        $independentReviewer = $operation->prepared_by && $operation->prepared_by !== $request->user()->id
            && $request->user()->hasPermission($company->id, 'inventory.review');
        $requiresPostingGrant = InventoryAccountingPolicy::forCompany($company->id)
            && ! in_array($operation->kind, InventoryStockService::WAREHOUSE_TRANSFERS, true) && ! $billed
            && ! ($operation->kind === 'opening' && $operation->quantity_units === 0);
        $valuation = DB::table('inventory_valuations')->where('company_id', $company->id)->where('inventory_operation_id', $operation->id)
            ->first(['id', 'value_minor', 'allowance_minor', 'receipt_relief_minor']);
        if ($valuation) {
            $valuation->carrying_minor = InventoryCostLedger::carryingValue($valuation);
        }
        $released = $valuation && $operation->kind === 'issue' ? DB::table('inventory_dispatch_releases as release')
            ->join('business_documents as invoice', 'invoice.id', '=', 'release.business_document_id')->where('release.company_id', $company->id)
            ->where('release.inventory_valuation_id', $valuation->id)->first(['invoice.number', 'release.cost_minor', 'release.entry_date']) : null;

        return Inertia::render('Inventory/Movement', ['operation' => $this->summary($operation) + $operation->only([
            'product_id', 'reference', 'destination', 'reason', 'serial_entries', 'reviewed_at', 'review_note', 'preparer', 'reviewer', 'original_issue_id',
            'receipt_exchange_rate', 'adjustment_cost_minor',
        ]) + ['completed_on' => $operation->completed_on?->toDateString()],
            'receiptNumber' => $receipt, 'originalNumber' => $original, 'originalRepair' => $repair, 'supplierSource' => $supplierSource,
            'kindLabel' => InventoryStockService::KINDS[$operation->kind],
            'canReview' => ! $operation->inventory_dispatch_id && $independentReviewer
                && ($operation->status === 'pending' || ($awaiting && ! $linkedCredit)),
            'canConfirm' => $operation->status === 'pending' && (! $requiresPostingGrant || $canPost),
            'supplierCredit' => $canViewDocuments ? $linkedCredit : null, 'sourceBill' => $sourceBill,
            'canDraftCredit' => $awaiting && ! $linkedCredit && $canViewDocuments && $request->user()->hasPermission($company->id, 'documents.create'),
            'today' => $company->localNow()->toDateString(),
            'canRecognize' => $operation->status === 'posted' && $operation->kind === 'issue' && $valuation && ! $released && $independentReviewer && $canPost,
            'valuation' => $canPost ? $valuation : null, 'recognized' => $canPost ? $released : null]);
    }

    public function saveProduct(Request $request, CompanyContext $context, AuditService $audit, ?Product $product = null)
    {
        $company = $context->current($request);
        abort_if($product && $product->company_id !== $company->id, 404);
        $data = $request->validate([
            'sku' => ['required', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.\/-]*$/D'], 'name' => 'required|string|max:180',
            'type' => 'required|in:product,service', 'active' => 'required|boolean', 'track_stock' => 'required|boolean',
            'track_serials' => 'required|boolean', 'reorder_level' => ['required', 'regex:'.InventoryStockService::QUANTITY_PATTERN],
        ]);
        $sku = $product?->sku === $data['sku'] ? $product->sku : strtoupper($data['sku']);
        $reorder = Money::fromDecimal($data['reorder_level'], 4);
        if (($data['track_stock'] && $data['type'] !== 'product') || (! $data['track_stock'] && ($data['track_serials'] || $reorder))
            || ($data['track_serials'] && $reorder % 10000)) {
            throw new DomainException('Only stocked products can use reorder or serial tracking. Enter a whole-unit reorder level for a serialized product.');
        }
        $product = DB::transaction(function () use ($request, $company, $product, $sku, $data, $reorder, $audit) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $existing = Product::where('company_id', $company->id);
            if ((clone $existing)->whereRaw('UPPER(sku) = ?', [strtoupper($sku)])->when($product, fn ($q) => $q->whereKeyNot($product->id))
                ->lockForUpdate()->first(['id'])) {
                throw new DomainException('That SKU is already in the company catalog.');
            }
            $product = $product ? $existing->lockForUpdate()->findOrFail($product->id) : new Product(['company_id' => $company->id]);
            $before = $product->only(['sku', 'name', 'type', 'track_stock', 'track_serials', 'active', 'reorder_units']);
            $product->fill(['sku' => $sku, 'name' => $data['name'], 'type' => $data['type'], 'track_stock' => $data['track_stock'],
                'track_serials' => $data['track_serials'], 'active' => $data['active'], 'reorder_units' => $reorder]);
            if ($product->exists) {
                $history = $this->operations($company)->where('product_id', $product->id);
                if ($product->specific_costing && ! $product->track_serials) {
                    throw new DomainException('Serial tracking is required for an individually costed SKU.');
                }
                if ($product->isDirty(['sku', 'type', 'track_stock', 'track_serials']) && (clone $history)->lockForUpdate()->first(['id'])) {
                    throw new DomainException('The SKU, type and tracking settings are fixed once its stock movement history begins.');
                }
                if (! $product->active && ((clone $history)->where('status', 'pending')->lockForUpdate()->first(['id'])
                    || app(InventoryStockService::class)->balances($company->id, $product->id)->selectRaw('SUM(quantity_units) AS units')->lockForUpdate()->value('units') > 0)) {
                    throw new DomainException('Resolve pending movements and reduce confirmed stock to zero before archiving this product.');
                }
            }
            $product->save();
            $audit->record('inventory.product_saved', $product, $before, $product->only(array_keys($before)), companyId: $company->id, userId: $request->user()->id);

            return $product;
        }, 3);

        return redirect('/inventory/products/'.$product->id)->with('success', 'Catalog item saved.');
    }

    public function saveWarehouse(Request $request, CompanyContext $context, AuditService $audit, ?Warehouse $warehouse = null)
    {
        $company = $context->current($request);
        abort_if($warehouse && $warehouse->company_id !== $company->id, 404);
        $data = $request->validate(['name' => 'required|string|max:120', 'active' => 'required|boolean', 'repair_only' => 'sometimes|boolean']);
        DB::transaction(function () use ($request, $company, $warehouse, $data, $audit) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $query = Warehouse::where('company_id', $company->id);
            if ((clone $query)->whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])])->when($warehouse, fn ($q) => $q->whereKeyNot($warehouse->id))
                ->lockForUpdate()->first(['id'])) {
                throw new DomainException('A warehouse with this name already exists.');
            }
            $warehouse = $warehouse ? $query->lockForUpdate()->findOrFail($warehouse->id) : new Warehouse(['company_id' => $company->id]);
            $before = $warehouse->only(['name', 'active', 'repair_only']);
            if ($warehouse->exists && isset($data['repair_only']) && (bool) $data['repair_only'] !== $warehouse->repair_only) {
                throw new DomainException('Add a repair location separately to preserve the purpose of existing warehouse records.');
            }
            if ($warehouse->exists && ! $data['active'] && (DB::table('stock_movements')->where('company_id', $company->id)
                ->where('warehouse_id', $warehouse->id)->whereNotNull('inventory_operation_id')->groupBy('product_id')
                ->select('product_id')->havingRaw('SUM(quantity_units) > 0')->lockForUpdate()->first()
                || $this->operations($company)->where('status', 'pending')->where(fn ($q) => $q->where('warehouse_id', $warehouse->id)
                    ->orWhere('destination_warehouse_id', $warehouse->id))->lockForUpdate()->first(['id']))) {
                throw new DomainException('Resolve pending movements and reduce confirmed stock to zero before archiving the warehouse.');
            }
            $warehouse->fill($data)->save();
            $audit->record('inventory.warehouse_saved', $warehouse, $before, $data, companyId: $company->id, userId: $request->user()->id);
        }, 3);

        return back()->with('success', 'Warehouse saved.');
    }

    public function prepare(Request $request, CompanyContext $context, InventoryStockService $stock, Product $product)
    {
        $company = $context->current($request);
        abort_unless($product->company_id === $company->id, 404);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(InventoryStockService::KINDS))],
            'quantity' => ['required', 'regex:'.InventoryStockService::QUANTITY_PATTERN], 'movement_date' => 'required|date_format:Y-m-d',
            'warehouse_id' => 'required|integer|min:1', 'destination_warehouse_id' => 'required_if:kind,'.implode(',', InventoryStockService::WAREHOUSE_TRANSFERS).'|nullable|integer|min:1',
            'purchase_receipt_line_id' => 'required_if:kind,receipt|nullable|integer|min:1',
            'original_issue_id' => 'required_if:kind,return|nullable|integer|min:1',
            'original_repair_id' => 'required_if:kind,repair_return|nullable|integer|min:1',
            'source_receipt_operation_id' => 'required_if:kind,supplier_return,billed_supplier_return|nullable|integer|min:1',
            'supplier_bill_number' => 'required_if:kind,billed_supplier_return|nullable|string|max:50',
            'invoice_number' => 'nullable|string|max:50', 'destination' => 'required_if:kind,issue|nullable|string|max:240',
            'receipt_exchange_rate' => ['nullable', 'regex:/^\d{1,10}(?:\.\d{1,8})?$/D'],
            'adjustment_value' => ['nullable', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'reference' => 'required|string|max:160', 'reason' => 'required|string|min:8|max:500',
            'serial_entries' => 'array|max:100',
            'serial_entries.*' => 'array:serial_number,license_reference,warranty_until',
            'serial_entries.*.serial_number' => 'required|string|max:120',
            'serial_entries.*.license_reference' => 'nullable|string|max:160',
            'serial_entries.*.warranty_until' => 'nullable|date_format:Y-m-d',
            'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid',
        ]);
        if ($data['kind'] === 'issue' && ! empty($data['invoice_number'])) {
            $data['business_document_id'] = BusinessDocument::where('company_id', $company->id)
                ->where('type', 'invoice')->whereIn('status', ['posted', 'paid'])->where('number', $data['invoice_number'])->value('id');
            if (! $data['business_document_id']) {
                throw new DomainException('Use the number of a posted sales invoice from this company.');
            }
        }
        $movement = $stock->prepare($company, $request->user(), $product, $data);

        return redirect('/inventory/movements/'.$movement->id)->with('success', 'Stock movement submitted for independent review.');
    }

    public function supplierCredit(Request $request, CompanyContext $context, InventoryOperation $operation, BilledSupplierReturns $returns)
    {
        $company = $context->current($request);
        abort_unless($operation->company_id === $company->id, 404);
        $data = $request->validate(['issue_date' => 'required|date_format:Y-m-d', 'reference' => 'required|string|max:160',
            'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid']);
        $credit = $returns->draft($company, $request->user(), $operation, $data);

        return redirect('/documents/view/'.$credit->id)->with('success', 'Supplier credit prepared for independent approval.');
    }

    public function review(Request $request, CompanyContext $context, InventoryStockService $stock, InventoryOperation $operation)
    {
        $company = $context->current($request);
        abort_unless($operation->company_id === $company->id, 404);
        $data = $request->validate(['decision' => 'required|in:approve,decline', 'note' => 'required_if:decision,decline|nullable|string|max:500', 'confirmed' => 'accepted']);
        $stock->decide($company, $request->user(), $operation, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Stock movement decision recorded.');
    }

    public function waybill(Request $request, CompanyContext $context, InventoryOperation $operation)
    {
        $company = $context->current($request);
        abort_unless($operation->company_id === $company->id && $operation->kind === 'issue' && $operation->status === 'posted', 404);
        if ($operation->inventory_dispatch_id) {
            return redirect('/inventory/dispatches/'.$operation->inventory_dispatch_id.'/waybill');
        }

        return response()->view('inventory.waybill', [
            'company' => $company, 'number' => $operation->number, 'operation' => $operation, 'items' => [$operation],
        ])->header('Cache-Control', 'private, no-store');
    }

    private function operations(Company $company)
    {
        return InventoryOperation::where('company_id', $company->id);
    }

    private function summary(InventoryOperation $operation): array
    {
        return $operation->only(['id', 'number', 'kind', 'status', 'quantity_units', 'item_snapshot', 'inventory_dispatch_id'])
            + ['movement_date' => $operation->movement_date->toDateString()];
    }
}
