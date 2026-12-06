<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Services\AuditService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuditAccessDenial
{
    public function __construct(private AuditService $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($response->getStatusCode() !== 403 || ! $request->route()) {
            return $response;
        }
        $actorId = $request->attributes->get('audit.actor_id') ?? $request->user()?->id;
        if (! $actorId) {
            return $response;
        }

        // The route has finished, so a failed posting transaction cannot roll back its denial event.
        $companyId = $request->attributes->get('audit.company_id');
        $this->audit->record('access.denied', meta: array_filter([
            'route' => $request->route()->uri(),
            'method' => $request->method(),
            'permission' => $request->attributes->get('audit.required_permission'),
            'outcome' => $request->attributes->get('audit.denial_reason'),
        ]), companyId: $companyId && Company::whereKey($companyId)->exists() ? (int) $companyId : null,
            userId: (int) $actorId, r: $request);

        return $response;
    }
}
