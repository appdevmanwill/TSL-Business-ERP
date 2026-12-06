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
        $companyId = (int) $request->session()->get('company_id');
        $request->attributes->set('audit.actor_id', $request->user()?->id);
        $request->attributes->set('audit.company_id', $companyId ?: null);
        if ($request->user()?->status !== 'active') {
            $request->attributes->set('audit.denial_reason', 'account_unavailable');
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            abort(403, 'This account is unavailable.');
        }
        // A revoked context must still allow logout or an explicitly selected valid company.
        if ($request->is('logout') || $request->is('companies/*/switch')) {
            return $next($request);
        }
        if ($companyId) {
            if (! $request->user()->isCompanyMember($companyId)) {
                $request->attributes->set('audit.denial_reason', 'company_access_unavailable');
                abort(403, 'Company access is unavailable.');
            }
        }
        $company = app(CompanyContext::class)->current($request);
        $request->attributes->set('audit.company_id', $company->id);
        abort_unless($company->active, 403, 'This company is unavailable.');

        return $next($request);
    }
}
