<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PayrollBankFile extends Model
{
    protected $hidden = ['snapshot'];

    protected $fillable = ['company_id', 'payroll_run_id', 'claimed_run_id', 'payroll_bank_layout_id', 'prepared_by', 'reviewed_by',
        'void_requested_by', 'voided_by', 'snapshot', 'reference', 'status', 'sha256', 'amount_minor', 'review_note', 'void_evidence', 'downloaded_at'];

    protected function casts(): array
    {
        return ['snapshot' => 'encrypted:array', 'amount_minor' => 'integer', 'downloaded_at' => 'datetime'];
    }

    public function layout()
    {
        return $this->belongsTo(PayrollBankLayout::class, 'payroll_bank_layout_id');
    }

    public function run()
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }
}
