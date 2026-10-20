<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $fillable = ['company_id', 'sku', 'name', 'type', 'sale_price_minor', 'purchase_price_minor', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
