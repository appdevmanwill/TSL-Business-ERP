<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;

final class TaxFilingPack extends Model
{
    protected $fillable = [
        'company_id', 'tax_return_id', 'supersedes_id', 'kind', 'authority', 'authority_key', 'period_start', 'period_end', 'as_of',
        'snapshot', 'snapshot_sha256', 'status', 'reference', 'prepared_by', 'reviewed_by', 'reviewed_at', 'review_reference',
        'receipt_reference', 'receipt_key', 'receipt_date', 'receipt_recorded_at', 'receipt_recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array', 'period_start' => 'date:Y-m-d', 'period_end' => 'date:Y-m-d', 'as_of' => 'date:Y-m-d',
            'reviewed_at' => 'datetime', 'receipt_date' => 'date:Y-m-d', 'receipt_recorded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        self::updating(function (self $pack) {
            $dirty = array_keys($pack->getDirty());
            $decision = $pack->getOriginal('status') === 'pending' && in_array($pack->status, ['approved', 'declined'], true)
                && ! array_diff($dirty, ['status', 'reviewed_by', 'reviewed_at', 'review_reference', 'updated_at']);
            $receipt = $pack->getOriginal('status') === 'approved' && $pack->getOriginal('receipt_key') === null && $pack->receipt_key
                && ! array_diff($dirty, ['receipt_reference', 'receipt_key', 'receipt_date', 'receipt_recorded_at', 'receipt_recorded_by', 'updated_at']);
            if (! $decision && ! $receipt) {
                throw new DomainException('Only a final review or the first receipt may be appended to a filing workbook.');
            }
        });
        self::deleting(fn () => throw new DomainException('Tax filing workbooks cannot be deleted.'));
    }
}
