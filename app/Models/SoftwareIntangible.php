<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SoftwareIntangible extends Model
{
    protected $fillable = [
        'company_id', 'name', 'origin', 'status', 'reference', 'recognition_basis',
        'criteria_met_on', 'available_on', 'useful_life_months', 'asset_account_id', 'contra_account_id',
        'expense_account_id', 'wip_account_id', 'cost_minor', 'amortised_minor',
        'prepared_by', 'reviewed_by', 'reviewed_at', 'review_reference', 'recognition_journal_id',
        'impairment_minor', 'disposed_on',
    ];

    protected function casts(): array
    {
        return [
            'criteria_met_on' => 'date:Y-m-d', 'available_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime',
            'useful_life_months' => 'integer', 'cost_minor' => 'integer', 'amortised_minor' => 'integer',
            'impairment_minor' => 'integer', 'disposed_on' => 'date:Y-m-d',
        ];
    }

    public function costs(): HasMany
    {
        return $this->hasMany(SoftwareIntangibleCost::class);
    }

    public function amortisations(): HasMany
    {
        return $this->hasMany(SoftwareAmortisation::class);
    }

    public function lifecycleActions(): HasMany
    {
        return $this->hasMany(SoftwareAssetAction::class);
    }
}
