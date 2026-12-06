<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class WithholdingRule extends Model
{
    protected $fillable = [
        'company_id', 'account_id', 'direction', 'code', 'name', 'authority', 'rate',
        'effective_from', 'effective_to', 'policy_reference', 'approved_by',
    ];

    protected function casts(): array
    {
        return ['rate' => 'decimal:8', 'effective_from' => 'date:Y-m-d', 'effective_to' => 'date:Y-m-d'];
    }
}
