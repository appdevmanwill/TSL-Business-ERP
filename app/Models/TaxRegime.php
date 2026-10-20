<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaxRegime extends Model
{
    protected $fillable = ['country_code', 'name', 'effective_from', 'effective_to', 'rules', 'active'];

    protected function casts(): array
    {
        return ['effective_from' => 'date:Y-m-d', 'effective_to' => 'date:Y-m-d', 'rules' => 'array', 'active' => 'boolean'];
    }
}
