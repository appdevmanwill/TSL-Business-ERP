<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebhookDelivery extends Model
{
    protected $fillable = ['webhook_id', 'delivery_uuid', 'source_key', 'event', 'payload', 'attempts', 'response_code', 'response_body',
        'status', 'delivered_at', 'next_attempt_at', 'failure_reason'];

    protected $hidden = ['payload', 'response_body'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'delivered_at' => 'datetime', 'next_attempt_at' => 'datetime', 'attempts' => 'integer'];
    }

    public function webhook(): BelongsTo
    {
        return $this->belongsTo(Webhook::class);
    }
}
