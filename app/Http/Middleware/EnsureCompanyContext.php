<?php

namespace App\Http\Middleware;

use App\Services\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsureCompanyContext
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->user()?->status !== 'active') {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            abort(403, 'This account is unavailable.');
        }
        // A revoked context must still allow logout or an explicitly selected valid company.
        if ($request->is('logout') || $request->is('companies/*/switch')) {
            return $next($request);
        }
        $companyId = (int) $request->session()->get('company_id');
        if ($companyId) {
            abort_unless($request->user()->isCompanyMember($companyId), 403, 'Company access is unavailable.');
        }
        $company = app(CompanyContext::class)->current($request);
        abort_unless($company->active, 403, 'This company is unavailable.');

        return $next($request);
    }
}
