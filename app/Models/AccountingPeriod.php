<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccountingPeriod extends Model
{
    protected $fillable = ['company_id', 'fiscal_year_id', 'name', 'starts_on', 'ends_on', 'status', 'locked_at', 'locked_by'];

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'locked_at' => 'datetime'];
    }

    public function checklist()
    {
        return $this->hasMany(CloseChecklistItem::class);
    }
}
