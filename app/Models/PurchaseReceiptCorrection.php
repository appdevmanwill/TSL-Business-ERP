<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PurchaseReceiptCorrection extends Model
{
    protected $fillable = ['company_id', 'purchase_receipt_line_id', 'prepared_by', 'reviewed_by', 'quantity_units', 'status',
        'reference', 'reason', 'review_note', 'reviewed_at'];

    protected function casts(): array
    {
        return ['quantity_units' => 'integer', 'reviewed_at' => 'datetime'];
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function canReview(User $actor, PurchaseReceiptLine $line): bool
    {
        return $this->status === 'pending' && $this->prepared_by !== null
            && $actor->id !== $this->prepared_by && $actor->id !== $line->received_by
            && $actor->hasPermission($this->company_id, 'procurement.approve');
    }
}
