<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class OemLicenseTerm extends Model
{
    protected $fillable = ['purchase_order_id', 'recorded_by', 'reviewed_by', 'kind', 'status', 'starts_on', 'ends_on',
        'renew_by_on', 'seats', 'evidence_reference', 'review_note', 'reviewed_at'];

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'renew_by_on' => 'date:Y-m-d', 'seats' => 'integer', 'reviewed_at' => 'datetime'];
    }

    public function scopeCovering(Builder $query, string $date): Builder
    {
        return $query->where('starts_on', '<=', $date)->where('ends_on', '>=', $date);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
