<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ServiceContract extends Model
{
    protected $fillable = ['company_id', 'policy_id', 'project_id', 'claimed_project_id', 'parent_contract_id', 'customer_id', 'income_account_id', 'prepared_by', 'reviewed_by',
        'department_id', 'cost_centre_id', 'cost_code_id',
        'reference', 'allocation_basis', 'status', 'agreed_on', 'starts_on', 'ends_on', 'last_posted_on', 'price_minor', 'billed_minor', 'earned_minor', 'advance_minor', 'reviewed_at', 'review_note'];

    protected function casts(): array
    {
        return ['agreed_on' => 'date:Y-m-d', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'last_posted_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime'];
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function customer()
    {
        return $this->belongsTo(Contact::class, 'customer_id');
    }

    public function obligations()
    {
        return $this->hasMany(ContractObligation::class)->orderBy('id');
    }

    public function movements()
    {
        return $this->hasMany(ContractMovement::class);
    }
}
