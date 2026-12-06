<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;

final class ContractAdvanceReview extends Model
{
    protected $fillable = ['company_id', 'service_contract_id', 'payment_id', 'parent_id', 'invoice_id', 'journal_entry_id',
        'prepared_by', 'reviewed_by', 'kind', 'status', 'posting_on', 'amount_minor', 'invoice_fingerprint', 'before_billing',
        'reference', 'reason', 'review_note', 'reviewed_at'];

    protected $hidden = ['invoice_fingerprint'];

    protected function casts(): array
    {
        return ['posting_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime', 'amount_minor' => 'integer', 'before_billing' => 'boolean'];
    }

    protected static function booted(): void
    {
        self::updating(function (self $row) {
            if (! in_array($row->getOriginal('status'), ['pending', 'reserved'], true) || array_diff(array_keys($row->getDirty()), [
                'status', 'journal_entry_id', 'reviewed_by', 'reviewed_at', 'review_note', 'updated_at',
            ])) {
                throw new DomainException('Keep the recorded advance review and prepare a dated correction.');
            }
        });
        self::deleting(fn () => throw new DomainException('Recorded advance reviews are immutable.'));
    }

    public function journal()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function invoice()
    {
        return $this->belongsTo(BusinessDocument::class, 'invoice_id');
    }
}
