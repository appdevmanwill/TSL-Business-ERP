<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditService;
use App\Services\CompanyContext;
use App\Services\PortalBranding;
use App\Services\SettingService;
use App\Services\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;

class TwoFactorController extends Controller
{
    public function challengeForm(Request $request, PortalBranding $branding)
    {
        $pending = $this->pendingUser($request);
        if (! $pending) {
            return redirect('/login');
        }

        return Inertia::render('Auth/TwoFactorChallenge', [
            'portalBranding' => $branding->publicProps(),
            'accountLabel' => $this->maskEmail($pending->email),
        ]);
    }

    public function verifyChallenge(
        Request $request,
        TwoFactorService $twoFactor,
        AuditService $audit,
        CompanyContext $companies
    ) {
        $pending = $this->pendingUser($request);
        if (! $pending) {
            return redirect('/login')->withErrors(['login' => 'Your sign-in session expired. Please sign in again.']);
        }

        $data = $request->validate([
            'code' => 'nullable|string|max:20',
            'recovery_code' => 'nullable|string|max:40',
        ]);
        $code = trim((string) ($data['code'] ?? ''));
        $recovery = trim((string) ($data['recovery_code'] ?? ''));
        if ($code === '' && $recovery === '') {
            return back()->withErrors(['code' => 'Enter a 6-digit authenticator code or a recovery code.']);
        }

        $rateKey = '2fa:'.$pending->id.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            $audit->record('auth.two_factor.rate_limited', userId: $pending->id, r: $request);

            return back()->withErrors(['code' => 'Too many verification attempts. Wait a minute and try again.']);
        }

        $usedRecovery = false;
        $verified = false;
        if ($recovery !== '') {
            $verified = $twoFactor->verifyRecoveryCode($pending, $recovery);
            $usedRecovery = $verified;
        } else {
            $verified = $twoFactor->verifyCode($pending, $code);
        }

        if (! $verified) {
            RateLimiter::hit($rateKey, 60);
            $audit->record('auth.two_factor.failed', meta: ['method' => $recovery !== '' ? 'recovery_code' : 'totp'], userId: $pending->id, r: $request);

            return back()->withErrors([
                $recovery !== '' ? 'recovery_code' : 'code' => $recovery !== ''
                    ? 'Invalid or already used recovery code.'
                    : 'Invalid or expired 6-digit code. Check your authenticator app and try again.',
            ]);
        }

        RateLimiter::clear($rateKey);
        $remember = (bool) $request->session()->get('two_factor.login.remember', false);
        $request->session()->forget(['two_factor.login.user_id', 'two_factor.login.remember', 'two_factor.login.expires_at']);

        Auth::login($pending, $remember);
        $request->session()->regenerate();
        $request->session()->forget('company_id');
        $pending->update(['last_login_at' => now()]);
        $company = $companies->defaultCompany($pending);
        $audit->record('auth.two_factor.verified', meta: ['method' => $usedRecovery ? 'recovery_code' : 'totp'], companyId: $company?->id, userId: $pending->id, r: $request);
        $audit->record('auth.login.succeeded', companyId: $company?->id, userId: $pending->id, r: $request);
        Inertia::clearHistory();

        $redirect = redirect()->intended($companies->landingPath($pending, $company));
        if ($usedRecovery) {
            return $redirect->with('success', 'Signed in using a single-use recovery code. Remaining codes: '.$twoFactor->remainingRecoveryCodeCount($pending->fresh()).'.');
        }

