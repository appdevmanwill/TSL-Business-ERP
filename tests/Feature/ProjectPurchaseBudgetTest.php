<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Project;
use App\Models\PurchaseRequest;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\ProcurementBillMatcher;
use App\Services\ProcurementService;
use App\Services\ProjectPurchaseBudget;
use App\Services\ProjectService;
use App\Services\QuickTransactionService;
use App\Services\RoleManagementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class ProjectPurchaseBudgetTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_active_projects_require_operating_details_and_only_finance_can_change_a_controlled_budget(): void
    {
        [$company, $owner] = $this->companyFixture();
        $base = ['code' => 'DRAFT', 'name' => 'Synthetic draft', 'currency' => 'NGN', 'budget' => '0'];
        $this->postJson('/projects', $base + ['status' => 'active'])->assertUnprocessable()->assertJsonValidationErrors(['contact_id', 'manager_id', 'budget']);
        $this->post('/projects', $base)->assertRedirect()->assertSessionHasNoErrors();
        $draft = Project::where('code', 'DRAFT')->sole();
        $this->assertSame('draft', $draft->status);
        $this->putJson('/projects/'.$draft->id.'/purchase-budget', $this->policy('enforce'))->assertUnprocessable();
        $project = $this->project($company, $owner, '800.00');
        $this->put('/projects/'.$project->id.'/purchase-budget', $this->policy('enforce'))->assertRedirect()->assertSessionHasNoErrors();
        [$manager] = $this->member($company, $owner, ['projects.view', 'projects.manage']);
        $this->selectActor($company, $manager);
        $values = ['code' => $project->code, 'name' => $project->name, 'currency' => 'NGN', 'status' => 'active',
            'contact_id' => $project->contact_id, 'manager_id' => $manager->id];
        $this->putJson('/projects/'.$project->id, $values + ['budget' => '900.00'])->assertForbidden();
        $this->put('/projects/'.$project->id, $values + ['budget' => '800.00', 'description' => 'Updated project notes.'])->assertRedirect()->assertSessionHasNoErrors();
        $this->putJson('/projects/'.$project->id.'/purchase-budget', $this->policy('off'))->assertForbidden();
        $this->assertSame(80000, $project->fresh()->budget_minor);
        $this->assertSame('enforce', $project->fresh()->budget_mode);
        [$other] = $this->companyFixture();
        $this->putJson('/projects/'.$project->id.'/purchase-budget', $this->policy('off'))->assertNotFound();
        $this->selectActor($company, $owner);
        $legacy = app(ProjectService::class)->save($company, $owner, ['code' => 'LEGACY', 'name' => 'Synthetic legacy history', 'currency' => 'NGN',
            'status' => 'active', 'budget' => '0'], recordedHistory: true);
        $this->get('/projects/'.$legacy->id)->assertOk();
        $this->assertNull($legacy->manager_id);
        $this->assertNotSame($other->id, $legacy->company_id);
    }

    public function test_approved_requests_and_open_orders_reserve_once_and_partial_posted_bills_consume_commitments(): void
    {
        [$company, $owner] = $this->companyFixture();
        $project = $this->project($company, $owner, '500.00');
        [$reviewer, $reviewRole] = $this->member($company, $owner, ['procurement.view', 'procurement.approve', 'procurement.receive']);
        app(ProcurementService::class)->setLimit($company, $owner, $reviewRole, 250000);
        $this->put('/projects/'.$project->id.'/purchase-budget', $this->policy('warn'))->assertRedirect()->assertSessionHasNoErrors();
        $request = $this->request($company, $owner, $project, '10');
        $route = '/procurement/requests/'.$request->id;
        $this->selectActor($company, $reviewer);
        $this->postJson($route.'/review', ['decision' => 'approve', 'confirmed' => true])->assertUnprocessable()
            ->assertJsonPath('message', 'Confirm the budget overrun and explain why this purchase should proceed.');
        $this->post($route.'/review', ['decision' => 'approve', 'confirmed' => true] + $this->exception())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertPosition($company, $project, [0, 100000, 0, -50000]);
        $this->selectActor($company, $owner);
        $this->post($route.'/order', $this->confirm())->assertRedirect()->assertSessionHasNoErrors();
        $order = $request->order()->sole();
        $this->assertPosition($company, $project, [0, 0, 100000, -50000]);
        $this->postJson($route.'/withdraw', ['reason' => 'This order has already been issued.'] + $this->confirm())->assertUnprocessable();
        $day = $company->localNow()->toDateString();
        $receipt = app(ProcurementService::class)->receive($company, $reviewer, $order, ['received_on' => $day, 'reference' => 'Synthetic delivery six',
            'lines' => [['line_id' => $request->lines()->sole()->id, 'quantity' => '6']]]);
        $this->post('/procurement/orders/'.$order->id.'/close', ['reason' => 'Release the four undelivered units.'] + $this->confirm())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertPosition($company, $project, [0, 0, 60000, -10000]);
        $bill = app(ProcurementBillMatcher::class)->createBill($company, $owner, $order, [
            'posting_date' => $day, 'supplier_invoice_date' => $day, 'invoice_reference' => 'Synthetic two units',
            'exchange_rate' => '1', 'invoice_total' => '215.00', 'invoice_tax' => '15.00',
            'lines' => [['receipt_line_id' => $receipt->lines()->sole()->id, 'quantity' => '2', 'unit_price' => '100.00']],
        ]);
        $this->assertPosition($company, $project, [0, 0, 60000, -10000]);
        $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertPosition($company, $project, [20000, 0, 40000, -10000]);
        $reserved = $this->request($company, $owner, $project, '3');
        $procurement = app(ProcurementService::class);
        $procurement->review($company, $reviewer, $reserved, true, null, true, 'Authorized soft budget explanation.');
        $this->assertPosition($company, $project, [20000, 30000, 40000, -40000]);
        $this->post('/procurement/requests/'.$reserved->id.'/withdraw', ['reason' => 'Supplier item is no longer required.'] + $this->confirm())
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertPosition($company, $project, [20000, 0, 40000, -10000]);
        $this->get('/projects/'.$project->id)->assertInertia(fn ($page) => $page->where('actuals.purchasing_budget.used_minor', 60000)
            ->where('actuals.cost_minor', 20000));
        $this->assertDatabaseHas('audit_events', ['event' => 'procurement.budget_warning_acknowledged', 'user_id' => $reviewer->id]);
        $this->assertDatabaseHas('audit_events', ['event' => 'procurement.request_withdrawn', 'user_id' => $owner->id]);
    }

    public function test_hard_budget_requires_independent_exception_and_rechecks_issue_if_spend_changes(): void
    {
        [$company, $owner] = $this->companyFixture();
        $project = $this->project($company, $owner, '1000.00');
        [$reviewer, $limitedRole] = $this->member($company, $owner, ['procurement.view', 'procurement.approve']);
        [$finance, $financeRole] = $this->member($company, $owner, ['procurement.view', 'procurement.approve', 'procurement.order', 'procurement.override_budget']);
        foreach ([$limitedRole, $financeRole] as $role) {
            app(ProcurementService::class)->setLimit($company, $owner, $role, 300000);
        }
        $this->put('/projects/'.$project->id.'/purchase-budget', $this->policy('enforce'))->assertRedirect()->assertSessionHasNoErrors();
        $request = $this->request($company, $owner, $project, '12');
        $path = '/procurement/requests/'.$request->id;
        $review = ['decision' => 'approve', 'confirmed' => true] + $this->exception();
        $this->selectActor($company, $reviewer);
        $this->get($path)->assertInertia(fn ($page) => $page->where('budget.projected_minor', 120000)->where('canOverrideBudget', false));
        $this->postJson($path.'/review', $review)->assertUnprocessable()
            ->assertJsonPath('message', 'This purchase exceeds the project budget. An independent Finance exception is required.');
        $this->selectActor($company, $finance);
        $this->postJson($path.'/review', ['decision' => 'approve', 'confirmed' => true])->assertUnprocessable();
        $this->post($path.'/review', $review)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(20000, $request->fresh()->budget_exception_minor);

        app(QuickTransactionService::class)->post($company->id, ['type' => 'expense', 'project_id' => $project->id,
            'transaction_date' => $company->localNow()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1',
            'cash_account_id' => $this->account($company, '1000'), 'category_account_id' => $this->account($company, '6000'),
            'subtotal_minor' => 5000, 'description' => 'Synthetic competing posted expense'], $owner->id);
        $this->selectActor($company, $owner);
        $this->postJson($path.'/order', $this->confirm() + $this->exception())->assertUnprocessable()
            ->assertJsonPath('message', 'This purchase exceeds the project budget. An independent Finance exception is required.');
        $this->assertFalse($request->order()->exists());
        $this->selectActor($company, $finance);
        $this->post($path.'/order', $this->confirm() + $this->exception())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(25000, $request->fresh()->budget_exception_minor);
        $this->assertPosition($company, $project, [5000, 0, 120000, -25000]);
        $this->assertDatabaseHas('audit_events', ['event' => 'procurement.budget_exception_approved', 'user_id' => $finance->id]);
    }

    public function test_as_of_report_respects_order_issue_close_and_requisition_withdrawal_dates(): void
    {
        $started = CarbonImmutable::parse('2026-09-10 09:00:00', 'Africa/Lagos');
        $this->travelTo($started, function () use ($started) {
            [$company, $owner] = $this->companyFixture();
            $project = $this->project($company, $owner, '2000.00');
            [$reviewer, $role] = $this->member($company, $owner, ['procurement.view', 'procurement.approve', 'procurement.receive']);
            $procurement = app(ProcurementService::class);
            $procurement->setLimit($company, $owner, $role, 300000);
            $ordered = $this->request($company, $owner, $project, '6');
            $withdrawn = $this->request($company, $owner, $project, '2');
            $procurement->review($company, $reviewer, $ordered, true, null);
            $procurement->review($company, $reviewer, $withdrawn, true, null);
            $this->travelTo($started->addDay());
            $order = $procurement->issue($company, $owner, $ordered);
            $procurement->receive($company, $reviewer, $order, ['received_on' => '2026-09-11', 'reference' => 'Synthetic delivery',
                'lines' => [['line_id' => $ordered->lines()->sole()->id, 'quantity' => '3']]]);
            $this->travelTo($started->addDays(2));
            $procurement->close($company, $owner, $order, 'Close the undelivered remainder.');
            $procurement->withdraw($company, $owner, $withdrawn, 'Withdraw the unused approved requisition.');
            $budget = app(ProjectPurchaseBudget::class);
            foreach ([
                '2026-09-09' => [0, 0],
                '2026-09-10' => [80000, 0],
                '2026-09-11' => [20000, 60000],
                '2026-09-12' => [0, 30000],
            ] as $asOf => $expected) {
                $position = $budget->position($company, $project, $asOf);
                $this->assertSame($expected, [$position['reserved_minor'], $position['open_order_minor']]);
            }
        });
    }

    private function project(Company $company, User $owner, string $budget): Project
    {
        $customer = Contact::create(['company_id' => $company->id, 'name' => 'Synthetic Systems Customer', 'type' => 'customer']);

        return app(ProjectService::class)->save($company, $owner, ['code' => 'CONTROLLED', 'name' => 'Synthetic plant networking',
            'status' => 'active', 'currency' => 'NGN', 'budget' => $budget, 'contact_id' => $customer->id, 'manager_id' => $owner->id]);
    }

    private function request(Company $company, User $owner, Project $project, string $units): PurchaseRequest
    {
        $supplier = Contact::where('company_id', $company->id)->where('type', 'supplier')->first() ??
            Contact::create(['company_id' => $company->id, 'name' => 'Synthetic supplier', 'type' => 'supplier']);

        return app(ProcurementService::class)->submit($company, $owner, ['project_id' => $project->id, 'supplier_id' => $supplier->id,
            'purpose' => 'Synthetic project equipment', 'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [
                ['description' => 'Synthetic service unit', 'quantity' => $units, 'unit_price' => '100.00',
                    'tax_code_id' => TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->sole()->id,
                    'account_id' => $this->account($company, '6000')],
            ]]);
    }

    private function member(Company $company, User $owner, array $permissions): array
    {
        $roles = app(RoleManagementService::class);
        $key = Str::lower(Str::random(8));
        $role = $roles->save($company, $owner, ['name' => 'Synthetic project role '.$key, 'slug' => 'project_'.$key, 'confirmed' => true, 'permissions' => $permissions]);
        $user = User::create(['name' => 'Synthetic project staff', 'username' => 'staff_'.$key,
            'email' => $key.'@example.test', 'password' => Str::random(24), 'status' => 'active']);
        $company->users()->attach($user->id, ['status' => 'active']);
        $roles->assign($company, $owner, $user, [$role->id]);

        return [$user, $role];
    }

    private function assertPosition(Company $company, Project $project, array $expected): void
    {
        $position = app(ProjectPurchaseBudget::class)->position($company, $project, $company->localNow()->toDateString());
        $this->assertSame($expected, [$position['posted_spend_minor'], $position['reserved_minor'], $position['open_order_minor'], $position['available_minor']]);
    }

    private function selectActor(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    private function policy(string $mode): array
    {
        return ['mode' => $mode, 'reference' => 'Synthetic Finance budget decision', 'confirmed' => true];
    }

    private function confirm(): array
    {
        return ['confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function exception(): array
    {
        return ['budget_acknowledged' => true, 'budget_reason' => 'Synthetic approved budget exception.'];
    }

    private function account(Company $company, string $code): int
    {
        return Account::where('company_id', $company->id)->where('code', $code)->sole()->id;
    }
}
