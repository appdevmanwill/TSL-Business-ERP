<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SoftwareAssetAction extends Model
{
    protected $fillable = [
        'sequence', 'kind', 'status', 'effective_on', 'evidence_reference', 'assessment', 'remaining_life_months',
        'recoverable_minor', 'proceeds_minor', 'impairment_account_id', 'impairment_expense_id', 'cash_account_id',
        'gain_account_id', 'loss_account_id', 'schedule_ends_on', 'amortised_before_minor', 'impairment_before_minor',
        'impairment_after_minor', 'carrying_before_minor', 'carrying_after_minor', 'unimpaired_before_minor',
        'prepared_by', 'reviewed_by', 'reviewed_at', 'review_reference', 'journal_entry_id',
    ];

    protected function casts(): array
    {
        return [
            'effective_on' => 'date:Y-m-d', 'schedule_ends_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime',
            'remaining_life_months' => 'integer', 'recoverable_minor' => 'integer', 'proceeds_minor' => 'integer',
            'amortised_before_minor' => 'integer', 'impairment_before_minor' => 'integer',
            'impairment_after_minor' => 'integer', 'carrying_before_minor' => 'integer',
            'carrying_after_minor' => 'integer', 'unimpaired_before_minor' => 'integer',
        ];
    }
}
