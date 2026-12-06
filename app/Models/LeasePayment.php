<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeasePayment extends Model
{
    protected $fillable = [
        'company_id',
        'cash_account_id', 'paid_on', 'reference', 'status', 'confirmed_receipt_key',
        'amount_minor', 'cash_interest_minor', 'prepared_by', 'reviewed_by', 'reviewed_at',
        'review_reference', 'journal_entry_id',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer', 'cash_interest_minor' => 'integer', 'paid_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime',
        ];
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(LeasePaymentAllocation::class);
    }
}
