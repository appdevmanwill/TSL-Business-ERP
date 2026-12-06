<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Warehouse extends Model
{
    protected $fillable = ['company_id', 'name', 'active', 'repair_only'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'repair_only' => 'boolean'];
    }
}
