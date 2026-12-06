<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaxCode extends Model
{
    protected $fillable = ['company_id', 'name', 'code', 'rate', 'kind', 'output_account_id', 'input_account_id', 'active', 'effective_from', 'effective_to', 'version', 'usage'];

    protected function casts(): array
    {
        return ['rate' => 'decimal:6', 'active' => 'boolean'];
    }
}
