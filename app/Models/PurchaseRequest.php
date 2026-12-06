<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PurchaseRequest extends Model
{
    protected $fillable = ['company_id', 'supplier_id', 'project_id', 'number', 'requested_on', 'purpose', 'currency', 'exchange_rate',
        'total_minor', 'base_total_minor', 'status', 'requested_by', 'reviewed_by', 'review_limit_minor', 'reviewed_at', 'review_note',
        'withdrawn_at', 'withdrawn_by', 'withdrawal_reason', 'budget_exception_minor', 'budget_exception_ceiling_minor', 'budget_exception_mode',
        'department_id', 'cost_centre_id', 'cost_code_id', 'annual_budget_exceptions', 'procurement_quote_id',
        'replaces_order_id', 'claimed_order_id', 'amendment_reference', 'amendment_basis'];

    protected $hidden = ['amendment_basis', 'claimed_order_id'];

    protected function casts(): array
    {
        return ['requested_on' => 'date:Y-m-d', 'exchange_rate' => 'decimal:8', 'reviewed_at' => 'datetime', 'withdrawn_at' => 'datetime',
            'budget_exception_minor' => 'integer', 'budget_exception_ceiling_minor' => 'integer', 'annual_budget_exceptions' => 'array'];
    }

    public function lines()
    {
        return $this->hasMany(PurchaseRequestLine::class)->orderBy('id');
    }

    public function order()
    {
        return $this->hasOne(PurchaseOrder::class);
    }

    public function replacedOrder()
    {
        return $this->belongsTo(PurchaseOrder::class, 'replaces_order_id');
    }

    public function supplier()
    {
        return $this->belongsTo(Contact::class);
    }

    public function quote()
    {
        return $this->belongsTo(ProcurementQuote::class, 'procurement_quote_id');
    }
}
