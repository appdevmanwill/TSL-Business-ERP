<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaseAccrual extends Model
{
    protected $fillable = [
        'posting_on', 'interest_minor', 'depreciation_minor', 'journal_entry_id',
    ];

    protected function casts(): array
    {
        return [
            'interest_minor' => 'integer', 'depreciation_minor' => 'integer', 'posting_on' => 'date:Y-m-d',
        ];
    }
}
