<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReportTemplate extends Model
{
    protected $fillable = ['company_id', 'name', 'slug', 'category', 'definition', 'system', 'active'];

    protected function casts(): array
    {
        return ['definition' => 'array', 'system' => 'boolean', 'active' => 'boolean'];
    }
}
