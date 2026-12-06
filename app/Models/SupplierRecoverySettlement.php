<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SupplierRecoverySettlement extends Model
{
    protected $fillable = ['company_id', 'supplier_recovery_id', 'bank_account_id', 'target_bill_id', 'journal_entry_id', 'prepared_by',
        'reviewed_by', 'kind', 'status', 'settled_on', 'reference', 'reference_key', 'review_note', 'amount_minor', 'target_minor',
        'exchange_rate', 'base_amount_minor', 'target_base_minor', 'review_sha256', 'reviewed_at'];

    protected function casts(): array
    {
        return ['settled_on' => 'date:Y-m-d', 'amount_minor' => 'integer', 'target_minor' => 'integer',
            'bank_account_id' => 'integer', 'target_bill_id' => 'integer', 'prepared_by' => 'integer',
            'exchange_rate' => 'decimal:8', 'base_amount_minor' => 'integer', 'target_base_minor' => 'integer', 'reviewed_at' => 'datetime'];
    }

    public function targetBill(): BelongsTo
    {
        return $this->belongsTo(BusinessDocument::class, 'target_bill_id');
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }
}
