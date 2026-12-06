<?php

namespace Tests\Feature;

use App\Exceptions\FinancialRangeException;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\MigrationItem;
use App\Models\MigrationJob;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\FinancialStatementService;
use App\Services\JournalService;
use App\Services\MigrationStudioService;
use App\Services\Money;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class FinancialAggregateContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 10, 21)->startOfDay());
    }

    private function fixture(): array
    {
        $owner = User::create(['name' => 'Synthetic Aggregate Owner', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => 'SyntheticAggregate!123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Aggregate Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);

        return [$company, fn (string $code) => Account::where('company_id', $company->id)->where('code', $code)->firstOrFail()];
    }

    private function postJournal(Company $company, Account $debit, Account $credit, int $minor, string $date = '2026-10-21'): void
    {
        app(JournalService::class)->post($company->id, $date, 'Synthetic aggregate boundary', [
            ['account_id' => $debit->id, 'debit_minor' => $minor, 'credit_minor' => 0],
            ['account_id' => $credit->id, 'debit_minor' => 0, 'credit_minor' => $minor],
        ], 'manual_journal');
    }

    public function test_executive_summary_preserves_maximum_supported_decimal_through_xlsx_round_trip(): void
    {
        [$company, $account] = $this->fixture();
        $this->postJournal($company, $account('1000'), $account('4000'), Money::MAX_MINOR);
        $path = tempnam(sys_get_temp_dir(), 'tsl-summary-export-');
        try {
            app(ReportService::class)->xlsx($company, '2026-01-01', '2026-10-21', $path);
            $book = IOFactory::load($path);
            $summary = $book->getSheetByName('Executive Summary');
            foreach (['B5' => '90071992547409.91', 'B6' => '0.00', 'B7' => '90071992547409.91', 'B8' => '90071992547409.91'] as $cell => $expected) {
                self::assertSame('s', $summary->getCell($cell)->getDataType());
                self::assertSame($expected, $summary->getCell($cell)->getValue());
            }
            foreach (['Trial Balance' => 'D2', 'Income Statement' => 'B2', 'Balance Sheet' => 'B2', 'Cash Flow' => 'B8'] as $sheet => $cell) {
                self::assertSame('s', $book->getSheetByName($sheet)->getCell($cell)->getDataType());
                self::assertSame('90071992547409.91', $book->getSheetByName($sheet)->getCell($cell)->getValue());
            }
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }
    }

    public function test_contra_income_and_expense_rows_agree_with_category_totals_and_exports(): void
    {
        [$company, $account] = $this->fixture();
        $contraRevenue = Account::create(['company_id' => $company->id, 'code' => '4200', 'name' => 'Synthetic sales returns', 'type' => 'income', 'normal_balance' => 'debit', 'active' => true]);
        $contraExpense = Account::create(['company_id' => $company->id, 'code' => '6200', 'name' => 'Synthetic expense recoveries', 'type' => 'expense', 'normal_balance' => 'credit', 'active' => true]);
        $this->postJournal($company, $contraRevenue, $account('1000'), 1000);
        $this->postJournal($company, $account('1000'), $contraExpense, 500);
        $fs = app(FinancialStatementService::class);
        $income = $fs->incomeStatement($company->id, '2026-01-01', '2026-10-21');
        self::assertSame(-1000, $income['rev'][0]['balance_minor']);
        self::assertSame(-500, $income['exp'][0]['balance_minor']);
        self::assertSame(-1000, $income['revenue']);
        self::assertSame(-500, $income['expenses']);
        self::assertSame(-500, $income['profit_minor']);
        self::assertNull($income['gross_margin_percent']);
        $trial = collect($fs->trialBalance($company->id, '2026-10-21'))->keyBy('code');
        self::assertSame(1000, $trial['4200']['balance_minor'], 'Trial balance retains account normal-balance signs.');
        self::assertSame(500, $trial['6200']['balance_minor']);
        $this->get('/reports')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('income.rev.0.balance_minor', -1000)->where('income.exp.0.balance_minor', -500));
        $path = tempnam(sys_get_temp_dir(), 'tsl-range-export-');
        try {
            app(ReportService::class)->xlsx($company, '2026-01-01', '2026-10-21', $path);
            $book = IOFactory::load($path);
            $amounts = array_column($book->getSheetByName('Income Statement')->toArray(), 1, 0);
            self::assertSame('-10.00', $amounts['Synthetic sales returns']);
            self::assertSame('-5.00', $amounts['Synthetic expense recoveries']);
            self::assertSame('Unavailable', $amounts['Gross margin']);
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }
    }

    public function test_gross_profit_reconciles_posted_sales_and_cost_of_sales_across_dashboard_reports_and_excel(): void
    {
        [$company, $account] = $this->fixture();
        $owner = auth()->user();
        $date = '2026-10-20';
        $this->postJournal($company, $account('1000'), $account('4000'), 125000, $date);
        $this->postJournal($company, $account('4000'), $account('1000'), 5000, $date);
        $this->postJournal($company, $account('5000'), $account('1000'), 48000, $date);
        $this->postJournal($company, $account('1000'), $account('5000'), 3000, $date);
        $this->postJournal($company, $account('1000'), $account('4100'), 8000, $date);
        $this->postJournal($company, $account('6000'), $account('1000'), 23000, $date);
        $this->postJournal($company, $account('1000'), $account('4000'), 980000, '2026-10-21');
        $this->postJournal($company, $account('5000'), $account('1000'), 920000, '2026-10-14');
        [$other, $otherAccount] = $this->fixture();
        $this->postJournal($other, $otherAccount('1000'), $otherAccount('4000'), 884000, $date);
        $this->actingAs($owner)->withSession(['company_id' => $company->id, 'password_hash_web' => $owner->getAuthPassword()]);

        $period = ['from' => '2026-10-15', 'to' => $date];
        $query = http_build_query($period);
        $expectedTotals = ['sales' => 120000, 'cost_of_sales' => 45000, 'gross_profit' => 75000,
            'other_income' => 8000, 'operating_expenses' => 23000, 'net_profit' => 60000];
        foreach (['/reports', '/dashboard'] as $route) {
            $this->get($route.'?'.$query)->assertOk()->assertInertia(function (Assert $page) use ($expectedTotals) {
                foreach ($expectedTotals as $key => $total) {
                    $page->where('income.sections.'.$key.'.total_minor', $total);
                }
                $page->where('income.gross_margin_percent', 62.5)->where('income.profit_minor', 60000)
                    ->where('income.revenue', 128000)->where('income.expenses', 68000);
            });
        }
        foreach (['cost_of_sales' => 45000, 'gross_profit' => 75000, 'operating_expenses' => 23000] as $metric => $minor) {
            $this->getJson('/reports/explain?'.http_build_query($period + ['metric' => $metric]))->assertOk()->assertJsonPath('total_minor', $minor);
        }
        $this->getJson('/reports/explain?'.http_build_query($period + ['metric' => 'gross_profit']))->assertJsonPath('lines.total', 4);
        $service = app(ReportService::class);
        $report = $service->data($company, $period['from'], $period['to']);
        self::assertTrue($report['balance']['balanced']);
        self::assertSame($expectedTotals, array_map(fn ($section) => $section['total_minor'], $report['income']['sections']));
        $this->assertStringContainsString('62.5%', view('reports.management', $report)->render());

        $path = tempnam(sys_get_temp_dir(), 'tsl-gross-report-');
        try {
            $service->xlsx($company, $period['from'], $period['to'], $path);
            $book = IOFactory::load($path);
            foreach (['Executive Summary', 'Income Statement'] as $sheet) {
                $amounts = array_column($book->getSheetByName($sheet)->toArray(), 1, 0);
                foreach (['Sales revenue' => '1200.00', 'Cost of sales' => '450.00', 'Gross profit' => '750.00',
                    'Gross margin' => '62.5%', 'Other income' => '80.00', 'Operating and other expenses' => '230.00'] as $label => $value) {
                    self::assertSame($value, $amounts[$label]);
                }
            }
            $book->disconnectWorksheets();
        } finally {
            @unlink($path);
        }
    }

    public function test_three_valid_journals_cannot_transport_a_rounded_combined_balance(): void
    {
        [$company, $account] = $this->fixture();
        $this->postJournal($company, $account('1000'), $account('2000'), Money::MAX_MINOR);
        $this->postJournal($company, $account('1000'), $account('2000'), 2);
        $this->postJournal($company, $account('3000'), $account('1000'), Money::MAX_MINOR);
        self::assertSame(3, JournalEntry::count(), 'The individual postings are within their supported range.');
        self::assertSame(2, (int) DB::table('journal_lines')->where('account_id', $account('1000')->id)->selectRaw('SUM(debit_minor-credit_minor) value')->value('value'));
        self::assertSame(Money::MAX_MINOR + 2, (int) DB::table('journal_lines')->where('account_id', $account('2000')->id)->sum('credit_minor'));

        foreach (['/reports', '/dashboard', '/accounting', '/reports/management.csv', '/reports/management.xlsx', '/reports/management.pdf'] as $url) {
            $response = $this->get($url)->assertStatus(422)->assertHeaderMissing('Location');
            $response->assertInertia(fn (Assert $page) => $page->component('Errors/FinancialRange')
                ->where('message', FinancialRangeException::MESSAGE)->missing('income')->missing('balance')->missing('trialBalance'));
            self::assertStringContainsString('private', $response->headers->get('Cache-Control'));
            self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            self::assertDoesNotMatchRegularExpression('/900719925474099[23]|SQLSTATE|select .* from|Synthetic aggregate boundary/i', $response->getContent());
        }
        // Reuse the actual page version, including when the production build is present.
        $version = $response->inertiaPage()['version'] ?? '';
        $this->getJson('/reports')->assertStatus(422)->assertExactJson(['message' => FinancialRangeException::MESSAGE]);
        $this->get('/reports', ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'Accept' => 'text/html'])->assertStatus(422)
            ->assertHeader('X-Inertia', 'true')->assertJsonPath('component', 'Errors/FinancialRange')
            ->assertJsonMissingPath('props.balance')->assertJsonPath('props.message', FinancialRangeException::MESSAGE);
        // Even a safe net cannot conceal unsupported gross evidence totals.
        $this->getJson('/reports/explain?metric=cash')->assertStatus(422)->assertExactJson(['message' => FinancialRangeException::MESSAGE]);
        self::assertSame(3, JournalEntry::count());
    }

    public function test_overall_gross_totals_are_checked_even_when_each_account_is_within_range(): void
    {
        [$company, $account] = $this->fixture();
        $this->postJournal($company, $account('1000'), $account('3000'), Money::MAX_MINOR);
        $this->postJournal($company, $account('1100'), $account('2000'), 1);
        $this->getJson('/reports')->assertStatus(422)->assertExactJson(['message' => FinancialRangeException::MESSAGE]);
    }

    public function test_explanation_accepts_exact_limit_and_refuses_positive_and_negative_overflow(): void
    {
        [$company, $account] = $this->fixture();
        $this->postJournal($company, $account('1000'), $account('4000'), Money::MAX_MINOR);
        $this->getJson('/reports/explain?metric=revenue')->assertOk()->assertJsonPath('total_minor', Money::MAX_MINOR);
        $this->postJournal($company, $account('1000'), $account('4000'), 2);
        $this->getJson('/reports/explain?metric=revenue')->assertStatus(422)->assertExactJson(['message' => FinancialRangeException::MESSAGE]);
        $this->postJournal($company, $account('3000'), $account('6900'), Money::MAX_MINOR);
        $this->postJournal($company, $account('3000'), $account('6900'), 2);
        $this->getJson('/reports/explain?metric=expenses')->assertStatus(422)->assertExactJson(['message' => FinancialRangeException::MESSAGE]);
    }

    public function test_cash_flow_checks_gross_activity_and_opening_balances_without_partial_results(): void
    {
        [$company, $account] = $this->fixture();
        $this->postJournal($company, $account('1000'), $account('3000'), Money::MAX_MINOR, '2026-01-01');
        $this->postJournal($company, $account('1000'), $account('3000'), 2, '2026-01-02');
        foreach (['2026-01-01', '2026-02-01'] as $from) {
            try {
                app(FinancialStatementService::class)->cashFlow($company->id, $from, '2026-10-21');
                self::fail('Unsupported gross activity or opening balance must not yield cash-flow figures.');
            } catch (FinancialRangeException $exception) {
                self::assertSame(FinancialRangeException::MESSAGE, $exception->getMessage());
            }
        }
    }

    public function test_reconciliation_rejects_oversized_difference_without_saving_a_result(): void
    {
        [$company, $account] = $this->fixture();
        $bank = BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => $account('1000')->id, 'name' => 'Synthetic range bank', 'currency' => 'NGN']);
        $this->postJournal($company, $account('3000'), $account('1000'), Money::MAX_MINOR);
        $payload = ['period_end' => '2026-10-21', 'statement_balance' => Money::toDecimal(Money::MAX_MINOR)];
        $this->postJson('/banking/'.$bank->id.'/reconcile', $payload)->assertStatus(422)->assertExactJson(['message' => FinancialRangeException::MESSAGE]);
        $this->from('/banking')->post('/banking/'.$bank->id.'/reconcile', $payload)->assertRedirect('/banking')->assertSessionHasErrors(['accounting' => FinancialRangeException::MESSAGE]);
        self::assertSame(0, BankReconciliation::count());
        self::assertSame(1, JournalEntry::count());
    }

    public function test_banking_read_refuses_an_oversized_ledger_balance(): void
    {
        [$company, $account] = $this->fixture();
        BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => $account('1000')->id, 'name' => 'Synthetic oversized bank', 'currency' => 'NGN']);
        $this->postJournal($company, $account('1000'), $account('3000'), Money::MAX_MINOR);
        $this->postJournal($company, $account('1000'), $account('3000'), 2);
        $this->getJson('/banking')->assertStatus(422)->assertExactJson(['message' => FinancialRangeException::MESSAGE]);
    }

    public function test_migration_preview_cannot_emit_oversized_totals_before_import_validation(): void
    {
        $this->fixture();
        $job = new MigrationJob(['summary' => []]);
        $job->setRelation('items', collect([
            new MigrationItem(['debit_minor' => Money::MAX_MINOR, 'credit_minor' => 0, 'mapped_account_id' => 1, 'validation_status' => 'mapped']),
            new MigrationItem(['debit_minor' => 2, 'credit_minor' => 0, 'mapped_account_id' => 1, 'validation_status' => 'mapped']),
        ]));
        $this->expectException(FinancialRangeException::class);
        app(MigrationStudioService::class)->validation($job);
    }

    public function test_asset_register_transports_only_exact_individual_operands_for_bigint_totals(): void
    {
        [$company, $account] = $this->fixture();
        $attributes = ['company_id' => $company->id, 'asset_account_id' => $account('1500')->id,
            'accum_depr_account_id' => $account('1510')->id, 'depr_expense_account_id' => $account('6100')->id,
            'category' => 'Synthetic', 'acquired_on' => '2026-10-21', 'useful_life_months' => 36,
            'residual_value_minor' => 0, 'method' => 'straight_line', 'status' => 'active'];
        $first = FixedAsset::create($attributes + ['name' => 'Synthetic maximum asset', 'cost_minor' => Money::MAX_MINOR, 'accumulated_depreciation_minor' => Money::MAX_MINOR]);
        FixedAsset::create($attributes + ['name' => 'Synthetic small asset', 'cost_minor' => 2, 'accumulated_depreciation_minor' => 0]);
        $this->get('/assets')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('assets.data.0.cost_minor', Money::MAX_MINOR)->where('assets.data.1.cost_minor', 2));
        // Historical/corrupt operands must not reach JavaScript rounded before BigInt sees them.
        $first->update(['cost_minor' => Money::MAX_MINOR + 1]);
        $this->getJson('/assets')->assertStatus(422)->assertExactJson(['message' => FinancialRangeException::MESSAGE]);
    }
}
