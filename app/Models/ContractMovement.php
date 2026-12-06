<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class ContractMovement extends Model
{
    protected $fillable = ['contract_obligation_id', 'contract_amendment_id', 'business_document_id', 'journal_entry_id', 'prepared_by', 'reviewed_by', 'kind', 'status',
        'evidence', 'review_note', 'posting_on', 'target_bps', 'amount_minor', 'asset_delta_minor', 'liability_delta_minor', 'review_digest', 'reviewed_at', 'advance_review_id'];

    protected $hidden = ['review_digest'];

    protected function casts(): array
    {
        return ['posting_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime', 'target_bps' => 'integer'];
    }
}
