<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CurrencyRate;
use App\Models\Project;
use App\Models\QuickTransaction;
use App\Models\Role;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\Money;
use App\Services\QuickTransactionService;
use App\Services\TransactionExportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

final class TransactionExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-10-22T12:00:00Z'));
    }

    private function fixture(): array
    {
        $user = User::create(['name' => 'Synthetic Export Creator', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => 'Synthetic!Password123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Export Company', 'slug' => Str::lower(Str::random(12)),
            'base_currency' => 'NGN', 'timezone' => 'Africa/Lagos']);
        app(CompanyBootstrapService::class)->bootstrap($company, $user);
        $this->actingAs($user)->withSession(['company_id' => $company->id]);

        return [$user, $company];
    }

    private function transaction(User $user, Company $company, array $overrides = []): QuickTransaction
    {
        $type = $overrides['type'] ?? 'income';
        $data = array_replace(['type' => $type, 'transaction_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1',
            'subtotal_minor' => 10000, 'description' => 'Synthetic consultation', 'reference' => 'SYN-REF',
            'cash_account_id' => Account::where('company_id', $company->id)->where('code', '1000')->value('id'),
            'category_account_id' => Account::where('company_id', $company->id)->where('code', $type === 'income' ? '4000' : '6000')->value('id')], $overrides);

        return app(QuickTransactionService::class)->post($company->id, $data, $user->id);
    }

    private function limitedUser(Company $company, array $permissions): User
    {
        $user = User::create(['name' => 'Synthetic Limited Exporter', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => 'Synthetic!Password123', 'status' => 'active']);
        $company->users()->attach($user->id, ['status' => 'active']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Synthetic report role', 'slug' => Str::lower(Str::random(12))]);
        $role->permissions()->attach(DB::table('permissions')->whereIn('slug', $permissions)->pluck('id'));
        $user->roles()->attach($role->id, ['company_id' => $company->id]);

        return $user;
    }

    public function test_both_formats_require_transaction_view_and_report_export_and_authentication(): void
    {
        [$owner, $company] = $this->fixture();
        foreach ([[], ['transactions.view'], ['reports.export']] as $permissions) {
            $limited = $this->limitedUser($company, $permissions);
            $this->flushSession();
            foreach (['xlsx', 'pdf'] as $format) {
                $this->actingAs($limited)->withSession(['company_id' => $company->id])->get('/transactions/export.'.$format)->assertForbidden();
            }
        }
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        foreach (['xlsx', 'pdf'] as $format) {
            $this->get('/transactions/export.'.$format)->assertRedirect('/login');
        }
    }

    public function test_quick_ranges_use_company_calendar_and_include_exact_seven_days(): void
    {
        [, $company] = $this->fixture();
        $this->travelTo(Carbon::parse('2027-01-01T00:30:00Z'));
        $company->update(['timezone' => 'America/Los_Angeles']);
        $service = app(TransactionExportService::class);
        foreach ([
            'today' => ['2026-12-31', '2026-12-31'], '7days' => ['2026-12-25', '2026-12-31'],
            'month' => ['2026-12-01', '2026-12-31'], 'quarter' => ['2026-10-01', '2026-12-31'],
            'year' => ['2026-01-01', '2026-12-31'], 'all' => [null, null],
        ] as $range => [$from, $to]) {
            $filters = $service->filters($company, ['range' => $range]);
            self::assertSame($from, $filters['from']);
            self::assertSame($to, $filters['to']);
        }
        $filters = $service->filters($company, ['from' => '2025-02-01', 'to' => '2025-02-28']);
        self::assertSame('custom', $filters['range']);
        self::assertSame('2025-02-01', $filters['from']);
    }

    public function test_server_filters_and_pagination_preserve_scope_without_loading_whole_company_register(): void
    {
        [$user, $company] = $this->fixture();
        $contact = Contact::create(['company_id' => $company->id, 'type' => 'customer', 'name' => 'Synthetic Buyer']);
        $project = Project::create(['company_id' => $company->id, 'code' => 'SYN-P', 'name' => 'Synthetic Project', 'currency' => 'NGN']);
        for ($index = 0; $index < 42; $index++) {
            $this->transaction($user, $company, ['description' => 'Matched synthetic entry', 'contact_id' => $contact->id, 'project_id' => $project->id]);
        }
        $this->transaction($user, $company, ['description' => 'Unmatched entry']);
        $this->transaction($user, $company, ['description' => 'Matched synthetic entry', 'transaction_date' => '2026-10-15']);
        $filters = ['range' => '7days', 'q' => 'Matched', 'type' => 'income', 'currency' => 'NGN', 'contact_id' => $contact->id,
            'project_id' => $project->id, 'account_id' => Account::where('company_id', $company->id)->where('code', '4000')->value('id')];
        $this->get('/transactions?'.http_build_query($filters))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('transactions.total', 42)->has('transactions.data', 40)->where('filters.from', '2026-10-16')
            ->where('transactions.next_page_url', fn ($url) => str_contains($url, 'q=Matched') && str_contains($url, 'range=7days')));
        $this->get('/transactions?'.http_build_query($filters + ['page' => 2]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('transactions.data', 2)->where('transactions.current_page', 2));
    }

    public function test_invalid_and_foreign_filters_fail_before_export_and_literal_search_does_not_expand_wildcards(): void
    {
        [$user, $company] = $this->fixture();
        [, $foreign] = $this->fixture();
        $foreignContact = Contact::create(['company_id' => $foreign->id, 'type' => 'customer', 'name' => 'Secret foreign buyer']);
        $this->actingAs($user)->withSession(['company_id' => $company->id]);
        foreach ([['range' => 'custom', 'from' => '2026-10-01'], ['range' => 'custom', 'from' => '2026-10-22', 'to' => '2026-10-01'],
            ['range' => 'other'], ['from' => '2026-02-30', 'to' => '2026-10-22'], ['currency' => 'XXX'], ['contact_id' => $foreignContact->id]] as $filters) {
            $this->getJson('/transactions/export.xlsx?'.http_build_query($filters))->assertUnprocessable();
        }
        $this->transaction($user, $company, ['description' => '100%_literal! search']);
        $this->transaction($user, $company, ['description' => '100abwild search']);
        $this->get('/transactions?q='.urlencode('%_literal!'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('transactions.total', 1));
    }

    public function test_workbook_has_exact_rows_currency_summaries_saved_rates_and_injection_safe_text(): void
    {
        [$user, $company] = $this->fixture();
        $this->transaction($user, $company, ['description' => '=HYPERLINK("https://example.test","unsafe")', 'reference' => '+SUM(1,1)', 'subtotal_minor' => 10001,
            'tax_code_id' => TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->value('id')]);
        $this->transaction($user, $company, ['type' => 'expense', 'subtotal_minor' => 2500]);
        $this->transaction($user, $company, ['currency' => 'USD', 'exchange_rate' => '1500.12345678', 'subtotal_minor' => 123]);
        CurrencyRate::create(['company_id' => $company->id, 'base_currency' => 'NGN', 'currency' => 'USD', 'rate' => '9999', 'effective_date' => '2026-10-22', 'active' => true]);
        $before = DB::table('journal_entries')->count();
        $response = $this->get('/transactions/export.xlsx')->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $book = IOFactory::load($path);
            self::assertSame(['Transactions', 'Currency Summary', 'Report Scope'], $book->getSheetNames());
            $sheet = $book->getSheetByName('Transactions');
            self::assertSame(4, $sheet->getHighestDataRow());
            self::assertSame('=HYPERLINK("https://example.test","unsafe")', $sheet->getCell('D2')->getValue());
            self::assertSame(DataType::TYPE_STRING, $sheet->getCell('D2')->getDataType());
            self::assertSame(DataType::TYPE_STRING, $sheet->getCell('C2')->getDataType());
            self::assertSame('100.01', $sheet->getCell('K2')->getValue());
            self::assertSame('7.50', $sheet->getCell('L2')->getValue());
            self::assertSame('107.51', $sheet->getCell('M2')->getValue());
            self::assertSame('1500.12345678', $sheet->getCell('N4')->getValue());
            self::assertSame(Money::toDecimal(Money::baseAmount(123, '1500.12345678')), $sheet->getCell('O4')->getValue());
            self::assertSame('Synthetic Export Creator', $sheet->getCell('R2')->getValue());
            self::assertNotEmpty($sheet->getCell('S2')->getValue());
            $summary = $book->getSheetByName('Currency Summary');
            self::assertSame('NGN', $summary->getCell('A2')->getValue());
            self::assertSame('USD', $summary->getCell('A3')->getValue());
            self::assertSame('107.51', $summary->getCell('C2')->getValue());
            self::assertSame('25.00', $summary->getCell('D2')->getValue());
            self::assertSame('82.51', $summary->getCell('E2')->getValue());
            self::assertSame('1.23', $summary->getCell('C3')->getValue());
            self::assertSame(3, $summary->getHighestDataRow(), 'Never add an unlabeled mixed-currency grand total.');
            $book->disconnectWorksheets();
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
        self::assertSame($before, DB::table('journal_entries')->count());
    }

    public function test_exports_are_tenant_isolated_and_sensitive_creator_and_journal_fields_require_permissions(): void
    {
        [$owner, $company] = $this->fixture();
        $this->transaction($owner, $company, ['description' => 'Visible own company']);
        [$other, $foreign] = $this->fixture();
        $this->transaction($other, $foreign, ['description' => 'SECRET FOREIGN TRANSACTION']);
        $limited = $this->limitedUser($company, ['transactions.view', 'reports.export']);
        $this->actingAs($limited)->withSession(['company_id' => $company->id]);
        $response = $this->get('/transactions/export.xlsx')->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $book = IOFactory::load($path);
            $sheet = $book->getSheetByName('Transactions');
            self::assertSame(2, $sheet->getHighestDataRow());
            self::assertSame('Q', $sheet->getHighestDataColumn());
            $text = json_encode($sheet->toArray());
            self::assertStringNotContainsString('SECRET FOREIGN', $text);
            self::assertStringNotContainsString($owner->name, $text);
            self::assertStringNotContainsString($owner->email, $text);
            $book->disconnectWorksheets();
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->withSession(['company_id' => $foreign->id])->get('/transactions/export.pdf')->assertForbidden();
    }

    public function test_pdf_is_generated_with_filters_separate_currency_totals_and_repeated_pages(): void
    {
        [$user, $company] = $this->fixture();
        for ($index = 1; $index <= 24; $index++) {
            $this->transaction($user, $company, ['description' => 'Synthetic exported service '.$index]);
        }
        $this->transaction($user, $company, ['currency' => 'USD', 'exchange_rate' => '1500', 'subtotal_minor' => 123]);
        $response = $this->get('/transactions/export.pdf?range=today')->assertOk()->assertHeader('content-type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', $response->getContent());
        $pdf = (new Parser)->parseContent($response->getContent());
        $text = $pdf->getText();
        self::assertStringContainsString('Synthetic exported service 24', $text);
        self::assertStringContainsString('2026-10-22 to 2026-10-22', $text);
        self::assertStringContainsString('NGN', $text);
        self::assertStringContainsString('USD', $text);
        self::assertStringContainsString('1.23', $text);
        self::assertStringContainsString('1500.00000000', $text);
        self::assertStringContainsString('Page', $text);
        self::assertGreaterThan(1, count($pdf->getPages()));
    }

    public function test_export_limits_fail_honestly_and_filters_allow_a_bounded_subset(): void
    {
        [$user, $company] = $this->fixture();
        $prototype = $this->transaction($user, $company)->getAttributes();
        unset($prototype['id']);
        $records = [];
        for ($index = 1; $index <= TransactionExportService::XLSX_LIMIT; $index++) {
            $records[] = array_replace($prototype, ['transaction_no' => 'SYN-BULK-'.$index, 'description' => 'Bulk synthetic scope']);
            if (count($records) === 250) {
                DB::table('quick_transactions')->insert($records);
                $records = [];
            }
        }
        if ($records) {
            DB::table('quick_transactions')->insert($records);
        }
        foreach (['xlsx' => '5,000', 'pdf' => '500'] as $format => $limit) {
            $this->getJson('/transactions/export.'.$format)->assertUnprocessable()->assertJsonValidationErrors('export')
                ->assertJsonPath('errors.export.0', strtoupper($format).' exports support up to '.$limit.' transactions. Narrow the date range or filters and try again.');
        }
        $this->get('/transactions?q=consultation')->assertOk()->assertInertia(fn (Assert $page) => $page->where('transactions.total', 1));
    }

    public function test_empty_exports_are_valid_and_large_decimal_values_are_not_rounded_by_excel(): void
    {
        [$user, $company] = $this->fixture();
        $empty = $this->get('/transactions/export.pdf')->assertOk();
        self::assertStringContainsString('No transactions match', (new Parser)->parseContent($empty->getContent())->getText());
        $this->transaction($user, $company, ['subtotal_minor' => Money::MAX_MINOR]);
        $response = $this->get('/transactions/export.xlsx')->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        try {
            $book = IOFactory::load($path);
            self::assertSame('90071992547409.91', $book->getSheetByName('Transactions')->getCell('M2')->getValue());
            self::assertSame(DataType::TYPE_STRING, $book->getSheetByName('Transactions')->getCell('M2')->getDataType());
            self::assertSame('90071992547409.91', $book->getSheetByName('Currency Summary')->getCell('C2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
