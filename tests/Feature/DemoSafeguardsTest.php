<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AIEngineClient;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class DemoSafeguardsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function registration(): array
    {
        return [
            'name' => 'Synthetic Enrollment Tester',
            'company_name' => 'Synthetic Enrollment Company',
            'username' => 'synthetic_enrollment_tester',
            'email' => 'synthetic-enrollment@example.test',
            'password' => 'Synthetic!Password123',
            'password_confirmation' => 'Synthetic!Password123',
        ];
    }

    public function test_fixture_flag_does_not_override_enabled_registration(): void
    {
        config(['tsl.demo_enabled' => true, 'tsl.registration_enabled' => true]);
        app(SettingService::class)->set(null, 'general', 'registration_enabled', true);

        $this->get('/register')->assertOk();
        $this->post('/register', $this->registration())->assertRedirect('/dashboard');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('companies', 1);
    }

    public function test_login_has_normal_presentation_and_security_headers(): void
    {
        config(['tsl.demo_enabled' => true, 'tsl.registration_enabled' => true]);
        app(SettingService::class)->set(null, 'general', 'registration_enabled', true);

        $response = $this->get('/login')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Auth/Login')->where('registrationEnabled', true))
            ->assertDontSeeText('DEMO / SYNTHETIC DATA')
            ->assertDontSeeText('Public registration is closed')
            ->assertHeaderMissing('X-Robots-Tag')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'same-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        self::assertStringContainsString('private', $response->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertTrue($response->viewData('page')['encryptHistory']);
    }

    public function test_non_demo_keeps_existing_registration_and_login_behavior(): void
    {
        config(['tsl.demo_enabled' => false, 'tsl.registration_enabled' => true]);

        $this->get('/login')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Auth/Login')->where('registrationEnabled', true))
            ->assertDontSeeText('DEMO / SYNTHETIC DATA')
            ->assertHeaderMissing('X-Robots-Tag');
        $this->get('/register')->assertOk();
        $this->post('/register', $this->registration())->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs(User::where('username', 'synthetic_enrollment_tester')->firstOrFail());
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('companies', 1);
    }

    public function test_non_demo_still_honors_existing_closed_registration_policy(): void
    {
        config(['tsl.demo_enabled' => false, 'tsl.registration_enabled' => true]);
        app(SettingService::class)->set(null, 'general', 'registration_enabled', false);

        $this->get('/register')->assertNotFound();
        $this->post('/register', $this->registration())->assertNotFound();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_demo_does_not_enable_ai_or_paid_fallback(): void
    {
        Http::fake();
        config(['tsl.demo_enabled' => true, 'services.ntk_ai.mode' => 'off', 'services.ntk_ai.allow_paid_fallback' => false]);

        $this->get('/login')->assertOk();

        self::assertSame('off', app(AIEngineClient::class)->effectiveMode('assist'));
        self::assertFalse(config('services.ntk_ai.allow_paid_fallback'));
        Http::assertNothingSent();
    }
}
