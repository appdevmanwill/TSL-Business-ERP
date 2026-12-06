<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\Contact;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\StaffExpense;
use App\Models\StaffExpensePolicy;
use App\Models\User;
use App\Services\AnnualFinancialBudget;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\ProjectService;
use App\Services\RoleManagementService;
use App\Services\StaffExpenseWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class StaffExpenseWorkflowTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_advance_receipts_unused_cash_and_excess_reimbursement_book_exact_balances(): void
    {
        Storage::fake('local');
        [$company, $owner] = $this->companyFixture();
        $this->post('/staff-expenses/policy', ['code' => '1260', 'reference' => 'Synthetic Finance cash policy', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $policy = StaffExpensePolicy::where('company_id', $company->id)->sole();
        $staff = $this->member($company, $owner);
        $project = $this->project($company, $owner);
        $day = $company->localNow()->toDateString();
        $advance = $this->draft($company, $staff, 'advance', ['project_id' => $project->id, 'amount' => '1000.00']);
        $this->submit($advance);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->approve($company, $owner, $advance);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->postRecord($company, $advance, ['cash_account_id' => $this->account($company, '1000'), 'cash_reference' => 'Synthetic transfer ADV001']);
        $issued = JournalEntry::findOrFail($advance->fresh()->journal_entry_id);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $issued->id, 'account_id' => $policy->advance_account_id, 'debit_minor' => 100000, 'credit_minor' => 0]);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $issued->id, 'account_id' => $this->account($company, '1000'), 'debit_minor' => 0, 'credit_minor' => 100000]);

        $retirement = $this->draft($company, $staff, 'retirement', ['advance_id' => $advance->id, 'lines' => [
            $this->line($company, '500.00'), ['account_id' => $this->account($company, '5000'), 'description' => 'Synthetic field work', 'amount' => '100.00'],
        ]]);
        $this->get('/staff-expenses')->assertInertia(fn ($page) => $page->where('advances.0.available_minor', 100000));
        $this->postJson('/staff-expenses/'.$retirement->id.'/submit', ['confirmed' => true])->assertUnprocessable();
        $proof = $this->receipt($retirement);
        $this->submit($retirement);
        $this->approve($company, $owner, $retirement);
        $this->postRecord($company, $retirement);
        $this->assertSame(60000, $retirement->fresh()->applied_minor);
        $this->assertSame(0, $retirement->fresh()->cash_change_minor);
        $this->assertSame(40000, app(StaffExpenseWorkflow::class)->outstanding($advance));

        $return = $this->draft($company, $staff, 'return', ['advance_id' => $advance->id, 'amount' => '100.00']);
        $this->receipt($return);
        $this->submit($return);
        $this->approve($company, $owner, $return);
        $this->postRecord($company, $return, ['cash_account_id' => $this->account($company, '1000'), 'cash_reference' => 'Synthetic return RET001']);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $return->fresh()->journal_entry_id, 'account_id' => $this->account($company, '1000'),
            'debit_minor' => 10000, 'credit_minor' => 0]);
        $this->assertSame(30000, app(StaffExpenseWorkflow::class)->outstanding($advance));

        $excess = $this->draft($company, $staff, 'retirement', ['advance_id' => $advance->id, 'lines' => [$this->line($company, '350.00')]]);
        $this->receipt($excess);
        $this->submit($excess);
        $this->approve($company, $owner, $excess);
        $this->assertSame(-5000, $excess->fresh()->cash_change_minor);
        $this->postRecord($company, $excess, ['cash_account_id' => $this->account($company, '1000'), 'cash_reference' => 'Synthetic reimbursement EX001']);
        $this->get('/staff-expenses/'.$advance->id)->assertInertia(fn ($page) => $page->where('outstanding', 0)->has('settlements', 3));
        $this->get('/projects/'.$project->id)->assertInertia(fn ($page) => $page->where('actuals.cost_minor', 95000)->where('actuals.purchasing_budget.posted_spend_minor', 95000));
        $this->assertSame(100000, $issued->lines()->where('account_id', $policy->advance_account_id)->sole()->debit_minor);
        $this->assertDatabaseCount('journal_entries', 4);

        $archive = app(CompanyExport::class)->create($company, $owner, 'company');
        $inspection = app(PackageInspector::class)->inspect(app(PrivateArtifacts::class)->absolute($archive));
        $this->assertSame(4, $inspection['counts']['staff_expenses']);
        $this->assertSame(3, $inspection['counts']['staff_expense_lines']);
        $this->assertSame(3, $inspection['counts']['attachments']);
        $this->assertTrue(Storage::disk('local')->exists($proof->path));
        $this->assertSame($day, $issued->entry_date->toDateString());
    }

    public function test_claim_evidence_is_private_and_submission_review_and_post_are_separate(): void
    {
        Storage::fake('local');
        [$company, $owner] = $this->companyFixture();
        $staff = $this->member($company, $owner, ['staff_expenses.review', 'staff_expenses.post', 'journals.post']);
        $peer = $this->member($company, $owner);
        $claim = $this->draft($company, $staff, 'claim', ['lines' => [$this->line($company, '125.00')]]);
        $proof = $this->receipt($claim);
        $this->selectActor($company, $owner);
        $this->get('/staff-expenses/'.$claim->id)->assertForbidden();
        $this->get('/attachments/'.$proof->id.'/download')->assertForbidden();
        $this->selectActor($company, $peer);
        $this->get('/staff-expenses/'.$claim->id)->assertForbidden();
        $this->get('/attachments/'.$proof->id.'/download')->assertForbidden();
        $this->get('/staff-expenses?scope=submitted')->assertForbidden();
        $this->selectActor($company, $staff);
        $this->get('/attachments/'.$proof->id.'/download')->assertOk();
        $this->submit($claim);
        $this->postJson('/attachments/staff-expenses/'.$claim->id, ['file' => UploadedFile::fake()->image('extra.png')])->assertForbidden();
        $this->postJson('/staff-expenses/'.$claim->id.'/review', ['confirmed' => true, 'decision' => 'approve'])->assertForbidden();
        $this->selectActor($company, $owner);
        $this->get('/attachments/'.$proof->id.'/download')->assertOk();
        $post = ['confirmed' => true, 'posting_date' => $company->localNow()->toDateString(),
            'cash_account_id' => $this->account($company, '1000'), 'cash_reference' => 'Synthetic reimbursement'];
        $this->postJson('/staff-expenses/'.$claim->id.'/post', $post)->assertUnprocessable();
        $this->approve($company, $owner, $claim);
        $this->selectActor($company, $staff);
        $this->postJson('/staff-expenses/'.$claim->id.'/post', $post)->assertForbidden();
        $this->selectActor($company, $owner);
        $key = (string) Str::uuid();
        $this->post('/staff-expenses/'.$claim->id.'/post', $post + ['idempotency_key' => $key])->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/staff-expenses/'.$claim->id.'/post', $post + ['idempotency_key' => $key])->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $claim->fresh()->journal_entry_id,
            'account_id' => $this->account($company, '6000'), 'debit_minor' => 12500, 'credit_minor' => 0]);
    }

    public function test_locked_budget_and_changed_advance_balance_block_posting_without_altering_approvals(): void
    {
        Storage::fake('local');
        [$company, $owner] = $this->companyFixture();
        $this->post('/staff-expenses/policy', ['code' => '1260', 'reference' => 'Synthetic finance QA policy', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $staff = $this->member($company, $owner);
        $advance = $this->draft($company, $staff, 'advance', ['amount' => '100.00']);
        $this->submit($advance);
        $this->approve($company, $owner, $advance);
        $this->postRecord($company, $advance, ['cash_account_id' => $this->account($company, '1000'), 'cash_reference' => 'Synthetic transfer']);
        $options = ['advance_id' => $advance->id, 'lines' => [$this->line($company, '60.00')]];
        $alien = $this->member($company, $owner);
        $this->selectActor($company, $alien);
        $this->postJson('/staff-expenses', ['kind' => 'retirement', 'purpose' => 'Not this member advance',
            'occurred_on' => $company->localNow()->toDateString()] + $options)->assertNotFound();
        $first = $this->draft($company, $staff, 'retirement', $options);
        $this->receipt($first);
        $this->submit($first);
        $second = $this->draft($company, $staff, 'retirement', $options);
        $this->receipt($second);
        $this->submit($second);
        $this->approve($company, $owner, $first);
        $this->approve($company, $owner, $second);
        $this->postRecord($company, $first);
        $date = ['confirmed' => true, 'posting_date' => $company->localNow()->toDateString()];
        $this->postJson('/staff-expenses/'.$second->id.'/post', $date)->assertUnprocessable()
            ->assertJsonPath('message', 'The advance balance changed the approved cash split. Withdraw this request and submit an updated settlement.');
        $this->assertSame(0, $second->fresh()->cash_change_minor);
        $this->assertSame(4000, app(StaffExpenseWorkflow::class)->outstanding($advance));
        $year = FiscalYear::where('company_id', $company->id)->sole();
        app(AnnualFinancialBudget::class)->record($company, $owner, ['fiscal_year_id' => $year->id, 'amount' => '70.00', 'mode' => 'enforce',
            'reference' => 'Synthetic staff budget']);
        $claim = $this->draft($company, $staff, 'claim', ['lines' => [$this->line($company, '25.00')]]);
        $this->receipt($claim);
        $this->submit($claim);
        $this->approve($company, $owner, $claim);
        $this->postJson('/staff-expenses/'.$claim->id.'/post', $date + ['cash_account_id' => $this->account($company, '1000'),
            'cash_reference' => 'Synthetic blocked claim', 'budget_acknowledged' => true, 'budget_reason' => 'Synthetic attempt'])
            ->assertUnprocessable()->assertJsonPath('message', 'This posting would exceed an approved annual budget. Ask Finance to review the budget or use an authorized purchase order.');
        $this->assertSame('approved', $claim->fresh()->status);
        $this->postJson('/accounting/journals', ['date' => $date['posting_date'], 'description' => 'Synthetic manual balance change',
            'lines' => [
                ['account_id' => $this->account($company, '1260'), 'debit' => '10.00'],
                ['account_id' => $this->account($company, '1000'), 'credit' => '10.00'],
            ]])->assertUnprocessable()->assertJsonPath('message', 'Post to the staff advance ledger through the staff expense workflow.');
        $this->assertDatabaseCount('journal_entries', 2);
    }

    public function test_reviewed_corrections_reverse_journals_and_restore_an_advance_before_correcting_its_issue(): void
    {
        Storage::fake('local');
        [$company, $owner] = $this->companyFixture();
        $this->post('/staff-expenses/policy', ['code' => '1260', 'reference' => 'Synthetic correction policy', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $staff = $this->member($company, $owner);
        $cash = $this->account($company, '1000');
        $advance = $this->draft($company, $staff, 'advance', ['amount' => '100.00']);
        $this->submit($advance);
        $this->approve($company, $owner, $advance);
        $this->postRecord($company, $advance, ['cash_account_id' => $cash, 'cash_reference' => 'Synthetic posted transfer']);
        $retirement = $this->draft($company, $staff, 'retirement', ['advance_id' => $advance->id, 'lines' => [$this->line($company, '75.00')]]);
        $this->receipt($retirement);
        $this->submit($retirement);
        $this->approve($company, $owner, $retirement);
        $this->postRecord($company, $retirement);
        $this->assertSame(2500, app(StaffExpenseWorkflow::class)->outstanding($advance));
        $advancePath = '/staff-expenses/'.$advance->id.'/correct';
        $input = ['date' => $company->localNow()->toDateString(), 'reason' => 'Synthetic duplicate evidence correction', 'confirmed' => true];
        $this->selectActor($company, $staff);
        $this->postJson($advancePath, $input)->assertUnprocessable()
            ->assertJsonPath('message', 'Correct the linked retirement and return entries before correcting the original advance.');
        $this->post('/staff-expenses/'.$retirement->id.'/correct', $input)->assertRedirect()->assertSessionHasNoErrors();
        $correction = StaffExpense::where('correction_of_id', $retirement->id)->sole();
        $this->receipt($correction);
        $this->submit($correction);
        $this->approve($company, $owner, $correction);
        $this->postRecord($company, $correction);
        $this->assertSame(-7500, $correction->fresh()->applied_minor);
        $this->assertSame(10000, app(StaffExpenseWorkflow::class)->outstanding($advance));
        $originalJournal = JournalEntry::findOrFail($retirement->fresh()->journal_entry_id);
        $this->assertSame('posted', $originalJournal->status);
        $this->assertSame(7500, $originalJournal->lines()->where('account_id', $this->account($company, '6000'))->sole()->debit_minor);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $originalJournal->reversal()->sole()->id,
            'account_id' => $this->account($company, '6000'), 'credit_minor' => 7500]);
        $this->selectActor($company, $staff);
        $this->post($advancePath, $input)->assertRedirect()->assertSessionHasNoErrors();
        $reverseIssue = StaffExpense::where('correction_of_id', $advance->id)->sole();
        $this->receipt($reverseIssue);
        $this->submit($reverseIssue);
        $this->approve($company, $owner, $reverseIssue);
        $this->postRecord($company, $reverseIssue, ['cash_account_id' => $this->account($company, '1260'), 'cash_reference' => 'Synthetic cash correction']);
        $this->assertSame($cash, $reverseIssue->fresh()->cash_account_id);
        $this->assertSame(0, app(StaffExpenseWorkflow::class)->outstanding($advance));
        $this->selectActor($company, $staff);
        $this->postJson($advancePath, $input)->assertUnprocessable();
        $this->get('/staff-expenses')->assertInertia(fn ($page) => $page->has('advances', 0));
        $this->assertDatabaseCount('journal_entries', 4);
    }

    private function draft(Company $company, User $actor, string $kind, array $data): StaffExpense
    {
        $this->selectActor($company, $actor);
        $this->post('/staff-expenses', $data + ['kind' => $kind, 'purpose' => 'Synthetic field work request',
            'occurred_on' => $company->localNow()->toDateString()])->assertRedirect()->assertSessionHasNoErrors();

        return StaffExpense::where('company_id', $company->id)->latest('id')->firstOrFail();
    }

    private function receipt(StaffExpense $expense): Attachment
    {
        $this->postJson('/attachments/staff-expenses/'.$expense->id, ['file' => UploadedFile::fake()->image('receipt.png')])->assertCreated();

        return $expense->attachments()->sole();
    }

    private function submit(StaffExpense $expense): void
    {
        $this->post('/staff-expenses/'.$expense->id.'/submit', ['confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function approve(Company $company, User $actor, StaffExpense $expense): void
    {
        $this->selectActor($company, $actor);
        $this->post('/staff-expenses/'.$expense->id.'/review', ['confirmed' => true, 'decision' => 'approve'])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function postRecord(Company $company, StaffExpense $expense, array $cash = []): void
    {
        $this->post('/staff-expenses/'.$expense->id.'/post', $cash + ['posting_date' => $company->localNow()->toDateString(), 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function project(Company $company, User $owner): Project
    {
        $buyer = Contact::create(['company_id' => $company->id, 'name' => 'Synthetic expense customer', 'type' => 'customer']);

        return app(ProjectService::class)->save($company, $owner, ['code' => 'STAFF-QA', 'name' => 'Field service deployment',
            'status' => 'active', 'budget' => '5000.00', 'currency' => 'NGN', 'contact_id' => $buyer->id, 'manager_id' => $owner->id]);
    }

    private function member(Company $company, User $owner, array $extra = []): User
    {
        $key = Str::lower(Str::random(12));
        $staff = User::create(['name' => 'Synthetic member '.$key, 'username' => 'staff_'.$key, 'email' => $key.'@example.test',
            'password' => Str::random(38), 'status' => 'active']);
        $company->users()->attach($staff->id, ['status' => 'active']);
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic staff '.$key, 'slug' => 'staff_'.$key, 'confirmed' => true,
            'permissions' => ['staff_expenses.view', 'staff_expenses.submit', ...$extra]]);
        $roles->assign($company, $owner, $staff, [$role->id]);

        return $staff;
    }

    private function selectActor(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    private function line(Company $company, string $amount): array
    {
        return ['account_id' => $this->account($company, '6000'), 'description' => 'Synthetic field receipt', 'amount' => $amount];
    }

    private function account(Company $company, string $code): int
    {
        return Account::where('company_id', $company->id)->where('code', $code)->sole()->id;
    }
}
