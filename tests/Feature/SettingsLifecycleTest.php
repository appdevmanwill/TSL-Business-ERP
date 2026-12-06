<?php

namespace Tests\Feature;

use App\Http\Middleware\ApplyRuntimeSettings;
use App\Models\AIActivity;
use App\Models\Company;
use App\Models\Setting;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\SettingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

final class SettingsLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    private function fixture(): array
    {
        $owner = User::create(['name' => 'Synthetic Settings Owner', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => 'Synthetic!Password123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Settings Company', 'slug' => Str::lower(Str::random(12)),
            'base_currency' => 'NGN', 'timezone' => 'Africa/Lagos']);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);

        return [$owner, $company];
    }

    public function test_localization_persists_and_company_calendar_changes_without_relabeling_ledger_dates(): void
    {
        $this->travelTo(Carbon::parse('2026-10-21T00:30:00Z'));
        $processTimezone = config('app.timezone');
        [$owner, $company] = $this->fixture();
        $this->actingAs($owner)->withSession(['company_id' => $company->id])->from('/admin/settings');
        $this->put('/admin/settings', ['group' => 'localization', 'settings' => [
            'locale' => 'en-US', 'timezone' => 'America/Los_Angeles',
        ]])->assertRedirect('/admin/settings')->assertSessionHasNoErrors();
        self::assertSame('America/Los_Angeles', $company->fresh()->timezone);
        self::assertSame('2026-10-20', $company->fresh()->localNow()->toDateString());
        $this->get('/reports')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('to', '2026-10-20')->where('company.today', '2026-10-20')
            ->where('company.locale', 'en-US')->where('company.timezone', 'America/Los_Angeles'));
        $this->get('/admin/settings')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('settings.timezone', 'America/Los_Angeles')->where('settings.locale', 'en-US'));
        self::assertSame(0, DB::table('journal_entries')->count());
        self::assertSame($processTimezone, config('app.timezone'), 'Company preferences must not mutate the process timezone.');
    }

    public function test_invalid_locale_timezone_and_mixed_setting_groups_do_not_partially_save(): void
    {
        [$owner, $company] = $this->fixture();
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);
        foreach ([
            ['group' => 'localization', 'settings' => ['locale' => 'xx-unsupported', 'timezone' => 'UTC']],
            ['group' => 'localization', 'settings' => ['locale' => 'en-NG', 'timezone' => 'Invalid/Timezone']],
            ['group' => 'general', 'settings' => ['default_theme' => 'dark', 'smtp_host' => 'synthetic.example.test']],
        ] as $payload) {
            $this->put('/admin/settings', $payload)->assertSessionHasErrors();
            self::assertSame(0, Setting::where('company_id', $company->id)->count());
            self::assertSame('Africa/Lagos', $company->fresh()->timezone);
        }
    }

    public function test_appearance_and_locale_are_tenant_scoped_and_personal_preferences_are_preserved(): void
    {
        [$owner, $company] = $this->fixture();
        [$other, $second] = $this->fixture();
        $owner->update(['preferences' => ['theme' => 'light', 'experience_mode' => 'simple']]);
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);
        $this->put('/admin/settings', ['group' => 'general', 'settings' => ['default_theme' => 'dark']])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('company.default_theme', 'dark')->where('company.locale', 'en-NG')
            ->where('auth.user.preferences.theme', 'light')->where('auth.user.preferences.experience_mode', 'simple'));
        $this->flushSession();
        $this->actingAs($other)->withSession(['company_id' => $second->id])->get('/dashboard')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('company.default_theme', 'system')->where('company.locale', 'en-NG'));
    }

    public function test_mail_settings_preserve_exact_encrypted_secret_and_never_claim_delivery(): void
    {
        [$owner, $company] = $this->fixture();
        $this->actingAs($owner)->withSession(['company_id' => $company->id])->from('/admin/settings');
        $this->put('/admin/settings', ['group' => 'mail', 'settings' => [
            'smtp_host' => 'smtp.synthetic.example.test', 'smtp_port' => 587, 'smtp_username' => 'synthetic-user',
            'smtp_password' => '1234', 'from_email' => 'synthetic@example.test', 'from_name' => '123',
        ]])->assertRedirect('/admin/settings')->assertSessionHasNoErrors();
        $settings = app(SettingService::class);
        $encrypted = Setting::where('company_id', $company->id)->where('key', 'smtp_password')->sole();
        self::assertTrue($encrypted->encrypted);
        self::assertNotSame('1234', $encrypted->value);
        self::assertSame('1234', $settings->get($company->id, 'smtp_password'));
        self::assertSame('123', $settings->get($company->id, 'from_name'));
        foreach (['', null] as $blank) {
            $this->put('/admin/settings', ['group' => 'mail', 'settings' => ['smtp_password' => $blank]])
                ->assertRedirect()->assertSessionHasNoErrors();
            self::assertSame($encrypted->value, $encrypted->fresh()->value);
        }
        $this->put('/admin/settings', ['group' => 'mail', 'settings' => ['smtp_password' => " 1234 \t"]])
            ->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(" 1234 \t", $settings->get($company->id, 'smtp_password'));
        $this->get('/admin/settings')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->missing('settings.smtp_password')->where('settings.smtp_password_configured', true)
            ->where('mailStatus.configured', true)->where('mailStatus.transport', 'array')
            ->where('mailStatus.deliveryVerified', false)->where('mailStatus.testAvailable', false));
        Http::assertNothingSent();
    }

    public function test_smtp_configuration_and_cached_transport_are_isolated_and_restored_after_request(): void
    {
        [$owner, $company] = $this->fixture();
        $settings = app(SettingService::class);
        $settings->set($company->id, 'mail', 'smtp_host', 'smtp.synthetic.example.test');
        $settings->set($company->id, 'mail', 'smtp_password', 'synthetic-exact-password', true);
        config(['mail.mailers.smtp.host' => 'baseline.example.test', 'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.password' => 'synthetic-baseline', 'mail.default' => 'array']);
        $before = Mail::mailer('smtp'); // Constructs a transport; no connection or message is made.
        $request = Request::create('/dashboard');
        $request->setUserResolver(fn () => $owner);
        $session = app('session')->driver();
        $session->put('company_id', $company->id);
        $request->setLaravelSession($session);
        $during = null;
        app(ApplyRuntimeSettings::class)->handle($request, function () use (&$during) {
            self::assertSame('smtp.synthetic.example.test', config('mail.mailers.smtp.host'));
            self::assertSame('synthetic-exact-password', config('mail.mailers.smtp.password'));
            self::assertSame('array', config('mail.default'));
            $during = Mail::mailer('smtp');

            return response('synthetic');
        });
        self::assertNotSame($before, $during);
        self::assertNotSame($during, Mail::mailer('smtp'));
        self::assertSame('baseline.example.test', config('mail.mailers.smtp.host'));
        self::assertSame('synthetic-baseline', config('mail.mailers.smtp.password'));
    }

    public function test_invalid_smtp_form_does_not_flash_plaintext_secret_into_session(): void
    {
        [$owner, $company] = $this->fixture();
        $this->actingAs($owner)->withSession(['company_id' => $company->id])->from('/admin/settings')
            ->put('/admin/settings', ['group' => 'mail', 'settings' => [
                'smtp_host' => 'smtp.synthetic.example.test', 'smtp_port' => 70000,
                'smtp_password' => 'synthetic-should-never-be-flashed',
            ]])->assertRedirect('/admin/settings')->assertSessionHasErrors('settings.smtp_port')
            ->assertSessionMissing('_old_input.settings.smtp_password')
            ->assertSessionHas('_old_input.settings.smtp_host', 'smtp.synthetic.example.test');
        self::assertSame(0, Setting::where('company_id', $company->id)->count());
    }

    public function test_smtp_runtime_configuration_is_restored_when_downstream_throws(): void
    {
        [$owner, $company] = $this->fixture();
        app(SettingService::class)->set($company->id, 'mail', 'smtp_host', 'smtp.synthetic.example.test');
        config(['mail.mailers.smtp.host' => 'baseline.example.test']);
        $request = Request::create('/dashboard');
        $request->setUserResolver(fn () => $owner);
        $session = app('session')->driver();
        $session->put('company_id', $company->id);
        $request->setLaravelSession($session);
        try {
            app(ApplyRuntimeSettings::class)->handle($request, fn () => throw new RuntimeException('Synthetic downstream failure'));
            self::fail('Expected the downstream exception.');
        } catch (RuntimeException $exception) {
            self::assertSame('Synthetic downstream failure', $exception->getMessage());
        }
        self::assertSame('baseline.example.test', config('mail.mailers.smtp.host'));
    }

    public function test_tenant_smtp_host_cannot_inherit_platform_credentials_or_dsn_url(): void
    {
        [$owner, $company] = $this->fixture();
        app(SettingService::class)->set($company->id, 'mail', 'smtp_host', 'smtp.synthetic.example.test');
        config(['mail.mailers.smtp.host' => 'platform.example.test',
            'mail.mailers.smtp.username' => 'synthetic-platform-user', 'mail.mailers.smtp.password' => 'synthetic-platform-secret',
            'mail.mailers.smtp.url' => 'smtp://synthetic-platform.example.test:587']);
        $request = Request::create('/dashboard');
        $request->setUserResolver(fn () => $owner);
        $session = app('session')->driver();
        $session->put('company_id', $company->id);
        $request->setLaravelSession($session);
        app(ApplyRuntimeSettings::class)->handle($request, function () {
            self::assertSame('smtp.synthetic.example.test', config('mail.mailers.smtp.host'));
            self::assertNull(config('mail.mailers.smtp.url'));
            self::assertNull(config('mail.mailers.smtp.username'));
            self::assertNull(config('mail.mailers.smtp.password'));

            return response('synthetic');
        });
        self::assertSame('platform.example.test', config('mail.mailers.smtp.host'));
        self::assertSame('synthetic-platform-user', config('mail.mailers.smtp.username'));
        self::assertSame('synthetic-platform-secret', config('mail.mailers.smtp.password'));
        self::assertSame('smtp://synthetic-platform.example.test:587', config('mail.mailers.smtp.url'));
    }

    public function test_current_session_is_matched_by_id_even_when_another_device_is_more_recent(): void
    {
        [$owner, $company] = $this->fixture();
        [$other] = $this->fixture();
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);
        $current = session()->getId();
        foreach ([
            [$current, $owner->id, 'Synthetic current', now()->timestamp - 5],
            ['synthetic-newer-device', $owner->id, 'Synthetic other', now()->timestamp],
            ['synthetic-expired-device', $owner->id, 'Synthetic expired', now()->timestamp - 86400],
            ['synthetic-foreign-device', $other->id, 'Synthetic foreign', now()->timestamp],
        ] as [$id, $userId, $agent, $active]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $userId, 'ip_address' => '127.0.0.1',
                'user_agent' => $agent, 'payload' => 'synthetic-private-payload', 'last_activity' => $active]);
        }
        $this->withCookie(config('session.cookie'), $current)->get('/profile')->assertOk()->assertInertia(fn (Assert $page) => $page->has('sessions', 2)
            ->where('sessions.0.user_agent', 'Synthetic other')->where('sessions.0.is_current', false)
            ->where('sessions.1.user_agent', 'Synthetic current')->where('sessions.1.is_current', true)
            ->missing('sessions.0.id')->missing('sessions.0.payload')->missing('sessions.1.id'));
    }

    public function test_ai_diagnostics_use_actual_policy_and_scoped_activity_without_provider_requests(): void
    {
        [$owner, $company] = $this->fixture();
        [$other, $foreign] = $this->fixture();
        config(['services.ntk_ai.mode' => 'off', 'services.ntk_ai.url' => null,
            'services.ntk_ai.token' => null, 'services.ntk_ai.allow_paid_fallback' => false]);
        foreach ([$company->id, $foreign->id] as $companyId) {
            AIActivity::create(['company_id' => $companyId, 'user_id' => $owner->id, 'mode' => 'chat',
                'task_type' => 'synthetic_mock', 'status' => 'failed']);
        }
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);
        $this->get('/admin/settings')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('aiAvailableModes', ['off'])->where('aiPolicy.server_mode', 'off')->where('aiPolicy.effective_mode', 'off')
            ->where('aiPolicy.provider_configured', false)->where('aiPolicy.paid_fallback_enabled', false)
            ->where('aiPolicy.activity_count', 1)->missing('aiPolicy.token')->missing('aiPolicy.url'));
        $this->put('/admin/settings/ai', ['ai_mode' => 'chat', 'ai_chat_enabled' => true])->assertSessionHasErrors('ai_mode');
        self::assertNull(app(SettingService::class)->get($company->id, 'ai_mode'));
        $this->put('/admin/settings/ai', ['ai_mode' => 'off', 'ai_chat_enabled' => false])->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/ai')->assertOk()->assertInertia(fn (Assert $page) => $page->where('mode', 'off'));
        Http::assertNothingSent();
    }

    public function test_company_settings_require_current_tenant_permission_and_cannot_target_a_foreign_company(): void
    {
        [$owner, $company] = $this->fixture();
        [$member, $foreign] = $this->fixture();
        $company->users()->attach($member->id, ['status' => 'active']);
        $this->actingAs($member)->withSession(['company_id' => $company->id]);
        $this->get('/admin/settings')->assertForbidden();
        $this->put('/admin/settings', ['group' => 'general', 'settings' => ['default_theme' => 'dark']])->assertForbidden();
        $this->flushSession();
        $this->actingAs($owner)->withSession(['company_id' => $foreign->id]);
        $this->put('/admin/settings', ['group' => 'general', 'settings' => ['default_theme' => 'dark']])->assertForbidden();
        self::assertSame(0, Setting::count());
    }

    public function test_revoked_company_context_still_allows_logout_and_authorized_company_switch(): void
    {
        [$owner, $company] = $this->fixture();
        [$other, $second] = $this->fixture();
        $second->users()->attach($owner->id, ['status' => 'active']);
        $company->users()->updateExistingPivot($owner->id, ['status' => 'suspended']);
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);
        $this->post('/companies/'.$second->id.'/switch')->assertRedirect('/profile')->assertSessionHas('company_id', $second->id);
        $this->get('/profile')->assertOk();
        $this->withSession(['company_id' => $company->id])->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }
}
