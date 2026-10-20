<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Attachment;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Services\AIEngineClient;
use App\Services\CompanyBootstrapService;
use App\Services\JournalService;
use App\Services\ReportService;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class SecurityControlsTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $user = User::create(['name' => 'Synthetic Owner', 'username' => Str::random(12),
            'email' => Str::random(12).'@test.local', 'password' => 'Synthetic!Password123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $user);

        return [$user, $company];
    }

    private function document(Company $company): BusinessDocument
    {
        return BusinessDocument::create(['company_id' => $company->id, 'number' => Str::random(12), 'type' => 'invoice',
            'status' => 'draft', 'issue_date' => now()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => 1]);
    }

    public function test_tenant_owner_cannot_mutate_platform_registration(): void
    {
        [$owner, $company] = $this->fixture();
        $this->actingAs($owner)->withSession(['company_id' => $company->id])
            ->put('/admin/settings/registration', ['registration_enabled' => false])->assertForbidden();
        self::assertNull(DB::table('settings')->whereNull('company_id')->where('key', 'registration_enabled')->first());
    }

    public function test_platform_email_allowlist_does_not_grant_unverified_registrations_access(): void
    {
        [$owner] = $this->fixture();
        config(['services.platform.admin_emails' => [$owner->email]]);
        self::assertFalse($owner->isPlatformAdministrator());
        $owner->forceFill(['email_verified_at' => now()])->save();
        self::assertTrue($owner->isPlatformAdministrator());
    }

    public function test_explicit_platform_administrator_can_change_registration(): void
    {
        [$owner, $company] = $this->fixture();
        config(['services.platform.admin_ids' => [(string) $owner->id]]);
        $this->actingAs($owner)->withSession(['company_id' => $company->id])
            ->put('/admin/settings/registration', ['registration_enabled' => false])->assertRedirect();
        self::assertFalse((bool) app(SettingService::class)->get(null, 'registration_enabled', true));
    }

    public function test_generic_settings_reject_ai_and_global_policy_keys(): void
    {
        [$owner, $company] = $this->fixture();
        $this->actingAs($owner)->withSession(['company_id' => $company->id])
            ->put('/admin/settings', ['group' => 'general', 'settings' => ['ai_mode' => 'agent', 'registration_enabled' => false]])
            ->assertSessionHasErrors('settings');
        self::assertSame(0, DB::table('settings')->count());
    }

    public function test_settings_response_excludes_secrets_and_global_configuration(): void
    {
        [$owner, $company] = $this->fixture();
        $settings = app(SettingService::class);
        $settings->set($company->id, 'mail', 'smtp_password', 'synthetic-secret-value', true);
        $settings->set(null, 'general', 'api_secret', 'synthetic-platform-secret', true);
        $this->actingAs($owner)->withSession(['company_id' => $company->id])->get('/admin/settings')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/Settings')->where('settings.smtp_password_configured', true)
                ->missing('settings.smtp_password')->where('global', []));
    }

    public function test_membership_suspension_blocks_existing_session_only_in_that_company(): void
    {
        [$owner, $company] = $this->fixture();
        [$sharedUser, $otherCompany] = $this->fixture();
        $company->users()->attach($sharedUser->id, ['status' => 'active']);
        $this->actingAs($owner)->withSession(['company_id' => $company->id])
            ->put('/admin/users/'.$sharedUser->id.'/status', ['status' => 'suspended'])->assertRedirect();
        self::assertSame('active', $sharedUser->fresh()->status);
        self::assertFalse($sharedUser->isCompanyMember($company->id));
        self::assertTrue($sharedUser->isCompanyMember($otherCompany->id));
        $this->flushSession();
        $this->actingAs($sharedUser)->withSession(['company_id' => $company->id])->get('/dashboard')->assertForbidden();
        $this->withSession(['company_id' => $otherCompany->id])->get('/dashboard')->assertOk();
    }

    public function test_owner_cannot_suspend_self(): void
    {
        [$owner, $company] = $this->fixture();
        $this->actingAs($owner)->withSession(['company_id' => $company->id])
            ->put('/admin/users/'.$owner->id.'/status', ['status' => 'suspended'])->assertUnprocessable();
        self::assertTrue($owner->isCompanyMember($company->id));
    }

    public function test_foreign_and_global_roles_cannot_be_assigned_during_user_creation(): void
    {
        [$owner, $company] = $this->fixture();
        [$other, $foreign] = $this->fixture();
        $role = Role::where('company_id', $foreign->id)->firstOrFail();
        $this->actingAs($owner)->withSession(['company_id' => $company->id])->post('/admin/users', [
            'name' => 'Synthetic User', 'username' => 'synthetic_other', 'email' => 'synthetic-other@test.local',
            'password' => 'Synthetic!Password123', 'role_id' => $role->id,
        ])->assertNotFound();
        self::assertSame(2, User::count());
    }

    public function test_profile_response_does_not_expose_session_ids_or_payloads(): void
    {
        [$owner, $company] = $this->fixture();
        DB::table('sessions')->insert(['id' => 'synthetic-private-session', 'user_id' => $owner->id,
            'ip_address' => '127.0.0.1', 'user_agent' => 'Synthetic Browser', 'payload' => 'synthetic-private-payload', 'last_activity' => time()]);
        $this->actingAs($owner)->withSession(['company_id' => $company->id])->get('/profile')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Profile/Edit')->has('sessions', 1)
                ->missing('sessions.0.id')->missing('sessions.0.payload'));
    }

    public function test_password_change_rotates_remember_token_and_revokes_other_database_sessions(): void
    {
        [$owner, $company] = $this->fixture();
        $owner->forceFill(['remember_token' => 'synthetic-old-token'])->save();
        DB::table('sessions')->insert(['id' => 'synthetic-other-device', 'user_id' => $owner->id,
            'payload' => 'synthetic-data', 'last_activity' => time()]);
        $this->actingAs($owner)->withSession(['company_id' => $company->id])->put('/profile/password', [
            'current_password' => 'Synthetic!Password123', 'password' => 'Synthetic!NewPassword123', 'password_confirmation' => 'Synthetic!NewPassword123',
        ])->assertRedirect();
        self::assertNotSame('synthetic-old-token', $owner->fresh()->remember_token);
        self::assertSame(0, DB::table('sessions')->where('id', 'synthetic-other-device')->count());
    }

    public function test_ai_hard_off_never_calls_provider_and_accounting_remains_available(): void
    {
        [$owner, $company] = $this->fixture();
        config(['services.ntk_ai.mode' => 'off']);
        app(SettingService::class)->set($company->id, 'ai', 'ai_mode', 'assist');
        Http::preventStrayRequests();
        $this->actingAs($owner)->withSession(['company_id' => $company->id])->post('/ai', ['message' => 'Explain synthetic results'])
            ->assertSessionHasErrors('message');
        $this->get('/reports')->assertOk();
        Http::assertNothingSent();
    }

    public function test_ai_timeout_fails_safely_without_ledger_changes_or_secret_logging(): void
    {
        [$owner, $company] = $this->fixture();
        config(['services.ntk_ai.mode' => 'chat', 'services.ntk_ai.url' => 'https://synthetic.test',
            'services.ntk_ai.token' => 'synthetic-server-only-token', 'services.ntk_ai.allow_paid_fallback' => false]);
        app(SettingService::class)->set($company->id, 'ai', 'ai_mode', 'chat');
        $providerAttempts = 0;
        Http::fake(function () use (&$providerAttempts) {
            $providerAttempts++;
            throw new ConnectionException('synthetic-upstream-secret');
        });
        $this->actingAs($owner)->withSession(['company_id' => $company->id])->post('/ai', ['message' => 'Explain synthetic results'])
            ->assertSessionHasErrors('message');
        self::assertSame(0, DB::table('journal_entries')->count());
        self::assertStringNotContainsString('synthetic-upstream-secret', (string) DB::table('ai_activity')->value('response_meta'));
        self::assertSame(1, $providerAttempts);
    }

    public function test_ai_response_discards_tool_calls_and_private_upstream_metadata(): void
    {
        [$owner, $company] = $this->fixture();
        config(['services.ntk_ai.mode' => 'chat', 'services.ntk_ai.url' => 'https://synthetic.test',
            'services.ntk_ai.token' => 'synthetic-server-only-token', 'services.ntk_ai.allow_paid_fallback' => false]);
        Http::fake(['synthetic.test/*' => Http::response(['answer' => 'Synthetic explanation', 'tool_calls' => [['name' => 'post_journal']],
            'secret' => 'synthetic-provider-secret', 'provider' => 'synthetic', 'model' => 'synthetic'])]);
        $result = app(AIEngineClient::class)->ask($company->id, $owner->id, 'chat', 'accounting_chat', ['message' => 'Synthetic question']);
        self::assertTrue($result['untrusted']);
        self::assertArrayNotHasKey('tool_calls', $result);
        self::assertArrayNotHasKey('secret', $result);
        Http::assertSent(fn ($request) => $request['routing']['allow_paid_fallback'] === false && $request['context']['company']['id'] === $company->id);
    }

    public function test_private_attachments_are_tenant_scoped_and_executable_uploads_rejected(): void
    {
        Storage::fake('local');
        [$owner, $company] = $this->fixture();
        [$otherOwner, $otherCompany] = $this->fixture();
        $document = $this->document($company);
        $otherDocument = $this->document($otherCompany);
        $this->actingAs($owner)->withSession(['company_id' => $company->id])->post('/attachments/documents/'.$otherDocument->id, [
            'file' => UploadedFile::fake()->createWithContent('evidence.txt', 'Synthetic evidence'),
        ])->assertNotFound();
        $this->post('/attachments/documents/'.$document->id, ['file' => UploadedFile::fake()->createWithContent('payload.php', '<?php echo 1;')])
            ->assertSessionHasErrors('file');
        $this->postJson('/attachments/documents/'.$document->id, ['file' => UploadedFile::fake()->createWithContent('evidence.txt', 'Synthetic evidence')])->assertCreated();
        $attachment = Attachment::firstOrFail();
        Storage::disk('local')->assertExists($attachment->path);
        $this->get('/attachments/'.$attachment->id.'/download')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->flushSession();
        $this->actingAs($otherOwner)->withSession(['company_id' => $otherCompany->id])
            ->get('/attachments/'.$attachment->id.'/download')->assertNotFound();
    }

    public function test_exports_preserve_untrusted_labels_without_formula_execution(): void
    {
        [$owner, $company] = $this->fixture();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();
        $cash->update(['name' => '=HYPERLINK("https://synthetic.test")']);
        app(JournalService::class)->post($company->id, now()->toDateString(), 'Synthetic capital', [
            ['account_id' => $cash->id, 'debit_minor' => 12300, 'credit_minor' => 0],
            ['account_id' => $equity->id, 'debit_minor' => 0, 'credit_minor' => 12300],
        ], null, null, $owner->id);
        $report = app(ReportService::class);
        $csv = tempnam(sys_get_temp_dir(), 'tsl-sec-csv');
        $xlsx = tempnam(sys_get_temp_dir(), 'tsl-sec-xlsx');
        try {
            $report->csv($company, now()->startOfYear()->toDateString(), now()->toDateString(), $csv);
            self::assertStringContainsString("'=HYPERLINK", file_get_contents($csv));
            $report->xlsx($company, now()->startOfYear()->toDateString(), now()->toDateString(), $xlsx);
            $book = IOFactory::load($xlsx);
            self::assertSame(DataType::TYPE_STRING, $book->getSheetByName('Trial Balance')->getCell('B2')->getDataType());
            self::assertSame($cash->name, $book->getSheetByName('Trial Balance')->getCell('B2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($csv);
            unlink($xlsx);
        }
    }
}
