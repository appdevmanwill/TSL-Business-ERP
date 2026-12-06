<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaseInitialCost extends Model
{
    protected $fillable = [
        'source_line_id', 'claimed_line_id', 'incurred_on', 'amount_minor',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer', 'incurred_on' => 'date:Y-m-d',
        ];
    }
}
