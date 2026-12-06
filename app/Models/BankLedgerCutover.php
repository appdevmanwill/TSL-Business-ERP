<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class BankLedgerCutover extends Model
{
    protected $fillable = ['company_id', 'source_account_id', 'pending_account_id', 'journal_entry_id', 'prepared_by', 'reviewed_by',
        'effective_on', 'currency', 'status', 'reference', 'pool_balance_minor', 'retained_balance_minor', 'retained_evidence',
        'review_digest', 'review_note', 'reviewed_at'];

    protected $hidden = ['review_digest'];

    protected function casts(): array
    {
        return ['effective_on' => 'date:Y-m-d', 'pool_balance_minor' => 'integer', 'retained_balance_minor' => 'integer', 'reviewed_at' => 'datetime'];
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(BankCutoverAllocation::class)->orderBy('bank_account_id');
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'source_account_id');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
