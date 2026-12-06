<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    protected $fillable = ['company_id', 'contact_id', 'payment_no', 'direction', 'payment_date', 'currency', 'exchange_rate', 'amount_minor', 'unallocated_minor', 'cash_account_id', 'reference', 'notes', 'status', 'created_by', 'posted_by', 'posted_at', 'metadata'];

    protected function casts(): array
    {
        return ['payment_date' => 'date:Y-m-d', 'exchange_rate' => 'decimal:8', 'posted_at' => 'datetime', 'metadata' => 'array'];
    }

    public function allocations()
    {
        return $this->hasMany(PaymentAllocation::class);
    }
}
