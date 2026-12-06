<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class InventoryDispatch extends Model
{
    protected $fillable = ['company_id', 'number', 'item_count'];

    protected function casts(): array
    {
        return ['item_count' => 'integer'];
    }

    public function operations(): HasMany
    {
        return $this->hasMany(InventoryOperation::class);
    }

    public function firstOperation(): HasOne
    {
        return $this->hasOne(InventoryOperation::class)->oldestOfMany();
    }
}
