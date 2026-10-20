<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\CloseService;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentService;
use App\Services\FixedAssetService;
use App\Services\MigrationStudioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class AccountingEdgesTest extends TestCase
{
    use RefreshDatabase;

    public function test_idempotency_key_replays_once_and_rejects_changed_financial_payload(): void
    {
        [$owner,$company,$account] = $this->fixture();
        $payload = ['idempotency_key' => (string) Str::uuid(), 'type' => 'income', 'transaction_date' => now()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1', 'cash_account_id' => $account('1000')->id, 'category_account_id' => $account('4000')->id, 'amount' => '10.00', 'description' => 'Synthetic retry'];
        $this->post('/transactions', $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->post('/transactions', $payload)->assertHeader('X-Idempotent-Replay', 'true')->assertRedirect();
        self::assertSame(1, JournalEntry::count());
        $payload['amount'] = '20.00';
        $this->postJson('/transactions', $payload)->assertUnprocessable();
        self::assertSame(1, JournalEntry::count());
        self::assertSame(1, DB::table('posting_request_receipts')->count());
    }

    public function test_failed_validation_and_domain_rejections_do_not_consume_request_keys(): void
    {
        [$owner,$company,$account] = $this->fixture();
        foreach (['validation', 'domain'] as $failure) {
            $payload = ['idempotency_key' => (string) Str::uuid(), 'type' => 'income', 'transaction_date' => now()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => $failure === 'domain' ? '2' : '1', 'cash_account_id' => $account('1000')->id, 'category_account_id' => $account('4000')->id, 'amount' => $failure === 'validation' ? '0' : '10.00', 'description' => 'Synthetic corrected retry'];
            $before = DB::table('posting_request_receipts')->count();
            $this->post('/transactions', $payload)->assertSessionHasErrors($failure === 'validation' ? 'amount' : 'accounting');
            self::assertSame($before, DB::table('posting_request_receipts')->count());
            $payload['amount'] = '10.00';
            $payload['exchange_rate'] = '1';
            $this->post('/transactions', $payload)->assertRedirect();
            self::assertSame($before + 1, DB::table('posting_request_receipts')->count());
        }
        self::assertSame(2, JournalEntry::count());
    }

    private function fixture(): array
    {
        $owner = User::create(['name' => 'Synthetic Edge Owner', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test', 'password' => 'Synthetic!Password123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Edge Company', 'slug' => Str::random(12), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);

        return [$owner, $company, fn ($code) => Account::where('company_id', $company->id)->where('code', $code)->firstOrFail()];
    }

    public function test_tiny_source_credit_splits_finish_even_when_final_carrying_value_is_zero(): void
    {
        [$owner,$company,$account] = $this->fixture();
        foreach ([2, 3] as $total) {
            $service = app(DocumentService::class);
            $line = ['description' => 'Synthetic tiny', 'quantity' => '1', 'unit_price_minor' => $total];
            $source = $service->create($company->id, ['type' => 'invoice', 'issue_date' => now()->toDateString(), 'currency' => 'USD', 'exchange_rate' => '0.5', 'lines' => [$line]]);
            $service->post($source);
            for ($i = 0; $i < $total; $i++) {
                $line['unit_price_minor'] = 1;
                $credit = $service->create($company->id, ['type' => 'sales_credit', 'issue_date' => now()->toDateString(), 'source_document_id' => $source->id, 'currency' => 'USD', 'exchange_rate' => '0.5', 'lines' => [$line]]);
                $service->post($credit);
            }
            self::assertSame(0, (int) $source->fresh()->balance_minor);
            self::assertSame(0, $source->fresh()->metadata['base_balance_minor']);
        }
        foreach (['1100', '4000', '6900'] as $code) {
            self::assertSame(0, (int) DB::table('journal_lines')->where('account_id', $account($code)->id)->selectRaw('SUM(debit_minor-credit_minor) amount')->value('amount'));
        }
    }

    public function test_tiny_asset_depreciation_uses_elapsed_months_and_exhausts_cost(): void
    {
        [$owner,$company,$account] = $this->fixture();
        $start = now()->startOfYear();
        $asset = FixedAsset::create(['company_id' => $company->id, 'asset_account_id' => $account('1500')->id, 'accum_depr_account_id' => $account('1510')->id, 'depr_expense_account_id' => $account('6100')->id, 'name' => 'Synthetic tiny asset', 'category' => 'fixture', 'acquired_on' => $start->toDateString(), 'cost_minor' => 1, 'residual_value_minor' => 0, 'useful_life_months' => 3, 'method' => 'straight_line', 'status' => 'active']);
        $amounts = [];
        for ($month = 1; $month <= 3; $month++) {
            $amounts[] = app(FixedAssetService::class)->depreciate($asset, $start->copy()->month($month)->toDateString());
        }
        self::assertSame([0, 1, 0], $amounts);
        self::assertSame(1, (int) $asset->fresh()->accumulated_depreciation_minor);
    }

    public function test_fiscal_close_produces_reproducible_report_after_all_period_attestations(): void
    {
        [$owner,$company] = $this->fixture();
        $year = FiscalYear::where('company_id', $company->id)->firstOrFail();
        $close = app(CloseService::class);
        foreach (AccountingPeriod::where('fiscal_year_id', $year->id)->get() as $period) {
            foreach (array_keys(CloseService::ITEMS) as $key) {
                $close->checklist($period, $key, true, $owner->id, 'Synthetic evidence reviewed');
            }$close->lock($period, $owner->id);
        }
        $this->post('/accounting/fiscal-years/'.$year->id.'/close', ['confirmation' => 'CLOSE FISCAL YEAR'])->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('closed', $year->fresh()->status);
        $report = $this->get('/accounting/fiscal-years/'.$year->id.'/close-report')->assertOk()->json();
        self::assertSame(12, $report['period_count']);
        self::assertSame(hash('sha256', json_encode($report['trial_balance'], JSON_THROW_ON_ERROR)), $report['trial_balance_sha256']);
    }

    public function test_explain_number_is_deterministic_and_tenant_scoped(): void
    {
        [$owner,$company] = $this->fixture();
        $service = app(DocumentService::class);
        $document = $service->create($company->id, ['type' => 'invoice', 'issue_date' => now()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [['description' => 'Synthetic source', 'quantity' => '1', 'unit_price_minor' => 12345]]]);
        $service->post($document);
        $this->getJson('/reports/explain?metric=revenue')->assertOk()->assertJsonPath('total_minor', 12345)->assertJsonPath('ai_used', false)->assertJsonPath('lines.data.0.source_id', $document->id)->assertJsonPath('lines.data.0.source_type', 'business_document');
        $this->getJson('/reports/explain?metric=cash')->assertOk()->assertJsonPath('total_minor', 0);
    }

    public function test_multiple_trial_balance_sheets_are_blocked_before_import(): void
    {
        Storage::fake('local');
        [$owner,$company] = $this->fixture();
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Trial Balance 2022')->fromArray([['Account', 'DR', 'CR'], ['Cash', '10', ''], ['Capital', '', '10']]);
        $book->createSheet()->setTitle('Trial Balance 2023')->fromArray([['Account', 'DR', 'CR'], ['Cash', '10', ''], ['Capital', '', '10']]);
        $path = tempnam(sys_get_temp_dir(), 'tsl-workbook-');
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
        try {
            $job = app(MigrationStudioService::class)->analyse($company->id, new UploadedFile($path, 'synthetic-mixed.xlsx', test: true));
            self::assertNotEmpty($job->summary['warnings']);
            self::assertFalse(app(MigrationStudioService::class)->validation($job)['balanced']);
        } finally {
            if (file_exists($path)) {
                unlink($path);
            }
        }
    }

    public function test_nonzero_unlabelled_trial_balance_row_is_never_silently_omitted(): void
    {
        Storage::fake('local');
        [$owner,$company] = $this->fixture();
        $this->expectException(\DomainException::class);
        app(MigrationStudioService::class)->analyse($company->id, UploadedFile::fake()->createWithContent('synthetic.csv', "Account,DR,CR\nCash,10,\nCapital,,10\n,20,\n,,20\n"));
    }
}
