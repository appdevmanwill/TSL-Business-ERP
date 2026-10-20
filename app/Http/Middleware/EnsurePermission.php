<?php

namespace App\Http\Middleware;

use App\Services\CompanyContext;
use Closure;
use Illuminate\Http\Request;

class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $permission)
    {
        abort_unless($request->user(), 401);
        $company = app(CompanyContext::class)->current($request);
        // Tenant role slugs never bypass explicit permissions.
        abort_unless($request->user()->hasPermission($company->id, $permission), 403);

        return $next($request);
    }
}
