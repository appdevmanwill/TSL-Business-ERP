<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PayrollLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['employee_id', 'employee_user_id', 'gross_minor', 'deductions_minor', 'net_minor', 'breakdown'];

    protected function casts(): array
    {
        return ['breakdown' => 'array', 'gross_minor' => 'integer', 'deductions_minor' => 'integer', 'net_minor' => 'integer'];
    }

    public function run()
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }
}
