<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Employee extends Model
{
    protected $fillable = ['company_id', 'employee_no', 'name', 'email', 'basic_salary_minor', 'active'];
}
