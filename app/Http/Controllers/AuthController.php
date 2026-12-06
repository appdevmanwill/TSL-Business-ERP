<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\User;
use App\Services\AuditService;
use App\Services\CompanyBootstrapService;
use App\Services\CompanyContext;
use App\Services\PortalBranding;
use App\Services\SettingService;
use App\Services\TwoFactorService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;

class AuthController extends Controller
{
    private const DUMMY_HASH = '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

    private function registrationEnabled(): bool
    {
        return (bool) app(SettingService::class)->get(null, 'registration_enabled', config('tsl.registration_enabled'));
    }

    public function loginForm(PortalBranding $branding)
    {
        return Inertia::render('Auth/Login', [
            'registrationEnabled' => $this->registrationEnabled(),
            'portalBranding' => $branding->publicProps(),
        ]);
    }

    public function login(Request $request, AuditService $audit, CompanyContext $companies)
    {
        $data = $request->validate(['login' => 'required|string|max:255', 'password' => 'required|string|max:255', 'remember' => 'sometimes|boolean']);
        $key = Str::lower($data['login']).'|'.$request->ip();
        $ipKey = 'login-ip|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5) || RateLimiter::tooManyAttempts($ipKey, 20)) {
            RateLimiter::attempt('audit:login:'.hash('sha256', $key), 1,
                fn () => $audit->record('auth.login.failed', meta: ['outcome' => 'rate_limited'], r: $request), 60);

            return back()->withErrors(['login' => 'Too many attempts. Try again shortly.']);
        }
        $field = filter_var($data['login'], FILTER_VALIDATE_EMAIL) ? 'email' : 'username';
        $user = User::where($field, $data['login'])->first();
        $passwordMatches = Hash::check($data['password'], $user ? $user->password : self::DUMMY_HASH);
        if (! $user || $user->status !== 'active' || ! $passwordMatches) {
            RateLimiter::hit($key, 60);
            RateLimiter::hit($ipKey, 60);
            $audit->record('auth.login.failed', meta: ['outcome' => 'invalid_credentials'], userId: $user?->id, r: $request);

            return back()->withErrors(['login' => 'Invalid credentials or unavailable account.']);
        }
        RateLimiter::clear($key);
        $company = $companies->defaultCompany($user);
        $twoFactor = app(TwoFactorService::class);
        if ($twoFactor->mustChallengeAtLogin($user, $company)) {
            $request->session()->regenerate();
            $request->session()->put([
                'two_factor.login.user_id' => $user->id,
                'two_factor.login.remember' => (bool) ($data['remember'] ?? false),
                'two_factor.login.expires_at' => now()->addMinutes(10)->timestamp,
            ]);
            $audit->record('auth.two_factor.challenged', companyId: $company?->id, userId: $user->id, r: $request);

            return redirect('/two-factor-challenge');
        }

        Auth::login($user, (bool) ($data['remember'] ?? false));
        $request->session()->regenerate();
        $request->session()->forget('company_id');
        $user->update(['last_login_at' => now()]);
        $audit->record('auth.login.succeeded', companyId: $company?->id, userId: $user->id, r: $request);
        Inertia::clearHistory();

        if ($company && $twoFactor->requiresEnrollment($user, $company->id)) {
            return redirect('/profile?two_factor_setup=1')
                ->with('error', 'Your administrator requires Two-Factor Authentication for your account. Complete 2FA setup below to continue.');
        }

        return redirect()->intended($companies->landingPath($user, $company));
    }

    public function registerForm(PortalBranding $branding)
    {
        abort_unless($this->registrationEnabled(), 404);

        return Inertia::render('Auth/Register', ['portalBranding' => $branding->publicProps()]);
    }

    public function register(Request $request)
    {
        abort_unless($this->registrationEnabled(), 404);
        $data = $request->validate([
            'name' => 'required|string|max:255', 'company_name' => 'required|string|max:255',
            'username' => 'required|alpha_dash|max:255|unique:users,username',
            'email' => 'required|email|max:255|unique:users,email', 'password' => 'required|string|min:10|max:255|confirmed',
        ]);
        [$user, $company] = DB::transaction(function () use ($data) {
            $user = User::create(['name' => $data['name'], 'username' => $data['username'], 'email' => $data['email'], 'password' => $data['password'], 'status' => 'active']);
            $company = Company::create(['name' => $data['company_name'], 'legal_name' => $data['company_name'],
                'slug' => Str::slug($data['company_name']).'-'.Str::lower(Str::random(12)), 'email' => $data['email'],
                'country_code' => 'NG', 'base_currency' => 'NGN', 'timezone' => 'Africa/Lagos', 'financial_year_start' => now()->startOfYear()]);
            app(CompanyBootstrapService::class)->bootstrap($company, $user);

            return [$user, $company];
        });
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('company_id', $company->id);
        Inertia::clearHistory();

        return redirect('/dashboard');
    }

    public function forgotForm(PortalBranding $branding)
    {
        return Inertia::render('Auth/ForgotPassword', ['portalBranding' => $branding->publicProps()]);
    }

    public function forgot(Request $request)
    {
        $request->validate(['email' => 'required|email|max:255']);
        Password::sendResetLink($request->only('email'));

        return back()->with('success', 'If the address exists, a reset link has been sent.');
    }

    public function resetForm(Request $request, string $token, PortalBranding $branding)
    {
        return Inertia::render('Auth/ResetPassword', [
            'token' => $token,
            'email' => (string) $request->string('email'),
            'portalBranding' => $branding->publicProps(),
        ]);
    }

    public function reset(Request $request)
    {
        $data = $request->validate(['token' => 'required|string', 'email' => 'required|email|max:255', 'password' => 'required|string|min:10|max:255|confirmed']);
        $status = Password::reset($data, function (User $user, string $password) {
            DB::transaction(function () use ($user, $password) {
                $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            });
            event(new PasswordReset($user));
        });
        if ($status === Password::PASSWORD_RESET) {
            Inertia::clearHistory();
        }

        return $status === Password::PASSWORD_RESET
            ? redirect('/login')->with('success', 'Password reset. Sign in again on your devices.')
            : back()->withErrors(['email' => 'Reset failed or the link has expired.']);
    }

    public function logout(Request $request, AuditService $audit)
    {
        $audit->record('auth.logout', companyId: $request->attributes->get('audit.company_id'), userId: $request->user()->id, r: $request);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        // clearHistory uses the session, so it must follow invalidation.
        Inertia::clearHistory();

        return redirect('/login');
    }
}
