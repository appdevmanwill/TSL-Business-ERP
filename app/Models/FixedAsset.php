<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FixedAsset extends Model
{
    protected $fillable = ['company_id', 'asset_account_id', 'accum_depr_account_id', 'depr_expense_account_id', 'name', 'category', 'serial_number', 'location', 'custodian', 'acquired_on', 'cost_minor', 'residual_value_minor', 'useful_life_months', 'method', 'accumulated_depreciation_minor', 'status', 'disposed_on', 'disposal_proceeds_minor'];

    protected function casts(): array
    {
        return ['acquired_on' => 'date:Y-m-d', 'disposed_on' => 'date:Y-m-d'];
    }

    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
