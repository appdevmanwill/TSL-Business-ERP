<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class LabourAllocation extends Model
{
    protected $fillable = ['company_id', 'source_line_id', 'expense_account_id', 'claimed_line_id', 'journal_entry_id', 'reversal_journal_id', 'prepared_by', 'reviewed_by',
        'reversal_requested_by', 'reversed_by', 'starts_on', 'ends_on', 'posting_on', 'reversal_on', 'status', 'reference', 'review_note', 'reversal_reason',
        'source_minor', 'allocated_minor', 'worker_plan'];

    protected $hidden = ['worker_plan', 'claimed_line_id'];

    protected function casts(): array
    {
        return ['worker_plan' => 'array', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'posting_on' => 'date:Y-m-d', 'reversal_on' => 'date:Y-m-d'];
    }
}
