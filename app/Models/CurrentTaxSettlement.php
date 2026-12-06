<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;

final class CurrentTaxSettlement extends Model
{
    protected $fillable = [
        'company_id', 'current_tax_posting_id', 'corrects_id', 'withholding_entry_id', 'offset_account_id', 'fx_account_id',
        'journal_entry_id', 'prepared_by', 'reviewed_by', 'settled_on', 'kind', 'status', 'authority', 'reference', 'reference_key',
        'source_currency', 'functional_currency', 'exchange_rate', 'source_minor', 'source_base_minor', 'cit_minor', 'levy_minor',
        'top_up_minor', 'cit_base_minor', 'levy_base_minor', 'top_up_base_minor', 'review_basis', 'review_reference', 'reviewed_at',
    ];

    protected $hidden = ['reference_key', 'review_basis'];

    protected function casts(): array
    {
        return ['settled_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime', 'exchange_rate' => 'decimal:8', 'review_basis' => 'array',
            'source_minor' => 'int', 'source_base_minor' => 'int', 'cit_minor' => 'int', 'levy_minor' => 'int', 'top_up_minor' => 'int',
            'cit_base_minor' => 'int', 'levy_base_minor' => 'int', 'top_up_base_minor' => 'int'];
    }

    protected static function booted(): void
    {
        self::updating(function (self $settlement) {
            if ($settlement->getOriginal('status') !== 'pending' || ! in_array($settlement->status, ['posted', 'declined'], true)
                || array_diff(array_keys($settlement->getDirty()), ['status', 'journal_entry_id', 'reviewed_by',
                    'review_reference', 'reviewed_at', 'reference_key', 'updated_at'])) {
                throw new DomainException('Current tax settlement evidence can only record its final review.');
            }
        });
        self::deleting(fn () => throw new DomainException('Current tax settlement history cannot be deleted.'));
    }

    public function journal()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function provision()
    {
        return $this->belongsTo(CurrentTaxPosting::class, 'current_tax_posting_id');
    }

    public function original()
    {
        return $this->belongsTo(self::class, 'corrects_id');
    }

    public function corrections()
    {
        return $this->hasMany(self::class, 'corrects_id');
    }
}
