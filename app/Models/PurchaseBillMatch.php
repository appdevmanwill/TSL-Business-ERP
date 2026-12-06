<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class PurchaseBillMatch extends Model
{
    protected $fillable = ['company_id', 'purchase_order_id', 'business_document_id', 'supplier_id', 'invoice_reference', 'active_invoice_key',
        'supplier_invoice_date', 'gross_minor', 'base_gross_minor', 'terms_digest', 'matched_by'];

    protected function casts(): array
    {
        return ['supplier_invoice_date' => 'date:Y-m-d'];
    }

    public function bill()
    {
        return $this->belongsTo(BusinessDocument::class, 'business_document_id');
    }

    public function scopeForOrder(Builder $query, PurchaseOrder $order): Builder
    {
        return $query->where('purchase_bill_matches.company_id', $order->company_id)
            ->where(fn (Builder $matches) => $matches->where('purchase_bill_matches.purchase_order_id', $order->id)
                ->orWhereExists(fn ($allocation) => $allocation->selectRaw('1')->from('purchase_bill_match_orders as allocation')
                    ->whereColumn('allocation.company_id', 'purchase_bill_matches.company_id')
                    ->whereColumn('allocation.purchase_bill_match_id', 'purchase_bill_matches.id')
                    ->where('allocation.purchase_order_id', $order->id)));
    }
}
