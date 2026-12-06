<?php

namespace App\Http\Controllers;

use App\Models\AIActivity;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\AIEngineClient;
use App\Services\AuditService;
use App\Services\CompanyContext;
use App\Services\IntegrationKeys;
use App\Services\PortalBranding;
use App\Services\SettingService;
use App\Services\TwoFactorService;
use App\Support\SafeSmtpHost;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AdminController extends Controller
{
    private const SETTING_KEYS = ['default_theme', 'pwa_name', 'menu_configuration', 'locale', 'timezone', 'smtp_host', 'smtp_port', 'smtp_username', 'smtp_password', 'from_email', 'from_name'];

    private const GROUP_KEYS = [
        'general' => ['default_theme'],
        'localization' => ['locale', 'timezone'],
        'pwa' => ['pwa_name', 'menu_configuration'],
        'mail' => ['smtp_host', 'smtp_port', 'smtp_username', 'smtp_password', 'from_email', 'from_name'],
    ];

    public function users(Request $request, CompanyContext $context, TwoFactorService $twoFactor)
    {
        $company = $context->current($request);
        $users = $company->users()->withPivot('status', 'two_factor_required')->with(['roles' => fn ($query) => $query->where('role_user.company_id', $company->id)])->paginate(50);
        $users->through(function (User $user) use ($company, $twoFactor) {
            $user->setAttribute('account_status', $user->status);
            $user->setAttribute('status', $user->pivot->status);
            $user->setAttribute('two_factor_enabled', $user->hasConfirmedTwoFactor());
            $user->setAttribute('two_factor_required', (bool) $user->pivot->two_factor_required);
            $user->setAttribute('two_factor_admin_exempt', $twoFactor->isAdminExempt($user, $company->id));

            return $user;
        });

        return Inertia::render('Admin/Users', [
            'users' => $users,
            'roles' => Role::where('company_id', $company->id)->where('slug', '!=', 'super_admin')->with('permissions')->get(),
            'permissions' => Permission::orderBy('module')->get(),
            'twoFactorPolicy' => $twoFactor->companyPolicy($company->id),
        ]);
    }

    public function user(Request $request, CompanyContext $context, AuditService $audit)
    {
        $company = $context->current($request);
        $data = $request->validate([
            'name' => 'required|string|max:255', 'username' => 'required|alpha_dash|max:255|unique:users,username',
            'email' => 'required|email|max:255|unique:users,email', 'password' => 'required|string|min:10|max:255',
            'role_id' => 'required|integer',
        ]);
        $role = Role::where('company_id', $company->id)->where('slug', '!=', 'super_admin')->with('permissions')->findOrFail($data['role_id']);
        if ($role->slug === 'owner') {
            abort_unless($request->user()->roles()->wherePivot('company_id', $company->id)->where('slug', 'owner')->exists(), 403, 'Only an existing owner may create another owner.');
        }
        // Delegated user administrators cannot grant privileges they do not possess.
        foreach ($role->permissions as $permission) {
            abort_unless($request->user()->hasPermission($company->id, $permission->slug), 403);
        }
        DB::transaction(function () use ($company, $data, $role, $request, $audit) {
            unset($data['role_id']);
            $user = User::create($data + ['status' => 'active']);
            $company->users()->attach($user->id, ['status' => 'active']);
            $user->roles()->attach($role->id, ['company_id' => $company->id]);
            $audit->record('member.created', $user, after: ['role_id' => $role->id, 'status' => 'active'],
                companyId: $company->id, userId: $request->user()->id, r: $request);
        });

        return back()->with('success', 'User created.');
    }

    public function status(Request $request, CompanyContext $context, User $u)
    {
        $company = $context->current($request);
        $exists = DB::table('company_user')->where('company_id', $company->id)->where('user_id', $u->id)->exists();
        abort_unless($exists, 404);
        $data = $request->validate(['status' => 'required|in:active,suspended,banned,inactive']);
        abort_if($u->id === $request->user()->id, 422, 'You cannot change your own membership status.');
        DB::transaction(function () use ($company, $u, $data, $request) {
            // Serialize membership changes to preserve at least one active company owner.
            DB::table('companies')->where('id', $company->id)->lockForUpdate()->first();
            $membership = DB::table('company_user')->where('company_id', $company->id)->where('user_id', $u->id)->first();
            abort_unless($membership, 404);
            $isOwner = $u->roles()->wherePivot('company_id', $company->id)->where('slug', 'owner')->exists();
            foreach ($u->roles()->wherePivot('company_id', $company->id)->with('permissions')->get()->flatMap(fn ($role) => $role->permissions)->pluck('slug')->unique() as $slug) {
                abort_unless($request->user()->hasPermission($company->id, $slug), 403, 'You cannot change access above your permission ceiling.');
            }
            if ($isOwner) {
                abort_unless($request->user()->roles()->wherePivot('company_id', $company->id)->where('slug', 'owner')->exists(), 403, 'Only an existing owner may change owner access.');
            }
            if ($isOwner && $data['status'] !== 'active') {
                $otherOwnerExists = $company->users()->where('users.status', 'active')->wherePivot('status', 'active')
                    ->where('users.id', '!=', $u->id)->whereHas('roles', fn ($query) => $query->where('role_user.company_id', $company->id)->where('slug', 'owner'))->exists();
                abort_unless($otherOwnerExists, 422, 'The last active owner cannot be suspended.');
            }
            $company->users()->updateExistingPivot($u->id, ['status' => $data['status']]);
            app(AuditService::class)->record('member.status_changed', $u, ['status' => $membership->status], $data, [], $company->id, $request->user()->id);
        });

        return back()->with('success', 'Company membership updated.');
    }

    public function settings(Request $request, CompanyContext $context, SettingService $settings)
    {
        $company = $context->current($request);
        $values = [];
        foreach (self::SETTING_KEYS as $key) {
            if ($key === 'smtp_password') {
                $values['smtp_password_configured'] = $settings->get($company->id, $key, '') !== '';
            } else {
                $values[$key] = $settings->get($company->id, $key);
            }
        }
        // Calendar defaults read the authoritative company column, including for
        // older installations that have a redundant timezone setting.
        $values['timezone'] = $company->timezone ?: 'Africa/Lagos';
        $ai = app(AIEngineClient::class);
        $values['ai_mode'] = $ai->effectiveMode($settings->get($company->id, 'ai_mode', 'off'));
        $values['ai_chat_enabled'] = (bool) $settings->get($company->id, 'ai_chat_enabled', true);
        $aiProviderCfg = $ai->companyProviderConfig($company->id);
        $values['ai_provider'] = $aiProviderCfg['provider'];
        $values['ai_model'] = $aiProviderCfg['model'];
        $values['ai_api_key_configured'] = $aiProviderCfg['api_key_configured'];

        $twoFactor = app(TwoFactorService::class);
        $twoFactorPolicy = $twoFactor->companyPolicy($company->id);
        $activeMembers = $company->users()->wherePivot('status', 'active')->get();
        $twoFactorPolicy['enrolled_users_count'] = $activeMembers->filter(fn (User $member) => $member->hasConfirmedTwoFactor())->count();
        $twoFactorPolicy['total_users_count'] = $activeMembers->count();

        return Inertia::render('Admin/Settings', [
            'settings' => $values,
            'global' => $request->user()->isPlatformAdministrator()
                ? ['registration_enabled' => (bool) $settings->get(null, 'registration_enabled', config('tsl.registration_enabled'))] : [],
            'companyRecord' => $company->toArray() + ['logo_url' => $company->logoUrl()],
            'portalBranding' => app(PortalBranding::class)->publicProps(),
            'canManagePortalBranding' => app(PortalBranding::class)->canManage($company, $request->user()),
            'twoFactorPolicy' => $twoFactorPolicy,
            'ocrSettings' => [
                'browser_ocr_enabled' => (bool) $settings->get($company->id, 'browser_ocr_enabled', true),
                'browser_ocr_page_limit' => max(1, min(30, (int) $settings->get($company->id, 'browser_ocr_page_limit', \App\Services\LocalPdfOcr::MAX_PAGES))),
            ],
            'canManagePlatformRegistration' => $request->user()->isPlatformAdministrator(),
            'canManageIntegrationKeys' => IntegrationKeys::canManage($company, $request->user()),
            'aiAvailableModes' => array_values(array_filter(['off', 'chat', 'assist'], fn ($mode) => $ai->effectiveMode($mode) === $mode)),
            'pwaBuild' => is_file(public_path('build/manifest.json')) ? substr(hash_file('sha256', public_path('build/manifest.json')), 0, 16) : null,
            'mailStatus' => [
                'configured' => ! empty($values['smtp_host']) && ! empty($values['smtp_port']) && ! empty($values['from_email'])
                    && (empty($values['smtp_username']) || $values['smtp_password_configured']),
                'transport' => (string) config('mail.default', 'log'),
                'deliveryVerified' => false,
                'testAvailable' => false,
            ],
            'aiPolicy' => [
                'server_mode' => in_array(config('services.ntk_ai.mode'), ['off', 'chat', 'assist'], true) ? config('services.ntk_ai.mode') : 'off',
                'effective_mode' => $values['ai_chat_enabled'] ? $values['ai_mode'] : 'off',
                'provider_configured' => $ai->isProviderConfigured($company->id),
                'paid_fallback_enabled' => (bool) config('services.ntk_ai.allow_paid_fallback', false),
                'activity_count' => AIActivity::where('company_id', $company->id)->count(),
                'providers' => AIEngineClient::FREE_PROVIDERS,
            ],
        ]);
    }

    public function save(Request $request, CompanyContext $context, SettingService $settings, AuditService $audit)
    {
        $company = $context->current($request);
        $data = $request->validate([
            'group' => 'required|in:general,mail,localization,pwa',
            'settings' => 'required|array:'.implode(',', self::SETTING_KEYS),
            'settings.default_theme' => 'sometimes|in:light,dark,system',
            'settings.pwa_name' => 'sometimes|required|string|max:100',
            'settings.menu_configuration' => 'sometimes|array|max:50',
            'settings.menu_configuration.*' => 'array:href,label,visible,order',
            'settings.menu_configuration.*.href' => 'required|string|starts_with:/|max:150',
            'settings.menu_configuration.*.label' => 'required|string|max:60',
            'settings.menu_configuration.*.visible' => 'sometimes|boolean',
            'settings.menu_configuration.*.order' => 'sometimes|integer|min:0|max:100',
            'settings.locale' => 'sometimes|in:en-NG,en-GB,en-US', 'settings.timezone' => 'sometimes|timezone',
            'settings.smtp_host' => 'sometimes|nullable|string|max:255', 'settings.smtp_port' => 'sometimes|integer|min:1|max:65535',
            'settings.smtp_username' => 'sometimes|nullable|string|max:255', 'settings.smtp_password' => 'sometimes|nullable|string|max:1000',
            'settings.from_email' => 'sometimes|email|max:255', 'settings.from_name' => 'sometimes|string|max:100',
        ]);
        if (array_diff(array_keys($data['settings']), self::GROUP_KEYS[$data['group']])) {
            throw ValidationException::withMessages(['settings' => 'These settings do not belong to the selected group.']);
        }
        if (array_key_exists('smtp_host', $data['settings']) && ! SafeSmtpHost::isSafe($data['settings']['smtp_host'])) {
            throw ValidationException::withMessages(['settings.smtp_host' => 'Enter a public SMTP hostname or IP address. Local, private, and internal addresses are not permitted.']);
        }
        DB::transaction(function () use ($company, $settings, $data, $request, $audit) {
            $keys = [];
            foreach ($data['settings'] as $key => $value) {
                if ($key === 'smtp_password' && ($value === null || $value === '')) {
                    continue; // Blank secret fields preserve an existing privately stored credential.
                }
                $settings->set($company->id, $data['group'], $key, $value, $key === 'smtp_password');
                $keys[] = $key;
            }
            if (isset($data['settings']['timezone'])) {
                $company->update(['timezone' => $data['settings']['timezone']]);
            }
            if ($keys) {
                $audit->record('company.settings.updated', $company, meta: ['group' => $data['group'], 'fields' => $keys],
                    companyId: $company->id, userId: $request->user()->id, r: $request);
            }
        });

        return back()->with('success', 'Settings saved.');
    }

    public function ai(Request $request, CompanyContext $context, SettingService $settings, AuditService $audit)
    {
        $company = $context->current($request);
        $providerKeys = array_keys(AIEngineClient::FREE_PROVIDERS);
        $data = $request->validate([
            'ai_mode' => 'required|in:off,chat,assist',
            'ai_chat_enabled' => 'sometimes|boolean',
            'ai_provider' => 'sometimes|in:'.implode(',', $providerKeys),
            'ai_model' => ['sometimes', 'nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9._:\/-]*$/'],
            'ai_api_key' => 'sometimes|nullable|string|max:500',
            'clear_ai_api_key' => 'sometimes|boolean',
        ]);
        if (app(AIEngineClient::class)->effectiveMode($data['ai_mode']) !== $data['ai_mode']) {
            throw ValidationException::withMessages(['ai_mode' => 'This mode is disabled by the server AI policy.']);
        }
        $provider = $data['ai_provider'] ?? (string) $settings->get($company->id, 'ai_provider', 'custom_proxy');
        if ($provider === 'openrouter_free' && ! empty($data['ai_model']) && ! str_ends_with((string) $data['ai_model'], ':free')) {
            throw ValidationException::withMessages(['ai_model' => 'OpenRouter models must end with :free to guarantee $0 usage.']);
        }
        DB::transaction(function () use ($company, $settings, $data, $provider, $request, $audit) {
            $settings->set($company->id, 'ai', 'ai_mode', $data['ai_mode']);
            if (array_key_exists('ai_chat_enabled', $data)) {
                $settings->set($company->id, 'ai', 'ai_chat_enabled', (bool) $data['ai_chat_enabled']);
            }
            if (array_key_exists('ai_provider', $data)) {
                $settings->set($company->id, 'ai', 'ai_provider', $provider);
            }
            if (array_key_exists('ai_model', $data)) {
                $model = $provider === 'custom_proxy'
                    ? ''
                    : ((string) ($data['ai_model'] ?: app(AIEngineClient::class)->defaultModelFor($provider)));
                $settings->set($company->id, 'ai', 'ai_model', $model);
            }
            if (! empty($data['clear_ai_api_key'])) {
                $settings->set($company->id, 'ai', 'ai_api_key', '', true);
            } elseif (isset($data['ai_api_key']) && trim((string) $data['ai_api_key']) !== '') {
                $settings->set($company->id, 'ai', 'ai_api_key', trim((string) $data['ai_api_key']), true);
            }
            $audit->record('company.ai_policy.updated', $company, after: [
                'ai_mode' => $data['ai_mode'],
                'ai_provider' => $provider,
            ], companyId: $company->id, userId: $request->user()->id, r: $request);
        });

        return back()->with('success', 'AI policy saved.');
    }

    public function ocr(Request $request, CompanyContext $context, SettingService $settings, AuditService $audit)
    {
        $company = $context->current($request);
        $data = $request->validate([
            'browser_ocr_enabled' => 'required|boolean',
            'browser_ocr_page_limit' => 'required|integer|min:1|max:30',
        ]);
        DB::transaction(function () use ($company, $settings, $data, $request, $audit) {
            $settings->set($company->id, 'intake', 'browser_ocr_enabled', (bool) $data['browser_ocr_enabled']);
            $settings->set($company->id, 'intake', 'browser_ocr_page_limit', (int) $data['browser_ocr_page_limit']);
            $audit->record('company.ocr_settings.updated', $company, after: $data, companyId: $company->id, userId: $request->user()->id, r: $request);
        });

        return back()->with('success', 'Document & receipt OCR settings saved.');
    }

    public function registration(Request $request, SettingService $settings, AuditService $audit)
    {
        abort_unless($request->user()->isPlatformAdministrator(), 403);
        $data = $request->validate(['registration_enabled' => 'required|boolean']);
        DB::transaction(function () use ($settings, $data, $request, $audit) {
            $enabled = (bool) $data['registration_enabled'];
            $settings->set(null, 'auth', 'registration_enabled', $enabled);
            $audit->record('auth.registration_policy_updated', after: ['enabled' => $enabled], userId: $request->user()->id, r: $request);
        });

        return back()->with('success', 'Platform registration policy saved.');
    }
}
