<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PurchaseReceiptLine extends Model
{
    protected $fillable = ['purchase_request_line_id', 'quantity_units'];

    public function confirmedUnits(): int
    {
        return (int) $this->quantity_units - (int) $this->corrected_units - (int) $this->returned_units;
    }

    public static function confirmedQuantityExpression(string $table): string
    {
        return "({$table}.quantity_units - {$table}.corrected_units - {$table}.returned_units)";
    }
}
