<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class TwoFactorAuthenticationTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private function switchUser(User $user): self
    {
        $this->flushSession();

        return $this->actingAs($user);
    }

    private function createStaffMember($company, string $email = 'staff-2fa@example.test'): User
    {
        $staff = User::create([
            'name' => 'Staff Member',
            'username' => 'staff_'.substr(md5($email), 0, 8),
            'email' => $email,
            'password' => 'StaffPassword123!',
            'status' => 'active',
        ]);
        $company->users()->attach($staff->id, ['status' => 'active', 'is_default' => true]);

        $role = Role::create([
            'company_id' => $company->id,
            'name' => 'Sales Clerk',
            'slug' => 'sales-clerk-'.substr(md5($email), 0, 6),
        ]);
        $dashPerm = Permission::where('slug', 'dashboard.view')->first();
        if ($dashPerm) {
            $role->permissions()->attach($dashPerm->id);
        }
        $staff->roles()->attach($role->id, ['company_id' => $company->id]);

        return $staff;
    }

    public function test_two_factor_is_disabled_by_default_and_blocks_setup_until_admin_enables_it(): void
    {
        [$company, $owner] = $this->companyFixture();
        $service = app(TwoFactorService::class);

        $this->assertFalse($service->companyEnabled($company->id));
        $this->assertSame(['enabled' => false, 'required_for_non_admins' => false], $service->companyPolicy($company->id));
        $this->assertFalse($service->requiresEnrollment($owner, $company->id));

        $this->get('/admin/settings')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('twoFactorPolicy.enabled', false)
                ->where('twoFactorPolicy.required_for_non_admins', false)
            );

        $this->post('/profile/two-factor/begin')
            ->assertRedirect()
            ->assertSessionHasErrors(['two_factor']);

        $this->assertNull($owner->fresh()->two_factor_secret);
    }

    public function test_admin_can_require_2fa_for_non_admins_while_admin_remains_exempt(): void
    {
        [$company, $owner] = $this->companyFixture();
        $staff = $this->createStaffMember($company);

        // Admin enables company 2FA and marks it compulsory for non-admin staff
        $this->put('/admin/settings/two-factor', [
            'enabled' => true,
            'required_for_non_admins' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Owner/Admin is EXEMPT and still reaches /dashboard & /admin/settings without setting up 2FA
        $this->get('/dashboard')->assertOk();
        $this->get('/admin/settings')->assertOk();

        // Non-admin staff member IS forced to /profile?two_factor_setup=1 on login & middleware
        $this->switchUser($staff);
        $this->get('/dashboard')->assertRedirect('/profile?two_factor_setup=1');
        $this->get('/profile')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('twoFactor.company_enabled', true)
                ->where('twoFactor.is_admin_exempt', false)
                ->where('twoFactor.is_compulsory', true)
                ->where('twoFactor.enabled', false)
            );

        // Staff completes enrollment with a valid RFC 6238 TOTP code
        $this->post('/profile/two-factor/begin')->assertRedirect()->assertSessionHasNoErrors();
        $service = app(TwoFactorService::class);
        $secret = $service->decryptedSecret($staff->fresh());
        $this->assertNotNull($secret);
        $this->assertArrayNotHasKey('two_factor_secret', $staff->fresh()->toArray());
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $staff->fresh()->toArray());

        $code = $service->currentCodeForSecret($secret);
        $confirmResp = $this->post('/profile/two-factor/confirm', ['code' => $code]);
        $confirmResp->assertRedirect('/profile')->assertSessionHasNoErrors();
        $recoveryCodes = session('two_factor_recovery_codes');
        $this->assertIsArray($recoveryCodes);
        $this->assertCount(8, $recoveryCodes);
        $this->assertTrue($staff->fresh()->hasConfirmedTwoFactor());

        // Now staff can access /dashboard freely
        $this->get('/dashboard')->assertOk();

        // Compulsory staff member cannot self-disable 2FA
        $this->delete('/profile/two-factor', ['current_password' => 'StaffPassword123!'])
            ->assertRedirect()
            ->assertSessionHasErrors(['two_factor']);
        $this->assertTrue($staff->fresh()->hasConfirmedTwoFactor());
    }

    public function test_login_challenge_enforces_totp_replay_protection_recovery_codes_and_admin_disable(): void
    {
        [$company, $owner] = $this->companyFixture();
        $staff = $this->createStaffMember($company, 'challenge-staff@example.test');
        $service = app(TwoFactorService::class);

        $this->put('/admin/settings/two-factor', [
            'enabled' => true,
            'required_for_non_admins' => false,
        ])->assertRedirect();

        // Staff enrolls voluntarily
        $this->switchUser($staff);
        $secret = $service->beginEnrollment($staff);
        $initialCode = $service->currentCodeForSecret($secret, time() - 30);
        $recoveryCodes = $service->confirmEnrollment($staff, $initialCode);
        $this->assertCount(8, $recoveryCodes);

        // Log out and sign in with password -> redirected to /two-factor-challenge (not authenticated yet)
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();

        $this->post('/login', [
            'login' => $staff->email,
            'password' => 'StaffPassword123!',
        ])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();

        $this->get('/two-factor-challenge')->assertOk();

        // Wrong code rejected
        $this->post('/two-factor-challenge', ['code' => '000000'])
            ->assertRedirect()
            ->assertSessionHasErrors(['code']);
        $this->assertGuest();

        // Valid current TOTP code succeeds
        $freshCode = $service->currentCodeForSecret($secret, time());
        $this->post('/two-factor-challenge', ['code' => $freshCode])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($staff);

        // Replay protection: reusing the exact same code within the same 30s step fails
        $this->post('/logout');
        $this->post('/login', [
            'login' => $staff->email,
            'password' => 'StaffPassword123!',
        ])->assertRedirect('/two-factor-challenge');

        $this->post('/two-factor-challenge', ['code' => $freshCode])
            ->assertRedirect()
            ->assertSessionHasErrors(['code']);
        $this->assertGuest();

        // Single-use recovery code succeeds and is consumed immediately
        $this->post('/two-factor-challenge', ['recovery_code' => $recoveryCodes[0]])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($staff);
        $this->assertSame(7, $service->remainingRecoveryCodeCount($staff->fresh()));

        // Reusing the same recovery code fails
        $this->post('/logout');
        $this->post('/login', [
            'login' => $staff->email,
            'password' => 'StaffPassword123!',
        ])->assertRedirect('/two-factor-challenge');
        $this->post('/two-factor-challenge', ['recovery_code' => $recoveryCodes[0]])
            ->assertRedirect()
            ->assertSessionHasErrors(['recovery_code']);
        $this->assertGuest();

        // Admin disables company 2FA -> staff logs straight in with ZERO 2FA prompt
        $this->switchUser($owner);
        $this->put('/admin/settings/two-factor', [
            'enabled' => false,
            'required_for_non_admins' => false,
        ])->assertRedirect();

        $this->post('/logout');
        $this->post('/login', [
            'login' => $staff->email,
            'password' => 'StaffPassword123!',
        ])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($staff);
    }

    public function test_admin_can_require_2fa_per_non_admin_user_and_reset_2fa_but_cannot_force_admins(): void
    {
        [$company, $owner] = $this->companyFixture();
        $staffA = $this->createStaffMember($company, 'staff-a@example.test');
        $staffB = $this->createStaffMember($company, 'staff-b@example.test');

        // Enable 2FA globally as optional
        $this->put('/admin/settings/two-factor', [
            'enabled' => true,
            'required_for_non_admins' => false,
        ])->assertRedirect();

        // Require 2FA specifically for staffA only
        $this->put('/admin/users/'.$staffA->id.'/two-factor-required', ['required' => true])
            ->assertRedirect()->assertSessionHasNoErrors();

        // Cannot force 2FA on owner/admin
        $this->put('/admin/users/'.$owner->id.'/two-factor-required', ['required' => true])
            ->assertRedirect()->assertSessionHasErrors(['two_factor']);

        // staffA is required to set up 2FA; staffB is NOT required
        $this->switchUser($staffA)->get('/dashboard')->assertRedirect('/profile?two_factor_setup=1');
        $this->switchUser($staffB)->get('/dashboard')->assertOk();

        // Enroll staffA, then Admin resets staffA's 2FA
        $service = app(TwoFactorService::class);
        $secret = $service->beginEnrollment($staffA);
        $service->confirmEnrollment($staffA, $service->currentCodeForSecret($secret));
        $this->assertTrue($staffA->fresh()->hasConfirmedTwoFactor());

        // Non-admin staffB cannot reset staffA's 2FA or update company policy
        $this->switchUser($staffB)->delete('/admin/users/'.$staffA->id.'/two-factor')->assertForbidden();
        $this->switchUser($staffB)->put('/admin/settings/two-factor', ['enabled' => false, 'required_for_non_admins' => false])->assertForbidden();

        // Owner resets staffA's 2FA
        $this->switchUser($owner)->delete('/admin/users/'.$staffA->id.'/two-factor')
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($staffA->fresh()->hasConfirmedTwoFactor());
        $this->assertTrue(DB::table('audit_events')->where('event', 'member.two_factor_reset')->exists());
    }
}
