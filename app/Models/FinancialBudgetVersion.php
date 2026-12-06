<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class FinancialBudgetVersion extends Model
{
    protected $fillable = ['company_id', 'fiscal_year_id', 'project_id', 'account_id', 'department_id', 'cost_centre_id', 'cost_code_id',
        'scope_key', 'version', 'effective_on', 'amount_minor', 'reference', 'approved_by', 'mode'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'version' => 'integer'];
    }
}
