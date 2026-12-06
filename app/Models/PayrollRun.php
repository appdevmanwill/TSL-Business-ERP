<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayrollRun extends Model
{
    protected $fillable = ['company_id', 'period_start', 'period_end', 'status', 'gross_minor', 'deductions_minor', 'net_minor',
        'payroll_control_id', 'claimed_month', 'posting_on', 'reference', 'summary', 'prepared_by', 'reviewed_by', 'review_note',
        'reviewed_at', 'journal_entry_id', 'reversal_on', 'reversal_reason', 'reversal_requested_by', 'reversal_journal_id', 'reversed_by', 'reversal_history'];

    protected function casts(): array
    {
        return ['summary' => 'array', 'reversal_history' => 'array', 'gross_minor' => 'integer', 'deductions_minor' => 'integer', 'net_minor' => 'integer'];
    }

    public function lines()
    {
        return $this->hasMany(PayrollLine::class);
    }
}
