<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\HostingerDemoProvisioner;
use App\Services\DocumentService;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

final class HostingerDemoProvisioningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(new \DateTimeImmutable('2026-10-22 10:00:00 Africa/Lagos'));
        config(['tsl.demo_enabled' => true, 'services.ntk_ai.mode' => 'off',
            'services.ntk_ai.allow_paid_fallback' => false, 'mail.default' => 'array',
            'services.platform.admin_ids' => [], 'services.platform.admin_emails' => []]);
    }

    private function credentials(): array
    {
        $accounts = [];
        foreach (['owner', 'accountant', 'reviewer'] as $role) {
            $accounts[$role] = ['name' => 'Synthetic Demo '.ucfirst($role),
                'username' => 'synthetic-demo-'.$role, 'email' => $role.'@example.test',
                'password' => 'Synthetic-Test-Only!'.$role.'-2026'];
        }

        return ['accounts' => $accounts];
    }

    public function test_fresh_provisioning_hashes_unique_accounts_and_verifies_fixed_ledger_expectations(): void
    {
        $credentials = $this->credentials();
        $result = app(HostingerDemoProvisioner::class)->provision($credentials);
        self::assertSame('PASS', $result['status']);
        self::assertSame('2026-10-22', $result['as_of']);
        self::assertSame(3, User::count());
        self::assertSame(2, Company::count());
        self::assertSame(6, JournalEntry::count());
        self::assertSame(16, DB::table('journal_lines')->count());
        self::assertSame(4, BusinessDocument::where('status', 'draft')->count());
        foreach ($credentials['accounts'] as $key => $account) {
            $user = User::findOrFail($result['accounts'][$key]['id']);
            self::assertNotSame($account['password'], $user->password);
            self::assertTrue(Hash::check($account['password'], $user->password));
            self::assertStringNotContainsString($account['password'], json_encode($result, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString($user->password, json_encode($result, JSON_THROW_ON_ERROR));
        }
        foreach ($result['companies'] as $company) {
            self::assertStringStartsWith('DEMO - ', $company['name']);
            self::assertSame(11612500, $company['ledger']['debit_minor']);
            self::assertSame(11612500, $company['ledger']['credit_minor']);
            self::assertSame(11075000, $company['ledger']['cash_minor']);
            self::assertSame(1000000, $company['ledger']['profit_minor']);
            self::assertTrue($company['ledger']['balance_sheet_balanced']);
            self::assertTrue($company['ledger']['cashflow_reconciled']);
        }
        self::assertFalse((bool) app(SettingService::class)->get(null, 'registration_enabled', true));
        if (DB::getDriverName() === 'sqlite') {
            self::assertSame([], DB::select('PRAGMA foreign_key_check'));
        } else {
            // MySQL validates the real FK constraints during fixture inserts.
            self::assertEquals(1, DB::selectOne('SELECT @@foreign_key_checks AS enabled')->enabled);
        }
    }

    public function test_real_account_logins_tenant_boundaries_and_reviewer_write_denials(): void
    {
        $credentials = $this->credentials();
        $result = app(HostingerDemoProvisioner::class)->provision($credentials);
        $reviewId = $result['companies']['review']['id'];
        $sandboxId = $result['companies']['sandbox']['id'];
        foreach (['owner', 'accountant', 'reviewer'] as $key) {
            $user = User::findOrFail($result['accounts'][$key]['id']);
            $this->post('/login', ['login' => $credentials['accounts'][$key]['username'],
                'password' => $credentials['accounts'][$key]['password']])->assertRedirect('/dashboard');
            $this->assertAuthenticatedAs($user);
            foreach (['/dashboard', '/transactions', '/accounting', '/reports', '/tax'] as $path) {
                $this->get($path)->assertOk();
            }
            if ($key === 'owner') {
                self::assertTrue($user->isCompanyMember($reviewId));
                self::assertTrue($user->isCompanyMember($sandboxId));
                $this->get('/admin/settings')->assertOk();
                $this->get('/admin/users')->assertOk();
            } else {
                $ownId = $key === 'accountant' ? $sandboxId : $reviewId;
                $foreignId = $key === 'accountant' ? $reviewId : $sandboxId;
                self::assertTrue($user->isCompanyMember($ownId));
                self::assertFalse($user->isCompanyMember($foreignId));
                $this->post('/companies/'.$foreignId.'/switch')->assertForbidden();
                foreach (['/admin/settings', '/admin/users', '/accounting/close', '/migration', '/ai'] as $path) {
                    $this->get($path)->assertForbidden();
                }
                $ownBankId = DB::table('bank_accounts')->where('company_id', $ownId)->value('id');
                $ownPeriodId = DB::table('accounting_periods')->where('company_id', $ownId)->value('id');
                foreach (['/admin/users', '/migration', '/banking/'.$ownBankId.'/import', '/accounting/close/'.$ownPeriodId.'/lock',
                    '/accounting/accounts', '/ai'] as $path) {
                    $this->post($path, [])->assertForbidden();
                }
                $this->put('/admin/settings', [])->assertForbidden();
                $this->put('/admin/settings/registration', [])->assertForbidden();
                $foreignDocument = BusinessDocument::where('company_id', $foreignId)->firstOrFail();
                $this->get('/documents/view/'.$foreignDocument->id)->assertNotFound();
                if ($key === 'reviewer') {
                    $this->get('/documents/invoice/create')->assertForbidden();
                    foreach (['/transactions', '/accounting/journals', '/documents/invoice', '/payments', '/contacts'] as $path) {
                        $this->post($path, [])->assertForbidden();
                    }
                }
            }
            $this->post('/logout')->assertRedirect('/login');
            $this->assertGuest();
            $this->flushSession();
        }
        self::assertSame(6, JournalEntry::count());
        self::assertSame(4, BusinessDocument::count());
    }

    public function test_accounting_tester_can_post_only_in_the_disposable_company(): void
    {
        $result = app(HostingerDemoProvisioner::class)->provision($this->credentials());
        $user = User::findOrFail($result['accounts']['accountant']['id']);
        $sandboxId = $result['companies']['sandbox']['id'];
        $reviewId = $result['companies']['review']['id'];
        $account = fn ($companyId, $code) => Account::where('company_id', $companyId)->where('code', $code)->firstOrFail()->id;
        $data = ['type' => 'income', 'transaction_date' => '2026-10-22', 'currency' => 'NGN',
            'exchange_rate' => '1', 'amount' => '123.45', 'description' => 'Synthetic sandbox acceptance',
            'cash_account_id' => $account($sandboxId, '1000'), 'category_account_id' => $account($sandboxId, '4000')];
        $this->actingAs($user)->withSession(['company_id' => $sandboxId])
            ->post('/transactions', $data)->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(4, JournalEntry::where('company_id', $sandboxId)->count());
        self::assertSame(3, JournalEntry::where('company_id', $reviewId)->count());
        $data['cash_account_id'] = $account($reviewId, '1000');
        $this->post('/transactions', $data)->assertNotFound();
        self::assertSame(4, JournalEntry::where('company_id', $sandboxId)->count());
        self::assertSame(3, JournalEntry::where('company_id', $reviewId)->count());
    }

    public function test_public_registration_stays_closed_after_demo_provisioning(): void
    {
        app(HostingerDemoProvisioner::class)->provision($this->credentials());
        $this->get('/register')->assertNotFound();
        $this->post('/register', ['name' => 'Unauthorized', 'company_name' => 'Unauthorized',
            'username' => 'unauthorized', 'email' => 'unauthorized@example.test',
            'password' => 'Synthetic-Test-Only!123', 'password_confirmation' => 'Synthetic-Test-Only!123'])->assertNotFound();
        self::assertSame(3, User::count());
        self::assertSame(2, Company::count());
    }

    public function test_repeat_provisioning_refuses_existing_data_without_changing_it(): void
    {
        $service = app(HostingerDemoProvisioner::class);
        $service->provision($this->credentials());
        try {
            $service->provision($this->credentials());
            self::fail('Existing application records must never be adopted or overwritten.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('existing application records', $exception->getMessage());
        }
        self::assertSame(3, User::count());
        self::assertSame(6, JournalEntry::count());
    }

    public function test_existing_settings_alone_also_block_provisioning(): void
    {
        app(SettingService::class)->set(null, 'general', 'unrelated_setting', 'preserve-me');
        try {
            app(HostingerDemoProvisioner::class)->provision($this->credentials());
            self::fail('A non-empty database must be rejected even without users.');
        } catch (RuntimeException) {
            self::assertSame(0, User::count());
            self::assertSame('preserve-me', app(SettingService::class)->get(null, 'unrelated_setting'));
        }
    }

    public function test_mid_provisioning_failure_rolls_back_users_companies_and_ledger(): void
    {
        $this->mock(DocumentService::class, function ($mock): void {
            $mock->shouldReceive('create')->once()->andThrow(new RuntimeException('Synthetic failure injection.'));
        });
        try {
            app(HostingerDemoProvisioner::class)->provision($this->credentials());
            self::fail('Injected failure should abort provisioning.');
        } catch (RuntimeException $exception) {
            self::assertSame('Synthetic failure injection.', $exception->getMessage());
        }
        self::assertSame(0, User::count());
        self::assertSame(0, Company::count());
        self::assertSame(0, JournalEntry::count());
        self::assertSame(0, DB::table('journal_lines')->count());
        self::assertSame(0, DB::table('settings')->count());
    }

    public function test_unsafe_runtime_or_duplicate_secrets_fail_before_any_database_write(): void
    {
        $service = app(HostingerDemoProvisioner::class);
        foreach ([['tsl.demo_enabled', false], ['services.ntk_ai.mode', 'chat'],
            ['services.ntk_ai.allow_paid_fallback', true], ['mail.default', 'smtp']] as [$key, $unsafe]) {
            $old = config($key);
            config([$key => $unsafe]);
            try {
                $service->provision($this->credentials());
                self::fail('Unsafe runtime was accepted.');
            } catch (RuntimeException) {
                self::assertSame(0, User::count());
                self::assertSame(0, Company::count());
            } finally {
                config([$key => $old]);
            }
        }
        $credentials = $this->credentials();
        $credentials['accounts']['reviewer']['password'] = $credentials['accounts']['owner']['password'];
        try {
            $service->provision($credentials);
            self::fail('Shared demo passwords must be rejected.');
        } catch (RuntimeException) {
            self::assertSame(0, User::count());
        }
    }
}
