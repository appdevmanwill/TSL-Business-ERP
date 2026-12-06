<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ProcurementQuoteLine extends Model
{
    protected $fillable = ['procurement_rfq_line_id', 'tax_code_id', 'unit_price_minor', 'tax_rate'];

    protected function casts(): array
    {
        return ['unit_price_minor' => 'integer', 'tax_rate' => 'decimal:6'];
    }
}
