<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PurchaseRequestLine extends Model
{
    protected $fillable = ['product_id', 'tax_code_id', 'account_id', 'description', 'uom', 'quantity_units', 'unit_price_minor', 'tax_rate'];

    protected function casts(): array
    {
        return ['tax_rate' => 'decimal:6'];
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }
}
