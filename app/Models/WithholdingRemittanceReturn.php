<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class WithholdingRemittanceReturn extends Model
{
    protected $fillable = [
        'company_id', 'remittance_id', 'claimed_remittance_id', 'cash_account_id', 'journal_entry_id', 'returned_on',
        'cash_currency', 'cash_minor', 'evidence_reference', 'claimed_evidence_digest', 'reason', 'status',
        'prepared_by', 'reviewed_by', 'reviewed_at', 'review_note',
        'deduction_minor', 'rate_base_minor', 'book_cash_minor',
    ];

    protected $hidden = ['claimed_evidence_digest'];

    protected function casts(): array
    {
        return ['returned_on' => 'date:Y-m-d', 'cash_minor' => 'integer', 'reviewed_at' => 'datetime',
            'deduction_minor' => 'integer', 'rate_base_minor' => 'integer', 'book_cash_minor' => 'integer'];
    }

    protected static function booted(): void
    {
        self::updating(function (self $record) {
            if ($record->getOriginal('status') !== 'pending' || array_diff(array_keys($record->getDirty()), [
                'status', 'claimed_remittance_id', 'claimed_evidence_digest', 'journal_entry_id', 'reviewed_by', 'reviewed_at', 'review_note', 'updated_at',
            ])) {
                throw new DomainException('Recorded withholding returns are immutable.');
            }
        });
        self::deleting(fn () => throw new DomainException('Recorded withholding returns are immutable.'));
    }

    public function remittance(): BelongsTo
    {
        return $this->belongsTo(WithholdingRemittance::class, 'remittance_id');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
