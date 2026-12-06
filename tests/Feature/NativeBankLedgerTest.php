<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\User;
use App\Services\JournalService;
use App\Services\NativeBankLedger;
use App\Services\PaymentService;
use App\Services\Portability\PortableSchema;
use App\Services\QuickTransactionService;
use App\Services\RoleManagementService;
use App\Services\TransactionCorrectionService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class NativeBankLedgerTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_receipts_and_withdrawals_preserve_native_cash_and_book_bank_fx_separately(): void
    {
        [$company, $owner] = $this->companyFixture();
        $account = $this->ledger($company);
        $this->post('/banking/accounts', ['name' => 'Synthetic USD account', 'currency' => 'USD', 'ledger_account_id' => $account->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $bank = BankAccount::sole();
        $date = $company->localNow()->toDateString();
        $receipt = $this->payment($company, $account, $owner, 'receipt', 10000, '1500');
        $withdrawal = $this->payment($company, $account, $owner, 'payment', 4000, '1600');
        $received = $this->paymentJournal($receipt)->lines()->where('account_id', $account->id)->sole();
        $journal = $this->paymentJournal($withdrawal);
        $paid = $journal->lines()->where('account_id', $account->id)->sole();
        $fx = $journal->lines()->where('account_id', $this->account($company, '6900')->id)->sole();

        $this->assertSame(['USD', 10000, 15000000], [$received->native_currency, $received->native_amount_minor, $received->debit_minor]);
        $this->assertSame(['USD', -4000, 6000000], [$paid->native_currency, $paid->native_amount_minor, $paid->credit_minor]);
        $this->assertSame([0, 400000, 'Realized bank FX gain'], [$fx->debit_minor, $fx->credit_minor, $fx->memo]);
        $this->assertSame($journal->lines()->sum('debit_minor'), $journal->lines()->sum('credit_minor'));

        $this->get('/banking')->assertInertia(fn ($page) => $page->where('bankAccounts.0.currency', 'USD')
            ->where('bankAccounts.0.ledger_balance_minor', 6000)->where('bankAccounts.0.functional_ledger_balance_minor', 9000000));
        $this->post('/banking/'.$bank->id.'/reconcile', ['period_end' => $date, 'statement_balance' => '60.00'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('bank_reconciliations', ['bank_account_id' => $bank->id, 'currency' => 'USD',
            'statement_balance_minor' => 6000, 'ledger_balance_minor' => 6000, 'difference_minor' => 0, 'status' => 'completed']);
        $this->assertSame(['native_currency' => 'USD', 'native_amount_minor' => -4000], array_intersect_key(
            PortableSchema::sanitize('journal_lines', $paid->getAttributes()),
            array_flip(['native_currency', 'native_amount_minor']),
        ));
    }

    public function test_old_functional_entries_are_preserved_and_cannot_be_used_as_native_balances(): void
    {
        [$company, $owner] = $this->companyFixture();
        $account = $this->ledger($company);
        $this->payment($company, $account, $owner, 'receipt', 10000, '1', 'NGN');
        $bank = $this->bank($company, $account, 'EUR');
        $date = $company->localNow()->toDateString();
        $this->get('/banking')->assertInertia(fn ($page) => $page->where('bankAccounts.0.reconciliation_blocker', NativeBankLedger::MISSING_HISTORY)
            ->where('bankAccounts.0.ledger_balance_minor', null)->where('bankAccounts.0.functional_ledger_balance_minor', 10000));
        $this->postJson('/banking/'.$bank->id.'/reconcile', ['period_end' => $date, 'statement_balance' => '100'])
            ->assertUnprocessable()->assertJsonPath('message', NativeBankLedger::MISSING_HISTORY);
        $this->assertDatabaseCount('bank_reconciliations', 0);
        $this->assertDatabaseHas('journal_lines', ['account_id' => $account->id, 'debit_minor' => 10000, 'native_amount_minor' => null]);
        $this->expectExceptionMessage(NativeBankLedger::MISSING_HISTORY);
        $this->payment($company, $account, $owner, 'receipt', 10000, '1600', 'EUR');
    }

    public function test_wrong_currency_overdraw_backdating_and_raw_journal_input_cannot_change_native_cash(): void
    {
        [$company, $owner] = $this->companyFixture();
        $account = $this->ledger($company);
        $bank = $this->bank($company, $account, 'GBP');
        $date = $company->localNow()->toDateString();
        $this->payment($company, $account, $owner, 'receipt', 2000, '2000', 'GBP');
        foreach ([
            ['payment', 2001, 'GBP', $date, 'does not cover'],
            ['receipt', 1000, 'USD', $date, 'in GBP'],
            ['receipt', 1000, 'GBP', $company->localNow()->subDay()->toDateString(), 'cannot precede'],
        ] as [$direction, $amount, $currency, $postingDate, $message]) {
            try {
                $this->payment($company, $account, $owner, $direction, $amount, '2000', $currency, $postingDate);
                $this->fail('The invalid payment was posted.');
            } catch (DomainException $error) {
                $this->assertStringContainsString($message, $error->getMessage());
            }
        }
        try {
            app(JournalService::class)->post($company->id, $date, 'Synthetic manual input', [
                ['account_id' => $account->id, 'debit_minor' => 2000, 'native_amount_minor' => 1, 'native_currency' => 'GBP'],
                ['account_id' => $this->account($company, '3000')->id, 'credit_minor' => 2000],
            ]);
            $this->fail('The manual journal changed the foreign-bank balance.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('in GBP', $error->getMessage());
        }
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame(2000, app(NativeBankLedger::class)->position($bank, $date)['native']);
    }

    public function test_quick_transaction_reversal_records_the_exact_opposite_native_amount(): void
    {
        [$company, $owner] = $this->companyFixture();
        $account = $this->ledger($company);
        $bank = $this->bank($company, $account, 'USD');
        $date = $company->localNow()->toDateString();
        $transaction = app(QuickTransactionService::class)->post($company->id, [
            'type' => 'income', 'currency' => 'USD', 'exchange_rate' => '1500', 'subtotal_minor' => 4000,
            'transaction_date' => $date, 'description' => 'Synthetic direct income',
            'cash_account_id' => $account->id, 'category_account_id' => $this->account($company, '4000')->id,
        ], $owner->id);
        $reversal = app(TransactionCorrectionService::class)->reverse($transaction, $owner, $date, 'Duplicate incoming payment');
        $line = $reversal->lines()->where('account_id', $account->id)->sole();
        $this->assertSame(['USD', -4000, 6000000], [$line->native_currency, $line->native_amount_minor, $line->credit_minor]);
        $position = app(NativeBankLedger::class)->position($bank, $date);
        $this->assertSame([0, 0, false], [$position['native'], $position['functional'], $position['untracked']]);
    }

    public function test_payment_approval_rechecks_the_reviewed_bank_carrying_amount(): void
    {
        [$company, $owner] = $this->companyFixture();
        $account = $this->ledger($company);
        $this->bank($company, $account, 'USD');
        $this->payment($company, $account, $owner, 'receipt', 10000, '1500');
        $reviewer = User::create(['username' => 'bank_review_fixture', 'name' => 'Synthetic bank reviewer',
            'email' => 'bank-review@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($reviewer->id, ['status' => 'active']);
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Payment release', 'slug' => 'payment_release',
            'permissions' => ['payments.view', 'payments.post'], 'confirmed' => true]);
        $roles->assign($company, $owner, $reviewer, [$role->id]);
        $service = app(PaymentService::class);
        $intent = ['direction' => 'payment', 'currency' => 'USD', 'exchange_rate' => '1600', 'amount_minor' => 4000,
            'cash_account_id' => $account->id, 'payment_date' => $company->localNow()->toDateString()];
        $review = $service->prepare($company->id, $intent, $owner);
        $this->assertSame(6000000, $review->snapshot['ledger'][0]['credit_minor']);
        $this->payment($company, $account, $owner, 'receipt', 10000, '1700');
        try {
            $service->approve($review, $reviewer, $review->revision());
            $this->fail('The reviewer posted stale bank amounts.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('posting details changed', $error->getMessage());
        }
        $this->assertSame('pending', $review->fresh()->status);
        $this->assertDatabaseCount('payments', 2);
        $freshReview = $service->prepare($company->id, $intent, $owner);
        $posted = $service->approve($freshReview, $reviewer, $freshReview->revision());
        $this->assertSame(6400000, $this->paymentJournal($posted)->lines()->where('account_id', $account->id)->sole()->credit_minor);
    }

    public function test_declared_statement_currency_must_match_and_import_does_not_post_cash(): void
    {
        [$company] = $this->companyFixture();
        $bank = $this->bank($company, $this->ledger($company), 'USD');
        $path = '/banking/'.$bank->id.'/import';
        $date = $company->localNow()->toDateString();
        $this->postJson($path, ['file' => UploadedFile::fake()->createWithContent('mixed.csv', "date,amount,currency\n$date,12.34,USD\n$date,5.00,GBP\n")])
            ->assertUnprocessable()->assertJsonPath('message', 'The statement declares a different currency from this bank profile.');
        $this->assertDatabaseCount('bank_transactions', 0);
        $this->postJson($path, ['file' => UploadedFile::fake()->createWithContent('statement.ofx',
            '<CURDEF>EUR<BANKTRANLIST><STMTTRN><DTPOSTED>'.str_replace('-', '', $date).'<TRNAMT>12.34</STMTTRN></BANKTRANLIST>')])
            ->assertUnprocessable();
        $this->post($path, ['file' => UploadedFile::fake()->createWithContent('statement.csv', "date,amount,currency\n$date,12.34,USD\n")])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('bank_transactions', ['bank_account_id' => $bank->id, 'currency' => 'USD', 'amount_minor' => 1234, 'status' => 'unmatched']);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    private function ledger(Company $company): Account
    {
        return Account::create(['company_id' => $company->id, 'code' => '1008', 'name' => 'Synthetic dedicated bank ledger',
            'type' => 'asset', 'subtype' => 'bank', 'normal_balance' => 'debit', 'active' => true]);
    }

    private function bank(Company $company, Account $account, string $currency): BankAccount
    {
        return BankAccount::create(['company_id' => $company->id, 'name' => 'Synthetic '.$currency.' bank',
            'currency' => $currency, 'ledger_account_id' => $account->id]);
    }

    private function account(Company $company, string $code): Account
    {
        return Account::where('company_id', $company->id)->where('code', $code)->sole();
    }

    private function payment(Company $company, Account $account, User $actor, string $direction, int $amount, string $rate, string $currency = 'USD', ?string $date = null): Payment
    {
        return app(PaymentService::class)->post($company->id, ['direction' => $direction, 'currency' => $currency,
            'exchange_rate' => $rate, 'amount_minor' => $amount, 'cash_account_id' => $account->id,
            'payment_date' => $date ?? $company->localNow()->toDateString()], $actor->id);
    }

    private function paymentJournal(Payment $payment): JournalEntry
    {
        return JournalEntry::where('company_id', $payment->company_id)->where('source_type', 'payment')->where('source_id', $payment->id)->sole();
    }
}
