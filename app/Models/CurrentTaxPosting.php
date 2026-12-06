<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;

final class CurrentTaxPosting extends Model
{
    protected $fillable = [
        'company_id', 'tax_return_id', 'corrects_id', 'journal_entry_id', 'prepared_by', 'reviewed_by',
        'expense_account_id', 'cit_account_id', 'levy_account_id', 'top_up_account_id', 'basis_start', 'basis_end',
        'posting_on', 'currency', 'exchange_rate', 'cit_minor', 'levy_minor', 'top_up_minor', 'cit_base_minor',
        'levy_base_minor', 'top_up_base_minor', 'status', 'snapshot_sha256', 'reference', 'review_reference', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'basis_start' => 'date:Y-m-d', 'basis_end' => 'date:Y-m-d', 'posting_on' => 'date:Y-m-d',
            'exchange_rate' => 'decimal:8', 'reviewed_at' => 'datetime',
            'cit_minor' => 'int', 'levy_minor' => 'int', 'top_up_minor' => 'int',
            'cit_base_minor' => 'int', 'levy_base_minor' => 'int', 'top_up_base_minor' => 'int',
        ];
    }

    protected static function booted(): void
    {
        self::updating(function (self $posting) {
            if ($posting->getOriginal('status') !== 'pending' || ! in_array($posting->status, ['posted', 'declined'], true)
                || array_diff(array_keys($posting->getDirty()), ['status', 'reviewed_by', 'reviewed_at', 'review_reference', 'journal_entry_id', 'updated_at'])) {
                throw new DomainException('Current tax posting evidence can only record its final decision.');
            }
        });
        self::deleting(fn () => throw new DomainException('Current tax posting history cannot be deleted.'));
    }

    public function journal()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
