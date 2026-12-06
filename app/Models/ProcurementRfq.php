<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ProcurementRfq extends Model
{
    protected $fillable = ['company_id', 'project_id', 'department_id', 'cost_centre_id', 'cost_code_id', 'number', 'purpose', 'status',
        'requested_on', 'responses_due_on', 'created_by', 'selected_by', 'selected_quote_id', 'selected_at', 'selection_reason'];

    protected function casts(): array
    {
        return ['requested_on' => 'date:Y-m-d', 'responses_due_on' => 'date:Y-m-d', 'selected_at' => 'datetime'];
    }

    public function lines()
    {
        return $this->hasMany(ProcurementRfqLine::class)->orderBy('id');
    }

    public function quotes()
    {
        return $this->hasMany(ProcurementQuote::class);
    }

    public function selectedQuote()
    {
        return $this->belongsTo(ProcurementQuote::class, 'selected_quote_id');
    }

    public function canView(User $actor): bool
    {
        return $actor->hasPermission($this->company_id, 'procurement.view')
            && ($actor->hasPermission($this->company_id, 'procurement.request') || $actor->hasPermission($this->company_id, 'procurement.approve'));
    }
}
