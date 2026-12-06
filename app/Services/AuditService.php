<?php

namespace App\Services;

use App\Models\AuditEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class AuditService
{
    public function record(string $event, ?Model $m = null, array $before = [], array $after = [], array $meta = [], ?int $companyId = null, ?int $userId = null, ?Request $r = null): AuditEvent
    {
        return AuditEvent::create([
            'company_id' => $companyId, 'user_id' => $userId ?? auth()->id(), 'event' => $event,
            'auditable_type' => $m ? get_class($m) : null, 'auditable_id' => $m?->getKey(),
            'ip_address' => $r?->ip() ?? request()?->ip(),
            'user_agent' => mb_substr((string) ($r?->userAgent() ?? request()?->userAgent()), 0, 500) ?: null,
            'before' => $before ?: null, 'after' => $after ?: null, 'metadata' => $meta ?: null,
        ]);
    }
}
