<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Employee extends Model
{
    protected $hidden = ['payroll_beneficiary'];

    protected $fillable = ['company_id', 'employee_no', 'name', 'email', 'basic_salary_minor', 'active',
        'user_id', 'housing_minor', 'transport_minor', 'allowance_minor', 'payroll_beneficiary'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'basic_salary_minor' => 'integer', 'housing_minor' => 'integer',
            'transport_minor' => 'integer', 'allowance_minor' => 'integer', 'payroll_beneficiary' => 'encrypted:array'];
    }
}
