<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditEvent extends Model
{
    protected $fillable = ['company_id', 'user_id', 'event', 'auditable_type', 'auditable_id', 'ip_address', 'user_agent', 'before', 'after', 'metadata'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'metadata' => 'array'];
    }
}
