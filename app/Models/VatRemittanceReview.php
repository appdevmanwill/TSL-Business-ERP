<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;

final class VatRemittanceReview extends Model
{
    protected $fillable = ['company_id', 'journal_entry_id', 'claimed_journal_id', 'cash_account_id', 'receipt_key',
        'period_start', 'paid_on', 'currency', 'amount_minor', 'authority', 'receipt_reference', 'status',
        'prepared_by', 'reviewed_by', 'reviewed_at', 'review_reference'];

    protected $hidden = ['receipt_key', 'claimed_journal_id'];

    protected function casts(): array
    {
        return ['period_start' => 'date:Y-m-d', 'paid_on' => 'date:Y-m-d', 'amount_minor' => 'int', 'reviewed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        self::updating(function (self $review) {
            if ($review->getOriginal('status') !== 'pending' || ! in_array($review->status, ['confirmed', 'declined'], true)
                || array_diff(array_keys($review->getDirty()), ['status', 'reviewed_by', 'reviewed_at', 'review_reference', 'receipt_key', 'claimed_journal_id', 'updated_at'])) {
                throw new DomainException('VAT payment evidence can only record its final review.');
            }
        });
        self::deleting(fn () => throw new DomainException('VAT payment evidence history cannot be deleted.'));
    }

    public function journal()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
