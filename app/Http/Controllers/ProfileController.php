<?php

namespace App\Http\Controllers;

use App\Services\CompanyContext;
use App\Services\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Inertia;

class ProfileController extends Controller
{
    public function edit(Request $request, CompanyContext $context, TwoFactorService $twoFactor)
    {
        $user = $request->user();
        $company = $context->current($request);
        $currentSessionId = $request->session()->getId();
        $sessions = DB::table('sessions')->where('user_id', $user->id)
            ->where('last_activity', '>=', now()->timestamp - (int) config('session.lifetime', 120) * 60)
            ->orderByDesc('last_activity')->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn ($session) => [
                'ip_address' => $session->ip_address,
                'user_agent' => $session->user_agent,
                'last_activity' => $session->last_activity,
                'is_current' => hash_equals($currentSessionId, $session->id),
            ]);

        $policy = $twoFactor->companyPolicy($company->id);
        $pendingEnrollment = ! $user->hasConfirmedTwoFactor() && filled($user->two_factor_secret);
        $setup = null;
        if ($pendingEnrollment && $policy['enabled']) {
            $secret = $twoFactor->decryptedSecret($user);
            if ($secret) {
                $setup = [
                    'secret' => $secret,
                    'otpauth_uri' => $twoFactor->provisioningUri($user, $secret, $company),
                ];
            }
        }

        // Session identifiers are compared only on the server and never sent in props.
        return Inertia::render('Profile/Edit', [
            'sessions' => $sessions,
            'twoFactor' => [
                'company_enabled' => $policy['enabled'],
                'company_requires_non_admins' => $policy['required_for_non_admins'],
                'is_admin_exempt' => $twoFactor->isAdminExempt($user, $company->id),
                'is_compulsory' => $twoFactor->isCompulsoryForUser($user, $company->id),
                'enabled' => $user->hasConfirmedTwoFactor(),
                'pending_enrollment' => $pendingEnrollment && $policy['enabled'],
                'confirmed_at' => $user->two_factor_confirmed_at?->toIso8601String(),
                'remaining_recovery_codes' => $user->hasConfirmedTwoFactor() ? $twoFactor->remainingRecoveryCodeCount($user) : 0,
                'setup' => $setup,
                'recovery_codes' => $request->session()->get('two_factor_recovery_codes'),
            ],
        ]);
    }

    public function update(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => 'required|string|max:255', 'display_name' => 'nullable|string|max:255',
            'username' => 'required|alpha_dash|max:255|unique:users,username,'.$user->id,
            'email' => 'required|email|max:255|unique:users,email,'.$user->id,
            'phone' => 'nullable|string|max:50', 'job_title' => 'nullable|string|max:255',
            'experience_mode' => 'nullable|in:simple,professional', 'theme' => 'nullable|in:light,dark,system',
        ]);
        $preferences = $user->preferences ?? [];
        $preferences['experience_mode'] = $data['experience_mode'] ?? ($preferences['experience_mode'] ?? 'professional');
        $preferences['theme'] = $data['theme'] ?? ($preferences['theme'] ?? 'system');
        unset($data['experience_mode'], $data['theme']);
        $identityChanged = $data['email'] !== $user->email || $data['username'] !== $user->username;
        if ($data['email'] !== $user->email) {
            $user->email_verified_at = null;
        }
        $user->update($data + ['preferences' => $preferences]);
        if ($identityChanged) {
            Inertia::clearHistory();
        }

        return back()->with('success', 'Profile updated.');
    }

    public function password(Request $request)
    {
        $data = $request->validate(['current_password' => 'required|string|max:255', 'password' => 'required|string|min:10|max:255|confirmed']);
        if (! Hash::check($data['current_password'], $request->user()->password)) {
            return back()->withErrors(['current_password' => 'Incorrect password.']);
        }
        DB::transaction(function () use ($request, $data) {
            $request->user()->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->save();
            DB::table('sessions')->where('user_id', $request->user()->id)->where('id', '!=', $request->session()->getId())->delete();
        });
        $request->session()->regenerate();
        Inertia::clearHistory();

        return back()->with('success', 'Password changed. Other device sessions were signed out.');
    }
}
