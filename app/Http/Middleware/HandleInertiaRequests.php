<?php

namespace App\Http\Middleware;

use App\Services\CompanyContext;
use App\Services\SettingService;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function handle(Request $request, Closure $next)
    {
        // Browser history contains complete financial props. Encrypt every page and
        // invalidate prior keys whenever an unauthenticated page is loaded.
        Inertia::encryptHistory();
        if (! $request->user() || $request->user()->status !== 'active') {
            Inertia::clearHistory();
        }

        $response = parent::handle($request, $next);
        // This web middleware also covers authenticated JSON, exports, redirects,
        // and errors. Public static assets are served separately by the web server.
        $response->headers->set('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');
        if ($request->routeIs('pwa.manifest')) {
            // Inertia adds its own Vary header. Keep the manifest's cookie
            // dependency as well, since its name follows the selected company.
            $response->setVary(array_unique([...$response->getVary(), 'Cookie']));
        }

        return $response;
    }

    public function share(Request $request): array
    {
        $user = $request->user();
        $company = null;
        $roles = [];
        $permissions = [];
        $menu = [];
        $companyPreferences = ['default_theme' => 'system', 'locale' => 'en-NG'];
        if ($user && $user->status === 'active') {
            $companyId = (int) $request->session()->get('company_id');
            if (! $companyId || $user->isCompanyMember($companyId)) {
                try {
                    $company = app(CompanyContext::class)->current($request);
                    $roles = $user->roles()->wherePivot('company_id', $company->id)->pluck('slug')->values();
                    $permissions = $user->roles()->wherePivot('company_id', $company->id)->with('permissions')->get()->flatMap->permissions->pluck('slug')->unique()->values();
                    $menu = app(SettingService::class)->get($company->id, 'menu_configuration', []);
                    foreach (['default_theme' => ['light', 'dark', 'system'], 'locale' => ['en-NG', 'en-GB', 'en-US']] as $key => $allowed) {
                        $value = app(SettingService::class)->get($company->id, $key);
                        if (in_array($value, $allowed, true)) {
                            $companyPreferences[$key] = $value;
                        }
                    }
                } catch (\RuntimeException) {
                    // An account without active memberships may still log out or recover access.
                }
            }
        }

        return parent::share($request) + [
            'auth' => ['user' => $user?->only(['id', 'name', 'display_name', 'username', 'email', 'phone', 'job_title', 'avatar_path', 'status', 'preferences']),
                'roles' => $roles, 'permissions' => $permissions, 'platform_audit' => $user?->isPlatformAdministrator() ?? false],
            'company' => $company ? $company->only(['id', 'name', 'slug', 'base_currency', 'country_code', 'timezone'])
                + ['logo_url' => $company->logoUrl(), 'today' => $company->localNow()->toDateString()] + $companyPreferences : null,
            'companies' => $user && $user->status === 'active' ? $user->companies()->wherePivot('status', 'active')->where('companies.active', true)->get(['companies.id', 'companies.name', 'companies.slug']) : [],
            'menuConfig' => $menu,
            'flash' => ['success' => fn () => $request->session()->get('success'), 'error' => fn () => $request->session()->get('error'), 'ai_response' => fn () => $request->session()->get('ai_response')],
        ];
    }
}
