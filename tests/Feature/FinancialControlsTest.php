<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\BankAccount;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\MigrationJob;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentService;
use App\Services\JournalService;
use App\Services\MigrationStudioService;
use App\Services\PaymentService;
use App\Services\SettingService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class FinancialControlsTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $user = User::create(['name' => 'Test Owner', 'username' => Str::random(12), 'email' => Str::random(12).'@test.local', 'password' => 'not-a-live-password', 'status' => 'active']);
        $company = Company::create(['name' => 'Test Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $user);
        $get = fn (string $code) => Account::where('company_id', $company->id)->where('code', $code)->firstOrFail();

        return [$user, $company, $get];
    }

    public function test_company_owner_gets_explicit_permissions_without_demo_seeding(): void
    {
        [$user, $company] = $this->fixture();
        self::assertTrue($user->isCompanyMember($company->id));
        self::assertTrue($user->hasPermission($company->id, 'dashboard.view'));
        self::assertTrue($user->hasPermission($company->id, 'journals.post'));
        self::assertFalse($user->hasPermission($company->id + 999, 'journals.post'));
    }

    public function test_disabled_registration_is_enforced_on_post(): void
    {
        app(SettingService::class)->set(null, 'auth', 'registration_enabled', false);
        $this->post('/register', ['name' => 'Bad', 'company_name' => 'Bad', 'email' => 'bad@test.local', 'username' => 'bad', 'password' => 'Password!123', 'password_confirmation' => 'Password!123'])->assertNotFound();
        self::assertSame(0, User::count());
    }

    public function test_balanced_journal_posts_and_period_lock_refuses_new_post(): void
    {
        [$user, $company, $account] = $this->fixture();
        $day = now()->toDateString();
        $journal = app(JournalService::class)->post($company->id, $day, 'Capital', [
            ['account_id' => $account('1000')->id, 'debit_minor' => 10000, 'credit_minor' => 0],
            ['account_id' => $account('3000')->id, 'debit_minor' => 0, 'credit_minor' => 10000],
        ], 'test', null, $user->id);
        self::assertSame(10000, (int) $journal->lines->sum('debit_minor'));
        self::assertSame(10000, (int) $journal->lines->sum('credit_minor'));
        AccountingPeriod::where('company_id', $company->id)->whereDate('starts_on', '<=', $day)->whereDate('ends_on', '>=', $day)->update(['status' => 'locked']);
        $this->expectException(DomainException::class);
        app(JournalService::class)->post($company->id, $day, 'Should fail', [
            ['account_id' => $account('1000')->id, 'debit_minor' => 100, 'credit_minor' => 0],
            ['account_id' => $account('3000')->id, 'debit_minor' => 0, 'credit_minor' => 100],
        ]);
    }

    public function test_invoice_vat_payment_and_reposting_protection(): void
    {
        [$user, $company, $account] = $this->fixture();
        $documents = app(DocumentService::class);
        $doc = $documents->create($company->id, [
            'type' => 'invoice', 'issue_date' => now()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => 1,
            'lines' => [['description' => 'Service', 'quantity' => 1, 'unit_price_minor' => 10000, 'discount_rate' => 0,
                'tax_code_id' => TaxCode::where('company_id', $company->id)->firstOrFail()->id]],
        ], $user->id);
        self::assertSame(10750, (int) $doc->total_minor);
        $documents->post($doc, $user->id);
        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'business_document')->where('source_id', $doc->id)->firstOrFail();
        self::assertSame(10750, (int) $entry->lines()->sum('debit_minor'));
        self::assertSame(10750, (int) $entry->lines()->sum('credit_minor'));
        $payment = app(PaymentService::class)->post($company->id, [
            'direction' => 'receipt', 'payment_date' => now()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => 1,
            'amount_minor' => 10750, 'cash_account_id' => $account('1000')->id,
            'allocations' => [['document_id' => $doc->id, 'document_amount_minor' => 10750, 'payment_amount_minor' => 10750]],
        ], $user->id);
        self::assertSame('posted', $payment->status);
        self::assertSame(0, (int) BusinessDocument::findOrFail($doc->id)->balance_minor);
        self::assertSame('paid', BusinessDocument::findOrFail($doc->id)->status);
        $this->expectException(DomainException::class);
        $documents->post($doc, $user->id);
    }

    public function test_reversal_is_balanced_and_duplicate_reversal_rejected(): void
    {
        [$user, $company, $account] = $this->fixture();
        $service = app(JournalService::class);
        $entry = $service->post($company->id, now()->toDateString(), 'Capital deposit', [
            ['account_id' => $account('1000')->id, 'debit_minor' => 2300, 'credit_minor' => 0],
            ['account_id' => $account('3000')->id, 'debit_minor' => 0, 'credit_minor' => 2300],
        ]);
        $reversal = $service->reverse($entry, now()->toDateString(), 'Error in source evidence', $user->id);
        self::assertSame($entry->id, $reversal->reverses_entry_id);
        self::assertSame(2300, (int) $reversal->lines()->sum('debit_minor'));
        self::assertSame(2300, (int) $reversal->lines()->sum('credit_minor'));
        $this->expectException(DomainException::class);
        $service->reverse($entry, now()->toDateString(), 'Second reversal refused', $user->id);
    }

    public function test_company_bank_selection_never_leaks_other_company_transactions(): void
    {
        [$user, $company, $account] = $this->fixture();
        [$otherUser, $otherCompany, $otherAccount] = $this->fixture();
        $otherBank = BankAccount::create(['company_id' => $otherCompany->id, 'ledger_account_id' => $otherAccount('1000')->id, 'name' => 'Other tenant bank', 'currency' => 'NGN']);
        $this->actingAs($user)->withSession(['company_id' => $company->id])->get('/banking?bank_account='.$otherBank->id)->assertOk()
            ->assertInertia(fn ($page) => $page->component('Banking/Index')->where('selected', null));
    }

    public function test_migration_cannot_be_posted_twice(): void
    {
        [$user, $company, $account] = $this->fixture();
        Storage::fake('local');
        $sourcePath = 'companies/'.$company->id.'/migration/synthetic.csv';
        Storage::disk('local')->put($sourcePath, 'Synthetic test source');
        $job = MigrationJob::create(['uuid' => (string) Str::uuid(), 'company_id' => $company->id, 'name' => 'Balance sheet from actual source',
            'status' => 'review', 'source_path' => $sourcePath, 'source_sha256' => hash('sha256', 'Synthetic test source')]);
        $job->items()->create(['source_label' => 'Cash', 'validation_status' => 'mapped', 'debit_minor' => 25000, 'credit_minor' => 0, 'mapped_account_id' => $account('1000')->id]);
        $job->items()->create(['source_label' => 'Equity', 'validation_status' => 'mapped', 'debit_minor' => 0, 'credit_minor' => 25000, 'mapped_account_id' => $account('3000')->id]);
        $service = app(MigrationStudioService::class);
        $service->import($job, now()->toDateString(), $user->id, app(JournalService::class));
        self::assertSame('imported', $job->fresh()->status);
        self::assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'migration_job')->where('source_id', $job->id)->count());
        $this->expectException(DomainException::class);
        $service->import($job, now()->toDateString(), $user->id, app(JournalService::class));
    }
}
