<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Project;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\JournalService;
use App\Support\SafeSmtpHost;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class AccountingControlsAndHardeningTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_manual_journals_cannot_post_directly_to_ar_ap_or_vat_control_accounts(): void
    {
        [$company, $owner] = $this->companyFixture();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();
        $ar = Account::where('company_id', $company->id)->where('code', '1100')->firstOrFail();
        $ap = Account::where('company_id', $company->id)->where('code', '2000')->firstOrFail();
        $vat = Account::where('company_id', $company->id)->where('code', '2100')->firstOrFail();
        $expense = Account::where('company_id', $company->id)->where('code', '6000')->firstOrFail();
        $today = $company->localNow()->toDateString();

        foreach ([$ar, $ap, $vat] as $controlAccount) {
            $this->postJson('/accounting/journals', [
                'date' => $today,
                'description' => 'Direct manual journal to control '.$controlAccount->code,
                'lines' => [
                    ['account_id' => $controlAccount->id, 'debit' => '100.00', 'credit' => '0'],
                    ['account_id' => $cash->id, 'debit' => '0', 'credit' => '100.00'],
                ],
            ])->assertUnprocessable()->assertJsonPath('message', match ($controlAccount->subtype) {
                'receivable' => 'Post to Accounts Receivable through customer invoices, credit notes, or receipts instead of a manual journal.',
                'payable' => 'Post to Accounts Payable through supplier bills, credit notes, or vendor payments instead of a manual journal.',
                'tax' => 'Post VAT movements through taxable documents, quick transactions, or tax filings instead of a manual journal.',
            });
        }

        // Ordinary non-control manual journal still posts cleanly
        $this->post('/accounting/journals', [
            'date' => $today,
            'description' => 'Legitimate manual accrual',
            'lines' => [
                ['account_id' => $expense->id, 'debit' => '100.00', 'credit' => '0'],
                ['account_id' => $cash->id, 'debit' => '0', 'credit' => '100.00'],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('journal_entries', 1);
    }

    public function test_smtp_host_blocks_private_loopback_and_internal_ssrf_targets(): void
    {
        [$company] = $this->companyFixture();

        foreach ([
            '127.0.0.1',
            'localhost',
            'mail.localhost',
            '169.254.169.254',
            '10.0.0.5',
            '192.168.1.10',
            '172.16.0.1',
            '::1',
            'metadata.google.internal',
            'internal-host',
            'smtp://evil.example.com',
        ] as $unsafe) {
            $this->assertFalse(SafeSmtpHost::isSafe($unsafe), 'Expected unsafe SMTP host to be rejected: '.$unsafe);
        }

        $this->assertTrue(SafeSmtpHost::isSafe('smtp.synthetic.example.test'));
        $this->assertTrue(SafeSmtpHost::isSafe(''));
        $this->assertTrue(SafeSmtpHost::isSafe(null));

        $this->put('/admin/settings', [
            'group' => 'mail',
            'settings' => [
                'smtp_host' => '169.254.169.254',
                'smtp_port' => 587,
            ],
        ])->assertRedirect()->assertSessionHasErrors(['settings.smtp_host']);
    }

    public function test_cross_tenant_user_status_returns_404_before_validation_422(): void
    {
        [$companyA, $ownerA] = $this->companyFixture();
        $foreignUser = User::create([
            'name' => 'Foreign Tenant User',
            'username' => 'foreign_u_'.substr(md5((string) microtime(true)), 0, 8),
            'email' => 'foreign-tenant-'.uniqid().'@example.test',
            'password' => 'StrongPass123!',
            'status' => 'active',
        ]);
        $companyB = Company::create([
            'name' => 'Other Company',
            'legal_name' => 'Other Company Ltd',
            'slug' => 'other-'.uniqid(),
            'email' => 'other@example.test',
            'country_code' => 'NG',
            'base_currency' => 'NGN',
            'timezone' => 'Africa/Lagos',
            'financial_year_start' => now()->startOfYear(),
        ]);
        app(CompanyBootstrapService::class)->bootstrap($companyB, $foreignUser);

        // Invalid status payload targeting foreign user must still return 404 (not 422 oracle)
        $this->actingAs($ownerA)->withSession(['company_id' => $companyA->id])
            ->putJson('/admin/users/'.$foreignUser->id.'/status', ['status' => 'invalid_value'])
            ->assertNotFound();
    }

    public function test_sql_like_wildcards_are_escaped_in_project_search(): void
    {
        [$company] = $this->companyFixture();
        Project::create([
            'company_id' => $company->id,
            'code' => 'PRJ-ALPHA',
            'name' => 'Alpha Rollout',
            'currency' => 'NGN',
            'status' => 'active',
        ]);
        Project::create([
            'company_id' => $company->id,
            'code' => 'PRJ-100%',
            'name' => '100% Solar Grid',
            'currency' => 'NGN',
            'status' => 'active',
        ]);

        // Searching literal "%" should match only "100% Solar Grid", NOT "Alpha Rollout"
        $this->get('/projects?search=%25')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('projects.data', 1)
                ->where('projects.data.0.code', 'PRJ-100%')
            );
    }

    public function test_help_centre_renders_novice_guides_and_new_topics(): void
    {
        $this->companyFixture();

        $this->get('/help')->assertOk()->assertInertia(fn ($page) => $page->component('Help/Index'));
        foreach (['browser-ocr-scanning', 'branding-login-setup', 'two-factor-security'] as $slug) {
            $this->get('/help/'.$slug)
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->component('Help/Index')
                    ->where('selectedTopic', $slug)
                );
        }
    }
}
