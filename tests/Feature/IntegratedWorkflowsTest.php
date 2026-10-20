<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\BankImportService;
use App\Services\CloseService;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentService;
use App\Services\FixedAssetService;
use App\Services\JournalService;
use App\Services\MigrationStudioService;
use App\Services\PaymentService;
use App\Services\ReportService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class IntegratedWorkflowsTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $owner = User::create(['name' => 'Synthetic QA Owner', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test', 'password' => 'Synthetic!Password123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic QA Business', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);

        return [$owner, $company, fn (string $code) => Account::where('company_id', $company->id)->where('code', $code)->firstOrFail()];
    }

    private function document(Company $company, string $type = 'invoice', array $overrides = []): BusinessDocument
    {
        return app(DocumentService::class)->create($company->id, array_replace([
            'type' => $type, 'issue_date' => now()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1',
            'lines' => [['description' => 'Synthetic service', 'quantity' => '1', 'unit_price_minor' => 10000, 'tax_code_id' => DB::table('tax_codes')->where('company_id', $company->id)->value('id')]],
        ], $overrides));
    }

    public function test_registration_bootstraps_an_owner_and_financial_pages_without_ai(): void
    {
        Http::preventStrayRequests();
        $this->post('/register', ['name' => 'Synthetic New Owner', 'company_name' => 'Synthetic Registered Business', 'username' => 'synthetic-registration', 'email' => 'synthetic-registration@example.test', 'password' => 'Synthetic!Password123', 'password_confirmation' => 'Synthetic!Password123'])->assertRedirect('/dashboard');
        $user = User::firstOrFail();
        self::assertTrue($user->hasPermission($user->companies()->firstOrFail()->id, 'journals.post'));
        foreach (['/dashboard', '/transactions', '/documents/invoice', '/payments', '/banking', '/accounting', '/accounting/close', '/reports', '/migration', '/projects', '/assets', '/contacts', '/tax', '/ai', '/profile', '/admin/users', '/admin/settings'] as $path) {
            $this->get($path)->assertOk();
        }
        Http::assertNothingSent();
    }

    public function test_quick_income_and_expense_vat_post_exact_balanced_journals(): void
    {
        [$owner,$company,$account] = $this->fixture();
        foreach ([['income', '4000', '100.00'], ['expense', '6000', '20.00']] as [$type,$category,$amount]) {
            $this->post('/transactions', ['type' => $type, 'transaction_date' => now()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1', 'cash_account_id' => $account('1000')->id, 'category_account_id' => $account($category)->id, 'tax_code_id' => DB::table('tax_codes')->where('company_id', $company->id)->value('id'), 'amount' => $amount, 'description' => 'Synthetic '.$type])->assertSessionHasNoErrors()->assertRedirect();
        }
        self::assertSame(2, JournalEntry::count());
        $cash = DB::table('journal_lines')->where('account_id', $account('1000')->id)->selectRaw('SUM(debit_minor-credit_minor) amount')->value('amount');
        self::assertSame(8600, (int) $cash);
        foreach (JournalEntry::with('lines')->get() as $entry) {
            self::assertSame($entry->lines->sum('debit_minor'), $entry->lines->sum('credit_minor'));
        }
    }

    public function test_invoice_and_bill_partial_then_complete_payments_exhaust_carrying_values(): void
    {
        [$owner,$company,$account] = $this->fixture();
        foreach (['invoice' => 'receipt', 'bill' => 'payment'] as $type => $direction) {
            $document = $this->document($company, $type);
            app(DocumentService::class)->post($document);
            foreach ([5000, 5750] as $amount) {
                app(PaymentService::class)->post($company->id, ['direction' => $direction, 'payment_date' => now()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1', 'amount_minor' => $amount, 'cash_account_id' => $account('1000')->id, 'allocations' => [['document_id' => $document->id, 'document_amount_minor' => $amount, 'payment_amount_minor' => $amount]]], $owner->id);
            }
            self::assertSame('paid', $document->fresh()->status);
            self::assertSame(0, (int) $document->fresh()->balance_minor);
            self::assertSame(0, $document->fresh()->metadata['base_balance_minor']);
        }
        foreach (['1100', '2000'] as $code) {
            self::assertSame(0, (int) DB::table('journal_lines')->where('account_id', $account($code)->id)->selectRaw('SUM(debit_minor-credit_minor) amount')->value('amount'));
        }
    }

    public function test_multiple_source_credits_reverse_exact_vat_and_source_balances(): void
    {
        [$owner,$company,$account] = $this->fixture();
        $tax = DB::table('tax_codes')->where('company_id', $company->id)->value('id');
        $line = ['description' => 'Synthetic small service', 'quantity' => '1', 'unit_price_minor' => 13, 'tax_code_id' => $tax];
        $source = $this->document($company, 'invoice', ['currency' => 'USD', 'exchange_rate' => '0.5', 'lines' => [array_merge($line, ['account_id' => $account('4000')->id]), array_merge($line, ['account_id' => $account('4100')->id])]]);
        app(DocumentService::class)->post($source);
        for ($i = 0; $i < 2; $i++) {
            $credit = $this->document($company, 'sales_credit', ['source_document_id' => $source->id, 'lines' => [array_merge($line, ['account_id' => $account($i === 0 ? '4000' : '4100')->id])]]);
            app(DocumentService::class)->post($credit);
        }
        self::assertSame(0, (int) $source->fresh()->balance_minor);
        self::assertSame(0, $source->fresh()->metadata['base_balance_minor']);
        foreach (['1100', '4000', '4100', '2100', '6900'] as $code) {
            self::assertSame(0, (int) DB::table('journal_lines')->where('account_id', $account($code)->id)->selectRaw('SUM(debit_minor-credit_minor) amount')->value('amount'), $code);
        }
    }

    public function test_source_credit_cannot_refund_a_paid_document(): void
    {
        [$owner,$company,$account] = $this->fixture();
        $source = $this->document($company);
        app(DocumentService::class)->post($source);
        app(PaymentService::class)->post($company->id, ['direction' => 'receipt', 'payment_date' => now()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1', 'amount_minor' => 10750, 'cash_account_id' => $account('1000')->id, 'allocations' => [['document_id' => $source->id, 'document_amount_minor' => 10750, 'payment_amount_minor' => 10750]]]);
        $this->expectException(DomainException::class);
        $this->document($company, 'sales_credit', ['source_document_id' => $source->id]);
    }

    public function test_historical_fiscal_year_close_and_immutable_ledger(): void
    {
        [$owner,$company,$account] = $this->fixture();
        $year = now()->year - 2;
        $this->post('/accounting/fiscal-years', ['name' => 'Synthetic historical year', 'starts_on' => "$year-01-01", 'ends_on' => "$year-12-31"])->assertSessionHasNoErrors();
        $period = AccountingPeriod::where('company_id', $company->id)->whereDate('starts_on', "$year-01-01")->firstOrFail();
        foreach (array_keys(CloseService::ITEMS) as $key) {
            $this->put('/accounting/close/'.$period->id.'/checklist', ['key' => $key, 'completed' => true, 'evidence' => 'Synthetic reviewer evidence'])->assertSessionHasNoErrors();
        }
        $this->post('/accounting/close/'.$period->id.'/lock')->assertSessionHasNoErrors();
        $this->postJson('/accounting/journals', ['date' => "$year-01-15", 'description' => 'Must reject locked period', 'lines' => [['account_id' => $account('1000')->id, 'debit' => '1.00'], ['account_id' => $account('3000')->id, 'credit' => '1.00']]])->assertUnprocessable();
        $entry = app(JournalService::class)->post($company->id, now()->toDateString(), 'Synthetic capital', [['account_id' => $account('1000')->id, 'debit_minor' => 100, 'credit_minor' => 0], ['account_id' => $account('3000')->id, 'debit_minor' => 0, 'credit_minor' => 100]]);
        $this->expectException(DomainException::class);
        $entry->lines->first()->update(['debit_minor' => 999]);
    }

    public function test_reviewed_migration_checks_original_hash_and_repeat_source_identity(): void
    {
        Storage::fake('local');
        [$owner,$company,$account] = $this->fixture();
        $content = "Account,DR,CR\nCash,250.00,\nShare Capital,,250.00\n";
        $service = app(MigrationStudioService::class);
        $job = $service->analyse($company->id, UploadedFile::fake()->createWithContent('synthetic.csv', $content), $owner->id);
        self::assertFalse($service->validation($job)['balanced']);
        foreach ($job->items as $item) {
            $this->put('/migration/items/'.$item->id, ['mapped_account_id' => $account($item->debit_minor ? '1000' : '3000')->id])->assertSessionHasNoErrors();
        }
        $this->post('/migration/'.$job->uuid.'/import', ['date' => now()->toDateString(), 'confirmation' => 'IMPORT HISTORICAL BALANCES'])->assertSessionHasNoErrors();
        $repeat = $service->analyse($company->id, UploadedFile::fake()->createWithContent('synthetic-again.csv', $content), $owner->id);
        foreach ($repeat->items as $item) {
            $item->update(['mapped_account_id' => $account($item->debit_minor ? '1000' : '3000')->id, 'validation_status' => 'mapped']);
        }
        try {
            $service->import($repeat, now()->toDateString(), $owner->id, app(JournalService::class));
            self::fail('Repeated checksum imported');
        } catch (DomainException $exception) {
            self::assertStringContainsString('already imported', $exception->getMessage());
        }
        self::assertSame(1, JournalEntry::count());
    }

    public function test_migration_tamper_and_invalid_bank_rows_are_atomic(): void
    {
        Storage::fake('local');
        [$owner,$company,$account] = $this->fixture();
        $service = app(MigrationStudioService::class);
        $job = $service->analyse($company->id, UploadedFile::fake()->createWithContent('synthetic.csv', "Account,DR,CR\nCash,10,\nEquity,,10\n"), $owner->id);
        foreach ($job->items as $item) {
            $item->update(['mapped_account_id' => $account($item->debit_minor ? '1000' : '3000')->id, 'validation_status' => 'mapped']);
        }
        Storage::disk('local')->put($job->source_path, 'tampered synthetic source');
        try {
            $service->import($job, now()->toDateString(), $owner->id, app(JournalService::class));
            self::fail('Tampered source imported');
        } catch (DomainException $exception) {
            self::assertStringContainsString('checksum', $exception->getMessage());
        }
        $bank = BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => $account('1000')->id, 'name' => 'Synthetic Bank', 'currency' => 'NGN', 'active' => true]);
        try {
            app(BankImportService::class)->import($bank, UploadedFile::fake()->createWithContent('statement.csv', "date,description,amount\n2026-10-01,Valid,1.00\n2026-02-30,Invalid,2.00\n"));
            self::fail('Invalid date imported');
        } catch (DomainException) {
        }
        self::assertSame(0, BankTransaction::count());
        self::assertSame(0, JournalEntry::count());
    }

    public function test_identical_bank_occurrences_survive_and_repeat_file_is_rejected_as_duplicates(): void
    {
        [$owner,$company,$account] = $this->fixture();
        $bank = BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => $account('1000')->id, 'name' => 'Synthetic Bank', 'currency' => 'NGN', 'active' => true]);
        $data = "date,description,debit\n2026-10-01,Synthetic fee,10.00\n2026-10-01,Synthetic fee,10.00\n";
        $service = app(BankImportService::class);
        self::assertSame(2, $service->import($bank, UploadedFile::fake()->createWithContent('statement.csv', $data))['imported']);
        self::assertSame(2, $service->import($bank, UploadedFile::fake()->createWithContent('statement.csv', $data))['duplicates']);
        self::assertSame(-2000, (int) BankTransaction::sum('amount_minor'));
    }

    public function test_reports_export_real_pdf_xlsx_and_csv(): void
    {
        [$owner,$company,$account] = $this->fixture();
        app(DocumentService::class)->post($this->document($company));
        $this->get('/reports/management.pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get('/reports/management.xlsx')->assertOk()->assertDownload();
        $this->get('/reports/management.csv')->assertOk()->assertDownload();
        $data = app(ReportService::class)->data($company, now()->startOfYear()->toDateString(), now()->toDateString());
        self::assertSame(10000, $data['income']['profit_minor']);
        self::assertTrue($data['balance']['balanced']);
        self::assertTrue($data['cashflow']['reconciled']);
    }

    public function test_depreciation_exhausts_useful_life_with_exact_rounding(): void
    {
        [$owner,$company,$account] = $this->fixture();
        $asset = FixedAsset::create(['company_id' => $company->id, 'asset_account_id' => $account('1500')->id, 'accum_depr_account_id' => $account('1510')->id, 'depr_expense_account_id' => $account('6100')->id, 'name' => 'Synthetic fixture asset', 'category' => 'test', 'acquired_on' => now()->startOfYear()->toDateString(), 'cost_minor' => 100, 'residual_value_minor' => 0, 'useful_life_months' => 3, 'method' => 'straight_line', 'status' => 'active']);
        $service = app(FixedAssetService::class);
        $amounts = [];
        for ($month = 1; $month <= 3; $month++) {
            $amounts[] = $service->depreciate($asset,now()->startOfYear()->month($month)->toDateString(),$owner->id);
        }
        self::assertSame([33, 34, 33],$amounts);
        self::assertSame(100,(int) $asset->fresh()->accumulated_depreciation_minor);
    }
}
