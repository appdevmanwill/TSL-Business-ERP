<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CompanyLease extends Model
{
    protected $fillable = [
        'company_id', 'supplier_id', 'name', 'category', 'status',
        'currency', 'reference', 'assessment', 'discount_basis', 'discount_percent',
        'interest_cash_class', 'commences_on', 'expires_on', 'rou_account_id', 'contra_account_id',
        'liability_account_id', 'interest_account_id', 'depreciation_account_id', 'clearing_account_id', 'initial_liability_minor',
        'rou_cost_minor', 'initial_adjustment_minor', 'accrued_interest_minor', 'depreciation_minor', 'paid_minor',
        'accrued_through', 'prepared_by', 'reviewed_by', 'reviewed_at', 'review_reference',
        'recognition_journal_id',
    ];

    protected function casts(): array
    {
        return [
            'initial_liability_minor' => 'integer', 'rou_cost_minor' => 'integer', 'initial_adjustment_minor' => 'integer', 'accrued_interest_minor' => 'integer',
            'depreciation_minor' => 'integer', 'paid_minor' => 'integer', 'commences_on' => 'date:Y-m-d', 'expires_on' => 'date:Y-m-d',
            'accrued_through' => 'date:Y-m-d', 'reviewed_at' => 'datetime', 'discount_percent' => 'decimal:6',
        ];
    }

    public function periods(): HasMany
    {
        return $this->hasMany(LeasePeriod::class);
    }

    public function initialCosts(): HasMany
    {
        return $this->hasMany(LeaseInitialCost::class);
    }

    public function accruals(): HasMany
    {
        return $this->hasMany(LeaseAccrual::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(LeasePayment::class);
    }
}
