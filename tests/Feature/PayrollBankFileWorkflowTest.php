<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\PayrollBankFile;
use App\Models\PayrollBankLayout;
use App\Models\PayrollRun;
use App\Models\PayrollSettlement;
use App\Models\User;
use App\Services\RoleManagementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class PayrollBankFileWorkflowTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private const PATH = '/payroll/bank-files';

    private const DECISION = ['decision' => 'approve', 'confirmed' => true];

    public function test_an_independently_reviewed_csv_matches_the_layout_and_keeps_bank_numbers_private(): void
    {
        [$company, $owner, $reviewer, $viewer, $employee, $bank, $run] = $this->fixture();
        $invalid = $this->layout($bank);
        $invalid['columns'][0]['label'] = '=1+1';
        $this->postJson(self::PATH.'/layout', $invalid)->assertUnprocessable();
        $layout = $this->configure($bank);
        $this->postJson(self::PATH, $this->batch($run, $layout))->assertUnprocessable();

        $beneficiary = $this->beneficiary();
        $path = self::PATH.'/beneficiary/'.$employee->id;
        $this->from(self::PATH)->put($path, ['confirmed' => false] + $beneficiary)
            ->assertRedirect(self::PATH)->assertSessionHasErrors('confirmed')->assertSessionMissing('_old_input.beneficiary');
        $this->put($path, $beneficiary)->assertRedirect()->assertSessionHasNoErrors();
        $stored = DB::table('employees')->where('id', $employee->id)->value('payroll_beneficiary');
        $this->assertStringNotContainsString('0012345678', $stored);
        $this->assertArrayNotHasKey('payroll_beneficiary', $employee->fresh()->toArray());
        $this->get('/payroll/employees')->assertOk()->assertDontSee('0012345678');
        $this->get(self::PATH)->assertInertia(fn (Assert $page) => $page->component('Payroll/BankFiles')->where('people.0.ending', '5678'));

        $batch = $this->batch($run, $layout);
        $this->post(self::PATH, $batch)->assertRedirect()->assertSessionHasNoErrors();
        $file = PayrollBankFile::sole();
        $path = self::PATH.'/'.$file->id;
        $this->post(self::PATH, $batch)->assertRedirect($path)->assertHeader('X-Idempotent-Replay', 'true');
        $this->postJson(self::PATH, ['idempotency_key' => (string) Str::uuid()] + $batch)->assertUnprocessable();
        $this->assertDatabaseCount('payroll_bank_files', 1);
        $this->assertStringNotContainsString('0012345678', $file->getRawOriginal('snapshot'));
        $this->get($path)->assertInertia(fn (Assert $page) => $page->component('Payroll/BankFile')->where('rows.0.review_number', null)
            ->where('canReview', false)->where('canDownload', false)->missing('file.snapshot'));
        $this->postJson($path.'/review', self::DECISION)->assertForbidden();
        $this->postJson($path.'/download')->assertUnprocessable();
        $this->useAccount($company, $viewer);
        $this->get($path)->assertForbidden();
        $this->postJson($path.'/download')->assertForbidden();

        $this->useAccount($company, $reviewer);
        $this->get($path)->assertInertia(fn (Assert $page) => $page->where('canReview', true)->where('rows.0.review_number', '0012345678')
            ->where('rows.0.amount_minor', 9000)->where('file.layout.columns.0.key', 'number'));
        $this->post($path.'/review', self::DECISION)->assertRedirect()->assertSessionHasNoErrors();
        $this->get($path)->assertInertia(fn (Assert $page) => $page->where('canReview', false)->where('rows.0.review_number', null)->where('canDownload', true));
        $csv = $this->post($path.'/download')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="payroll-bank-file-'.$file->id.'.csv"');
        $this->assertStringContainsString('no-store', $csv->headers->get('Cache-Control'));
        $bytes = $csv->getContent();
        $this->assertSame("Account,Institution,Payee,Value\r\n0012345678,011,\"Synthetic Engineer\",90.00\r\n", $bytes);
        $this->assertSame(hash('sha256', $bytes), $file->fresh()->sha256);
        $this->assertNotNull($file->fresh()->downloaded_at);
        $this->useAccount($company, $owner);
        $this->assertSame($bytes, $this->post($path.'/download')->assertOk()->getContent());
        $this->assertDatabaseHas('audit_events', ['event' => 'payroll.bank_file_downloaded', 'auditable_id' => $file->id]);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('payroll_settlements', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->companyFixture();
        $this->get($path)->assertNotFound();
        $this->postJson($path.'/download')->assertNotFound();
    }

    public function test_only_the_matching_completed_transfer_can_post_and_a_full_return_releases_the_run(): void
    {
        [$company, $owner, $reviewer, , $employee, $bank, $run] = $this->fixture();
        $layout = $this->configure($bank);
        $this->put(self::PATH.'/beneficiary/'.$employee->id, $this->beneficiary())->assertRedirect()->assertSessionHasNoErrors();
        $this->post(self::PATH, $this->batch($run, $layout))->assertRedirect()->assertSessionHasNoErrors();
        $file = PayrollBankFile::sole();
        $path = self::PATH.'/'.$file->id;
        $payment = ['bank_file_id' => $file->id, 'bank_account_id' => $bank->id, 'liability' => 'salaries', 'recipient' => 'Synthetic payroll batch',
            'settled_on' => '2026-12-05', 'bank_reference' => 'BANK-ACTUAL', 'evidence_reference' => 'Synthetic completed bank confirmation',
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid(), 'allocations' => [['payroll_run_id' => $run->id, 'amount' => '90.00']]];
        $settlements = '/payroll/settlements';
        $this->postJson($settlements, $payment)->assertUnprocessable();
        $this->postJson('/payroll/runs/'.$run->id.'/reversal', ['date' => '2026-12-10', 'reason' => 'Synthetic correction', 'confirmed' => true])
            ->assertUnprocessable();
        $this->useAccount($company, $reviewer);
        $this->post($path.'/review', self::DECISION)->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $this->postJson($settlements, $payment)->assertUnprocessable();
        $this->post($path.'/download')->assertOk();
        $this->get($settlements.'?file='.$file->id)->assertInertia(fn (Assert $page) => $page->where('selected', $run->id)
            ->where('bankFile.bank_id', $bank->id)->where('bankFile.amount', '90.00'));
        $this->postJson($settlements, ['allocations' => [['payroll_run_id' => $run->id, 'amount' => '89.99']]] + $payment)->assertUnprocessable();
        $this->postJson($settlements, ['bank_account_id' => $this->bank($company, 'QA-OTHER')->id] + $payment)->assertUnprocessable();
        $this->postJson($settlements, ['liability' => 'paye'] + $payment)->assertUnprocessable();
        $this->post($settlements, $payment)->assertRedirect()->assertSessionHasNoErrors();
        $settlement = PayrollSettlement::sole();
        $this->assertSame($file->id, $settlement->bank_file_id);
        $this->assertSame('approved', $file->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->postJson($settlements, ['idempotency_key' => (string) Str::uuid(), 'bank_reference' => 'DUPLICATE'] + $payment)->assertUnprocessable();
        $this->postJson($path.'/void', ['evidence' => 'Synthetic non-execution claim', 'confirmed' => true])->assertUnprocessable();
        $this->useAccount($company, $reviewer);
        $this->post($settlements.'/'.$settlement->id.'/review', self::DECISION)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('settled', $file->fresh()->status);
        $this->assertSame('posted', $settlement->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 2);
        $this->postJson($path.'/download')->assertUnprocessable();
        $this->useAccount($company, $owner);
        $this->post($settlements.'/'.$settlement->id.'/return', ['settled_on' => '2026-12-06', 'bank_reference' => 'BANK-RETURN',
            'evidence_reference' => 'Synthetic full returned bank credit', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $return = PayrollSettlement::where('kind', 'return')->sole();
        $this->useAccount($company, $reviewer);
        $this->post($settlements.'/'.$return->id.'/review', self::DECISION)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($file->id, $return->bank_file_id);
        $this->assertSame('returned', $file->fresh()->status);
        $this->assertSame('posted', $settlement->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 3);
        $this->assertSame(9000, $return->beneficiaryReturns()->sole()->amount_minor);
        // The previous release stored only the full return and held its claim permanently.
        DB::table('payroll_bank_return_lines')->where('payroll_settlement_id', $return->id)->delete();
        $return->update(['claimed_return_id' => $settlement->id]);
        $this->useAccount($company, $owner);
        $this->get($settlements.'/'.$settlement->id)->assertInertia(fn (Assert $page) => $page->where('remainingReturnMinor', 0)->where('canReturn', false));
        $this->post(self::PATH, $this->batch($run, $layout))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('payroll_bank_files', 2);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_stale_beneficiary_or_layout_blocks_release_and_void_requires_an_independent_decision(): void
    {
        [$company, $owner, $reviewer, , $employee, $bank, $run] = $this->fixture();
        $layout = $this->configure($bank);
        $beneficiaryPath = self::PATH.'/beneficiary/'.$employee->id;
        $this->put($beneficiaryPath, $this->beneficiary())->assertRedirect()->assertSessionHasNoErrors();
        $this->post(self::PATH, $this->batch($run, $layout))->assertRedirect()->assertSessionHasNoErrors();
        $stale = PayrollBankFile::sole();
        $this->put($beneficiaryPath, $this->beneficiary('0098765432'))->assertRedirect()->assertSessionHasNoErrors();
        $stalePath = self::PATH.'/'.$stale->id;
        $this->useAccount($company, $reviewer);
        $this->postJson($stalePath.'/review', self::DECISION)->assertUnprocessable();
        $this->post($stalePath.'/review', ['decision' => 'decline', 'note' => 'The verified beneficiary changed', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $this->post(self::PATH, $this->batch($run, $layout))->assertRedirect()->assertSessionHasNoErrors();
        $file = PayrollBankFile::latest('id')->firstOrFail();
        $path = self::PATH.'/'.$file->id;
        $this->useAccount($company, $reviewer);
        $this->post($path.'/review', self::DECISION)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($path.'/download')->assertOk();
        $this->useAccount($company, $owner);
        $newLayout = $this->configure($bank);
        $this->postJson($path.'/download')->assertUnprocessable();
        $this->post($path.'/void', ['evidence' => 'Synthetic bank confirmed no execution', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($path.'/void/review', self::DECISION)->assertForbidden();
        $this->postJson(self::PATH, $this->batch($run, $newLayout))->assertUnprocessable();
        $this->useAccount($company, $reviewer);
        $this->post($path.'/void/review', self::DECISION)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('voided', $file->fresh()->status);
        $this->assertNull($file->fresh()->claimed_run_id);
        $this->useAccount($company, $owner);
        $this->post(self::PATH, $this->batch($run, $newLayout))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('journal_entries', 1);
    }

    public function test_replacement_files_pay_only_the_beneficiaries_and_amounts_confirmed_as_returned(): void
    {
        [$company, $owner, $reviewer, , $employee, $bank, $run, $secondEmployee] = $this->fixture(true);
        $layout = $this->configure($bank);
        $this->put(self::PATH.'/beneficiary/'.$employee->id, $this->beneficiary())->assertRedirect()->assertSessionHasNoErrors();
        $this->put(self::PATH.'/beneficiary/'.$secondEmployee->id, $this->beneficiary('0098765432'))->assertRedirect()->assertSessionHasNoErrors();
        $this->post(self::PATH, $this->batch($run, $layout))->assertRedirect()->assertSessionHasNoErrors();
        $file = PayrollBankFile::sole();
        $filePath = self::PATH.'/'.$file->id;
        $this->useAccount($company, $reviewer);
        $this->post($filePath.'/review', self::DECISION)->assertRedirect()->assertSessionHasNoErrors();
        $originalCsv = $this->post($filePath.'/download')->assertOk()->getContent();
        $base = ['bank_file_id' => $file->id, 'bank_account_id' => $bank->id, 'liability' => 'salaries', 'recipient' => 'Synthetic payroll batch',
            'settled_on' => '2026-12-05', 'bank_reference' => 'BANK-ORIGINAL', 'evidence_reference' => 'Synthetic completed original bank transfer',
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid(), 'allocations' => [['payroll_run_id' => $run->id, 'amount' => '140.00']]];
        $settlements = '/payroll/settlements';
        $this->useAccount($company, $owner);
        $this->post($settlements, $base)->assertRedirect()->assertSessionHasNoErrors();
        $original = PayrollSettlement::sole();
        $originalPath = $settlements.'/'.$original->id;
        $this->useAccount($company, $reviewer);
        $this->post($originalPath.'/review', self::DECISION)->assertRedirect()->assertSessionHasNoErrors();
        $original->refresh();
        $journal = JournalEntry::with('lines')->findOrFail($original->journal_entry_id)->toArray();
        $firstLine = $run->lines()->where('employee_id', $employee->id)->sole();
        $secondLine = $run->lines()->where('employee_id', $secondEmployee->id)->sole();
        $return = ['settled_on' => '2026-12-06', 'bank_reference' => 'BANK-FIRST-RETURN', 'return_mode' => 'partial',
            'evidence_reference' => 'Synthetic returned beneficiary credit', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid(),
            'beneficiary_allocations' => [['payroll_line_id' => $secondLine->id, 'amount' => '15.00']]];
        $this->useAccount($company, $owner);
        $this->postJson($originalPath.'/return', ['beneficiary_allocations' => [['payroll_line_id' => $secondLine->id, 'amount' => '50.01']]] + $return)
            ->assertUnprocessable();
        $this->postJson($originalPath.'/return', ['allocations' => [['payroll_run_id' => $run->id, 'amount' => '15.00']]] + $return)
            ->assertUnprocessable();
        $this->post($originalPath.'/return', $return)->assertRedirect()->assertSessionHasNoErrors();
        $firstReturn = $original->returns()->sole();
        $reviewPath = $settlements.'/'.$firstReturn->id;
        $this->get($reviewPath)->assertInertia(fn (Assert $page) => $page->where('beneficiaryReturns.0.employee_no', 'QA-2')
            ->where('beneficiaryReturns.0.ending', '5432')->where('beneficiaryReturns.0.amount_minor', 1500));
        $withoutBank = $this->member($company, $owner, ['payroll.view', 'payroll.post', 'journals.post', 'payments.post']);
        $this->useAccount($company, $withoutBank);
        $this->get($reviewPath)->assertInertia(fn (Assert $page) => $page->where('canReview', true)->where('canApprove', false)->has('beneficiaryReturns', 0));
        $this->postJson($reviewPath.'/review', self::DECISION)->assertForbidden();
        $this->useAccount($company, $reviewer);
        $this->post($reviewPath.'/review', self::DECISION)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('partial_return', $file->fresh()->status);
        $this->assertNull($file->fresh()->claimed_run_id);
        $this->assertSame(hash('sha256', $originalCsv), $file->fresh()->sha256);
        $this->postJson($filePath.'/download')->assertUnprocessable();
        $this->useAccount($company, $owner);
        $this->postJson($settlements, ['bank_file_id' => null, 'idempotency_key' => (string) Str::uuid(), 'bank_reference' => 'UNLINKED-RETRY',
            'settled_on' => '2026-12-07', 'allocations' => [['payroll_run_id' => $run->id, 'amount' => '15.00']]] + $base)->assertUnprocessable();
        $this->post(self::PATH, $this->batch($run, $layout))->assertRedirect()->assertSessionHasNoErrors();
        $retry = PayrollBankFile::latest('id')->firstOrFail();
        $retryPath = self::PATH.'/'.$retry->id;
        $this->assertSame(1500, $retry->amount_minor);
        $this->useAccount($company, $reviewer);
        $this->post($retryPath.'/review', self::DECISION)->assertRedirect()->assertSessionHasNoErrors();
        $retryCsv = $this->post($retryPath.'/download')->assertOk()->getContent();
        $this->assertStringContainsString('0098765432', $retryCsv);
        $this->assertStringContainsString(',15.00', $retryCsv);
        $this->assertStringNotContainsString('0012345678', $retryCsv);

        $this->useAccount($company, $owner);
        $secondReturnData = ['settled_on' => '2026-12-07', 'bank_reference' => 'BANK-SECOND-RETURN', 'idempotency_key' => (string) Str::uuid(),
            'beneficiary_allocations' => [['payroll_line_id' => $firstLine->id, 'amount' => '10.00']]] + $return;
        $this->postJson($originalPath.'/return', ['beneficiary_allocations' => [['payroll_line_id' => $secondLine->id, 'amount' => '35.01']]] + $secondReturnData)
            ->assertUnprocessable();
        $this->post($originalPath.'/return', $secondReturnData)->assertRedirect()->assertSessionHasNoErrors();
        $secondReturn = $original->returns()->latest('id')->firstOrFail();
        $this->useAccount($company, $reviewer);
        $this->post($settlements.'/'.$secondReturn->id.'/review', self::DECISION)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($retryCsv, $this->post($retryPath.'/download')->assertOk()->getContent());
        $this->useAccount($company, $owner);
        $this->post($settlements, ['bank_file_id' => $retry->id, 'bank_reference' => 'BANK-ACTUAL-RETRY', 'settled_on' => '2026-12-08',
            'idempotency_key' => (string) Str::uuid(), 'allocations' => [['payroll_run_id' => $run->id, 'amount' => '15.00']]] + $base)
            ->assertRedirect()->assertSessionHasNoErrors();
        $retryPayment = PayrollSettlement::where('bank_file_id', $retry->id)->sole();
        $this->useAccount($company, $reviewer);
        $this->post($settlements.'/'.$retryPayment->id.'/review', self::DECISION)->assertRedirect()->assertSessionHasNoErrors();
        $this->get($settlements)->assertInertia(fn (Assert $page) => $page->where('reconciliation.salaries.due', 1000)
            ->where('reconciliation.salaries.ledger', 1000)->where('reconciliation.salaries.difference', 0));
        $this->useAccount($company, $owner);
        $this->post(self::PATH, $this->batch($run, $layout))->assertRedirect()->assertSessionHasNoErrors();
        $next = PayrollBankFile::latest('id')->firstOrFail();
        $this->assertSame([['QA-1', 1000]], array_map(fn ($row) => [$row['employee_no'], $row['net_minor']], $next->snapshot['rows']));
        $this->assertSame($journal, JournalEntry::with('lines')->findOrFail($original->journal_entry_id)->toArray());
        $this->assertDatabaseCount('journal_entries', 5);
        $this->assertDatabaseCount('payments', 0);
    }

    private function fixture(bool $twoBeneficiaries = false): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->member($company, $owner, ['payroll.view', 'payroll.bank', 'payroll.post', 'journals.post', 'payments.post']);
        $viewer = $this->member($company, $owner, ['payroll.view']);
        $this->post('/payroll/controls', ['prefix' => 'PAY', 'reference' => 'Synthetic payroll control evidence', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $employee = Employee::create(['company_id' => $company->id, 'employee_no' => 'QA-1', 'name' => 'Synthetic Engineer', 'active' => true]);
        $first = ['employee_id' => $employee->id, 'method' => 'recorded', 'gross' => '100.00', 'paye' => '10.00',
            'pension_employee' => '0', 'pension_employer' => '0', 'nhf' => '0', 'nsitf' => '0', 'itf' => '0'];
        $lines = [$first];
        $second = null;
        if ($twoBeneficiaries) {
            $second = Employee::create(['company_id' => $company->id, 'employee_no' => 'QA-2', 'name' => 'Synthetic Technician', 'active' => true]);
            $lines[] = ['employee_id' => $second->id, 'gross' => '50.00', 'paye' => '0'] + $first;
        }
        $this->post('/payroll/runs', ['month' => '2026-12', 'posting_on' => '2026-12-04', 'reference' => 'Synthetic assessed payroll',
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid(), 'lines' => $lines])
            ->assertRedirect()->assertSessionHasNoErrors();
        $run = PayrollRun::sole();
        $this->useAccount($company, $reviewer);
        $this->post('/payroll/runs/'.$run->id.'/review', self::DECISION)->assertRedirect()->assertSessionHasNoErrors();
        $bank = $this->bank($company, 'QA-BANK');
        $this->useAccount($company, $owner);

        return [$company, $owner, $reviewer, $viewer, $employee, $bank, $run->fresh(), $second];
    }

    private function bank(Company $company, string $code): BankAccount
    {
        $account = Account::create(['company_id' => $company->id, 'code' => $code, 'name' => 'Synthetic '.$code, 'type' => 'asset',
            'subtype' => 'bank', 'normal_balance' => 'debit', 'active' => true]);

        return BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => $account->id, 'name' => $account->name, 'currency' => 'NGN']);
    }

    private function layout(BankAccount $bank): array
    {
        return ['bank_account_id' => $bank->id, 'reference' => 'Synthetic fixture layout', 'confirmed' => true, 'with_header' => true,
            'columns' => [['key' => 'number', 'label' => 'Account'], ['key' => 'code', 'label' => 'Institution'],
                ['key' => 'name', 'label' => 'Payee'], ['key' => 'amount', 'label' => 'Value']]];
    }

    private function configure(BankAccount $bank): PayrollBankLayout
    {
        $this->post(self::PATH.'/layout', $this->layout($bank))->assertRedirect()->assertSessionHasNoErrors();

        return PayrollBankLayout::where('active_bank_id', $bank->id)->sole();
    }

    private function beneficiary(string $number = '0012345678'): array
    {
        return ['confirmed' => true, 'beneficiary' => ['name' => 'Synthetic Engineer', 'number' => $number, 'bank' => 'Synthetic Payee Bank',
            'code' => '011', 'reference' => 'Synthetic callback verification']];
    }

    private function batch(PayrollRun $run, PayrollBankLayout $layout): array
    {
        return ['run_id' => $run->id, 'layout_id' => $layout->id, 'reference' => 'Synthetic salary batch',
            'idempotency_key' => (string) Str::uuid(), 'confirmed' => true];
    }

    private function member(Company $company, User $owner, array $permissions): User
    {
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic payroll bank role', 'slug' => 'paybank_'.Str::lower(Str::random(10)),
            'permissions' => $permissions, 'confirmed' => true]);
        $user = User::create(['name' => 'Synthetic Finance user', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test',
            'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($user->id, ['status' => 'active']);
        $roles->assign($company, $owner, $user, [$role->id]);

        return $user;
    }

    private function useAccount(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }
}
