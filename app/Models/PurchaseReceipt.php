<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PurchaseReceipt extends Model
{
    protected $fillable = ['company_id', 'purchase_order_id', 'number', 'received_on', 'reference', 'reference_key', 'received_by'];

    protected function casts(): array
    {
        return ['received_on' => 'date:Y-m-d'];
    }

    public function lines()
    {
        return $this->hasMany(PurchaseReceiptLine::class)->orderBy('id');
    }
}
