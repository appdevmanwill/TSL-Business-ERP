<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;

final class ContractFulfilmentReview extends Model
{
    protected $fillable = ['company_id', 'service_contract_id', 'contract_obligation_id', 'capitalisation_id', 'source_line_id', 'journal_entry_id',
        'prepared_by', 'reviewed_by', 'posting_on', 'status', 'kind', 'reference', 'basis', 'review_note', 'reviewed_at', 'input_minor',
        'transferred_bps', 'before_minor', 'carrying_minor', 'unimpaired_minor'];

    protected function casts(): array
    {
        return ['posting_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime', 'input_minor' => 'integer', 'transferred_bps' => 'integer',
            'before_minor' => 'integer', 'carrying_minor' => 'integer', 'unimpaired_minor' => 'integer'];
    }

    protected static function booted(): void
    {
        self::updating(function (self $row) {
            if ($row->getOriginal('status') !== 'pending' || array_diff(array_keys($row->getDirty()), [
                'status', 'journal_entry_id', 'reviewed_by', 'reviewed_at', 'review_note', 'updated_at',
            ])) {
                throw new DomainException('Reviewed contract cost evidence is immutable.');
            }
        });
        self::deleting(fn () => throw new DomainException('Keep the original contract cost review and record a correction.'));
    }

    public function sourceLine()
    {
        return $this->belongsTo(JournalLine::class, 'source_line_id');
    }

    public function journal()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
