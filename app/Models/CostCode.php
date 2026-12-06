<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class CostCode extends Model
{
    protected $fillable = ['company_id', 'code', 'name', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
