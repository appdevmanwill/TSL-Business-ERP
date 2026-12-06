<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeasePaymentAllocation extends Model
{
    protected $fillable = [
        'lease_period_id', 'amount_minor', 'cash_interest_minor',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer', 'cash_interest_minor' => 'integer',
        ];
    }
}
