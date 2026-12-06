<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ProcurementRfqLine extends Model
{
    protected $fillable = ['product_id', 'account_id', 'description', 'uom', 'quantity_units'];

    protected function casts(): array
    {
        return ['quantity_units' => 'integer'];
    }
}
