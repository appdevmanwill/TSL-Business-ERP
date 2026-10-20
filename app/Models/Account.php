<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Account extends Model
{
    protected $fillable = ['company_id', 'parent_id', 'code', 'name', 'type', 'subtype', 'normal_balance', 'system', 'active', 'metadata'];

    protected function casts(): array
    {
        return ['system' => 'boolean', 'active' => 'boolean', 'metadata' => 'array'];
    }

    public function lines()
    {
        return $this->hasMany(JournalLine::class);
    }
}
