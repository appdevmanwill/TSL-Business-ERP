<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\CompanyLease;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\BankStatementMatching;
use App\Services\BusinessAnalysisService;
use App\Services\CashForecast;
use App\Services\FinancialStatementService;
use App\Services\JournalService;
use App\Services\LeaseAccounting;
use App\Services\LeasePayments;
use App\Services\LeaseSchedule;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\LeaseHistoryValidator;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\Portability\RestoreRecords;
use App\Services\StatutoryTaxService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class LeaseAccountingTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private function fixture(Company $company): array
    {
        $accounts = [];
        foreach (LeaseAccounting::ACCOUNT_ROLES as $field => [$subtype, $type, $balance, $label]) {
            $accounts[$field] = Account::create(['company_id' => $company->id, 'code' => 'QA-'.$subtype,
                'name' => $label, 'type' => $type, 'subtype' => $subtype, 'normal_balance' => $balance, 'active' => true])->id;
        }
        $supplier = Contact::create(['company_id' => $company->id, 'name' => 'Synthetic colocation provider', 'type' => 'supplier']);
        $accounts['supplier_id'] = $supplier->id;

        return $accounts;
    }

    private function input(array $accounts, array $overrides = []): array
    {
        unset($accounts['clearing_account_id']);

        return $overrides + $accounts + [
            'name' => 'Synthetic managed rack', 'category' => 'colocation', 'reference' => 'LEASE-QA-01',
            'assessment' => 'Finance reviewed the identified equipment, enforceable term and control during use.',
            'discount_basis' => 'Synthetic effective annual financing rate evidence', 'discount_percent' => '12.000000',
            'interest_cash_class' => 'operating', 'commences_on' => '2026-01-01', 'expires_on' => '2026-07-01',
            'payments' => [['due_on' => '2026-07-01', 'amount' => '900.00'], ['due_on' => '2026-03-01', 'amount' => '100.00']],
            'opening_lines' => [], 'eligibility_confirmed' => true,
        ];
    }

    private function reviewer(Company $company): User
    {
        $actor = User::create(['name' => 'Lease Finance reviewer', 'username' => Str::random(15),
            'email' => Str::random(15).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Lease reviewer', 'slug' => Str::lower(Str::random(12))]);
        $role->permissions()->attach(Permission::whereIn('slug', ['assets.view', 'assets.post', 'accounting.view', 'payments.post'])->pluck('id'));
        $company->users()->attach($actor->id, ['status' => 'active']);
        $actor->roles()->attach($role->id, ['company_id' => $company->id]);

        return $actor;
    }

    private function login(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    private function decision(): array
    {
        return ['decision' => 'approve', 'review_reference' => 'Synthetic independent Finance evidence review', 'confirmed' => true];
    }

    public function test_the_dated_schedule_discounts_uneven_instalments_and_retains_unpaid_interest(): void
    {
        $plan = LeaseSchedule::build('2026-01-01', '12.000000', ['2026-03-01' => 10000, '2026-07-01' => 90000]);
        self::assertSame(94900, $plan['initial_liability_minor']);
        self::assertSame([1755, 3345], array_column($plan['periods'], 'interest_minor'));
        self::assertSame([86655, 0], array_column($plan['periods'], 'closing_minor'));
        self::assertSame(1755, LeaseSchedule::interestThrough('2026-01-01', '12.000000', $plan['periods'], '2026-03-01'));
        self::assertSame(5100, LeaseSchedule::interestThrough('2026-01-01', '12.000000', $plan['periods'], '2026-07-05'));
        $small = LeaseSchedule::build('2026-01-01', '12.000000', ['2026-03-01' => 100, '2026-07-01' => 90000]);
        self::assertGreaterThan(100, $small['periods'][0]['interest_minor']);
        self::assertSame(100, $small['periods'][0]['cash_interest_minor']);
        self::assertSame(array_sum(array_column($small['periods'], 'interest_minor')), array_sum(array_column($small['periods'], 'cash_interest_minor')));
        self::assertSame(1100, LeaseSchedule::build('2026-01-01', '0', ['2026-02-01' => 100, '2026-03-01' => 1000])['initial_liability_minor']);
    }

    public function test_reviewed_lease_opens_accrues_and_matches_partial_and_late_payments(): void
    {
        Storage::fake('local');
        [$company, $owner] = $this->companyFixture();
        $accounts = $this->fixture($company);
        $reviewer = $this->reviewer($company);
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->sole();
        $bank = BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => $cash->id, 'name' => 'Synthetic rent bank',
            'account_number' => 'QA-LEASE', 'currency' => 'NGN', 'active' => true]);
        $original = app(JournalService::class)->post($company->id, '2026-01-01', 'Synthetic paid-at-commencement cost', [
            ['account_id' => $accounts['clearing_account_id'], 'debit_minor' => 10000], ['account_id' => $cash->id, 'credit_minor' => 10000],
        ], 'manual_journal', userId: $owner->id);
        $source = $original->lines()->where('account_id', $accounts['clearing_account_id'])->sole();
        $before = JournalEntry::with('lines')->findOrFail($original->id)->toArray();
        $input = $this->input($accounts, ['opening_lines' => [$source->id], 'clearing_account_id' => $accounts['clearing_account_id']]);
        $this->post('/assets/leases', $input)->assertRedirect()->assertSessionHasNoErrors();
        $lease = CompanyLease::sole();
        $url = '/assets/leases/'.$lease->id;
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Assets/LeaseDetail')
            ->where('lease.rou_cost_minor', 104900)->where('lease.status', 'pending')->where('canReview', false));
        self::assertSame(1, JournalEntry::count());
        $this->postJson($url.'/review', $this->decision())->assertUnprocessable();
        $this->login($company, $reviewer);
        $this->from($url)->post($url.'/review', $this->decision())->assertRedirect($url)->assertSessionHasNoErrors();
        self::assertSame('active', $lease->fresh()->status);
        self::assertSame($source->id, $lease->initialCosts()->sole()->claimed_line_id);
        self::assertSame(94900, $lease->fresh()->initial_liability_minor);
        $forecast = app(CashForecast::class)->projection($company, CarbonImmutable::parse('2026-03-01'));
        self::assertSame(1, $forecast['baseline']['beyond']['count']);
        self::assertSame(90000, $forecast['baseline']['beyond']['payments']);

        $service = app(LeasePayments::class);
        $partial = $service->prepare($company, $lease, $owner, ['cash_account_id' => $cash->id, 'paid_on' => '2026-03-01',
            'reference' => 'QA-PART-01', 'amount' => '50.00', 'confirmed' => true]);
        self::assertSame(2, JournalEntry::count());
        self::assertSame(1755, $partial->cash_interest_minor);
        $this->postJson($url.'/payments/'.$partial->id.'/review', $this->decision())->assertUnprocessable();
        $this->from($url)->post($url.'/accrue', ['posting_on' => '2026-03-01', 'confirmed' => true])->assertRedirect($url)->assertSessionHasNoErrors();
        $this->from($url)->post($url.'/payments/'.$partial->id.'/review', $this->decision())->assertRedirect($url)->assertSessionHasNoErrors();
        $statement = BankTransaction::create(['bank_account_id' => $bank->id, 'transaction_date' => '2026-03-01', 'description' => 'Lease part settlement',
            'amount_minor' => -5000, 'currency' => 'NGN', 'source' => 'csv', 'source_hash' => hash('sha256', 'lease-qa-01'), 'status' => 'unmatched']);
        $bankLine = JournalEntry::findOrFail($partial->fresh()->journal_entry_id)->lines()->where('account_id', $cash->id)->sole();
        app(BankStatementMatching::class)->match($company, $bank, $statement, $bankLine->id, $reviewer->id);
        self::assertSame('matched', $statement->fresh()->status);
        $last = $service->prepare($company, $lease, $owner, ['cash_account_id' => $cash->id, 'paid_on' => '2026-07-15',
            'reference' => 'QA-COMB-02', 'amount' => '950.00', 'confirmed' => true]);
        self::assertSame([5000, 90000], $last->allocations()->orderBy('id')->pluck('amount_minor')->all());
        $this->from($url)->post($url.'/accrue', ['posting_on' => '2026-07-15', 'confirmed' => true])->assertRedirect($url)->assertSessionHasNoErrors();
        $service->review($company, $lease, $last, $reviewer, $this->decision());
        $done = $lease->fresh();
        self::assertSame(0, $done->initial_liability_minor + $done->accrued_interest_minor - $done->paid_minor);
        self::assertSame(104900, $done->depreciation_minor);
        self::assertSame($before, JournalEntry::with('lines')->findOrFail($original->id)->toArray());
        self::assertSame(6, JournalEntry::count());
        $statements = app(FinancialStatementService::class);
        $flow = $statements->cashFlow($company->id, '2026-03-01', '2026-07-15');
        self::assertSame(-94900, $flow['financing']);
        self::assertSame(-5100, $flow['operating']);
        self::assertTrue($flow['reconciled']);
        self::assertTrue($flow['classification_complete']);
        self::assertTrue($statements->balanceSheet($company->id, '2026-07-15')['balanced']);
        $analysis = app(BusinessAnalysisService::class)->supplementary($company, '2026-03-01', '2026-07-15');
        self::assertSame(5100, $analysis['cash_comparison']['operating_result']['expense_minor']);
        self::assertSame([['currency' => 'NGN', 'direction' => 'payment', 'amount_minor' => 100000]], $analysis['cash_comparison']['payment_currencies']);
        $taxInput = ['policy_version' => 'NG-CIT-2026-10-22-v1', 'period_start' => '2026-01-01', 'period_end' => '2026-07-15',
            'scope' => 'ordinary_resident_single_trade', 'turnover' => '0', 'fixed_assets' => '0', 'profit_mode' => 'ledger',
            'loss_brought_forward' => '0', 'allowance_brought_forward' => '0', 'franked_income' => '0', 'unrealised_net_gain' => '0',
            'adjustments' => [], 'assets' => [], 'confirmed' => true, 'loss_scope_confirmed' => true];
        $tax = app(StatutoryTaxService::class);
        try {
            $tax->calculate($company, $taxInput);
            self::fail('The tax calculation omitted lease treatment review.');
        } catch (DomainException $error) {
            self::assertStringContainsString('reviewed tax treatment of lease interest', $error->getMessage());
        }
        $calculation = $tax->calculate($company, ['lease_treatment_reference' => 'Synthetic Finance lease treatment'] + $taxInput);
        self::assertSame(5100, $calculation['book_lease_interest_minor']);
        self::assertSame(104900, $calculation['book_lease_depreciation_minor']);
        self::assertSame(0, $calculation['depreciation_add_back_minor']);
        $export = app(CompanyExport::class)->create($company, $owner, 'company');
        $archive = app(PrivateArtifacts::class)->absolute($export);
        $inspector = app(PackageInspector::class);
        $manifest = $inspector->inspect($archive)['manifest'];
        self::assertSame(2, $manifest['counts']['lease_payments']);
        self::assertSame(3, $manifest['counts']['lease_payment_allocations']);
        $rows = [];
        foreach ($inspector->rows($archive, $manifest) as $item) {
            $rows[$item['record']['ref']] = $item;
        }
        self::assertArrayNotHasKey('assessment', $rows['company_leases:'.$lease->id]['record']);
        self::assertSame('lease_payments:'.$last->id, $rows['journal_entries:'.$last->fresh()->journal_entry_id]['record']['source_id']);
        $financialRows = [];
        foreach ($rows as $ref => $item) {
            if (in_array($item['entity'], LeaseHistoryValidator::ENTITIES, true)) {
                $financialRows[$item['entity']][$ref] = $item['record'];
            }
        }
        $altered = array_key_last($financialRows['lease_payment_allocations']);
        $financialRows['lease_payment_allocations'][$altered]['amount_minor']++;
        try {
            app(LeaseHistoryValidator::class)->check($financialRows);
            self::fail('Lease archive inspection did not detect the changed allocation.');
        } catch (DomainException $error) {
            self::assertStringContainsString('instalment', $error->getMessage());
        }
        [$target, $targetOwner] = $this->companyFixture();
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('managed backup');
        app(RestoreRecords::class)->units($target, $targetOwner, 'historical', $manifest, $rows,
            ['journal_entries:'.$last->fresh()->journal_entry_id => 'new']);
    }

    public function test_lease_controls_reject_duplicate_terms_shortcut_posting_and_locked_periods(): void
    {
        [$company, $owner] = $this->companyFixture();
        $accounts = $this->fixture($company);
        $reviewer = $this->reviewer($company);
        $input = $this->input($accounts, ['category' => 'office']);
        $this->postJson('/assets/leases', ['payments' => [['due_on' => '2026-01-01', 'amount' => '100.00']]] + $input)->assertUnprocessable();
        $this->post('/assets/leases', $input)->assertRedirect()->assertSessionHasNoErrors();
        $lease = CompanyLease::sole();
        $this->postJson('/assets/leases', $input)->assertUnprocessable();
        $this->postJson('/assets/leases', ['reference' => 'NEW-LEASE', 'interest_cash_class' => 'financing'] + $input)->assertUnprocessable();
        $this->login($company, $reviewer);
        $period = AccountingPeriod::where('company_id', $company->id)->where('starts_on', '2026-01-01')->sole();
        $period->update(['status' => 'locked']);
        $this->postJson('/assets/leases/'.$lease->id.'/review', $this->decision())->assertUnprocessable();
        self::assertSame('pending', $lease->fresh()->status);
        self::assertSame(0, JournalEntry::count());
        $period->update(['status' => 'open']);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('authorised lease workflow');
        app(JournalService::class)->post($company->id, '2026-01-02', 'Unreviewed lease entry', [
            ['account_id' => $accounts['rou_account_id'], 'debit_minor' => 1000],
            ['account_id' => $accounts['liability_account_id'], 'credit_minor' => 1000],
        ], 'manual_journal', userId: $owner->id);
    }
}
