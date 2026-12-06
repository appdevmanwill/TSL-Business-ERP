<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $fillable = ['company_id', 'sku', 'name', 'type', 'sale_price_minor', 'purchase_price_minor', 'active', 'track_stock', 'track_serials', 'reorder_units'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'track_stock' => 'boolean', 'track_serials' => 'boolean', 'reorder_units' => 'integer', 'specific_costing' => 'boolean'];
    }
}
