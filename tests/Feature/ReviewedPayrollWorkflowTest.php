<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\CostCode;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\LabourAllocation;
use App\Models\PayrollRun;
use App\Models\Project;
use App\Models\Timesheet;
use App\Models\User;
use App\Services\JournalService;
use App\Services\PayrollCalculation;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\ProjectService;
use App\Services\RoleManagementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Smalot\PdfParser\Parser;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class ReviewedPayrollWorkflowTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_mixed_assessments_require_independent_posting_and_keep_payslips_private(): void
    {
        [$company, $owner, $reviewer, $worker, $other, $employee, $second] = $this->fixture();
        $input = $this->input([$this->estimate($employee), $this->recorded($second)]);
        $run = $this->submit($input);
        $path = '/payroll/runs/'.$run->id;
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(40000000, $run->gross_minor);
        $this->assertSame(33320000, $run->net_minor);
        $this->assertSame(4600000, $run->summary['employer']);
        $this->assertSame(7080000, $run->summary['pension']);
        $this->get($path)->assertInertia(fn (Assert $page) => $page->where('run.period_start', '2026-11-01')
            ->where('run.posting_on', '2026-11-30')->where('canReview', false));
        $this->postJson($path.'/review', $this->approval())->assertForbidden();
        $this->postJson('/payroll/runs', ['idempotency_key' => (string) Str::uuid()] + $input)->assertUnprocessable();

        $slip = $run->lines()->where('employee_id', $employee->id)->sole();
        $otherSlip = $run->lines()->where('employee_id', $second->id)->sole();
        $this->useAccount($company, $worker);
        $this->get('/payroll')->assertForbidden();
        $this->get('/payslips/'.$slip->id.'/pdf')->assertNotFound();
        $this->useAccount($company, $reviewer);
        $locked = AccountingPeriod::where('company_id', $company->id)->where('ends_on', '2026-11-30')->sole();
        $locked->update(['status' => 'locked']);
        $this->postJson($path.'/review', $this->approval())->assertUnprocessable();
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertSame('pending', $run->fresh()->status);
        $locked->update(['status' => 'open']);
        $this->post($path.'/review', $this->approval())->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($path.'/review', $this->approval())->assertUnprocessable();
        $this->assertSame('posted', $run->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame([
            'QA-BURDEN' => 4600000, 'QA-ITF' => -300000, 'QA-NET' => -33320000, 'QA-NHF' => -250000,
            'QA-NSITF' => -400000, 'QA-PAYE' => -3250000, 'QA-PENSION' => -7080000, 'QA-WAGES' => 40000000,
        ], $this->balances($company));
        $this->useAccount($company, $worker);
        $this->get('/payslips')->assertInertia(fn (Assert $page) => $page->has('slips.data', 1)->where('slips.data.0.id', $slip->id));
        $pdf = $this->get('/payslips/'.$slip->id.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('no-store', $pdf->headers->get('Cache-Control'));
        $text = (new Parser)->parseContent($pdf->getContent())->getText();
        $this->assertStringContainsString('Synthetic Payroll Engineer', $text);
        $this->assertStringContainsString('246000.00', $text);
        $this->assertStringNotContainsString('Synthetic Other Employee', $text);
        $this->get('/payslips/'.$otherSlip->id.'/pdf')->assertNotFound();
        $this->useAccount($company, $other);
        $this->get('/payslips/'.$slip->id.'/pdf')->assertNotFound();
        $this->companyFixture();
        $this->get('/payslips/'.$slip->id.'/pdf')->assertNotFound();
        $this->get($path)->assertNotFound();
    }

    public function test_payroll_uses_recorded_ytd_and_only_an_independent_correction_can_reopen_a_month(): void
    {
        [$company, $owner, $reviewer, $worker, $other, $employee] = $this->fixture();
        $run = $this->submit($this->input([$this->estimate($employee)]));
        $this->approve($company, $reviewer, $run);
        $this->useAccount($company, $owner);
        $december = $this->submit(['month' => '2026-12', 'posting_on' => '2026-12-20'] + $this->input([$this->estimate($employee)]));
        $this->assertSame(2750000, $december->lines()->sole()->breakdown['prior_registered_paye_minor']);
        $this->assertSame(2750000, $december->lines()->sole()->breakdown['amounts']['paye']);
        $decemberPath = '/payroll/runs/'.$december->id;
        $this->postJson('/payroll/runs/'.$run->id.'/reversal', $this->reversal())->assertUnprocessable();
        $this->useAccount($company, $reviewer);
        $this->post($decemberPath.'/review', ['decision' => 'decline', 'confirmed' => true, 'note' => 'Hold December for review'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $path = '/payroll/runs/'.$run->id;
        $this->useAccount($company, $owner);
        $this->post($path.'/reversal', $this->reversal())->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($path.'/reversal/review', $this->approval())->assertForbidden();
        $this->useAccount($company, $reviewer);
        $this->post($path.'/reversal/review', $this->approval())->assertRedirect()->assertSessionHasNoErrors();
        $run->refresh();
        $this->assertSame('reversed', $run->status);
        $this->assertSame('posted', JournalEntry::findOrFail($run->journal_entry_id)->status);
        $this->assertSame($run->journal_entry_id, JournalEntry::findOrFail($run->reversal_journal_id)->reverses_entry_id);
        $this->assertSame('approved', $run->reversal_history[0]['decision']);
        $this->assertSame(array_fill_keys(array_keys($this->balances($company)), 0), $this->balances($company));
        $this->useAccount($company, $owner);
        $this->postJson('/payroll/runs', $this->input([$this->estimate($employee)]))->assertUnprocessable();
        $this->submit(['posting_on' => '2026-12-09'] + $this->input([$this->estimate($employee)]));
        $this->assertDatabaseCount('journal_entries', 2);
    }

    public function test_native_payroll_allocates_only_recorded_employee_gross_and_holds_source_reversal_until_labour_is_reversed(): void
    {
        [$company, $owner, $reviewer, $worker, $other, $employee] = $this->fixture();
        $run = $this->submit(['posting_on' => '2026-11-29'] + $this->input([$this->estimate($employee)]));
        $this->approve($company, $reviewer, $run);
        $project = Project::create(['company_id' => $company->id, 'code' => 'PAY-QA', 'name' => 'Synthetic engineering project',
            'status' => 'active', 'currency' => 'NGN', 'budget_minor' => 50000000, 'budget_exchange_rate' => '1']);
        $code = CostCode::create(['company_id' => $company->id, 'code' => 'ENG', 'name' => 'Engineering labour', 'active' => true]);
        $this->useAccount($company, $worker);
        $this->post('/timesheets', ['worked_on' => '2026-11-25', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid(),
            'lines' => [['project_id' => $project->id, 'cost_code_id' => $code->id, 'minutes' => 60, 'activity' => 'Project delivery'],
                ['minutes' => 60, 'activity' => 'Internal training']]])->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $this->post('/timesheets/'.Timesheet::sole()->id.'/review', $this->approval())->assertRedirect()->assertSessionHasNoErrors();
        $gross = JournalEntry::findOrFail($run->fresh()->journal_entry_id)->lines()->where('debit_minor', 30000000)->sole();
        $this->get('/timesheets/allocations?starts_on=2026-11-01&ends_on=2026-11-30')
            ->assertInertia(fn (Assert $page) => $page->where('sources.0.id', $gross->id));
        $data = ['source_line_id' => $gross->id, 'expense_account_id' => Account::where('company_id', $company->id)->where('code', '5000')->value('id'),
            'starts_on' => '2026-11-01', 'ends_on' => '2026-11-30', 'posting_on' => '2026-12-01', 'reference' => 'Synthetic payroll work allocation',
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
        $this->postJson('/timesheets/allocations', $data + ['workers' => [['user_id' => $worker->id, 'cost' => '299999.00']]])->assertUnprocessable();
        $this->post('/timesheets/allocations', ['idempotency_key' => (string) Str::uuid(), 'workers' => [['user_id' => $worker->id, 'cost' => '300000.00']]] + $data)
            ->assertRedirect()->assertSessionHasNoErrors();
        $allocation = LabourAllocation::sole();
        $this->useAccount($company, $reviewer);
        $this->post('/timesheets/allocations/'.$allocation->id.'/review', $this->approval())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(15000000, app(ProjectService::class)->actuals($project, '2026-12-01')['cost_minor']);
        $this->useAccount($company, $owner);
        $path = '/payroll/runs/'.$run->id;
        $this->post($path.'/reversal', $this->reversal())->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $reviewer);
        $this->postJson($path.'/reversal/review', $this->approval())->assertUnprocessable();
        $this->assertSame('reversal_pending', $run->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 2);
    }

    public function test_protected_payroll_liabilities_and_exports_require_the_payroll_workflow_and_permission(): void
    {
        [$company, $owner, $reviewer, $worker, $other, $employee] = $this->fixture();
        $run = $this->submit($this->input([$this->estimate($employee)]));
        $this->approve($company, $reviewer, $run);
        try {
            app(JournalService::class)->post($company->id, '2026-12-08', 'Synthetic manual payroll bypass', [
                ['account_id' => Account::where('company_id', $company->id)->where('code', 'QA-PAYE')->value('id'), 'debit_minor' => 1],
                ['account_id' => Account::where('company_id', $company->id)->where('code', '1000')->value('id'), 'credit_minor' => 1],
            ], 'manual_journal', null, $owner->id);
            $this->fail('A manual journal cannot post to PAYE payable.');
        } catch (\DomainException $error) {
            $this->assertStringContainsString('protected payroll liabilities', $error->getMessage());
        }
        Storage::fake('local');
        $exporter = $this->member($company, $owner, ['portability.export_company']);
        $export = function (User $actor) use ($company) {
            $artifact = app(CompanyExport::class)->create($company, $actor, 'company');

            return app(PackageInspector::class)->inspect(app(PrivateArtifacts::class)->absolute($artifact))['manifest']['counts'];
        };
        $counts = $export($exporter);
        foreach (['employees', 'payroll_runs', 'payroll_lines'] as $entity) {
            $this->assertArrayNotHasKey($entity, $counts);
        }
        $this->assertSame(1, $counts['journal_entries']);
        $this->assertSame(1, $export($owner)['payroll_lines']);
        $this->assertSame(0, PayrollCalculation::annualTax(80000000));
        $this->assertSame(33000000, PayrollCalculation::annualTax(300000000));
        $this->assertSame(1168000000, PayrollCalculation::annualTax(5500000000));
    }

    private function fixture(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->member($company, $owner, ['payroll.view', 'payroll.post', 'journals.post', 'timesheets.view', 'timesheets.post']);
        $worker = $this->member($company, $owner, ['timesheets.record', 'timesheets.view']);
        $other = $this->member($company, $owner, ['timesheets.record', 'timesheets.view']);
        $this->post('/payroll/controls', ['prefix' => 'QA', 'reference' => 'Synthetic finance approval', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        foreach ([$worker, $other] as $index => $actor) {
            $this->post('/payroll/employees', ['employee_no' => 'QA-'.($index + 1), 'name' => $index ? 'Synthetic Other Employee' : 'Synthetic Payroll Engineer',
                'active' => true, 'user_id' => $actor->id, 'basic_salary_minor' => '200000', 'housing_minor' => '50000',
                'transport_minor' => '50000', 'allowance_minor' => '0'])->assertRedirect()->assertSessionHasNoErrors();
        }

        return [$company, $owner, $reviewer, $worker, $other, Employee::where('employee_no', 'QA-1')->sole(), Employee::where('employee_no', 'QA-2')->sole()];
    }

    private function submit(array $input): PayrollRun
    {
        $this->post('/payroll/runs', $input)->assertRedirect()->assertSessionHasNoErrors();

        return PayrollRun::latest('id')->firstOrFail();
    }

    private function estimate(Employee $employee): array
    {
        return ['employee_id' => $employee->id, 'method' => 'calculated', 'extra_earnings' => '0', 'annual_chargeable' => '3000000',
            'outside_paye' => '275000', 'pension_basis' => '300000', 'nhf_basis' => '100000', 'nsitf_basis' => '300000', 'itf_basis' => '300000'];
    }

    private function recorded(Employee $employee): array
    {
        return ['employee_id' => $employee->id, 'method' => 'recorded', 'gross' => '100000', 'paye' => '5000', 'pension_employee' => '7800',
            'pension_employer' => '9000', 'nhf' => '0', 'nsitf' => '1000', 'itf' => '0'];
    }

    private function input(array $lines): array
    {
        return ['month' => '2026-11', 'posting_on' => '2026-11-30', 'reference' => 'Synthetic payroll and statutory evidence',
            'rates' => ['nhf' => 250, 'nsitf' => 100, 'itf' => 100], 'confirmed' => true, 'lines' => $lines, 'idempotency_key' => (string) Str::uuid()];
    }

    private function balances(Company $company): array
    {
        return DB::table('journal_lines as line')->join('accounts as account', 'account.id', '=', 'line.account_id')
            ->where('account.company_id', $company->id)->where('account.code', 'like', 'QA-%')
            ->selectRaw('account.code, SUM(line.debit_minor - line.credit_minor) as net')->groupBy('account.code')->orderBy('account.code')
            ->pluck('net', 'account.code')->map(fn ($net) => (int) $net)->all();
    }

    private function approval(): array
    {
        return ['decision' => 'approve', 'confirmed' => true];
    }

    private function reversal(): array
    {
        return ['date' => '2026-12-09', 'reason' => 'Synthetic correction before payment', 'confirmed' => true];
    }

    private function approve(Company $company, User $reviewer, PayrollRun $run): void
    {
        $this->useAccount($company, $reviewer);
        $this->post('/payroll/runs/'.$run->id.'/review', $this->approval())->assertRedirect()->assertSessionHasNoErrors();
    }

    private function member(Company $company, User $owner, array $permissions): User
    {
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic payroll role', 'slug' => 'pay_'.strtolower(Str::random(9)),
            'permissions' => $permissions, 'confirmed' => true]);
        $actor = User::create(['name' => 'Synthetic member', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test',
            'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($actor->id, ['status' => 'active']);
        $roles->assign($company, $owner, $actor, [$role->id]);

        return $actor;
    }

    private function useAccount(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }
}
