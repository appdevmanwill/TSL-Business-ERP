<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only manual defaults; financial documents keep their own exact rate. */
class CurrencyRate extends Model
{
    protected $fillable = ['company_id', 'base_currency', 'currency', 'rate', 'effective_date', 'description', 'active', 'created_by'];

    protected function casts(): array
    {
        return ['rate' => 'decimal:8', 'effective_date' => 'date:Y-m-d', 'active' => 'boolean'];
    }
}
