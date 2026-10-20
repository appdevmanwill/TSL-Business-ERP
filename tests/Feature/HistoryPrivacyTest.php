<?php

namespace Tests\Feature;

use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Inertia\SessionKey;
use Tests\TestCase;

final class HistoryPrivacyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function fixture(): array
    {
        $user = User::create(['name' => 'Synthetic Privacy Owner', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => 'Synthetic!Password123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Private Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $user);

        return [$user, $company];
    }

    private function assertPrivateResponse($response): void
    {
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $response->assertHeader('Pragma', 'no-cache')->assertHeader('Expires', '0');
    }

    public function test_all_inertia_history_is_encrypted_and_guest_page_invalidates_previous_history(): void
    {
        $guest = $this->get('/login')->assertOk();
        $this->assertPrivateResponse($guest);
        self::assertTrue($guest->viewData('page')['encryptHistory']);
        self::assertTrue($guest->viewData('page')['clearHistory']);

        [$owner, $company] = $this->fixture();
        $private = $this->actingAs($owner)->withSession(['company_id' => $company->id])->get('/reports')->assertOk();
        $this->assertPrivateResponse($private);
        self::assertTrue($private->viewData('page')['encryptHistory']);
    }

    public function test_successful_login_and_registration_invalidate_prior_account_history(): void
    {
        [$owner] = $this->fixture();
        $this->post('/login', ['login' => $owner->username, 'password' => 'Synthetic!Password123'])
            ->assertRedirect('/dashboard')->assertSessionHas(SessionKey::ClearHistory->value, true);
        $this->assertAuthenticatedAs($owner);
        $dashboard = $this->get('/dashboard')->assertOk();
        self::assertTrue($dashboard->viewData('page')['clearHistory']);
        self::assertTrue($dashboard->viewData('page')['encryptHistory']);

        Auth::logout();
        $this->flushSession();
        $this->post('/register', ['name' => 'Synthetic New Owner', 'company_name' => 'Synthetic New Company',
            'username' => 'synthetic_privacy_new', 'email' => 'synthetic-privacy-new@example.test',
            'password' => 'Synthetic!Password123', 'password_confirmation' => 'Synthetic!Password123'])
            ->assertRedirect('/dashboard')->assertSessionHas(SessionKey::ClearHistory->value, true);
    }

    public function test_logout_invalidates_session_before_queueing_history_invalidation(): void
    {
        [$owner, $company] = $this->fixture();
        $this->actingAs($owner)->withSession(['company_id' => $company->id, 'synthetic_private_value' => 'must be removed']);
        $response = $this->post('/logout')->assertRedirect('/login')
            ->assertSessionMissing('company_id')->assertSessionMissing('synthetic_private_value')
            ->assertSessionHas(SessionKey::ClearHistory->value, true);
        $this->assertPrivateResponse($response);
        $this->assertGuest();
        $login = $this->get('/login')->assertOk();
        self::assertTrue($login->viewData('page')['clearHistory']);
        self::assertNull($login->viewData('page')['props']['auth']['user']);
    }

    public function test_switching_authorized_company_invalidates_history_and_denied_switch_preserves_context(): void
    {
        [$owner, $company] = $this->fixture();
        [$otherOwner, $second] = $this->fixture();
        [$foreignOwner, $foreign] = $this->fixture();
        $second->users()->attach($owner->id, ['status' => 'active']);
        $secondRole = $otherOwner->roles()->wherePivot('company_id', $second->id)->firstOrFail();
        $owner->roles()->attach($secondRole->id, ['company_id' => $second->id]);
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);
        $this->post('/companies/'.$foreign->id.'/switch')->assertForbidden()->assertSessionHas('company_id', $company->id);
        $this->post('/companies/'.$second->id.'/switch')->assertRedirect('/dashboard')
            ->assertSessionHas('company_id', $second->id)->assertSessionHas(SessionKey::ClearHistory->value, true);
        $dashboard = $this->get('/dashboard')->assertOk();
        self::assertTrue($dashboard->viewData('page')['clearHistory']);
        self::assertSame($second->id, $dashboard->viewData('page')['props']['company']['id']);
    }

    public function test_profile_identity_and_password_changes_invalidate_history(): void
    {
        [$owner, $company] = $this->fixture();
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);
        $this->put('/profile', ['name' => $owner->name, 'username' => $owner->username,
            'email' => 'synthetic-changed@example.test'])->assertRedirect()->assertSessionHas(SessionKey::ClearHistory->value, true);
        $this->get('/profile')->assertOk();
        $this->put('/profile/password', ['current_password' => 'Synthetic!Password123',
            'password' => 'Synthetic!Changed123', 'password_confirmation' => 'Synthetic!Changed123'])
            ->assertRedirect()->assertSessionHas(SessionKey::ClearHistory->value, true);
    }

    public function test_password_reset_invalidates_prior_history(): void
    {
        [$owner] = $this->fixture();
        $token = Password::createToken($owner);
        $this->post('/reset-password', ['email' => $owner->email, 'token' => $token,
            'password' => 'Synthetic!Reset123', 'password_confirmation' => 'Synthetic!Reset123'])
            ->assertRedirect('/login')->assertSessionHas(SessionKey::ClearHistory->value, true);
    }

    public function test_exports_json_and_denied_tenant_requests_are_not_browser_cacheable(): void
    {
        [$owner, $company] = $this->fixture();
        [$otherOwner, $foreign] = $this->fixture();
        $foreignDocument = BusinessDocument::create(['company_id' => $foreign->id, 'type' => 'invoice',
            'number' => 'SYNTHETIC-PRIVATE', 'issue_date' => now()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1']);
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);
        foreach (['/reports/explain?metric=revenue', '/reports/management.pdf', '/reports/management.xlsx', '/reports/management.csv'] as $path) {
            $response = $this->get($path)->assertOk();
            $this->assertPrivateResponse($response);
        }
        $denied = $this->get('/documents/view/'.$foreignDocument->id)->assertNotFound();
        $this->assertPrivateResponse($denied);
    }

    public function test_suspended_membership_is_denied_without_private_company_props(): void
    {
        [$owner, $company] = $this->fixture();
        $company->users()->updateExistingPivot($owner->id, ['status' => 'suspended']);
        $response = $this->actingAs($owner)->withSession(['company_id' => $company->id])->get('/reports')->assertForbidden();
        $this->assertPrivateResponse($response);
        $response->assertDontSee($company->name);
    }
}
