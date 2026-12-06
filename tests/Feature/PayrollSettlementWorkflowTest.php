<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\PayrollSettlement;
use App\Models\User;
use App\Services\BusinessAnalysisService;
use App\Services\FinancialStatementService;
use App\Services\PayrollSettlements;
use App\Services\RoleManagementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class PayrollSettlementWorkflowTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_reviewed_multi_month_remittance_matches_the_statement_and_a_return_preserves_original_history(): void
    {
        [$company, $owner, $reviewer, $withoutBank, $bank, $nov, $dec] = $this->fixture();
        $debit = $this->statement($bank, -1500, '2026-12-05');
        $data = ['statement_id' => $debit->id, 'allocations' => [
            ['payroll_run_id' => $dec->id, 'amount' => '5.00'],
            ['payroll_run_id' => $nov->id, 'amount' => '10.00'],
        ]] + $this->payment($bank, $dec);
        $payment = $this->submit($data);
        $path = '/payroll/settlements/'.$payment->id;
        $this->assertDatabaseCount('journal_entries', 2);
        $this->assertSame('unmatched', $debit->fresh()->status);
        $this->get($path)->assertInertia(fn (Assert $page) => $page->where('settlement.settled_on', '2026-12-05')
            ->where('settlement.amount_minor', 1500)->has('lines', 2)->where('canReview', false));
        $this->postJson($path.'/review', $this->decision())->assertForbidden();
        $this->postJson('/payroll/runs/'.$dec->id.'/reversal', $this->reversal())->assertUnprocessable();
        $this->postJson('/payroll/settlements', $this->freshKey(['bank_reference' => '  bank-   outgoing  '] + $data))->assertUnprocessable();
        $this->useAccount($company, $withoutBank);
        $this->get($path)->assertInertia(fn (Assert $page) => $page->where('canReview', true)->where('canApprove', false));
        $this->postJson($path.'/review', $this->decision())->assertForbidden();
        $this->assertDatabaseCount('journal_entries', 2);
        $this->review($company, $reviewer, $payment);
        $payment->refresh();
        $this->assertSame('posted', $payment->status);
        $bankLine = JournalEntry::findOrFail($payment->journal_entry_id)->lines()->where('account_id', $bank->ledger_account_id)->sole();
        $this->assertSame($bankLine->id, $debit->fresh()->matched_id);
        $this->assertSame(1500, (int) $bankLine->credit_minor);
        $this->assertSame('posted', $nov->fresh()->status);
        $this->assertSame('posted', $dec->fresh()->status);
        $this->get('/payroll/settlements')->assertInertia(fn (Assert $page) => $page->where('reconciliation.paye.due', 500)
            ->where('reconciliation.paye.ledger', 500)->where('reconciliation.paye.difference', 0));
        $reports = app(FinancialStatementService::class);
        $this->assertSame(-1500, $reports->cashFlow($company->id, '2026-12-05', '2026-12-05')['operating']);
        $this->assertSame(1500, app(BusinessAnalysisService::class)->supplementary($company, '2026-12-05', '2026-12-05')['cash_comparison']['operating_result']['expense_minor']);
        $this->useAccount($company, $owner);
        $this->postJson('/payroll/runs/'.$dec->id.'/reversal', $this->reversal())->assertUnprocessable();
        $credit = $this->statement($bank, 1500, '2026-12-06');
        $returnData = ['statement_id' => $credit->id, 'settled_on' => '2026-12-06', 'bank_reference' => 'BANK-RETURNED',
            'evidence_reference' => 'Synthetic returned bank confirmation', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
        $this->post($path.'/return', $returnData)->assertRedirect()->assertSessionHasNoErrors();
        $return = PayrollSettlement::where('kind', 'return')->sole();
        $this->postJson($path.'/return', $this->freshKey($returnData))->assertUnprocessable();
        $this->review($company, $reviewer, $return);
        $this->assertSame('matched', $credit->fresh()->status);
        $this->assertSame('posted', $payment->fresh()->status);
        $this->assertSame($payment->journal_entry_id, JournalEntry::findOrFail($return->fresh()->journal_entry_id)->reverses_entry_id);
        $this->assertSame(1500, $reports->cashFlow($company->id, '2026-12-06', '2026-12-06')['operating']);
        $this->get('/payroll/settlements')->assertInertia(fn (Assert $page) => $page->where('reconciliation.paye.due', 2000)
            ->where('reconciliation.paye.ledger', 2000)->where('reconciliation.paye.difference', 0));
        $this->useAccount($company, $owner);
        $this->post('/payroll/runs/'.$dec->id.'/reversal', $this->reversal())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('journal_entries', 4);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_stale_allocations_and_closed_periods_block_posting_and_decline_releases_claims(): void
    {
        [$company, $owner, $reviewer, $withoutBank, $bank, $nov, $dec] = $this->fixture();
        $original = $this->payment($bank, $dec);
        $statement = $this->statement($bank, -500, '2026-12-05');
        $first = $this->submit(['allocations' => [['payroll_run_id' => $dec->id, 'amount' => '3.00']]] + $original);
        $second = $this->submit($this->freshKey(['bank_reference' => 'BANK-SECOND', 'statement_id' => $statement->id] + $original));
        $this->useAccount($company, $reviewer);
        $period = AccountingPeriod::where('company_id', $company->id)->where('starts_on', '2026-12-01')->sole();
        $period->update(['status' => 'locked']);
        $this->postJson('/payroll/settlements/'.$first->id.'/review', $this->decision())->assertUnprocessable();
        $this->assertDatabaseCount('journal_entries', 2);
        $period->update(['status' => 'open']);
        $this->review($company, $reviewer, $first);
        $this->postJson('/payroll/settlements/'.$second->id.'/review', $this->decision())->assertUnprocessable();
        $this->assertSame('pending', $second->fresh()->status);
        $this->assertSame('unmatched', $statement->fresh()->status);
        $this->post('/payroll/settlements/'.$second->id.'/review', ['decision' => 'decline', 'confirmed' => true, 'note' => 'Refresh the posted liability balance'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $third = $this->submit($this->freshKey(['bank_reference' => 'BANK-SECOND', 'statement_id' => $statement->id] + $original));
        $this->review($company, $reviewer, $third);
        $this->assertSame(200, app(PayrollSettlements::class)->balances($company->id, [$dec])[$dec->id]['paye']['due']);
        $this->companyFixture();
        $this->get('/payroll/settlements/'.$third->id)->assertNotFound();
        $this->postJson('/payroll/settlements/'.$third->id.'/review', $this->decision())->assertNotFound();
    }

    public function test_multiple_partial_credits_are_capped_by_each_original_allocation(): void
    {
        [$company, $owner, $reviewer, , $bank, $nov, $dec] = $this->fixture();
        $payment = $this->submit(['allocations' => [
            ['payroll_run_id' => $nov->id, 'amount' => '10.00'], ['payroll_run_id' => $dec->id, 'amount' => '5.00'],
        ]] + $this->payment($bank, $dec));
        $this->review($company, $reviewer, $payment);
        $payment->refresh();
        $posted = JournalEntry::with('lines')->findOrFail($payment->journal_entry_id)->toArray();
        $url = '/payroll/settlements/'.$payment->id;
        $this->useAccount($company, $owner);
        $credit = $this->statement($bank, 450, '2026-12-06');
        $data = $this->freshKey(['statement_id' => $credit->id, 'return_mode' => 'partial', 'settled_on' => '2026-12-06',
            'bank_reference' => 'RETURN-PART-ONE', 'evidence_reference' => 'Synthetic partial bank return', 'confirmed' => true,
            'allocations' => [['payroll_run_id' => $nov->id, 'amount' => '3.00'], ['payroll_run_id' => $dec->id, 'amount' => '1.50']]]);
        $this->postJson($url.'/return', ['allocations' => [['payroll_run_id' => $nov->id, 'amount' => '4.51']]] + $data)->assertUnprocessable();
        $this->post($url.'/return', $data)->assertRedirect()->assertSessionHasNoErrors();
        $first = $payment->returns()->sole();
        $this->post($url.'/return', $data)->assertRedirect('/payroll/settlements/'.$first->id)->assertHeader('X-Idempotent-Replay', 'true');
        $this->postJson($url.'/return', $this->freshKey(['bank_reference' => 'RETURN-OVERLAP'] + $data))->assertUnprocessable();
        $this->postJson('/payroll/settlements/'.$first->id.'/review', $this->decision())->assertForbidden();
        $this->review($company, $reviewer, $first);
        $this->assertSame('matched', $credit->fresh()->status);
        $this->assertNull($first->fresh()->claimed_return_id);
        $this->assertSame([$nov->id => 700, $dec->id => 350], app(PayrollSettlements::class)->returnBalances($payment));

        $this->useAccount($company, $owner);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('remainingReturnMinor', 1050)->where('canReturn', true)
            ->where('lines.0.returnable_minor', 700)->where('returns.data.0.status', 'posted'));
        $retry = $this->submit($this->freshKey(['bank_reference' => 'PAYE-RETRY', 'settled_on' => '2026-12-07', 'allocations' => [
            ['payroll_run_id' => $nov->id, 'amount' => '3.00'],
        ]] + $this->payment($bank, $nov)));
        $this->review($company, $reviewer, $retry);
        $this->useAccount($company, $owner);
        $last = $this->freshKey(['settled_on' => '2026-12-08', 'bank_reference' => 'RETURN-PART-TWO',
            'evidence_reference' => 'Synthetic second bank credit', 'confirmed' => true]);
        $this->postJson($url.'/return', ['return_mode' => 'partial', 'allocations' => [['payroll_run_id' => $nov->id, 'amount' => '7.01']]] + $last)
            ->assertUnprocessable();
        $this->post($url.'/return', $last)->assertRedirect()->assertSessionHasNoErrors();
        $second = $payment->returns()->latest('id')->firstOrFail();
        $this->assertSame(1050, $second->amount_minor);
        $this->review($company, $reviewer, $second);
        $this->assertSame([$nov->id => 0, $dec->id => 0], app(PayrollSettlements::class)->returnBalances($payment));
        $this->assertSame([$payment->journal_entry_id, $payment->journal_entry_id], JournalEntry::where('source_type', PayrollSettlements::RETURN)
            ->orderBy('id')->pluck('reverses_entry_id')->all());
        $this->assertSame($posted, JournalEntry::with('lines')->findOrFail($payment->journal_entry_id)->toArray());
        $this->get('/payroll/settlements')->assertInertia(fn (Assert $page) => $page->where('reconciliation.paye.due', 1700)
            ->where('reconciliation.paye.ledger', 1700)->where('reconciliation.paye.difference', 0));
        $this->useAccount($company, $owner);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('canReturn', false));
        $this->postJson($url.'/return', $this->freshKey(['bank_reference' => 'RETURN-BEYOND-TOTAL'] + $last))->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_wrong_movement_amount_or_dates_and_over_application_are_rejected_before_journalling(): void
    {
        [$company, $owner, $reviewer, $withoutBank, $bank, $nov, $dec] = $this->fixture();
        $debit = $this->statement($bank, -600, '2026-12-05');
        $base = $this->payment($bank, $dec);
        $this->postJson('/payroll/settlements', ['statement_id' => $debit->id] + $base)->assertUnprocessable();
        $this->postJson('/payroll/settlements', $this->freshKey(['settled_on' => '2026-12-02'] + $base))->assertUnprocessable();
        $this->postJson('/payroll/settlements', $this->freshKey(['allocations' => [['payroll_run_id' => $dec->id, 'amount' => '10.01']]] + $base))
            ->assertUnprocessable();
        $this->assertDatabaseCount('payroll_settlements', 0);
        $this->assertDatabaseCount('journal_entries', 2);
    }

    private function fixture(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $grants = ['payroll.view', 'payroll.post', 'journals.post', 'payments.post'];
        $reviewer = $this->member($company, $owner, [...$grants, 'banking.reconcile']);
        $withoutBank = $this->member($company, $owner, $grants);
        $this->post('/payroll/controls', ['prefix' => 'PAY', 'reference' => 'Synthetic payroll control evidence', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $employee = Employee::create(['company_id' => $company->id, 'employee_no' => 'QA-1', 'name' => 'Synthetic Engineer', 'active' => true]);
        $runs = [];
        foreach (['2026-11' => '2026-11-26', '2026-12' => '2026-12-04'] as $month => $date) {
            $this->useAccount($company, $owner);
            $this->post('/payroll/runs', ['month' => $month, 'posting_on' => $date, 'reference' => 'Synthetic assessed payroll',
                'confirmed' => true, 'idempotency_key' => (string) Str::uuid(), 'lines' => [['employee_id' => $employee->id, 'method' => 'recorded',
                    'gross' => '100.00', 'paye' => '10.00', 'pension_employee' => '0', 'pension_employer' => '0', 'nhf' => '0', 'nsitf' => '0', 'itf' => '0']]])
                ->assertRedirect()->assertSessionHasNoErrors();
            $run = PayrollRun::latest('id')->firstOrFail();
            $this->useAccount($company, $reviewer);
            $this->post('/payroll/runs/'.$run->id.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
            $runs[] = $run->fresh();
        }
        $ledger = Account::create(['company_id' => $company->id, 'code' => 'QA-BANK', 'name' => 'Synthetic Payroll Bank', 'type' => 'asset',
            'subtype' => 'bank', 'normal_balance' => 'debit', 'active' => true]);
        $bank = BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => $ledger->id, 'name' => 'Synthetic NGN bank', 'currency' => 'NGN']);
        $this->useAccount($company, $owner);

        return [$company, $owner, $reviewer, $withoutBank, $bank, ...$runs];
    }

    private function payment(BankAccount $bank, PayrollRun $run): array
    {
        return ['bank_account_id' => $bank->id, 'liability' => 'paye', 'recipient' => 'Synthetic Revenue Authority', 'settled_on' => '2026-12-05',
            'bank_reference' => 'BANK- OUTGOING', 'evidence_reference' => 'Synthetic bank receipt', 'confirmed' => true,
            'idempotency_key' => (string) Str::uuid(), 'allocations' => [['payroll_run_id' => $run->id, 'amount' => '5.00']]];
    }

    private function statement(BankAccount $bank, int $amount, string $date): BankTransaction
    {
        return BankTransaction::create(['bank_account_id' => $bank->id, 'transaction_date' => $date, 'description' => 'Synthetic payroll transfer',
            'amount_minor' => $amount, 'currency' => 'NGN', 'source' => 'import', 'source_hash' => hash('sha256', Str::uuid()),
            'status' => 'unmatched']);
    }

    private function submit(array $data): PayrollSettlement
    {
        $this->post('/payroll/settlements', $data)->assertRedirect()->assertSessionHasNoErrors();

        return PayrollSettlement::latest('id')->firstOrFail();
    }

    private function review(Company $company, User $reviewer, PayrollSettlement $settlement): void
    {
        $this->useAccount($company, $reviewer);
        $this->post('/payroll/settlements/'.$settlement->id.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
    }

    private function freshKey(array $data): array
    {
        return ['idempotency_key' => (string) Str::uuid()] + $data;
    }

    private function decision(): array
    {
        return ['decision' => 'approve', 'confirmed' => true];
    }

    private function reversal(): array
    {
        return ['date' => '2026-12-10', 'reason' => 'Synthetic correction for December', 'confirmed' => true];
    }

    private function member(Company $company, User $owner, array $permissions): User
    {
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic settlement role', 'slug' => 'settle_'.Str::lower(Str::random(10)),
            'permissions' => $permissions, 'confirmed' => true]);
        $user = User::create(['name' => 'Synthetic Reviewer', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test',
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
