<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\CostCode;
use App\Models\FinancialBudgetVersion;
use App\Models\FiscalYear;
use App\Models\LabourAllocation;
use App\Models\Project;
use App\Models\Timesheet;
use App\Models\User;
use App\Services\AnnualFinancialBudget;
use App\Services\JournalService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\ProjectProfitability;
use App\Services\ProjectService;
use App\Services\RoleManagementService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class TimesheetLabourAllocationTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_independent_labour_reclassification_conserves_payroll_and_reverses_by_effective_date(): void
    {
        [$company, $owner, $staff, $checker, $projects, $code, $source, $expense] = $this->fixture();
        $this->useAccount($company, $staff);
        $this->get('/timesheets/allocations')->assertForbidden();
        $sheet = $this->recordTime($projects, $code);
        $this->post('/timesheets', $this->sheetData($projects, $code))->assertRedirect()->assertSessionHasErrors();
        $this->postJson('/timesheets/'.$sheet->id.'/review', $this->decision())->assertForbidden();
        $this->useAccount($company, $owner);
        $this->post('/timesheets/'.$sheet->id.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();

        $input = $this->allocationData($staff, $source->lines()->where('debit_minor', '>', 0)->sole()->id, $expense);
        $this->post('/timesheets/allocations', $input)->assertRedirect()->assertSessionHasNoErrors();
        $batch = LabourAllocation::sole();
        $path = '/timesheets/allocations/'.$batch->id;
        $this->assertSame(6667, $batch->allocated_minor);
        $this->postJson($path.'/review', $this->decision())->assertForbidden();
        $this->useAccount($company, $checker);
        $this->get('/timesheets/allocations')->assertInertia(fn (Assert $page) => $page->where('allocations.data.0.canReview', true)
            ->where('allocations.data.0.source_minor', 17500)->where('allocations.data.0.allocated_minor', 6667));
        $this->post($path.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $batch->refresh();
        $this->assertSame('posted', $batch->status);
        $sourceBefore = $source->lines()->orderBy('id')->get()->toArray();
        $this->assertSame(17500, $this->netExpense($company));
        $this->assertSame(3, $sheet->lines()->where('labour_allocation_id', $batch->id)->count());
        $actuals = app(ProjectService::class);
        $a = $actuals->actuals($projects[0], '2026-11-26');
        $this->assertSame(3334, $a['cost_minor']);
        $this->assertSame(3334, $a['purchasing_budget']['posted_spend_minor']);
        $this->assertSame(3334, $a['cost_codes'][0]['amount_minor']);
        $year = FiscalYear::where('company_id', $company->id)->sole();
        $budget = new FinancialBudgetVersion(['fiscal_year_id' => $year->id, 'project_id' => $projects[0]->id, 'account_id' => $expense->id,
            'cost_code_id' => $code->id, 'amount_minor' => 100000]);
        $this->assertSame(3334, app(AnnualFinancialBudget::class)->usage($company, $budget, '2026-11-01', '2026-11-26', '2026-11-26')['actual_minor']);
        $this->assertSame(3333, $actuals->actuals($projects[1], '2026-11-26')['cost_minor']);
        $margin = app(ProjectProfitability::class)->report($company->id, '2026-11-01', '2026-11-26');
        $allocations = collect($margin['projects'])->keyBy('id');
        $this->assertSame(3334, $allocations[$projects[0]->id]['cost_minor']);
        $this->assertSame(3333, $allocations[$projects[1]->id]['cost_minor']);
        $this->assertSame(17500, $margin['summaries']['ledger']['cost_minor']);
        $this->assertSame(10833, $margin['summaries']['unassigned_project']['cost_minor']);
        $this->assertSame(0, $actuals->actuals($projects[0], '2026-11-25')['cost_minor']);
        try {
            app(JournalService::class)->reverse($source, '2026-11-28', 'Reverse synthetic manual payroll.', $owner->id);
            $this->fail('The active project allocation must protect its source.');
        } catch (DomainException $failure) {
            $this->assertStringContainsString('Reverse the linked labour allocation', $failure->getMessage());
        }

        $this->useAccount($company, $staff);
        $late = $this->recordTime($projects, $code, '2026-11-24');
        $this->useAccount($company, $owner);
        $this->postJson('/timesheets/'.$late->id.'/review', $this->decision())->assertUnprocessable();
        $this->assertSame('pending', $late->fresh()->status);

        $this->useAccount($company, $owner);
        $this->post($path.'/reverse', ['date' => '2026-11-28', 'reason' => 'Correct the synthetic payroll evidence.', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($path.'/reversal-review', $this->decision())->assertForbidden();
        $this->useAccount($company, $checker);
        $this->post($path.'/reversal-review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(3334, $actuals->actuals($projects[0], '2026-11-27')['cost_minor']);
        $this->assertSame(0, $actuals->actuals($projects[0], '2026-11-28')['cost_minor']);
        $this->assertSame(17500, $this->netExpense($company));
        $this->assertSame($sourceBefore, $source->lines()->orderBy('id')->get()->toArray());
        $this->assertSame(0, app(AnnualFinancialBudget::class)->usage($company, $budget, '2026-11-01', '2026-11-28', '2026-11-28')['actual_minor']);
        $this->assertDatabaseCount('journal_entries', 3);
        $this->useAccount($company, $owner);
        $this->post('/timesheets/'.$late->id.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/timesheets/allocations', ['idempotency_key' => (string) Str::uuid()] + $input)->assertRedirect()->assertSessionHasErrors();
        Storage::fake('local');
        $export = app(CompanyExport::class)->create($company, $owner, 'company');
        $absolute = app(PrivateArtifacts::class)->absolute($export);
        $manifest = app(PackageInspector::class)->inspect($absolute)['manifest'];
        $records = collect(iterator_to_array(app(PackageInspector::class)->rows($absolute, $manifest)));
        $this->assertArrayNotHasKey('worker_plan', $records->firstWhere('entity', 'labour_allocations')['record']);
        $this->assertSame(4, $records->where('entity', 'labour_project_costs')->count());
    }

    public function test_changed_time_pool_and_cross_company_requests_are_rejected(): void
    {
        [$company, $owner, $staff, $checker, $projects, $code, $source, $expense] = $this->fixture();
        $this->useAccount($company, $staff);
        $first = $this->recordTime($projects, $code);
        $this->useAccount($company, $owner);
        $this->post('/timesheets/'.$first->id.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $input = $this->allocationData($staff, $source->lines()->where('debit_minor', '>', 0)->sole()->id, $expense);
        $this->post('/timesheets/allocations', ['workers' => [['user_id' => $staff->id, 'cost' => '180']]] + $input)
            ->assertRedirect()->assertSessionHasErrors();
        $this->post('/timesheets/allocations', ['idempotency_key' => (string) Str::uuid()] + $input)->assertRedirect()->assertSessionHasNoErrors();
        $batch = LabourAllocation::sole();
        $this->useAccount($company, $staff);
        $second = $this->recordTime($projects, $code, '2026-11-24');
        $this->useAccount($company, $owner);
        $this->post('/timesheets/'.$second->id.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $checker);
        $this->postJson('/timesheets/allocations/'.$batch->id.'/review', $this->decision())->assertUnprocessable();
        $this->assertSame('pending', $batch->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->companyFixture();
        $this->postJson('/timesheets/'.$second->id.'/review', $this->decision())->assertNotFound();
        $this->postJson('/timesheets/allocations/'.$batch->id.'/review', $this->decision())->assertNotFound();
    }

    private function fixture(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-28 12:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $staff = $this->member($company, $owner, ['timesheets.view', 'timesheets.record']);
        $checker = $this->member($company, $owner, ['timesheets.view', 'timesheets.post', 'journals.post']);
        $code = CostCode::create(['company_id' => $company->id, 'code' => 'ENG', 'name' => 'Engineering labour', 'active' => true]);
        $projects = [];
        foreach (['A', 'B'] as $codeSuffix) {
            $projects[] = Project::create(['company_id' => $company->id, 'code' => 'TIME-'.$codeSuffix, 'name' => 'Synthetic project '.$codeSuffix,
                'status' => 'active', 'budget_minor' => 100000, 'currency' => 'NGN', 'budget_exchange_rate' => '1']);
        }
        $payroll = Account::create(['company_id' => $company->id, 'code' => '6500', 'name' => 'Engineering payroll', 'type' => 'expense',
            'subtype' => 'payroll', 'normal_balance' => 'debit', 'active' => true]);
        $liability = Account::where('company_id', $company->id)->where('code', '2000')->sole();
        $expense = Account::where('company_id', $company->id)->where('code', '5000')->sole();
        $source = app(JournalService::class)->post($company->id, '2026-11-25', 'Synthetic posted summary', [
            ['account_id' => $payroll->id, 'debit_minor' => 17500], ['account_id' => $liability->id, 'credit_minor' => 17500],
        ], 'manual_journal', null, $owner->id);

        return [$company, $owner, $staff, $checker, $projects, $code, $source, $expense];
    }

    private function sheetData(array $projects, CostCode $code, string $date = '2026-11-23'): array
    {
        return ['idempotency_key' => (string) Str::uuid(), 'confirmed' => true, 'worked_on' => $date, 'lines' => [
            ['project_id' => $projects[0]->id, 'cost_code_id' => $code->id, 'minutes' => 60, 'activity' => 'Network deployment'],
            ['project_id' => $projects[1]->id, 'cost_code_id' => $code->id, 'minutes' => 60, 'activity' => 'Network testing'],
            ['minutes' => 60, 'activity' => 'Internal training'],
        ]];
    }

    private function recordTime(array $projects, CostCode $code, string $date = '2026-11-23'): Timesheet
    {
        $this->post('/timesheets', $this->sheetData($projects, $code, $date))->assertRedirect()->assertSessionHasNoErrors();

        return Timesheet::where('worked_on', $date)->sole();
    }

    private function allocationData(User $staff, int $sourceLine, Account $expense): array
    {
        return ['source_line_id' => $sourceLine, 'expense_account_id' => $expense->id, 'starts_on' => '2026-11-20', 'ends_on' => '2026-11-25',
            'posting_on' => '2026-11-26', 'reference' => 'QA-PAYROLL-25', 'workers' => [['user_id' => $staff->id, 'cost' => '100.01']],
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function netExpense(Company $company): int
    {
        return (int) DB::table('journal_lines as line')->join('accounts as account', 'account.id', '=', 'line.account_id')
            ->where('account.company_id', $company->id)->whereIn('account.type', ['expense', 'cost_of_sales'])
            ->selectRaw('SUM(line.debit_minor - line.credit_minor) as net')->value('net');
    }

    private function decision(): array
    {
        return ['decision' => 'approve', 'confirmed' => true];
    }

    private function member(Company $company, User $owner, array $permissions): User
    {
        $service = app(RoleManagementService::class);
        $role = $service->save($company, $owner, ['name' => 'Synthetic time role', 'slug' => 'time_'.Str::lower(Str::random(8)),
            'permissions' => $permissions, 'confirmed' => true]);
        $user = User::create(['name' => 'Synthetic staff member', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test',
            'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($user->id, ['status' => 'active']);
        $service->assign($company, $owner, $user, [$role->id]);

        return $user;
    }

    private function useAccount(Company $company, User $worker): void
    {
        $this->actingAs($worker)->withSession(['company_id' => $company->id, 'password_hash_web' => $worker->getAuthPassword()]);
    }
}
