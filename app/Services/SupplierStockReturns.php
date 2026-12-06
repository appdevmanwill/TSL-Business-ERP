<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\InventoryOperation;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceiptLine;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class SupplierStockReturns
{
    public function sourceQuery(int $companyId, int $productId): Builder
    {
        return InventoryOperation::where('inventory_operations.company_id', $companyId)->where('inventory_operations.product_id', $productId)
            ->where('inventory_operations.kind', 'receipt')->where('inventory_operations.status', 'posted')->whereNotNull('inventory_operations.purchase_receipt_line_id');
    }

    public function source(InventoryOperation $operation): InventoryOperation
    {
        return $this->sourceQuery($operation->company_id, $operation->product_id)
            ->lockForUpdate()->findOrFail($operation->source_receipt_operation_id);
    }

    public function eligibleReceipt(InventoryOperation $operation): PurchaseReceiptLine
    {
        $source = $this->source($operation);
        if ($operation->movement_date->lt($source->movement_date) || $source->purchase_receipt_line_id !== $operation->purchase_receipt_line_id) {
            throw new DomainException('Choose the original warehouse receipt and a return date on or after that receipt.');
        }
        $order = $this->lockOrder($operation);
        $line = PurchaseReceiptLine::lockForUpdate()->findOrFail($source->purchase_receipt_line_id);
        $matched = app(ProcurementBillMatcher::class)->matchedQuantities($order, lock: true)[$line->id] ?? 0;
        $returned = InventoryOperation::where('company_id', $operation->company_id)->where('source_receipt_operation_id', $source->id)
            ->whereIn('kind', ['supplier_return', BilledSupplierReturns::KIND])->whereIn('status', ['posted', BilledSupplierReturns::AWAITING])
            ->selectRaw('COALESCE(SUM(quantity_units), 0) AS units')->lockForUpdate()->value('units');
        if ($operation->quantity_units > min($source->quantity_units - $returned, $line->confirmedUnits() - $matched)) {
            throw new DomainException('Return only eligible unbilled stock. Active supplier bill matches or previous returns claim the remaining quantity.');
        }

        return $line;
    }

    public function lockOrder(InventoryOperation $operation): PurchaseOrder
    {
        $orderId = DB::table('purchase_receipts as receipt')->join('purchase_receipt_lines as line', 'line.purchase_receipt_id', '=', 'receipt.id')
            ->where('receipt.company_id', $operation->company_id)->where('line.id', $operation->purchase_receipt_line_id)
            ->value('receipt.purchase_order_id');

        return PurchaseOrder::where('company_id', $operation->company_id)->lockForUpdate()->findOrFail($orderId);
    }

    public function assertSerialSources(InventoryOperation $operation, array $keys): void
    {
        $origin = $this->source($operation);
        $registered = array_map(fn ($serial) => hash('sha256', mb_strtolower($serial['serial_number'])), $origin->serial_entries);
        if (array_diff($keys, $registered) !== []) {
            throw new DomainException('Every returned serial must come from the selected warehouse receipt.');
        }
    }

    public function accrual(InventoryOperation $operation): array
    {
        $entry = DB::table('inventory_valuations')->where('company_id', $operation->company_id)
            ->where('inventory_operation_id', $operation->source_receipt_operation_id)->where('kind', 'receipt')->lockForUpdate()->first();
        if (! $entry) {
            throw new DomainException('Choose a warehouse receipt with a recorded accrual. Pre-cutover receipts require a reconciled opening-stock correction.');
        }
        $used = $this->usedAccrual($entry);
        if ($operation->quantity_units > $entry->quantity_units - $used['units']) {
            throw new DomainException('The source receipt has insufficient unbilled accrual remaining.');
        }

        return ['valuation_id' => (int) $entry->id, 'minor' => $this->accrualShare($entry, $used, $operation->quantity_units)];
    }

    public function usedAccrual(object $entry): array
    {
        $billed = DB::table('inventory_bill_allocations')->where('inventory_valuation_id', $entry->id)
            ->selectRaw('COALESCE(SUM(quantity_units), 0) AS units, COALESCE(SUM(cleared_minor), 0) AS amount')->lockForUpdate()->first();
        $returned = DB::table('inventory_valuations as reduction')->join('inventory_operations as movement', 'movement.id', '=', 'reduction.inventory_operation_id')
            ->where('reduction.company_id', $entry->company_id)->where('reduction.kind', 'supplier_return')
            ->where('movement.source_receipt_operation_id', $entry->inventory_operation_id)
            ->selectRaw('COALESCE(SUM(reduction.quantity_units), 0) AS units, COALESCE(SUM(receipt_relief_minor), 0) AS amount')->lockForUpdate()->first();

        return ['units' => SupportedMinor::difference($billed->units, $returned->units),
            'minor' => SupportedMinor::sum([$billed->amount, $returned->amount])];
    }

    public function accrualShare(object $entry, array $used, int $units): int
    {
        return SupportedMinor::difference(Money::proportion($entry->value_minor, $used['units'] + $units, $entry->quantity_units), $used['minor']);
    }
}
