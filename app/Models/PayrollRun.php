<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PayrollRun extends Model
{
    protected $fillable = ['company_id', 'period_start', 'period_end', 'status', 'gross_minor', 'deductions_minor', 'net_minor'];
}
