<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CostCentre;
use App\Models\CostCode;
use App\Models\Department;
use App\Models\FinancialBudgetVersion;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\QuickTransaction;
use App\Models\User;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\Portability\RestoreRecords;
use App\Services\ProcurementBillMatcher;
use App\Services\ProcurementService;
use App\Services\ProjectService;
use App\Services\RoleManagementService;
use App\Services\TransactionCorrectionService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class FinancialBudgetDimensionsTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_finance_policy_checks_posting_and_credits_keep_the_original_archived_classification(): void
    {
        [$company, $owner] = $this->companyFixture();
        $scope = $this->dimensions($company);
        $project = $this->project($company, $owner);
        $foreign = Company::create(['name' => 'Other company', 'slug' => Str::lower(Str::random(14)), 'base_currency' => 'NGN']);
        $foreignCode = CostCode::create(['company_id' => $foreign->id, 'code' => 'FOREIGN', 'name' => 'Other company code']);
        $input = $this->bill($company);
        $recoveryPath = '/document-drafts/'.Str::uuid();
        $this->putJson($recoveryPath, ['type' => 'bill', 'expected_revision' => 0,
            'payload' => ['department_id' => (string) $scope['department_id'], 'cost_centre_id' => '', 'cost_code_id' => (string) $scope['cost_code_id']]])
            ->assertOk()->assertJsonPath('payload.cost_centre_id', '');
        $this->getJson($recoveryPath)->assertOk()->assertJsonPath('payload.cost_code_id', (string) $scope['cost_code_id']);
        $this->postJson('/documents/bill', $input + ['cost_code_id' => $foreignCode->id])->assertUnprocessable()
            ->assertJsonPath('message', 'Choose a valid cost code from the active company.');
        $this->put('/accounting/budgets/cost-code-policy', ['required' => true, 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/documents/bill', $input)->assertRedirect()->assertSessionHasNoErrors();
        $uncoded = BusinessDocument::where('company_id', $company->id)->sole();
        $this->postJson('/documents/view/'.$uncoded->id.'/post')->assertUnprocessable()
            ->assertJsonPath('message', 'Select a project and a cost code before posting project or cost-of-sales work.');
        $this->assertSame('draft', $uncoded->fresh()->status);
        $this->post('/documents/bill', $input + ['project_id' => $project->id] + $scope)->assertRedirect()->assertSessionHasNoErrors();
        $bill = BusinessDocument::where('company_id', $company->id)->latest('id')->firstOrFail();
        $this->get('/documents/view/'.$bill->id)->assertInertia(fn ($page) => $page->where('classification.cost_code', 'CC01 · Equipment'));
        $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $original = $this->journal($company, $bill, $input['lines'][0]['account_id']);
        $this->assertEquals($scope, $original->only(array_keys($scope)));
        $this->assertEquals(10000, $original->debit_minor);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $original->journal_entry_id,
            'account_id' => $this->account($company, '2000'), 'credit_minor' => 10000, 'cost_code_id' => null]);

        $this->put('/accounting/budgets/catalog/cost_code/'.$scope['cost_code_id'],
            ['code' => 'CC01', 'name' => 'Equipment', 'active' => false])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson('/documents/bill', $input + ['project_id' => $project->id] + $scope)->assertUnprocessable();
        $this->post('/documents/purchase_credit', ['source_document_id' => $bill->id, 'cost_code_id' => $foreignCode->id] + $input)
            ->assertRedirect()->assertSessionHasNoErrors();
        $credit = BusinessDocument::where('company_id', $company->id)->where('type', 'purchase_credit')->sole();
        $this->assertEquals($scope, $credit->only(array_keys($scope)));
        $this->assertEquals($project->id, $credit->project_id);
        $this->post('/documents/view/'.$credit->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $reversed = $this->journal($company, $credit, $input['lines'][0]['account_id']);
        $this->assertEquals($scope, $reversed->only(array_keys($scope)));
        $this->assertEquals(10000, $reversed->credit_minor);
        $this->assertEquals(10000, $original->fresh()->debit_minor);
        $this->get('/projects/'.$project->id)->assertInertia(fn ($page) => $page->where('actuals.cost_codes.0.code', 'CC01')
            ->where('actuals.cost_codes.0.amount_minor', 0));
    }

    public function test_annual_versions_compare_only_scoped_posted_activity_and_are_exported_with_references(): void
    {
        Storage::fake('local');
        $this->travelTo(now()->setDate(2026, 11, 20)->startOfDay()->addHours(12));
        [$company, $owner] = $this->companyFixture();
        $scope = $this->dimensions($company);
        $project = $this->project($company, $owner);
        $year = FiscalYear::where('company_id', $company->id)->sole();
        $account = $this->account($company, '6000');
        $budget = ['fiscal_year_id' => $year->id, 'amount' => '500.00', 'reference' => 'Finance approved 001',
            'project_id' => $project->id, 'account_id' => $account, 'confirmed' => true] + $scope;
        $this->post('/accounting/budgets', $budget)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/accounting/budgets', $budget)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('financial_budget_versions', 1);
        $expense = ['type' => 'expense', 'transaction_date' => $company->localNow()->toDateString(), 'currency' => 'NGN',
            'amount' => '123.45', 'description' => 'Synthetic classified expense', 'exchange_rate' => '1',
            'category_account_id' => $account, 'cash_account_id' => $this->account($company, '1000'), 'project_id' => $project->id];
        $this->post('/transactions', $expense + $scope)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/transactions', array_replace($expense, ['description' => 'Unclassified expense']))->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/transactions/drafts', array_replace($expense, ['description' => 'Unposted expense']) + $scope)->assertRedirect()->assertSessionHasNoErrors();
        $this->travel(1)->days();
        $this->post('/accounting/budgets', array_replace($budget, ['amount' => '550.00', 'reference' => 'Finance approved 002']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/accounting/budgets')->assertInertia(fn ($page) => $page->component('Accounting/FinancialBudgets')
            ->has('report.data', 1)->where('report.data.0.version', 2)->where('report.data.0.actual_minor', 12345)
            ->where('report.data.0.difference_minor', 42655)->where('report.data.0.scope.cost_code_id.name', 'Equipment'));
        $this->get('/accounting/budgets?as_of=2026-11-20')->assertInertia(fn ($page) => $page->where('report.data.0.version', 1)
            ->where('report.data.0.amount_minor', 50000)->where('report.data.0.actual_minor', 12345)
            ->where('report.data.0.difference_minor', 37655));
        $this->get('/projects/'.$project->id)->assertInertia(fn ($page) => $page->has('actuals.cost_codes', 2)
            ->where('actuals.cost_codes.0.name', 'Unclassified')->where('actuals.cost_codes.0.amount_minor', 12345)
            ->where('actuals.cost_codes.1.code', 'CC01')->where('actuals.cost_codes.1.amount_minor', 12345));
        $this->assertEquals(2, FinancialBudgetVersion::where('company_id', $company->id)->count());
        $this->assertEquals(2, AuditEvent::where('company_id', $company->id)->where('event', 'financial_budget.approved')->count());
        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $archive = app(PrivateArtifacts::class)->absolute($artifact);
        $inspector = app(PackageInspector::class);
        $inspection = $inspector->inspect($archive);
        $this->assertSame(2, $inspection['counts']['financial_budget_versions']);
        $this->assertSame(1, $inspection['counts']['cost_codes']);
        $rows = [];
        foreach ($inspector->rows($archive, $inspection['manifest']) as $item) {
            $rows[$item['record']['ref']] = $item;
        }
        $classified = collect($rows)->first(fn ($item) => $item['entity'] === 'journal_lines' && isset($item['record']['cost_code_id']));
        $this->assertSame('cost_codes:'.$scope['cost_code_id'], $classified['record']['cost_code_id']);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Business ZIP restore cannot preserve their cost dimensions.');
        app(RestoreRecords::class)->units($company, $owner, 'historical', $inspection['manifest'], $rows, [$classified['record']['ref'] => 'new']);
    }

    public function test_purchase_review_and_match_use_frozen_classifications_and_preserve_issued_legacy_orders(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 20)->startOfDay()->addHours(12));
        [$company, $owner] = $this->companyFixture();
        $scope = $this->dimensions($company);
        $project = $this->project($company, $owner);
        $billInput = $this->bill($company);
        $account = $billInput['lines'][0]['account_id'];
        $requestData = ['project_id' => $project->id, 'supplier_id' => $billInput['contact_id'], 'currency' => 'NGN',
            'exchange_rate' => '1', 'purpose' => 'Synthetic equipment purchase', 'lines' => [$billInput['lines'][0]]];
        $roles = app(RoleManagementService::class);
        $reviewer = User::create(['name' => 'Synthetic reviewer', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test',
            'password' => Str::random(30), 'status' => 'active']);
        $company->users()->attach($reviewer->id, ['status' => 'active']);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic reviewer', 'slug' => 'qa_reviewer', 'confirmed' => true,
            'permissions' => ['procurement.view', 'procurement.approve', 'procurement.receive', 'accounting.manage', 'accounting.view']]);
        $roles->assign($company, $owner, $reviewer, [$role->id]);
        $procurement = app(ProcurementService::class);
        $procurement->setLimit($company, $owner, $role, 50000);
        $legacy = $procurement->submit($company, $owner, $requestData);
        $procurement->review($company, $reviewer, $legacy, true, null);
        $olderOrder = $procurement->issue($company, $owner, $legacy->fresh());
        $this->travel(1)->days();
        $this->put('/accounting/budgets/cost-code-policy', ['required' => true, 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $uncoded = $procurement->submit($company, $owner, $requestData);
        $coded = $procurement->submit($company, $owner, $requestData + $scope);
        $selectActor = fn (User $actor) => $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
        $selectActor($reviewer);
        $this->putJson('/accounting/budgets/cost-code-policy', ['required' => false, 'confirmed' => true])->assertForbidden();
        $this->postJson('/procurement/requests/'.$uncoded->id.'/review', ['decision' => 'approve', 'confirmed' => true])
            ->assertUnprocessable()->assertJsonPath('message', 'Select a project and a cost code before posting project or cost-of-sales work.');
        $this->assertSame('submitted', $uncoded->fresh()->status);
        $this->post('/procurement/requests/'.$coded->id.'/review', ['decision' => 'approve', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $order = $procurement->issue($company, $owner, $coded->fresh());
        $selectActor($owner);
        $day = $company->localNow()->toDateString();
        $matcher = app(ProcurementBillMatcher::class);
        foreach ([[$olderOrder, $legacy, []], [$order, $coded, $scope]] as [$issued, $request, $dimensions]) {
            $received = $procurement->receive($company, $reviewer, $issued, ['received_on' => $day,
                'reference' => 'Synthetic delivery '.$issued->id, 'lines' => [['line_id' => $request->lines()->sole()->id, 'quantity' => '1']]]);
            $bill = $matcher->createBill($company, $owner, $issued, ['posting_date' => $day, 'supplier_invoice_date' => $day,
                'invoice_reference' => 'Synthetic match '.$issued->id, 'invoice_total' => '100.00', 'invoice_tax' => '0.00', 'exchange_rate' => '1',
                'lines' => [['receipt_line_id' => $received->lines()->sole()->id, 'quantity' => '1', 'unit_price' => '100.00']]]);
            $this->assertEquals($dimensions, array_filter($bill->only(array_keys($scope))));
            $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
            $this->assertEquals($dimensions, array_filter($this->journal($company, $bill, $account)->only(array_keys($scope))));
        }
    }

    public function test_project_invoice_and_direct_expense_require_codes_and_a_reversal_preserves_posted_classification(): void
    {
        [$company, $owner] = $this->companyFixture();
        $scope = $this->dimensions($company);
        $project = $this->project($company, $owner);
        $this->put('/accounting/budgets/cost-code-policy', ['required' => true, 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $day = $company->localNow()->toDateString();
        $revenue = $this->account($company, '4000');
        $invoice = ['contact_mode' => 'existing', 'contact_id' => $project->contact_id, 'project_id' => $project->id,
            'issue_date' => $day, 'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [
                ['account_id' => $revenue, 'description' => 'Synthetic project work', 'quantity' => '1', 'unit_price' => '175.00'],
            ]];
        $this->post('/documents/invoice', $invoice)->assertRedirect()->assertSessionHasNoErrors();
        $uncoded = BusinessDocument::where('company_id', $company->id)->sole();
        $this->postJson('/documents/view/'.$uncoded->id.'/post')->assertUnprocessable();
        $this->post('/documents/invoice', $invoice + $scope)->assertRedirect()->assertSessionHasNoErrors();
        $coded = BusinessDocument::where('company_id', $company->id)->latest('id')->firstOrFail();
        $this->post('/documents/view/'.$coded->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $postedRevenue = $this->journal($company, $coded, $revenue);
        $this->assertEquals($scope, $postedRevenue->only(array_keys($scope)));
        $this->assertEquals(17500, $postedRevenue->credit_minor);
        $cogs = $this->account($company, '5000');
        $expense = ['type' => 'expense', 'transaction_date' => $day, 'currency' => 'NGN', 'amount' => '12.00',
            'description' => 'Synthetic correction expense', 'exchange_rate' => '1', 'category_account_id' => $cogs,
            'cash_account_id' => $this->account($company, '1000')];
        $this->postJson('/transactions', $expense + $scope)->assertUnprocessable();
        $this->postJson('/transactions', $expense + ['project_id' => $project->id])->assertUnprocessable();
        $this->post('/transactions', $expense + ['project_id' => $project->id] + $scope)->assertRedirect()->assertSessionHasNoErrors();
        $transaction = QuickTransaction::where('company_id', $company->id)->sole();
        $reversal = app(TransactionCorrectionService::class)->reverse($transaction, $owner, $day, 'Synthetic correction reason');
        $detail = $reversal->lines()->where('account_id', $cogs)->sole();
        $this->assertEquals($scope, $detail->only(array_keys($scope)));
        $this->assertEquals(1200, $detail->credit_minor);
        $this->get('/projects/'.$project->id)->assertInertia(fn ($page) => $page->where('actuals.revenue_minor', 17500)
            ->where('actuals.cost_minor', 0)->where('actuals.cost_codes.0.amount_minor', 0));
    }

    private function dimensions(Company $company): array
    {
        foreach (['department' => ['OPS', 'Operations'], 'cost_centre' => ['FIELD', 'Field delivery'], 'cost_code' => ['CC01', 'Equipment']] as $kind => [$code, $name]) {
            $this->post('/accounting/budgets/catalog/'.$kind, ['code' => $code, 'name' => $name, 'active' => true])
                ->assertRedirect()->assertSessionHasNoErrors();
        }

        return ['department_id' => Department::where('company_id', $company->id)->sole()->id,
            'cost_centre_id' => CostCentre::where('company_id', $company->id)->sole()->id,
            'cost_code_id' => CostCode::where('company_id', $company->id)->sole()->id];
    }

    private function project(Company $company, User $owner): Project
    {
        $buyer = Contact::create(['company_id' => $company->id, 'name' => 'Synthetic customer', 'type' => 'customer']);

        return app(ProjectService::class)->save($company, $owner, ['code' => 'QA01', 'name' => 'Synthetic equipment project',
            'status' => 'active', 'budget' => '500.00', 'currency' => 'NGN', 'contact_id' => $buyer->id, 'manager_id' => $owner->id]);
    }

    private function bill(Company $company): array
    {
        $supplier = Contact::create(['company_id' => $company->id, 'name' => 'Synthetic equipment supplier', 'type' => 'supplier']);

        return ['contact_id' => $supplier->id, 'contact_mode' => 'existing', 'issue_date' => $company->localNow()->toDateString(),
            'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [['account_id' => $this->account($company, '5000'),
                'description' => 'Synthetic equipment', 'quantity' => '1', 'unit_price' => '100.00']]];
    }

    private function account(Company $company, string $code): int
    {
        return Account::where('company_id', $company->id)->where('code', $code)->sole()->id;
    }

    private function journal(Company $company, BusinessDocument $document, int $account)
    {
        return JournalEntry::where('company_id', $company->id)->where('source_type', 'business_document')
            ->where('source_id', $document->id)->sole()->lines()->where('account_id', $account)->sole();
    }
}
