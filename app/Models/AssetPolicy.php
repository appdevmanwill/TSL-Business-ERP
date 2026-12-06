<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssetPolicy extends Model
{
    protected $fillable = ['company_id', 'code', 'name', 'version', 'effective_from', 'useful_life_months', 'method', 'tax_class', 'active'];

    protected function casts(): array
    {
        return ['effective_from' => 'date:Y-m-d', 'active' => 'boolean'];
    }
}
