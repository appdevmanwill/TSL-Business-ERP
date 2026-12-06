<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ContractAmendment extends Model
{
    protected $fillable = ['company_id', 'service_contract_id', 'pending_contract_id', 'result_contract_id', 'prepared_by', 'reviewed_by',
        'kind', 'status', 'reference', 'basis', 'effective_on', 'ends_on', 'before_price_minor', 'before_billed_minor', 'before_earned_minor',
        'result_price_minor', 'adjustment_minor', 'review_digest', 'review_note', 'reviewed_at'];

    protected $hidden = ['review_digest'];

    protected function casts(): array
    {
        return ['effective_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime',
            'before_price_minor' => 'integer', 'before_billed_minor' => 'integer', 'before_earned_minor' => 'integer',
            'result_price_minor' => 'integer', 'adjustment_minor' => 'integer'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ContractAmendmentLine::class)->orderBy('id');
    }
}
