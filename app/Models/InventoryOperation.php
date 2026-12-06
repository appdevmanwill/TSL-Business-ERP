<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class InventoryOperation extends Model
{
    protected $fillable = ['company_id', 'product_id', 'warehouse_id', 'destination_warehouse_id', 'purchase_receipt_line_id', 'business_document_id',
        'original_issue_id', 'source_receipt_operation_id', 'supplier_bill_allocation_id', 'completed_on', 'number', 'kind', 'status', 'movement_date', 'quantity_units', 'reference', 'destination', 'reason',
        'item_snapshot', 'serial_entries', 'prepared_by', 'reviewed_by', 'reviewed_at', 'review_note', 'receipt_exchange_rate', 'adjustment_cost_minor', 'inventory_dispatch_id',
        'original_repair_id'];

    protected function casts(): array
    {
        return ['movement_date' => 'date:Y-m-d', 'completed_on' => 'date:Y-m-d', 'quantity_units' => 'integer', 'item_snapshot' => 'array', 'serial_entries' => 'array', 'reviewed_at' => 'datetime',
            'warehouse_id' => 'integer', 'destination_warehouse_id' => 'integer', 'original_issue_id' => 'integer', 'source_receipt_operation_id' => 'integer', 'prepared_by' => 'integer',
            'receipt_exchange_rate' => 'decimal:8', 'adjustment_cost_minor' => 'integer', 'business_document_id' => 'integer', 'inventory_dispatch_id' => 'integer',
            'original_repair_id' => 'integer'];
    }

    public function preparer()
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
