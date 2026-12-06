<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PurchaseOrder extends Model
{
    protected $fillable = ['company_id', 'purchase_request_id', 'number', 'issued_on', 'issued_by', 'closed_at', 'closed_by', 'close_reason'];

    protected function casts(): array
    {
        return ['issued_on' => 'date:Y-m-d', 'closed_at' => 'datetime'];
    }

    public function requisition()
    {
        return $this->belongsTo(PurchaseRequest::class, 'purchase_request_id');
    }

    public function receipts()
    {
        return $this->hasMany(PurchaseReceipt::class);
    }

    public function amendments()
    {
        return $this->hasMany(PurchaseRequest::class, 'replaces_order_id');
    }
}
