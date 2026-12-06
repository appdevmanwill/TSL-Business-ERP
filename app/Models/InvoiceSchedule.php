<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class InvoiceSchedule extends Model
{
    protected $fillable = ['company_id', 'source_document_id', 'claimed_source_id', 'prepared_by', 'reviewed_by', 'reference',
        'reference_key', 'claimed_reference', 'source_digest', 'status', 'interval_months', 'due_days', 'month_end', 'starts_on', 'ends_on', 'next_on',
        'reviewed_at', 'review_note', 'last_error', 'retry_after'];

    protected function casts(): array
    {
        return ['month_end' => 'boolean', 'starts_on' => 'immutable_date:Y-m-d', 'ends_on' => 'immutable_date:Y-m-d',
            'next_on' => 'immutable_date:Y-m-d', 'reviewed_at' => 'datetime', 'retry_after' => 'datetime'];
    }

    public function source()
    {
        return $this->belongsTo(BusinessDocument::class, 'source_document_id');
    }

    public function occurrences()
    {
        return $this->hasMany(InvoiceOccurrence::class);
    }
}
