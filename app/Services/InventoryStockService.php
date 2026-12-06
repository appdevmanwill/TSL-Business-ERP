<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\InventoryAccountingPolicy;
use App\Models\InventoryDispatch;
use App\Models\InventoryOperation;
use App\Models\Product;
use App\Models\PurchaseReceiptLine;
use App\Models\User;
use App\Models\Warehouse;
use DomainException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class InventoryStockService
{
    public const QUANTITY_PATTERN = '/^\d{1,11}(?:\.\d{1,4})?$/D';

    public const NET_RECEIPT_UNITS = "COALESCE(SUM(CASE WHEN kind IN ('supplier_return', 'billed_supplier_return') THEN -quantity_units ELSE quantity_units END), 0)";

    public const REPAIR_MOVEMENTS = ['repair_send', 'repair_return'];

    public const WAREHOUSE_TRANSFERS = ['transfer', ...self::REPAIR_MOVEMENTS];

    public const KINDS = [
        'opening' => 'Opening count', 'receipt' => 'Purchase receipt', 'issue' => 'Dispatch',
        'transfer' => 'Warehouse transfer', 'return' => 'Dispatch return',
        'repair_send' => 'Send to repair', 'repair_return' => 'Return from repair',
        'supplier_return' => 'Return to supplier',
        BilledSupplierReturns::KIND => 'Return billed stock to supplier',
        'adjust_in' => 'Count increase', 'adjust_out' => 'Count decrease',
    ];

    public function __construct(private SequenceService $numbers, private AuditService $audit) {}

    public function prepareDispatch(Company $company, User $actor, array $values): InventoryDispatch
    {
        abort_unless($actor->hasPermission($company->id, 'inventory.prepare'), 403);

        return DB::transaction(function () use ($company, $actor, $values) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $lines = collect($values['items']);
            $products = Product::where('company_id', $company->id)->whereKey($lines->pluck('product_id')->all())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($products->count() !== $lines->count()) {
                throw new DomainException('Choose a different product from this company for each dispatch line.');
            }

            $dispatch = InventoryDispatch::create(['company_id' => $company->id, 'item_count' => $lines->count(),
                'number' => $this->numbers->next($company->id, 'inventory_dispatch', 'DSP-')]);
            foreach ($lines as $line) {
                $this->prepare($company, $actor, $products[$line['product_id']], ['kind' => 'issue'] + $values + $line, $dispatch);
            }
            $this->audit->record('inventory.dispatch_prepared', $dispatch,
                after: ['number' => $dispatch->number, 'items' => $lines->count()], companyId: $company->id, userId: $actor->id);

            return $dispatch;
        }, 3);
    }

    public function prepare(Company $company, User $actor, Product $product, array $values, ?InventoryDispatch $dispatch = null): InventoryOperation
    {
        abort_unless($actor->hasPermission($company->id, 'inventory.prepare'), 403);

        return DB::transaction(function () use ($company, $actor, $product, $values, $dispatch) {
            $kind = $values['kind'];
            $supplierReturn = in_array($kind, ['supplier_return', BilledSupplierReturns::KIND], true);
            if ($supplierReturn) {
                Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            }
            $product = Product::where('company_id', $company->id)->lockForUpdate()->findOrFail($product->id);
            if (! preg_match(self::QUANTITY_PATTERN, (string) $values['quantity'])) {
                throw new DomainException('Enter a stock quantity with up to four decimal places.');
            }
            $units = Money::fromDecimal($values['quantity'], 4);
            if (! isset(self::KINDS[$kind]) || $units < 0 || ($units === 0 && $kind !== 'opening')) {
                throw new DomainException('Enter a positive quantity, or zero for an opening count.');
            }
            $operation = new InventoryOperation([
                'company_id' => $company->id, 'product_id' => $product->id, 'warehouse_id' => $values['warehouse_id'],
                'inventory_dispatch_id' => $dispatch?->id,
                'destination_warehouse_id' => in_array($kind, self::WAREHOUSE_TRANSFERS, true) ? ($values['destination_warehouse_id'] ?? null) : null,
                'purchase_receipt_line_id' => $kind === 'receipt' ? $values['purchase_receipt_line_id'] : null,
                'original_issue_id' => $kind === 'return' ? $values['original_issue_id'] : null,
                'original_repair_id' => $kind === 'repair_return' ? ($values['original_repair_id'] ?? null) : null,
                'source_receipt_operation_id' => $supplierReturn ? ($values['source_receipt_operation_id'] ?? null) : null,
                'business_document_id' => $kind === 'issue' ? ($values['business_document_id'] ?? null) : null,
                'kind' => $kind, 'status' => 'pending', 'movement_date' => $values['movement_date'],
                'quantity_units' => $units, 'reference' => trim($values['reference']), 'reason' => trim($values['reason']),
                'destination' => $kind === 'issue' ? trim($values['destination']) : null, 'prepared_by' => $actor->id,
                'receipt_exchange_rate' => $kind === 'receipt' ? ($values['receipt_exchange_rate'] ?? null) : null,
                'adjustment_cost_minor' => $kind === 'adjust_in' && isset($values['adjustment_value']) ? Money::fromDecimal($values['adjustment_value']) : null,
                'serial_entries' => array_map(fn (array $item) => [
                    'serial_number' => trim($item['serial_number']),
                    'license_reference' => in_array($kind, ['receipt', 'opening', 'adjust_in'], true) ? ($item['license_reference'] ?? null) : null,
                    'warranty_until' => in_array($kind, ['receipt', 'opening', 'adjust_in'], true) ? ($item['warranty_until'] ?? null) : null,
                ], $values['serial_entries'] ?? []),
            ]);
            if ($supplierReturn) {
                $operation->purchase_receipt_line_id = app(SupplierStockReturns::class)->source($operation)->purchase_receipt_line_id;
            }
            if ($kind === BilledSupplierReturns::KIND) {
                app(BilledSupplierReturns::class)->linkAllocation($operation, $values['supplier_bill_number'] ?? '');
            }
            $warehouses = $this->checkMovement($company, $product, $operation);
            $this->serialChanges($product, $operation);
            if ($policy = InventoryAccountingPolicy::forCompany($company->id)) {
                app(InventoryAccounting::class)->validateInputs($company, $operation, $policy);
            }
            $operation->item_snapshot = ['sku' => $product->sku, 'name' => $product->name,
                'warehouse' => $warehouses[$operation->warehouse_id]->name,
                'destination_warehouse' => $operation->destination_warehouse_id ? $warehouses[$operation->destination_warehouse_id]->name : null,
                'invoice_number' => $operation->business_document_id ? BusinessDocument::where('company_id', $company->id)
                    ->whereKey($operation->business_document_id)->value('number') : null];
            $operation->number = $this->numbers->next($company->id, 'inventory_operation', 'STK-');
            $operation->save();
            $this->audit->record('inventory.movement_prepared', $operation, after: $operation->only(['number', 'kind', 'quantity_units', 'status']),
                companyId: $company->id, userId: $actor->id);

            return $operation;
        }, 3);
    }

    public function decideDispatch(Company $company, User $actor, InventoryDispatch $dispatch, bool $approve, ?string $note): void
    {
        abort_unless($actor->hasPermission($company->id, 'inventory.review') && $dispatch->company_id === $company->id, 403);
        DB::transaction(function () use ($company, $actor, $dispatch, $approve, $note) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $lines = $dispatch->operations()->where('company_id', $company->id)->orderBy('product_id')->get();
            if ($lines->isEmpty() || $lines->count() !== $dispatch->item_count) {
                throw new DomainException('The dispatch does not contain all of its original stock movements.');
            }
            foreach ($lines as $operation) {
                $this->decide($company, $actor, $operation, $approve, $note, $dispatch);
            }
            $this->audit->record($approve ? 'inventory.dispatch_confirmed' : 'inventory.dispatch_declined', $dispatch,
                after: ['number' => $dispatch->number, 'items' => $lines->count()], companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function decide(Company $company, User $actor, InventoryOperation $operation, bool $approve, ?string $note, ?InventoryDispatch $dispatch = null): void
    {
        abort_unless($actor->hasPermission($company->id, 'inventory.review') && $operation->company_id === $company->id, 403);
        DB::transaction(function () use ($company, $actor, $operation, $approve, $note, $dispatch) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $product = Product::where('company_id', $company->id)->lockForUpdate()->findOrFail($operation->product_id);
            $operation = InventoryOperation::where('company_id', $company->id)->lockForUpdate()->findOrFail($operation->id);
            abort_unless($operation->inventory_dispatch_id === $dispatch?->id, 403, 'Review all items on the delivery dispatch page.');
            abort_if(! $operation->prepared_by || $operation->prepared_by === $actor->id, 403, 'A different user must review the movement.');
            $cancelHeld = $operation->status === BilledSupplierReturns::AWAITING && ! $approve;
            if ($cancelHeld && app(BilledSupplierReturns::class)->creditQuery($operation)->lockForUpdate()->first(['id'])) {
                throw new DomainException('Cancel the linked draft supplier credit before releasing this stock reservation.');
            }
            if ($operation->status !== 'pending' && ! $cancelHeld) {
                throw new DomainException('This stock movement has already been reviewed.');
            }
            $before = $operation->status;
            $status = $approve ? 'posted' : 'rejected';
            if ($approve) {
                $policy = InventoryAccountingPolicy::forCompany($company->id, lock: true);
                if ($policy && $operation->kind === 'supplier_return') {
                    // Bill matching also acquires the period before the purchase order.
                    app(PeriodLockService::class)->assertOpen($company->id, $operation->movement_date->toDateString());
                }
                $this->checkMovement($company, $product, $operation);
                $serials = $this->serialChanges($product, $operation);
                if ($operation->kind === BilledSupplierReturns::KIND) {
                    $status = BilledSupplierReturns::AWAITING;
                } else {
                    if ($policy) {
                        app(InventoryAccounting::class)->confirmStock($company, $actor, $operation, $policy);
                    }
                    $this->recordStock($operation, $serials);
                    if ($operation->kind === 'supplier_return') {
                        PurchaseReceiptLine::whereKey($operation->purchase_receipt_line_id)->increment('returned_units', $operation->quantity_units);
                    }
                }
            }
            $operation->update(['status' => $status, 'reviewed_by' => $actor->id,
                'reviewed_at' => now(), 'review_note' => $note]);
            $event = match ($status) {
                BilledSupplierReturns::AWAITING => 'inventory.billed_return_approved',
                'posted' => 'inventory.movement_confirmed',
                default => 'inventory.movement_declined',
            };
            $this->audit->record($event, $operation,
                before: ['status' => $before], after: $operation->only(['status', 'review_note']),
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function completeBilledReturn(InventoryOperation $operation, string $date, User $actor): int
    {
        $company = Company::whereKey($operation->company_id)->lockForUpdate()->firstOrFail();
        $product = Product::where('company_id', $company->id)->lockForUpdate()->findOrFail($operation->product_id);
        $policy = InventoryAccountingPolicy::forCompany($company->id, lock: true);
        if (! $policy || $date < $policy->effective_on) {
            throw new DomainException('An active inventory accounting policy is required to post this credited return.');
        }
        $posted = clone $operation;
        $posted->movement_date = $date;
        $this->checkMovement($company, $product, $posted);
        $serials = $this->serialChanges($product, $posted);
        $last = app(InventoryCostLedger::class)->entries($company->id)->where('product_id', $product->id)->orderByDesc('id')->lockForUpdate()->value('entry_date');
        if ($last && $date < $last) {
            throw new DomainException('Date the stock credit on or after the latest valuation for this SKU.');
        }
        $allocation = app(BilledSupplierReturns::class)->allocation($operation);
        $valuation = app(InventoryCostLedger::class)->issue($policy, $product->id, $date, $operation->quantity_units, BilledSupplierReturns::KIND,
            $operation->id, (int) $allocation->valuation_id);
        $this->recordStock($posted, $serials);
        PurchaseReceiptLine::whereKey($operation->purchase_receipt_line_id)->increment('returned_units', $operation->quantity_units);
        $operation->update(['status' => 'posted', 'completed_on' => $date]);
        $this->audit->record('inventory.billed_return_posted', $operation, before: ['status' => BilledSupplierReturns::AWAITING],
            after: ['status' => 'posted', 'completed_on' => $date], companyId: $company->id, userId: $actor->id);

        return $valuation;
    }

    public function balances(int $companyId, int $productId): Builder
    {
        return DB::table('stock_movements')->where('company_id', $companyId)->where('product_id', $productId)->whereNotNull('inventory_operation_id');
    }

    public function receiptLines(int $companyId, int $productId): Builder
    {
        return DB::table('purchase_receipt_lines as lines')
            ->join('purchase_receipts as receipts', 'receipts.id', '=', 'lines.purchase_receipt_id')
            ->join('purchase_request_lines as requested', 'requested.id', '=', 'lines.purchase_request_line_id')
            ->where('receipts.company_id', $companyId)->where('requested.product_id', $productId)
            ->select('lines.id', 'receipts.number', 'receipts.received_on')
            ->selectRaw(PurchaseReceiptLine::confirmedQuantityExpression('lines').' AS quantity_units');
    }

    public function receiptClaims(int $companyId): EloquentBuilder
    {
        return InventoryOperation::where('company_id', $companyId)->where('status', 'posted')
            ->whereIn('kind', ['receipt', 'supplier_return', BilledSupplierReturns::KIND])->whereNotNull('purchase_receipt_line_id');
    }

    private function checkMovement(Company $company, Product $product, InventoryOperation $operation): Collection
    {
        if (! $product->active || ! $product->track_stock) {
            throw new DomainException('Choose an active product with stock tracking enabled.');
        }
        $day = $operation->movement_date->toDateString();
        if ($day > $company->localNow()->toDateString()) {
            throw new DomainException('A stock movement cannot be dated in the future.');
        }
        $warehouseIds = array_filter([$operation->warehouse_id, $operation->destination_warehouse_id]);
        $transfer = in_array($operation->kind, self::WAREHOUSE_TRANSFERS, true);
        $warehouses = Warehouse::where('company_id', $company->id)->where('active', true)->whereKey($warehouseIds)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($warehouses->count() !== count($warehouseIds) || ($transfer && count($warehouseIds) !== 2)) {
            throw new DomainException('Choose active warehouses in this company. Transfers require two different warehouses.');
        }
        $sourceInRepair = $warehouses[$operation->warehouse_id]->repair_only;
        $destinationInRepair = $warehouses->get($operation->destination_warehouse_id)?->repair_only ?? false;
        if ($sourceInRepair !== ($operation->kind === 'repair_return') || $destinationInRepair !== ($operation->kind === 'repair_send')) {
            throw new DomainException('Only repair movements can use a repair location. Choose the correct stock warehouse and repair location.');
        }
        if (in_array($operation->kind, self::REPAIR_MOVEMENTS, true) && ! $product->track_serials) {
            throw new DomainException('Repair movements require a stock item with serial tracking.');
        }
        foreach ($warehouseIds as $warehouseId) {
            $balance = $this->balances($company->id, $product->id)->where('warehouse_id', $warehouseId);
            $current = (clone $balance)->selectRaw('COUNT(*) AS entries, COALESCE(SUM(quantity_units), 0) AS units, MAX(movement_date) AS latest')
                ->lockForUpdate()->first();
            if ($operation->kind === 'opening' && (int) $current->entries !== 0) {
                throw new DomainException('An opening count can only be recorded before the first stock movement in a warehouse.');
            }
            if ($current->latest && $day < $current->latest) {
                throw new DomainException('Use a date on or after the most recent confirmed movement in the affected warehouses.');
            }
            if ((int) $current->entries === 0 && $operation->kind !== 'opening'
                && DB::table('stock_movements')->where('company_id', $company->id)->where('product_id', $product->id)
                    ->where('warehouse_id', $warehouseId)->whereNull('inventory_operation_id')->lockForUpdate()->first(['id'])) {
                throw new DomainException('Reconcile the legacy stock and confirm an opening count for this warehouse first.');
            }
            $direction = $operation->warehouse_id === $warehouseId && $this->isOutgoing($operation->kind) ? -1 : 1;
            $held = $direction < 0 ? app(BilledSupplierReturns::class)->heldStock($company->id, $product->id, $warehouseId, $operation->id)
                ->selectRaw('COALESCE(SUM(quantity_units), 0) AS units')->lockForUpdate()->value('units') : 0;
            if (SupportedMinor::sum([$current->units, $direction * $operation->quantity_units, -$held]) < 0) {
                throw new DomainException('The confirmed stock on hand is too low for this movement.');
            }
        }
        if (! $transfer) {
            $current = $this->balances($company->id, $product->id)->selectRaw('COALESCE(SUM(quantity_units), 0) AS units')->lockForUpdate()->value('units');
            SupportedMinor::sum([$current, $this->isOutgoing($operation->kind) ? -$operation->quantity_units : $operation->quantity_units]);
        }
        $this->checkSources($operation, $day);

        return $warehouses;
    }

    private function checkSources(InventoryOperation $operation, string $day): void
    {
        $posted = InventoryOperation::where('company_id', $operation->company_id)->where('product_id', $operation->product_id)->where('status', 'posted');
        if ($operation->kind === 'receipt') {
            $receipt = $this->receiptLines($operation->company_id, $operation->product_id)
                ->where('lines.id', $operation->purchase_receipt_line_id)->lockForUpdate()->first();
            $claimed = $this->receiptClaims($operation->company_id)->where('purchase_receipt_line_id', $operation->purchase_receipt_line_id)
                ->selectRaw(self::NET_RECEIPT_UNITS.' AS units')->lockForUpdate()->value('units');
            if (! $receipt || $receipt->received_on > $day || $operation->quantity_units > $receipt->quantity_units - $claimed) {
                throw new DomainException('Choose unused quantities from a confirmed purchase receipt for this product dated on or before the movement.');
            }
        }
        if ($operation->kind === 'supplier_return') {
            app(SupplierStockReturns::class)->eligibleReceipt($operation);
        }
        if ($operation->kind === BilledSupplierReturns::KIND) {
            app(BilledSupplierReturns::class)->assertEligible($operation);
        }
        if ($operation->kind === 'return') {
            $issue = (clone $posted)->where('kind', 'issue')->whereKey($operation->original_issue_id)->lockForUpdate()->first();
            $returned = (clone $posted)->where('original_issue_id', $operation->original_issue_id)->selectRaw('COALESCE(SUM(quantity_units), 0) AS units')
                ->lockForUpdate()->value('units');
            if (! $issue || $issue->movement_date->toDateString() > $day || $operation->quantity_units > $issue->quantity_units - $returned) {
                throw new DomainException('Choose an earlier confirmed dispatch with sufficient quantity still available to return.');
            }
        }
        if ($operation->kind === 'repair_return') {
            $sent = (clone $posted)->where('kind', 'repair_send')->where('destination_warehouse_id', $operation->warehouse_id)
                ->whereDate('movement_date', '<=', $day)->whereKey($operation->original_repair_id)->lockForUpdate()->first();
            if (! $sent) {
                throw new DomainException('Choose the original confirmed repair movement for this item and repair location.');
            }
        }
        if ($operation->business_document_id) {
            $invoice = BusinessDocument::where('company_id', $operation->company_id)->where('type', 'invoice')
                ->whereIn('status', ['posted', 'paid'])->find($operation->business_document_id);
            if (! $invoice) {
                throw new DomainException('Link a posted sales invoice from this company.');
            }
            $this->assertInvoiceQuantity($invoice, $operation);
        }
    }

    public function assertInvoiceQuantity(BusinessDocument $invoice, InventoryOperation $operation): void
    {
        $catalogLines = $invoice->lines()->whereNotNull('product_id')->get(['product_id', 'quantity']);
        if ($catalogLines->isEmpty()) {
            return;
        }
        $billed = SupportedMinor::sum($catalogLines->where('product_id', $operation->product_id)
            ->map(fn ($line) => Money::fromDecimal($line->quantity, 4)));
        if ($billed === 0) {
            throw new DomainException('Choose an invoice that includes this catalog SKU.');
        }
        $company = $operation->company_id;
        $issued = InventoryOperation::where('company_id', $company)->where('product_id', $operation->product_id)
            ->where('kind', 'issue')->where('status', 'posted')->when($operation->exists, fn ($query) => $query->whereKeyNot($operation->id))
            ->where(fn ($query) => $query->where('business_document_id', $invoice->id)->orWhereExists(fn ($release) => $release
                ->from('inventory_dispatch_releases as releases')->join('inventory_valuations as value', 'value.id', '=', 'releases.inventory_valuation_id')
                ->where('releases.company_id', $company)->where('value.company_id', $company)->where('releases.business_document_id', $invoice->id)
                ->whereColumn('value.inventory_operation_id', 'inventory_operations.id')))
            ->when($operation->exists, fn ($query) => $query->lockForUpdate())->get(['id', 'quantity_units']);
        $returned = InventoryOperation::where('company_id', $company)->where('kind', 'return')->where('status', 'posted')
            ->whereIn('original_issue_id', $issued->modelKeys())->when($operation->exists, fn ($query) => $query->lockForUpdate())
            ->pluck('quantity_units');
        $used = SupportedMinor::difference(SupportedMinor::sum($issued->pluck('quantity_units')), SupportedMinor::sum($returned));
        $selfReturned = $operation->status === 'posted'
            ? SupportedMinor::sum(InventoryOperation::where('company_id', $company)->where('kind', 'return')->where('status', 'posted')
                ->where('original_issue_id', $operation->id)->lockForUpdate()->pluck('quantity_units'))
            : 0;
        if (SupportedMinor::sum([$used, $operation->quantity_units, -$selfReturned]) > $billed) {
            throw new DomainException('The dispatch exceeds the remaining invoiced quantity for this catalog SKU.');
        }
    }

    private function serialChanges(Product $product, InventoryOperation $operation): array
    {
        $entries = $operation->serial_entries;
        if (! $product->track_serials) {
            if ($entries !== []) {
                throw new DomainException('This product does not use serial tracking.');
            }

            return [];
        }
        if (count($entries) * 10000 !== $operation->quantity_units || count($entries) > 100) {
            throw new DomainException('Enter one serial number per whole unit, up to 100 units per movement.');
        }
        $keys = array_map(fn (array $entry) => hash('sha256', mb_strtolower($entry['serial_number'])), $entries);
        if (count($keys) !== count(array_unique($keys))) {
            throw new DomainException('Enter each serial number only once.');
        }
        if (in_array($operation->kind, ['supplier_return', BilledSupplierReturns::KIND], true)) {
            app(SupplierStockReturns::class)->assertSerialSources($operation, $keys);
        }
        if ($this->isOutgoing($operation->kind)) {
            $held = app(BilledSupplierReturns::class)->heldStock($operation->company_id, $product->id, $operation->warehouse_id, $operation->id)
                ->lockForUpdate()->get(['serial_entries'])->flatMap(fn ($return) => array_column($return->serial_entries, 'serial_number'));
            if ($held->contains(fn ($serial) => in_array(hash('sha256', mb_strtolower($serial)), $keys, true))) {
                throw new DomainException('A selected serial is reserved for a reviewed supplier credit.');
            }
        }
        $existing = DB::table('inventory_serials')->where('company_id', $operation->company_id)->where('product_id', $product->id)
            ->whereIn('serial_key', $keys)->lockForUpdate()->get()->keyBy('serial_key');
        $newSerials = in_array($operation->kind, ['receipt', 'opening', 'adjust_in'], true);
        $changes = [];
        foreach ($entries as $index => $entry) {
            $key = $keys[$index];
            $current = $existing->get($key);
            if ($newSerials && ! $current) {
                $changes[] = $entry + ['serial_key' => $key, 'warehouse_id' => $operation->warehouse_id];

                continue;
            }
            if ($operation->kind === 'return' && $current && $current->warehouse_id === null &&
                (int) $current->last_operation_id === $operation->original_issue_id) {
                $changes[] = ['id' => $current->id, 'warehouse_id' => $operation->warehouse_id];

                continue;
            }
            if ($this->isOutgoing($operation->kind) && $current && (int) $current->warehouse_id === $operation->warehouse_id
                && ($operation->kind !== 'repair_return' || (int) $current->last_operation_id === $operation->original_repair_id)) {
                $changes[] = ['id' => $current->id, 'warehouse_id' => $operation->destination_warehouse_id];

                continue;
            }
            throw new DomainException('Serial '.$entry['serial_number'].' is already registered or is unavailable for this movement.');
        }

        return $changes;
    }

    private function recordStock(InventoryOperation $operation, array $serials): void
    {
        $units = $operation->quantity_units;
        $quantities = [$operation->warehouse_id => $this->isOutgoing($operation->kind) ? -$units : $units];
        if ($operation->destination_warehouse_id) {
            $quantities[$operation->destination_warehouse_id] = $units;
        }
        foreach ($quantities as $warehouse => $quantity) {
            DB::table('stock_movements')->insert([
                'company_id' => $operation->company_id, 'product_id' => $operation->product_id, 'warehouse_id' => $warehouse,
                'inventory_operation_id' => $operation->id, 'movement_date' => $operation->movement_date->toDateString(), 'type' => $operation->kind,
                'quantity' => Money::toDecimal($quantity, 4), 'quantity_units' => $quantity, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach ($serials as $serial) {
            $changes = ['last_operation_id' => $operation->id, 'updated_at' => now()];
            if (isset($serial['id'])) {
                DB::table('inventory_serials')->where('id', $serial['id'])->update($changes + ['warehouse_id' => $serial['warehouse_id']]);
            } else {
                DB::table('inventory_serials')->insert($changes + $serial + ['company_id' => $operation->company_id,
                    'product_id' => $operation->product_id, 'created_at' => now()]);
            }
        }
    }

    private function isOutgoing(string $kind): bool
    {
        return in_array($kind, ['issue', 'adjust_out', 'supplier_return', BilledSupplierReturns::KIND, ...self::WAREHOUSE_TRANSFERS], true);
    }
}
