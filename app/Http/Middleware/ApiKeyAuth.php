<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use App\Models\Company;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ApiKeyAuth
{
    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $token = $request->bearerToken();
        abort_unless(is_string($token) && preg_match('/\Atsl_[0-9a-f]{64}\z/', $token), 401);
        $key = ApiKey::where('token_hash', hash('sha256', $token))->where('active', true)->first();
        abort_unless($key && $key->expires_at?->isFuture(), 401);
        $company = Company::where('active', true)->find($key->company_id);
        abort_unless($company, 401);
        abort_unless(in_array($scope, $key->abilities ?? [], true), 403);

        if (! $key->last_used_at || $key->last_used_at->lt(now()->subMinute())) {
            $key->update(['last_used_at' => now()]);
        }
        $request->attributes->set('integration_company', $company);

        return $next($request);
    }
}
