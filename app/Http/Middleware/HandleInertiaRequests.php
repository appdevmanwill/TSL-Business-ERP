<?php

namespace App\Http\Middleware;

use App\Services\CompanyContext;
use App\Services\SettingService;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        $user = $request->user();
        $company = null;
        $roles = [];
        $permissions = [];
        $menu = [];
        if ($user && $user->status === 'active') {
            $companyId = (int) $request->session()->get('company_id');
            if (! $companyId || $user->isCompanyMember($companyId)) {
                try {
                    $company = app(CompanyContext::class)->current($request);
                    $roles = $user->roles()->wherePivot('company_id', $company->id)->pluck('slug')->values();
                    $permissions = $user->roles()->wherePivot('company_id', $company->id)->with('permissions')->get()->flatMap->permissions->pluck('slug')->unique()->values();
                    $menu = app(SettingService::class)->get($company->id, 'menu_configuration', []);
                } catch (\RuntimeException) {
                    // An account without active memberships may still log out or recover access.
                }
            }
        }

        return parent::share($request) + [
            'auth' => ['user' => $user?->only(['id', 'name', 'display_name', 'username', 'email', 'phone', 'job_title', 'avatar_path', 'status', 'preferences']), 'roles' => $roles, 'permissions' => $permissions],
            'company' => $company?->only(['id', 'name', 'slug', 'base_currency', 'country_code', 'timezone', 'logo_path']),
            'companies' => $user && $user->status === 'active' ? $user->companies()->wherePivot('status', 'active')->where('companies.active', true)->get(['companies.id', 'companies.name', 'companies.slug']) : [],
            'menuConfig' => $menu,
            'flash' => ['success' => fn () => $request->session()->get('success'), 'error' => fn () => $request->session()->get('error'), 'ai_response' => fn () => $request->session()->get('ai_response')],
        ];
    }
}
