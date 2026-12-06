<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeasePeriod extends Model
{
    protected $fillable = [
        'due_on', 'payment_minor', 'opening_minor', 'interest_minor', 'closing_minor',
        'cash_interest_minor', 'paid_minor',
    ];

    protected function casts(): array
    {
        return [
            'payment_minor' => 'integer', 'opening_minor' => 'integer', 'interest_minor' => 'integer', 'closing_minor' => 'integer',
            'cash_interest_minor' => 'integer', 'paid_minor' => 'integer', 'due_on' => 'date:Y-m-d',
        ];
    }
}
