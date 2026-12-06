<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class FixedAsset extends Model
{
    protected $fillable = ['company_id', 'asset_account_id', 'accum_depr_account_id', 'depr_expense_account_id', 'name', 'category', 'serial_number', 'location', 'custodian', 'acquired_on', 'cost_minor', 'residual_value_minor', 'useful_life_months', 'method', 'accumulated_depreciation_minor', 'status', 'disposed_on', 'disposal_proceeds_minor', 'currency', 'exchange_rate', 'native_cost_minor', 'native_residual_minor', 'acquisition_mode', 'acquisition_line_id', 'policy_snapshot', 'archived_at'];

    protected function casts(): array
    {
        return ['policy_snapshot' => 'array', 'exchange_rate' => 'decimal:8', 'archived_at' => 'datetime', 'acquired_on' => 'date:Y-m-d', 'disposed_on' => 'date:Y-m-d'];
    }

    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function custodyEvents(): HasMany
    {
        return $this->hasMany(AssetCustodyEvent::class);
    }

    public function currentCustody(): HasOne
    {
        return $this->hasOne(AssetCustodyEvent::class)->latestOfMany();
    }
}