        return $redirect;
    }

    public function begin(Request $request, CompanyContext $context, TwoFactorService $twoFactor, AuditService $audit)
    {
        $company = $context->current($request);
        if (! $twoFactor->companyEnabled($company->id)) {
            return back()->withErrors(['two_factor' => 'Two-Factor Authentication is currently disabled by your company administrator.']);
        }
        $user = $request->user();
        if ($user->hasConfirmedTwoFactor()) {
            return back()->with('success', 'Two-Factor Authentication is already active on your account.');
        }

        $twoFactor->beginEnrollment($user);
        $audit->record('auth.two_factor.setup_started', companyId: $company->id, userId: $user->id, r: $request);

        return back()->with('success', 'Scan the QR code in your authenticator app and enter the 6-digit code to finish setup.');
    }

    public function confirm(Request $request, CompanyContext $context, TwoFactorService $twoFactor, AuditService $audit)
    {
        $company = $context->current($request);
        if (! $twoFactor->companyEnabled($company->id)) {
            return back()->withErrors(['two_factor' => 'Two-Factor Authentication is currently disabled by your company administrator.']);
        }
        $data = $request->validate(['code' => 'required|string|max:20']);
        $user = $request->user();
        $codes = $twoFactor->confirmEnrollment($user, $data['code']);
        if ($codes === null) {
            return back()->withErrors(['two_factor_code' => 'That 6-digit code did not match. Check your device clock and try the latest code.']);
        }

        $audit->record('auth.two_factor.enabled', companyId: $company->id, userId: $user->id, r: $request);

        return redirect('/profile')
            ->with('two_factor_recovery_codes', $codes)
            ->with('success', 'Two-Factor Authentication is now active. Save your single-use recovery codes somewhere safe.');
    }

    public function cancelSetup(Request $request, TwoFactorService $twoFactor)
    {
        $user = $request->user();
        if (! $user->hasConfirmedTwoFactor() && filled($user->two_factor_secret)) {
            $twoFactor->disable($user);
        }

        return back()->with('success', 'Pending 2FA setup cancelled.');
    }

    public function regenerateRecoveryCodes(Request $request, CompanyContext $context, TwoFactorService $twoFactor, AuditService $audit)
    {
        $company = $context->current($request);
        $data = $request->validate(['current_password' => 'required|string|max:255']);
        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            return back()->withErrors(['two_factor_password' => 'Incorrect current password.']);
        }
        if (! $user->hasConfirmedTwoFactor()) {
            return back()->withErrors(['two_factor' => 'Enable Two-Factor Authentication first.']);
        }

        $codes = $twoFactor->regenerateRecoveryCodes($user);
        $audit->record('auth.two_factor.recovery_codes_regenerated', companyId: $company->id, userId: $user->id, r: $request);

        return back()
            ->with('two_factor_recovery_codes', $codes)
            ->with('success', 'Generated 8 fresh recovery codes. Previous unused codes are no longer valid.');
    }

    public function disable(Request $request, CompanyContext $context, TwoFactorService $twoFactor, AuditService $audit)
    {
        $company = $context->current($request);
        $user = $request->user();
        $data = $request->validate(['current_password' => 'required|string|max:255']);
        if (! Hash::check($data['current_password'], $user->password)) {
            return back()->withErrors(['two_factor_password' => 'Incorrect current password.']);
        }
        if ($twoFactor->isCompulsoryForUser($user, $company->id)) {
            return back()->withErrors(['two_factor' => 'Your administrator requires Two-Factor Authentication on your account. Contact an administrator if you need a reset.']);
        }

        $twoFactor->disable($user);
        $audit->record('auth.two_factor.disabled', companyId: $company->id, userId: $user->id, r: $request);

        return back()->with('success', 'Two-Factor Authentication has been disabled on your account.');
    }

    public function updatePolicy(Request $request, CompanyContext $context, SettingService $settings, AuditService $audit)
    {
        $company = $context->current($request);
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'required_for_non_admins' => 'required|boolean',
        ]);
        $enabled = (bool) $data['enabled'];
        $requiredForNonAdmins = $enabled && (bool) $data['required_for_non_admins'];

        DB::transaction(function () use ($company, $settings, $audit, $request, $enabled, $requiredForNonAdmins) {
            $settings->set($company->id, 'security', 'two_factor_enabled', $enabled);
            $settings->set($company->id, 'security', 'two_factor_required_for_non_admins', $requiredForNonAdmins);
            $audit->record(
                'company.two_factor_policy.updated',
                $company,
                after: ['enabled' => $enabled, 'required_for_non_admins' => $requiredForNonAdmins],
                companyId: $company->id,
                userId: $request->user()->id,
                r: $request
            );
        });

        $message = ! $enabled
            ? 'Two-Factor Authentication disabled for this company. No users will be prompted for 2FA.'
            : ($requiredForNonAdmins
                ? 'Two-Factor Authentication enabled and required for non-admin staff (administrators remain exempt).'
                : 'Two-Factor Authentication enabled as optional for this company.');

        return back()->with('success', $message);
    }

    public function updateUserRequirement(
        Request $request,
        CompanyContext $context,
        User $u,
        TwoFactorService $twoFactor,
        AuditService $audit
    ) {
        $company = $context->current($request);
        $data = $request->validate(['required' => 'required|boolean']);
        $membership = DB::table('company_user')->where('company_id', $company->id)->where('user_id', $u->id)->first();
        abort_unless($membership, 404);
        $this->assertWithinAdminCeiling($request->user(), $u, $company->id);

        if ($twoFactor->isAdminExempt($u, $company->id)) {
            return back()->withErrors(['two_factor' => 'Administrators and company owners are exempt from compulsory 2FA.']);
        }

        $required = (bool) $data['required'];
        DB::transaction(function () use ($company, $u, $membership, $required, $audit, $request) {
            $company->users()->updateExistingPivot($u->id, ['two_factor_required' => $required]);
            $audit->record(
                'member.two_factor_requirement_changed',
                $u,
                before: ['two_factor_required' => (bool) $membership->two_factor_required],
                after: ['two_factor_required' => $required],
                companyId: $company->id,
                userId: $request->user()->id,
                r: $request
            );
        });

        return back()->with('success', $required
            ? 'Compulsory 2FA enabled for '.$u->name.' (applies when company 2FA is enabled).'
            : 'Compulsory 2FA removed for '.$u->name.'.');
    }

    public function adminResetUser(
        Request $request,
        CompanyContext $context,
        User $u,
        TwoFactorService $twoFactor,
        AuditService $audit
    ) {
        $company = $context->current($request);
        $membership = DB::table('company_user')->where('company_id', $company->id)->where('user_id', $u->id)->first();
        abort_unless($membership, 404);
        $this->assertWithinAdminCeiling($request->user(), $u, $company->id);

        DB::transaction(function () use ($company, $u, $twoFactor, $audit, $request) {
            $twoFactor->disable($u);
            $audit->record(
                'member.two_factor_reset',
                $u,
                after: ['two_factor_enabled' => false],
                companyId: $company->id,
                userId: $request->user()->id,
                r: $request
            );
        });

        return back()->with('success', 'Two-Factor Authentication reset for '.$u->name.'.');
    }

    private function assertWithinAdminCeiling(User $actor, User $target, int $companyId): void
    {
        $isOwner = $target->roles()->wherePivot('company_id', $companyId)->where('slug', 'owner')->exists();
        foreach ($target->roles()->wherePivot('company_id', $companyId)->with('permissions')->get()->flatMap(fn ($role) => $role->permissions)->pluck('slug')->unique() as $slug) {
            abort_unless($actor->hasPermission($companyId, $slug), 403, 'You cannot manage security controls above your permission ceiling.');
        }
        if ($isOwner) {
            abort_unless($actor->roles()->wherePivot('company_id', $companyId)->where('slug', 'owner')->exists(), 403, 'Only an existing owner may manage another owner.');
        }
    }

    private function pendingUser(Request $request): ?User
    {
        $userId = $request->session()->get('two_factor.login.user_id');
        $expiresAt = (int) $request->session()->get('two_factor.login.expires_at', 0);
        if (! $userId || $expiresAt < now()->timestamp) {
            $request->session()->forget(['two_factor.login.user_id', 'two_factor.login.remember', 'two_factor.login.expires_at']);

            return null;
        }
        $user = User::find($userId);
        if (! $user || $user->status !== 'active') {
            $request->session()->forget(['two_factor.login.user_id', 'two_factor.login.remember', 'two_factor.login.expires_at']);

            return null;
        }

        return $user;
    }

    private function maskEmail(string $email): string
    {
        if (! str_contains($email, '@')) {
            return $email;
        }
        [$local, $domain] = explode('@', $email, 2);
        $prefix = substr($local, 0, min(2, strlen($local)));

        return $prefix.'***@'.$domain;
    }
}
