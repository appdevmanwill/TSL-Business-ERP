<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Department;
use App\Models\FinancialBudgetVersion;
use App\Models\FiscalYear;
use App\Models\Project;
use App\Models\QuickTransaction;
use App\Models\User;
use App\Services\ProcurementBillMatcher;
use App\Services\ProcurementService;
use App\Services\ProjectPurchaseBudget;
use App\Services\ProjectService;
use App\Services\RoleManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class AnnualBudgetSpendingTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_posted_actual_and_approved_commitments_are_scoped_and_matched_bills_replace_commitment_once(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 20)->startOfDay()->addHours(12));
        [$company, $owner] = $this->companyFixture();
        $supplier = $this->supplier($company);
        $project = $this->project($company, $owner);
        $department = Department::create(['company_id' => $company->id, 'code' => 'OPS', 'name' => 'Operations', 'active' => true]);
        $expense = $this->account($company, '6000');
        $this->budget($company, '200.00', 'off', 'Company expense budget');
        $limit = $this->budget($company, '80.00', 'enforce', 'Project operations', [
            'account_id' => $expense, 'department_id' => $department->id, 'project_id' => $project->id,
        ]);
        $procurement = app(ProcurementService::class);
        $reviewer = $this->reviewer($company, $owner);
        $purchase = $procurement->submit($company, $owner, [
            'supplier_id' => $supplier->id, 'project_id' => $project->id, 'department_id' => $department->id,
            'currency' => 'NGN', 'exchange_rate' => '1', 'purpose' => 'Synthetic mixed-account order',
            'lines' => [
                ['account_id' => $expense, 'description' => 'Project service', 'quantity' => '3', 'unit_price' => '20.00'],
                ['account_id' => $this->account($company, '5000'), 'description' => 'Subcontract cost', 'quantity' => '1', 'unit_price' => '15.00'],
                ['account_id' => $this->account($company, '1200'), 'description' => 'Stock for resale', 'quantity' => '1', 'unit_price' => '100.00'],
            ],
        ]);
        $this->assertPosition($limit, [0, 0, 0, 8000]);
        $procurement->review($company, $reviewer, $purchase, true, null);
        $this->assertPosition($limit, [0, 6000, 0, 2000]);
        $global = FinancialBudgetVersion::where('company_id', $company->id)->whereNull('project_id')->sole();
        $this->assertPosition($global, [0, 7500, 0, 12500]);
        $this->travel(1)->days();
        $order = $procurement->issue($company, $owner, $purchase->fresh());
        $this->assertPosition($limit, [0, 0, 6000, 2000]);
        $this->assertPosition($limit, [0, 6000, 0, 2000], '2026-11-20');
        $day = $company->localNow()->toDateString();
        $receipt = $procurement->receive($company, $reviewer, $order, ['received_on' => $day, 'reference' => 'Synthetic services received',
            'lines' => [['line_id' => $purchase->lines()->where('account_id', $expense)->sole()->id, 'quantity' => '2']]]);
        $bill = app(ProcurementBillMatcher::class)->createBill($company, $owner, $order, ['posting_date' => $day, 'supplier_invoice_date' => $day,
            'invoice_reference' => 'Synthetic first line bill', 'invoice_total' => '20.00', 'invoice_tax' => '0.00', 'exchange_rate' => '1',
            'lines' => [['receipt_line_id' => $receipt->lines()->sole()->id, 'quantity' => '1', 'unit_price' => '20.00']]]);
        $scope = $limit->only(['account_id', 'department_id', 'project_id']);
        $revised = $this->budget($company, '25.00', 'enforce', 'Revised operations budget', $scope);
        $this->assertPosition($revised, [0, 0, 6000, -3500]);
        $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertPosition($revised, [2000, 0, 4000, -3500]);
        $procurement->close($company, $owner, $order, 'Cancel the remaining service and stock order.');
        $this->assertPosition($revised, [2000, 0, 2000, -1500]);
        $this->assertPosition($global, [2000, 0, 2000, 16000]);
        $this->assertDatabaseCount('journal_entries', 1);
    }

    public function test_direct_warning_requires_acknowledgment_and_hard_limit_keeps_bill_and_expense_draft_unposted(): void
    {
        [$company, $owner] = $this->companyFixture();
        $account = $this->account($company, '6000');
        $scope = ['account_id' => $account];
        $this->budget($company, '100.00', 'warn', 'Confirmed warning budget', $scope);
        $this->post('/transactions', $this->expense($company, '90.00'))->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/documents/bill', $this->bill($company, '20.00'))->assertRedirect()->assertSessionHasNoErrors();
        $bill = BusinessDocument::where('company_id', $company->id)->sole();
        $this->postJson('/documents/view/'.$bill->id.'/post')->assertUnprocessable()->assertJsonValidationErrors('budget')
            ->assertJsonPath('errors.budget.0', 'This would exceed an annual budget by up to NGN 10.00. Confirm the overrun and enter a reason to proceed.');
        $this->assertSame('draft', $bill->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->post('/documents/view/'.$bill->id.'/post', $this->acknowledgment())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_events', ['event' => 'financial_budget.posting_overrun_acknowledged', 'user_id' => $owner->id]);
        $limit = $this->budget($company, '120.00', 'enforce', 'Confirmed hard budget', $scope);
        $this->post('/documents/bill', $this->bill($company, '20.00'))->assertRedirect()->assertSessionHasNoErrors();
        $tooMuch = BusinessDocument::where('company_id', $company->id)->latest('id')->firstOrFail();
        $this->postJson('/documents/view/'.$tooMuch->id.'/post', $this->acknowledgment())->assertUnprocessable();
        $this->postJson('/transactions', $this->expense($company, '20.00') + $this->acknowledgment())->assertUnprocessable();
        $this->post('/transactions/drafts', $this->expense($company, '20.00'))->assertRedirect()->assertSessionHasNoErrors();
        $draft = QuickTransaction::where('company_id', $company->id)->where('status', 'draft')->sole();
        $this->postJson('/transactions/'.$draft->id.'/post', ['expected_revision' => $draft->revision(), 'confirmed' => true] + $this->acknowledgment())
            ->assertUnprocessable();
        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertSame('draft', $tooMuch->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 2);
        $this->assertPosition($limit, [11000, 0, 0, 1000]);
        $this->assertSame(1, AuditEvent::where('company_id', $company->id)->where('event', 'financial_budget.posting_overrun_acknowledged')->count());
    }

    public function test_order_amendment_checks_project_and_annual_limits_on_the_net_commitment_change(): void
    {
        [$company, $owner] = $this->companyFixture();
        $project = $this->project($company, $owner);
        $expense = $this->account($company, '6000');
        $limit = $this->budget($company, '1000.00', 'enforce', 'Synthetic controlled service spend', ['project_id' => $project->id, 'account_id' => $expense]);
        $this->put('/projects/'.$project->id.'/purchase-budget', ['mode' => 'enforce', 'reference' => 'Synthetic Finance control decision', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $normal = $this->reviewer($company, $owner);
        $finance = $this->reviewer($company, $owner, true);
        $procurement = app(ProcurementService::class);
        $data = ['supplier_id' => $this->supplier($company)->id, 'project_id' => $project->id, 'currency' => 'NGN', 'exchange_rate' => '1',
            'purpose' => 'Synthetic original project order', 'lines' => [['account_id' => $expense, 'description' => 'Project services', 'quantity' => '8', 'unit_price' => '100.00']]];
        $original = $procurement->submit($company, $owner, $data);
        $procurement->review($company, $normal, $original, true, null);
        $order = $procurement->issue($company, $owner, $original);
        $procurement->receive($company, $normal, $order, ['received_on' => $company->localNow()->toDateString(), 'reference' => 'Synthetic committed delivery',
            'lines' => [['line_id' => $original->lines()->sole()->id, 'quantity' => '2']]]);
        $amendment = $procurement->submit($company, $owner, [
            'purpose' => 'Synthetic remaining scope price change', 'amendment_reference' => 'SUPPLIER-AMEND-1',
            'amendment_basis' => $procurement->amendmentBasis($order)['sha256'],
            'lines' => [['account_id' => $expense, 'description' => 'Remaining project services', 'quantity' => '6', 'unit_price' => '140.00']],
        ] + $data, amending: $order);
        $url = '/procurement/requests/'.$amendment->id;
        $this->selectActor($company, $normal);
        $this->get($url)->assertInertia(fn ($page) => $page->where('budget.candidate_minor', 24000)->where('budget.projected_minor', 104000)
            ->where('budget.overrun_minor', 4000)->where('annualWarnings.0.overrun_minor', 4000));
        $this->postJson($url.'/review', ['decision' => 'approve', 'confirmed' => true] + $this->acknowledgment())->assertUnprocessable()
            ->assertJsonPath('message', 'This purchase exceeds the project budget. An independent Finance exception is required.');
        $this->selectActor($company, $finance);
        $revision = $this->annualRevision($url);
        $this->post($url.'/review', ['decision' => 'approve', 'confirmed' => true, 'annual_budget_revision' => $revision] + $this->acknowledgment())
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->selectActor($company, $owner);
        $this->assertPosition($limit, [0, 24000, 80000, -4000]);
        $this->assertNull($order->fresh()->closed_at);
        $this->post($url.'/order', ['confirmed' => true, 'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertPosition($limit, [0, 0, 104000, -4000]);
        $this->assertSame(104000, app(ProjectPurchaseBudget::class)->position($company, $project, $company->localNow()->toDateString())['used_minor']);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_annual_requisition_exception_is_independent_and_rechecked_when_finance_changes_the_ceiling(): void
    {
        [$company, $owner] = $this->companyFixture();
        $limit = $this->budget($company, '50.00', 'enforce', 'Annual approval budget');
        $procurement = app(ProcurementService::class);
        $ordinary = $this->reviewer($company, $owner);
        $finance = $this->reviewer($company, $owner, true);
        $request = $procurement->submit($company, $owner, [
            'supplier_id' => $this->supplier($company)->id, 'currency' => 'NGN', 'exchange_rate' => '1', 'purpose' => 'Synthetic overrun',
            'lines' => [['account_id' => $this->account($company, '6000'), 'description' => 'Service', 'quantity' => '1', 'unit_price' => '60.00']],
        ]);
        $path = '/procurement/requests/'.$request->id;
        $approval = ['decision' => 'approve', 'confirmed' => true];
        $this->selectActor($company, $ordinary);
        $this->get($path)->assertInertia(fn ($page) => $page->where('annualWarnings.0.id', $limit->id)->where('annualWarnings.0.overrun_minor', 1000));
        $this->postJson($path.'/review', $approval + $this->acknowledgment())->assertUnprocessable()
            ->assertJsonPath('message', 'This purchase exceeds an annual budget. An independent Finance exception is required.');
        $this->selectActor($company, $finance);
        $this->postJson($path.'/review', $approval)->assertUnprocessable()->assertJsonValidationErrors('budget');
        $before = $this->annualRevision($path);
        $this->post($path.'/review', $approval + $this->acknowledgment() + ['annual_budget_revision' => $before])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1000, $request->fresh()->annual_budget_exceptions[$limit->id]);
        $this->selectActor($company, $owner);
        $changed = $this->budget($company, '45.00', 'enforce', 'Revised ceiling reference');
        $confirm = ['confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
        $this->postJson($path.'/order', $confirm + $this->acknowledgment())->assertUnprocessable();
        $this->selectActor($company, $finance);
        $this->postJson($path.'/order', $confirm + $this->acknowledgment() + ['annual_budget_revision' => $before])
            ->assertUnprocessable()->assertJsonPath('errors.budget.0', 'The annual budget projection changed. Review the current amounts and confirm again.');
        $this->post($path.'/order', $confirm + $this->acknowledgment() + ['annual_budget_revision' => $this->annualRevision($path)])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1500, $request->fresh()->annual_budget_exceptions[$changed->id]);
        $this->assertSame(1, $request->order()->count());
        $this->assertSame(2, AuditEvent::where('company_id', $company->id)->where('event', 'financial_budget.purchase_overrun_authorized')->count());
        $this->assertDatabaseCount('journal_entries', 0);
    }

    private function budget(Company $company, string $amount, string $mode, string $reference, array $scope = []): FinancialBudgetVersion
    {
        $year = FiscalYear::where('company_id', $company->id)->sole();
        $this->post('/accounting/budgets', ['fiscal_year_id' => $year->id, 'amount' => $amount, 'mode' => $mode,
            'reference' => $reference, 'confirmed' => true] + $scope)->assertRedirect()->assertSessionHasNoErrors();

        return FinancialBudgetVersion::where('company_id', $company->id)->latest('id')->firstOrFail();
    }

    private function assertPosition(FinancialBudgetVersion $budget, array $expected, ?string $asOf = null): void
    {
        $this->get('/accounting/budgets'.($asOf ? '?as_of='.$asOf : ''))->assertInertia(function ($page) use ($budget, $expected) {
            $row = collect($page->toArray()['props']['report']['data'])->firstWhere('id', $budget->id);
            $this->assertNotNull($row);
            $this->assertSame($expected, [$row['actual_minor'], $row['reserved_minor'], $row['open_order_minor'], $row['available_minor']]);
        });
    }

    private function reviewer(Company $company, User $owner, bool $finance = false): User
    {
        $code = Str::lower(Str::random(12));
        $reviewer = User::create(['name' => 'Synthetic budget reviewer', 'username' => 'reviewer_'.$code,
            'email' => $code.'@example.test', 'password' => Str::random(25), 'status' => 'active']);
        $company->users()->attach($reviewer->id, ['status' => 'active']);
        $roles = app(RoleManagementService::class);
        $permissions = ['procurement.view', 'procurement.approve', 'procurement.receive', 'procurement.order'];
        if ($finance) {
            $permissions[] = 'procurement.override_budget';
        }
        $role = $roles->save($company, $owner, ['name' => 'Synthetic '.$code, 'slug' => 'reviewer_'.$code, 'confirmed' => true, 'permissions' => $permissions]);
        $roles->assign($company, $owner, $reviewer, [$role->id]);
        app(ProcurementService::class)->setLimit($company, $owner, $role, 100000);

        return $reviewer;
    }

    private function project(Company $company, User $owner): Project
    {
        $buyer = Contact::create(['company_id' => $company->id, 'name' => 'Synthetic project customer', 'type' => 'customer']);

        return app(ProjectService::class)->save($company, $owner, ['code' => 'SPEND-01', 'name' => 'Synthetic mixed purchases',
            'status' => 'active', 'budget' => '1000.00', 'currency' => 'NGN', 'contact_id' => $buyer->id, 'manager_id' => $owner->id]);
    }

    private function bill(Company $company, string $amount): array
    {
        return ['type' => 'bill', 'contact_mode' => 'existing', 'contact_id' => $this->supplier($company)->id,
            'currency' => 'NGN', 'exchange_rate' => '1', 'issue_date' => $company->localNow()->toDateString(),
            'lines' => [['account_id' => $this->account($company, '6000'), 'description' => 'Test service', 'quantity' => '1', 'unit_price' => $amount]]];
    }

    private function expense(Company $company, string $amount): array
    {
        return ['type' => 'expense', 'transaction_date' => $company->localNow()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1',
            'cash_account_id' => $this->account($company, '1000'), 'category_account_id' => $this->account($company, '6000'),
            'amount' => $amount, 'description' => 'Synthetic budget expense'];
    }

    private function supplier(Company $company): Contact
    {
        return Contact::firstOrCreate(['company_id' => $company->id, 'type' => 'supplier', 'name' => 'Synthetic budget supplier']);
    }

    private function acknowledgment(): array
    {
        return ['budget_acknowledged' => true, 'budget_reason' => 'Synthetic Finance exception reason.'];
    }

    private function annualRevision(string $path): string
    {
        return $this->get($path)->assertOk()->viewData('page')['props']['annualBudgetRevision'];
    }

    private function selectActor(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    private function account(Company $company, string $code): int
    {
        return Account::where('company_id', $company->id)->where('code', $code)->sole()->id;
    }
}
