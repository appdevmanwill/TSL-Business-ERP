<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CloseChecklistItem extends Model
{
    protected $fillable = ['accounting_period_id', 'key', 'label', 'completed', 'completed_by', 'completed_at', 'evidence'];

    protected function casts(): array
    {
        return ['completed' => 'boolean', 'completed_at' => 'datetime'];
    }

    public function accountingPeriod()
    {
        return $this->belongsTo(AccountingPeriod::class);
    }
}
