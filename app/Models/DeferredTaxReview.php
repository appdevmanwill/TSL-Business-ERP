<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;

final class DeferredTaxReview extends Model
{
    protected $fillable = ['company_id', 'prior_review_id', 'journal_entry_id', 'prepared_by', 'reviewed_by', 'asset_account_id',
        'liability_account_id', 'expense_account_id', 'oci_account_id', 'equity_account_id', 'reported_on', 'currency', 'status',
        'reference', 'review_reference', 'review_basis', 'reviewed_at'];

    protected $hidden = ['review_basis'];

    protected function casts(): array
    {
        return ['reported_on' => 'date:Y-m-d', 'review_basis' => 'array', 'reviewed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        self::updating(function (self $review) {
            if ($review->getOriginal('status') !== 'pending' || ! in_array($review->status, ['posted', 'declined'], true)
                || array_diff(array_keys($review->getDirty()), ['status', 'journal_entry_id', 'reviewed_by', 'review_reference', 'reviewed_at', 'updated_at'])) {
                throw new DomainException('Deferred tax schedules can only record their final review.');
            }
        });
        self::deleting(fn () => throw new DomainException('Deferred tax review history cannot be deleted.'));
    }

    public function items()
    {
        return $this->hasMany(DeferredTaxItem::class);
    }

    public function journal()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
