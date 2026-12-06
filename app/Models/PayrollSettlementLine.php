<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PayrollSettlementLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['payroll_run_id', 'amount_minor', 'balance_before_minor'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'balance_before_minor' => 'integer'];
    }

    public function run()
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }
}
