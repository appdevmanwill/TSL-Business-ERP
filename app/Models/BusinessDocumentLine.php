<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessDocumentLine extends Model
{
    protected $fillable = ['business_document_id', 'account_id', 'tax_code_id', 'description', 'uom', 'brand', 'quantity',
        'unit_price_minor', 'discount_rate', 'subtotal_minor', 'tax_minor', 'total_minor', 'metadata', 'product_id', 'sku_snapshot', 'source_line_id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'discount_rate' => 'decimal:6', 'metadata' => 'array'];
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function taxCode()
    {
        return $this->belongsTo(TaxCode::class);
    }
}
