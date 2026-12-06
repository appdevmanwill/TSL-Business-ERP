<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ProjectChangeOrder extends Model
{
    protected $fillable = ['contact_id', 'requested_by', 'reviewed_by', 'number', 'status', 'reference', 'active_reference_key', 'evidence_on',
        'effective_on', 'scope_change', 'original_terms', 'proposed_terms', 'review_note', 'reviewed_at'];

    protected $hidden = ['active_reference_key'];

    protected function casts(): array
    {
        return ['original_terms' => 'array', 'proposed_terms' => 'array', 'evidence_on' => 'date:Y-m-d', 'effective_on' => 'date:Y-m-d', 'reviewed_at' => 'datetime'];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function changesBudget(): bool
    {
        return $this->original_terms['budget_minor'] !== $this->proposed_terms['budget_minor']
            || $this->original_terms['budget_exchange_rate'] !== $this->proposed_terms['budget_exchange_rate'];
    }
}
