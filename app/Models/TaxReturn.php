<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaxReturn extends Model
{
    protected $fillable = ['company_id', 'tax_regime_id', 'type', 'period_start', 'period_end', 'amount_minor', 'status', 'calculation_uuid', 'policy_version', 'calculation'];

    protected function casts(): array
    {
        return ['period_start' => 'date:Y-m-d', 'period_end' => 'date:Y-m-d', 'calculation' => 'array'];
    }
}
