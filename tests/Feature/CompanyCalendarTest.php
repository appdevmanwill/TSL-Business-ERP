<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\JournalService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class CompanyCalendarTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_clock_preserves_instant_and_uses_documented_zone_fallback(): void
    {
        $this->travelTo(Carbon::parse('2026-10-20T23:30:00Z'));
        foreach (['Africa/Lagos' => '2026-10-21', 'America/Los_Angeles' => '2026-10-20',
            'UTC' => '2026-10-20', 'invalid/legacy-zone' => '2026-10-21'] as $zone => $date) {
            $company = new Company(['timezone' => $zone]);
            self::assertSame($date, $company->localNow()->toDateString());
            self::assertSame(now()->timestamp, $company->localNow()->timestamp);
        }
    }

    public function test_company_calendar_drives_bootstrap_default_reports_provenance_banking_and_exports(): void
    {
        // The PHP host is already in 2027; Los Angeles' books are still in 2026.
        $this->travelTo(Carbon::parse('2027-01-01T00:30:00Z'));
        $this->withoutVite();
        $owner = User::create(['name' => 'Synthetic Calendar Owner', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => 'SyntheticCalendar!123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Calendar Company', 'slug' => Str::lower(Str::random(12)),
            'base_currency' => 'NGN', 'timezone' => 'America/Los_Angeles']);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);
        self::assertSame('2026-01-01', FiscalYear::where('company_id', $company->id)->sole()->starts_on->toDateString());
        self::assertSame('2026-12-31', FiscalYear::where('company_id', $company->id)->sole()->ends_on->toDateString());
        $account = fn ($code) => Account::where('company_id', $company->id)->where('code', $code)->sole();
        app(JournalService::class)->post($company->id, '2026-12-31', 'Synthetic company-local date', [
            ['account_id' => $account('1000')->id, 'debit_minor' => 1234, 'credit_minor' => 0],
            ['account_id' => $account('4000')->id, 'debit_minor' => 0, 'credit_minor' => 1234],
        ], 'manual_journal');
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);
        foreach (['/dashboard', '/reports'] as $url) {
            $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('from', '2026-01-01')->where('to', '2026-12-31')->where('income.revenue', 1234));
        }
        $this->get('/banking')->assertOk()->assertInertia(fn (Assert $page) => $page->where('balanceDate', '2026-12-31'));
        $this->get('/accounting')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('trialBalance.0.debit_minor', 1234));
        $this->getJson('/reports/explain?metric=revenue')->assertOk()
            ->assertJsonPath('from', '2026-01-01')->assertJsonPath('to', '2026-12-31')->assertJsonPath('total_minor', 1234);
        foreach (['csv', 'xlsx', 'pdf'] as $format) {
            $response = $this->get('/reports/management.'.$format)->assertOk();
            self::assertStringContainsString('2026-12-31', $response->headers->get('Content-Disposition'));
        }
        // Explicit user-selected scopes remain authoritative.
        $this->get('/reports?from=2026-01-01&to=2026-12-30')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('from', '2026-01-01')->where('to', '2026-12-30')->where('income.revenue', 0));
    }
}
