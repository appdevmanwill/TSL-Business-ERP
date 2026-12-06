<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\CurrencyRate;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\JournalService;
use App\Services\PaymentService;
use App\Services\RoleManagementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class CashForecastWorkflowTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private const PATH = '/reports/cash-forecast';

    private const TODAY = '2026-11-23';

    public function test_weekly_cash_uses_outstanding_amounts_booked_movements_and_daily_deficits(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $accounts = Account::where('company_id', $company->id)->pluck('id', 'code');
        $journals = app(JournalService::class);
        $journals->post($company->id, self::TODAY, 'Synthetic opening equity', [
            ['account_id' => $accounts['1000'], 'debit_minor' => 90000, 'credit_minor' => 0],
            ['account_id' => $accounts['3000'], 'debit_minor' => 0, 'credit_minor' => 90000],
        ], 'manual_journal');
        $overdue = $this->document($company, $owner, 'invoice', 40000, '2026-11-20');
        $this->receipt($company, $owner, $overdue, self::TODAY, 10000, $accounts['1000']);
        $documents = app(DocumentService::class);
        $documents->post($documents->create($company->id, ['type' => 'sales_credit', 'source_document_id' => $overdue->id, 'issue_date' => self::TODAY,
            'lines' => [['description' => 'Synthetic service credit', 'quantity' => '1', 'unit_price_minor' => 10000]]], $owner->id), $owner->id);
        $this->document($company, $owner, 'invoice', 30000, '2026-11-29');
        $booked = $this->document($company, $owner, 'invoice', 5000, '2026-11-25');
        $this->receipt($company, $owner, $booked, '2026-11-26', 5000, $accounts['1000']);
        $this->document($company, $owner, 'bill', 150000, '2026-11-24');
        $this->document($company, $owner, 'bill', 10000, null);
        $this->document($company, $owner, 'invoice', 5000, '2027-02-22');
        $this->document($company, $owner, 'invoice', 2500, '2027-02-21');
        $journals->post($company->id, '2026-11-30', 'Synthetic dated cash operating cost', [
            ['account_id' => $accounts['6000'], 'debit_minor' => 1200, 'credit_minor' => 0],
            ['account_id' => $accounts['1000'], 'debit_minor' => 0, 'credit_minor' => 1200],
        ], 'manual_journal');
        $secondCash = Account::create(['company_id' => $company->id, 'code' => 'QA-BANK', 'name' => 'Synthetic second cash account',
            'type' => 'asset', 'subtype' => 'bank', 'normal_balance' => 'debit', 'active' => true]);
        $journals->post($company->id, '2026-11-27', 'Synthetic cash transfer', [
            ['account_id' => $secondCash->id, 'debit_minor' => 40000, 'credit_minor' => 0],
            ['account_id' => $accounts['1000'], 'debit_minor' => 0, 'credit_minor' => 40000],
        ], 'manual_journal');
        $snapshot = fn () => hash('sha256', json_encode(array_map(fn ($table) => DB::table($table)->orderBy('id')->get(), [
            'business_documents', 'payments', 'payment_allocations', 'journal_entries', 'journal_lines',
        ]), JSON_THROW_ON_ERROR));
        $before = $snapshot();

        $this->get(self::PATH)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Reports/CashForecast')
            ->where('forecast.opening_minor', 100000)->where('forecast.from', self::TODAY)->where('forecast.through', '2027-02-21')
            ->has('forecast.baseline.weeks', 13)->where('forecast.baseline.weeks.0.receipts', 50000)
            ->where('forecast.baseline.weeks.0.posted_in', 5000)->where('forecast.baseline.weeks.0.posted_out', 0)
            ->where('forecast.baseline.weeks.0.payments', 150000)->where('forecast.baseline.weeks.0.closing_minor', 5000)
            ->where('forecast.baseline.lowest_minor', -30000)->where('forecast.baseline.first_deficit_on', '2026-11-24')
            ->where('forecast.baseline.weeks.1.posted_out', 1200)->where('forecast.baseline.weeks.12.receipts', 2500)
            ->where('forecast.baseline.closing_minor', 6300)->where('forecast.undated.payments', 10000)
            ->where('forecast.baseline.beyond.receipts', 5000)->where('forecast.scenario', null));

        $this->postJson(self::PATH.'/scenario', ['receipt_delay_days' => 7, 'entries' => [
            ['on' => '2026-11-25', 'direction' => 'out', 'amount' => '20.00', 'description' => 'Synthetic upcoming payroll'],
            ['on' => '2026-11-30', 'direction' => 'in', 'amount' => '12.00', 'description' => 'Synthetic other cash'],
        ]])->assertOk()->assertJsonPath('baseline.closing_minor', 6300)
            ->assertJsonPath('scenario.weeks.0.receipts', 0)->assertJsonPath('scenario.weeks.0.planned_out', 2000)
            ->assertJsonPath('scenario.weeks.0.closing_minor', -47000)->assertJsonPath('scenario.lowest_minor', -52000)
            ->assertJsonPath('scenario.weeks.1.receipts', 50000)->assertJsonPath('scenario.weeks.1.planned_in', 1200)
            ->assertJsonPath('scenario.beyond.receipts', 7500)->assertJsonPath('scenario.closing_minor', 3000);
        $this->postJson(self::PATH.'/scenario', ['receipt_delay_days' => 0, 'entries' => [
            ['on' => '2027-02-22', 'direction' => 'out', 'amount' => '0.00', 'description' => 'Outside forecast'],
        ]])->assertUnprocessable()->assertJsonValidationErrors(['entries.0.on', 'entries.0.amount']);
        $this->assertSame($before, $snapshot());
    }

    public function test_currency_rates_and_forecast_visibility_are_tenant_scoped(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $this->document($company, $owner, 'invoice', 200, self::TODAY, 'USD', '1200');
        $this->document($company, $owner, 'bill', 100, self::TODAY, 'EUR', '1700');
        foreach ([['2026-11-15', '1500'], ['2026-11-24', '2000']] as [$effective, $rate]) {
            CurrencyRate::create(['company_id' => $company->id, 'base_currency' => 'NGN', 'currency' => 'USD',
                'effective_date' => $effective, 'rate' => $rate, 'active' => true, 'created_by' => $owner->id]);
        }
        [$other, $foreignOwner] = $this->companyFixture();
        $this->document($other, $foreignOwner, 'invoice', 999000, self::TODAY);
        $this->actingAs($owner)->withSession(['company_id' => $company->id, 'password_hash_web' => $owner->getAuthPassword()]);
        $this->get(self::PATH)->assertInertia(fn (Assert $page) => $page->where('forecast.baseline.weeks.0.receipts', 300000)
            ->where('forecast.baseline.weeks.0.payments', 170000)->where('forecast.original_rate_count', 1)
            ->where('forecast.baseline.closing_minor', 130000));
        $limited = User::create(['name' => 'Synthetic limited forecaster', 'username' => Str::random(16),
            'email' => Str::random(15).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($limited->id, ['status' => 'active']);
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic report reader', 'slug' => 'qa_cash_report', 'permissions' => ['reports.view'], 'confirmed' => true]);
        $roles->assign($company, $owner, $limited, [$role->id]);
        $this->actingAs($limited)->withSession(['company_id' => $company->id, 'password_hash_web' => $limited->getAuthPassword()]);
        $this->get(self::PATH)->assertForbidden();
        $this->postJson(self::PATH.'/scenario', ['receipt_delay_days' => 0])->assertForbidden();
    }

    private function document(Company $company, User $owner, string $type, int $minor, ?string $due, string $currency = 'NGN', string $rate = '1'): BusinessDocument
    {
        $documents = app(DocumentService::class);

        return $documents->post($documents->create($company->id, ['type' => $type, 'issue_date' => '2026-11-17', 'due_date' => $due,
            'currency' => $currency, 'exchange_rate' => $rate, 'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic trading party'],
            'lines' => [['description' => 'Synthetic services', 'quantity' => '1', 'unit_price_minor' => $minor]],
        ], $owner->id), $owner->id);
    }

    private function receipt(Company $company, User $owner, BusinessDocument $invoice, string $date, int $amount, int $cash): void
    {
        app(PaymentService::class)->post($company->id, ['direction' => 'receipt', 'payment_date' => $date, 'currency' => 'NGN',
            'exchange_rate' => '1', 'amount_minor' => $amount, 'cash_account_id' => $cash,
            'allocations' => [['document_id' => $invoice->id, 'document_amount_minor' => $amount, 'payment_amount_minor' => $amount]],
        ], $owner->id);
    }
}
