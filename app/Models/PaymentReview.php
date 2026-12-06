<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PaymentReview extends Model
{
    protected $fillable = [
        'company_id', 'source_invoice_id', 'prepared_by', 'resolved_by', 'payment_id', 'status',
        'intent', 'snapshot', 'review_sha256', 'resolved_at', 'resolution_note',
    ];

    protected function casts(): array
    {
        return ['intent' => 'array', 'snapshot' => 'array', 'resolved_at' => 'datetime'];
    }

    public function preparer()
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function revision(): string
    {
        return hash('sha256', json_encode([
            $this->id, $this->company_id, $this->source_invoice_id, $this->prepared_by, $this->review_sha256,
        ], JSON_THROW_ON_ERROR));
    }
}
