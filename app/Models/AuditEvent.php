<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;

class AuditEvent extends Model
{
    protected $fillable = ['company_id', 'user_id', 'event', 'auditable_type', 'auditable_id', 'ip_address', 'user_agent', 'before', 'after', 'metadata'];

    protected static function booted(): void
    {
        $reject = static fn () => throw new DomainException('Audit history is append-only.');
        static::updating($reject);
        static::deleting($reject);
    }

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'metadata' => 'array'];
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
