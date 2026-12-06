<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JournalLine extends Model
{
    protected $fillable = ['journal_entry_id', 'account_id', 'branch_id', 'department_id', 'cost_centre_id', 'cost_code_id', 'debit_minor', 'credit_minor', 'memo', 'native_currency', 'native_amount_minor', 'purchase_bill_match_order_id'];

    protected function casts(): array
    {
        return ['native_amount_minor' => 'integer'];
    }

    protected static function booted(): void
    {
        $guard = function (self $line) {
            $ids = array_unique(array_filter([$line->journal_entry_id, $line->getOriginal('journal_entry_id')]));
            if (JournalEntry::whereIn('id', $ids)->where('status', 'posted')->exists()) {
                throw new \DomainException('Posted journal lines are immutable.');
            }
        };
        static::creating($guard);
        static::updating($guard);
        static::deleting($guard);
    }

    public function entry()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }
}
