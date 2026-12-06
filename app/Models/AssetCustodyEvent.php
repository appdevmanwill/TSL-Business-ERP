<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetCustodyEvent extends Model
{
    protected $fillable = [
        'fixed_asset_id', 'employee_id', 'recorded_by', 'action', 'occurred_on',
        'previous_custodian', 'previous_employee_number', 'previous_location',
        'custodian', 'employee_number', 'location', 'reference',
    ];

    protected function casts(): array
    {
        return ['occurred_on' => 'date:Y-m-d'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
