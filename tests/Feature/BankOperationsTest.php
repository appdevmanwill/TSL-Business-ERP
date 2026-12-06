<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\AuditEvent;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\CurrencyRate;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\BankCarryingReplay;
use App\Services\BankCloseValuations;
use App\Services\BankOperations;
use App\Services\CloseService;
use App\Services\FinancialStatementService;
use App\Services\NativeBankLedger;
use App\Services\PaymentService;
use App\Services\QuickTransactionService;
use App\Services\RoleManagementService;
use App\Services\TransactionCorrectionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class BankOperationsTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_same_currency_transfer_and_sale_preserve_cost_and_report_cash_fx(): void
    {
        [$company, $owner] = $this->companyFixture();
        $left = $this->bank($company, '1007', 'USD');
        $right = $this->bank($company, '1008', 'USD');
        $local = $this->bank($company, '1009', 'NGN');
        $date = $company->localNow()->toDateString();
        $this->receipt($company, $left, $owner, $date);

        $same = $this->transferRequest($left, $right, $date, '40', '40', 'USD funding');
        $this->post('/banking/transfers', $same)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertBank($left, $date, 6000, 9000000);
        $this->assertBank($right, $date, 4000, 6000000);
        $first = JournalEntry::where('source_type', 'bank_transfer')->sole();
        $this->assertSame(2, $first->lines()->count());

        $conversion = $this->transferRequest($right, $local, $date, '10', '16000', 'Sale of USD principal');
        $this->post('/banking/transfers', $conversion)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/banking/transfers', $conversion)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        $sale = JournalEntry::where('source_type', 'bank_transfer')->latest('id')->firstOrFail();
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $sale->id, 'memo' => 'Realized bank FX gain', 'credit_minor' => 100000]);
        $this->assertBank($right, $date, 3000, 4500000);
        $this->assertBank($local, $date, 0, 1600000);
        $flow = app(FinancialStatementService::class)->cashFlow($company->id, $date, $date);
        $this->assertSame(15000000, $flow['operating']);
        $this->assertSame(100000, $flow['exchange_effect_minor']);
        $this->assertSame(15100000, $flow['closing_cash_minor']);
        $this->assertTrue($flow['reconciled']);

        $this->post('/accounting/journals/'.$sale->id.'/reverse', ['date' => $date, 'reason' => 'Duplicate transfer instruction'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $reversal = $sale->reversal()->sole();
        $this->assertSame('bank_transfer_reversal', $reversal->source_type);
        $this->assertBank($right, $date, 4000, 6000000);
        $this->assertBank($local, $date, 0, 0);
        $this->assertSame(0, app(FinancialStatementService::class)->cashFlow($company->id, $date, $date)['exchange_effect_minor']);
    }

    public function test_cross_currency_conversion_needs_evidence_value_and_respects_company_and_period(): void
    {
        [$company, $owner] = $this->companyFixture();
        $usd = $this->bank($company, '1007', 'USD');
        $eur = $this->bank($company, '1008', 'EUR');
        [$other] = $this->companyFixture();
        $foreign = $this->bank($other, '1007', 'EUR');
        $this->actingAs($owner)->withSession(['company_id' => $company->id, 'password_hash_web' => $owner->getAuthPassword()]);
        $date = $company->localNow()->toDateString();
        $this->receipt($company, $usd, $owner, $date);
        $request = $this->transferRequest($usd, $eur, $date, '40', '36', 'Cross-currency conversion');
        $this->postJson('/banking/transfers', $request)->assertUnprocessable();
        $this->postJson('/banking/transfers', array_replace($request, ['conversion_value' => '64000', 'to_bank' => $foreign->id]))
            ->assertUnprocessable();
        $this->post('/banking/transfers', $request + ['conversion_value' => '64000'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertBank($usd, $date, 6000, 9000000);
        $this->assertBank($eur, $date, 3600, 6400000);
        AccountingPeriod::where('company_id', $company->id)->whereDate('starts_on', '<=', $date)->whereDate('ends_on', '>=', $date)->update(['status' => 'locked']);
        $this->postJson('/banking/transfers', array_replace($request, ['conversion_value' => '64000', 'idempotency_key' => (string) Str::uuid()]))
            ->assertUnprocessable();
        $this->assertDatabaseCount('journal_entries', 2);
    }

    public function test_closing_rate_posts_only_functional_delta_and_blocks_stale_or_duplicate_requests(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $bank = $this->bank($company, '1007', 'USD');
        $date = '2026-11-30';
        $this->receipt($company, $bank, $owner, $date);
        $path = '/banking/'.$bank->id.'/revalue';
        $this->get('/banking?bank_account='.$bank->id.'&period_end='.$date)->assertInertia(fn ($page) => $page
            ->where('closingValuation.message', 'Record a verified exchange rate dated '.$date.' in Currency & Exchange Rates.'));

        $this->rate($company, $owner, '1550', $date);
        $operations = app(BankOperations::class);
        $revision = fn () => $operations->valuationPreview($company, $bank, $date)['revision'];
        $oldRevision = $revision();
        $currentRate = $this->rate($company, $owner, '1600', $date);
        $payload = ['date' => $date, 'revision' => $oldRevision,
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
        $this->postJson($path, $payload)->assertUnprocessable()->assertJsonPath('message', 'The balance or closing rate changed. Reload and review the revaluation again.');
        $this->get('/banking?bank_account='.$bank->id.'&period_end='.$date)->assertInertia(fn ($page) => $page
            ->where('closingValuation.preview.rate_id', $currentRate->id)
            ->where('closingValuation.preview.native_minor', 10000)->where('closingValuation.preview.difference_minor', 1000000));
        $approved = array_replace($payload, ['revision' => $revision()]);
        $this->post($path, $approved)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($path, $approved)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        $journal = JournalEntry::where('source_type', 'bank_revaluation')->sole();
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $journal->id, 'account_id' => $bank->ledger_account_id,
            'debit_minor' => 1000000, 'native_currency' => 'USD', 'native_amount_minor' => 0]);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $journal->id, 'memo' => 'Unrealized bank FX gain', 'credit_minor' => 1000000]);
        $this->post($path, array_replace($approved, ['revision' => $revision(), 'idempotency_key' => (string) Str::uuid()]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('journal_entries', 2);
        $this->assertBank($bank, $date, 10000, 16000000);

        $this->rate($company, $owner, '1550', $date);
        $this->post($path, array_replace($approved, ['revision' => $revision(), 'idempotency_key' => (string) Str::uuid()]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('journal_lines', ['memo' => 'Unrealized bank FX loss', 'debit_minor' => 500000]);
        $this->assertBank($bank, $date, 10000, 15500000);
        $flow = app(FinancialStatementService::class)->cashFlow($company->id, $date, $date);
        $this->assertSame(15000000, $flow['net_cash_flows_minor']);
        $this->assertSame(500000, $flow['exchange_effect_minor']);
        $this->assertSame(15500000, $flow['closing_cash_minor']);
        $this->assertTrue($flow['reconciled']);
    }

    public function test_reconciliation_grant_alone_cannot_post_a_transfer_or_revaluation(): void
    {
        [$company, $owner] = $this->companyFixture();
        $bank = $this->bank($company, '1007', 'USD');
        $to = $this->bank($company, '1008', 'NGN');
        $roleService = app(RoleManagementService::class);
        $role = $roleService->save($company, $owner, ['name' => 'Bank review only', 'slug' => 'bank_review_only',
            'permissions' => ['banking.view', 'banking.reconcile', 'periods.manage'], 'confirmed' => true]);
        $reviewer = User::create(['name' => 'Bank reviewer', 'username' => 'bank_read_fixture',
            'email' => 'bank-read@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($reviewer->id, ['status' => 'active']);
        $roleService->assign($company, $owner, $reviewer, [$role->id]);
        $this->actingAs($reviewer)->withSession(['company_id' => $company->id, 'password_hash_web' => $reviewer->getAuthPassword()]);
        $this->get('/banking?bank_account='.$bank->id)->assertInertia(fn ($page) => $page->where('closingValuation', null));
        $this->postJson('/banking/transfers', $this->transferRequest($bank, $to, $company->localNow()->toDateString(), '10', '16000', 'Rejected transaction'))->assertForbidden();
        $this->postJson('/banking/'.$bank->id.'/revalue', [])->assertForbidden();
        $period = AccountingPeriod::where('company_id', $company->id)->firstOrFail();
        $this->postJson('/accounting/close/'.$period->id.'/foreign-bank-valuations', [])->assertForbidden();
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_period_close_reviews_all_exposed_bank_balances_and_posts_a_confirmed_batch_after_independent_inflows(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 12:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $usd = $this->bank($company, '1007', 'USD');
        $eur = $this->bank($company, '1008', 'EUR');
        $this->bank($company, '1009', 'GBP');
        $end = '2026-11-30';
        $period = AccountingPeriod::where('company_id', $company->id)->whereDate('ends_on', $end)->sole();
        $this->receipt($company, $usd, $owner, $end);
        $this->receipt($company, $eur, $owner, $end, '1700');
        $this->receipt($company, $usd, $owner, '2026-12-02', '1640', 2500);
        $later = JournalEntry::whereDate('entry_date', '2026-12-02')->sole();
        $laterLines = $later->lines()->orderBy('id')->get()->toArray();
        $this->completeChecklist($period, $owner);
        $planPage = '/accounting/close?period='.$period->id;
        $lock = '/accounting/close/'.$period->id.'/lock';
        $post = '/accounting/close/'.$period->id.'/foreign-bank-valuations';
        $close = app(BankCloseValuations::class);
        $this->get($planPage)->assertInertia(fn ($page) => $page->has('bankValuations.rows', 2)
            ->where('bankValuations.unresolved', 2)->where('bankValuations.postable', 0)
            ->where('bankValuations.rows.0.status', 'blocked'));
        $this->postJson($lock)->assertUnprocessable()->assertJsonFragment(['message' => 'Resolve the foreign bank closing valuations before locking this period.']);
        $this->assertSame('open', $period->fresh()->status);
        $this->rate($company, $owner, '1550', $end);
        $this->rate($company, $owner, '1650', $end, 'EUR');
        $stale = $this->valuationRequest($close->assess($company, $period)['revision']);
        $this->rate($company, $owner, '1600', $end);
        $this->postJson($post, $stale)->assertUnprocessable()->assertJsonFragment([
            'message' => 'Bank balances, rates or review status changed. Reload Financial Close and confirm the updated amounts.',
        ]);
        $this->assertDatabaseCount('journal_entries', 3);

        $this->get($planPage)->assertInertia(fn ($page) => $page->where('bankValuations.postable', 2)
            ->where('bankValuations.rows.0.native_minor', 10000)->where('bankValuations.rows.0.preview.difference_minor', 1000000)
            ->where('bankValuations.rows.1.preview.difference_minor', -500000));
        $payload = $this->valuationRequest($close->assess($company, $period)['revision']);
        $this->post($post, $payload)->assertRedirect($planPage)->assertSessionHasNoErrors();
        $this->post($post, $payload)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertSame(2, JournalEntry::where('source_type', 'bank_revaluation')->whereDate('entry_date', $end)->count());
        $this->assertSame($laterLines, $later->lines()->orderBy('id')->get()->toArray());
        $this->assertBank($usd, $end, 10000, 16000000);
        $this->assertBank($usd, '2026-12-02', 12500, 20100000);
        $this->assertBank($eur, $end, 10000, 16500000);
        $flow = app(FinancialStatementService::class)->cashFlow($company->id, $end, $end);
        $this->assertSame(500000, $flow['exchange_effect_minor']);
        $this->assertSame(32500000, $flow['closing_cash_minor']);
        $this->assertTrue($flow['reconciled']);
        $this->get($planPage)->assertInertia(fn ($page) => $page->where('bankValuations.unresolved', 0)->where('bankValuations.postable', 0));
        $this->post($lock)->assertRedirect()->assertSessionHasNoErrors();
        $evidence = AuditEvent::where('event', 'period.locked')->where('auditable_id', $period->id)->sole()->metadata;
        $this->assertSame($end, $evidence['foreign_bank_closing_date']);
        $this->assertSame($usd->id, $evidence['foreign_bank_valuations'][0]['bank_id']);
        $this->assertSame(16000000, $evidence['foreign_bank_valuations'][0]['preview']['closing_minor']);
        $local = $this->bank($company, '1010', 'NGN');
        $this->post('/banking/transfers', $this->transferRequest($usd, $local, '2026-12-03', '50', '85000', 'USD after closing valuation'))
            ->assertRedirect()->assertSessionHasNoErrors();
        $withdrawal = JournalEntry::where('source_type', 'bank_transfer')->sole();
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $withdrawal->id, 'account_id' => $usd->ledger_account_id,
            'credit_minor' => 8040000, 'native_amount_minor' => -5000]);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $withdrawal->id, 'memo' => 'Realized bank FX gain', 'credit_minor' => 460000]);
    }

    public function test_later_withdrawal_requires_a_reviewed_carrying_adjustment_before_close(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 12:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $usd = $this->bank($company, '1007', 'USD');
        $local = $this->bank($company, '1008', 'NGN');
        $end = '2026-11-30';
        $period = AccountingPeriod::where('company_id', $company->id)->whereDate('ends_on', $end)->sole();
        $this->receipt($company, $usd, $owner, $end);
        $this->post('/banking/transfers', $this->transferRequest($usd, $local, '2026-12-02', '40', '64000', 'Later USD withdrawal'))
            ->assertRedirect()->assertSessionHasNoErrors();
        $later = JournalEntry::where('source_type', 'bank_transfer')->sole();
        $journal = $later->getAttributes();
        $lines = $later->lines()->orderBy('id')->get()->toArray();
        $this->rate($company, $owner, '1600', $end);
        $this->completeChecklist($period, $owner);
        $this->get('/accounting/close?period='.$period->id)->assertInertia(fn ($page) => $page
            ->where('bankValuations.rows.0.status', 'blocked')->where('bankValuations.postable', 0)
            ->where('bankValuations.rows.0.preview.carrying_plan.steps.0.fx_minor', 400000));
        $this->postJson('/accounting/close/'.$period->id.'/lock')->assertUnprocessable();
        $route = '/banking/'.$usd->id.'/revalue';
        $this->postJson($route, $this->valuationRequest(str_repeat('a', 64)) + ['date' => $end])->assertUnprocessable();
        $this->assertDatabaseCount('journal_entries', 2);

        $revision = app(BankOperations::class)->valuationPreview($company, $usd, $end)['revision'];
        $december = AccountingPeriod::where('company_id', $company->id)->whereDate('ends_on', '2026-12-31')->sole();
        $december->update(['status' => 'locked']);
        $this->postJson($route, $this->valuationRequest($revision) + ['date' => $end])->assertUnprocessable();
        $this->assertDatabaseCount('journal_entries', 2);
        $december->update(['status' => 'open']);
        $approval = $this->valuationRequest($revision) + ['date' => $end];
        $this->get('/banking?bank_account='.$usd->id.'&period_end='.$end)->assertInertia(fn ($page) => $page
            ->where('closingValuation.preview.carrying_plan.steps.0.journal_id', $later->id)
            ->where('closingValuation.preview.carrying_plan.steps.0.banks.0.amount_minor', -400000));
        $this->post($route, $approval)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($route, $approval)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        $supplement = JournalEntry::where('source_type', BankCarryingReplay::ADJUSTMENT)->sole();
        $this->assertSame($later->id, $supplement->metadata['original_journal_id']);
        $this->assertSame('2026-12-02', $supplement->entry_date->toDateString());
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $supplement->id, 'account_id' => $usd->ledger_account_id,
            'credit_minor' => 400000, 'native_amount_minor' => 0]);
        $this->assertSame($journal, $later->fresh()->getAttributes());
        $this->assertSame($lines, $later->lines()->orderBy('id')->get()->toArray());
        $this->assertBank($usd, $end, 10000, 16000000);
        $this->assertBank($usd, '2026-12-02', 6000, 9600000);

        $this->get('/accounting/close?period='.$period->id)->assertInertia(fn ($page) => $page
            ->where('bankValuations.unresolved', 0)->where('bankValuations.rows.0.status', 'matched'));
        $this->post('/accounting/close/'.$period->id.'/lock')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('locked', $period->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 4);
    }

    public function test_carrying_adjustments_follow_same_currency_transfers_and_preserve_a_later_closing_rate(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $from = $this->bank($company, '1007', 'USD');
        $to = $this->bank($company, '1008', 'USD');
        $local = $this->bank($company, '1009', 'NGN');
        $november = '2026-11-30';
        $december = '2026-12-31';
        $operations = app(BankOperations::class);
        $this->receipt($company, $from, $owner, $november);
        $this->post('/banking/transfers', $this->transferRequest($from, $to, '2026-12-01', '40', '40', 'Later USD transfer'))->assertSessionHasNoErrors();
        $this->post('/banking/transfers', $this->transferRequest($to, $local, '2026-12-02', '10', '16000', 'Later USD conversion'))->assertSessionHasNoErrors();
        $this->rate($company, $owner, '1700', $december);
        $laterValuation = $operations->revalue($company, $to->id, $december, $operations->valuationPreview($company, $to, $december)['revision'], $owner->id);
        $original = JournalEntry::with('lines')->orderBy('id')->get()->keyBy('id')->toArray();
        $this->rate($company, $owner, '1600', $november);
        $preview = $operations->valuationPreview($company, $from, $november);
        $steps = $preview['carrying_plan']['steps'];
        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-31'], array_column($steps, 'date'));
        $this->assertSame([-400000, 400000], array_column($steps[0]['banks'], 'amount_minor'));
        $this->assertSame([0, 100000, 300000], array_column($steps, 'fx_minor'));
        $this->assertSame($laterValuation->id, $steps[2]['journal_id']);
        $operations->revalue($company, $from->id, $november, $preview['revision'], $owner->id);
        $this->assertSame($original, JournalEntry::with('lines')->whereKey(array_keys($original))->orderBy('id')->get()->keyBy('id')->toArray());
        $this->assertBank($from, $december, 6000, 9600000);
        $this->assertBank($to, '2026-12-02', 3000, 4800000);
        $this->assertBank($to, $december, 3000, 5100000);
        $cashFlow = app(FinancialStatementService::class)->cashFlow($company->id, '2026-12-01', $december);
        $this->assertSame(0, $cashFlow['net_cash_flows_minor']);
        $this->assertSame(300000, $cashFlow['exchange_effect_minor']);
        $this->assertTrue($cashFlow['reconciled']);

        $this->rate($company, $owner, '1650', $november);
        $repeat = $operations->valuationPreview($company, $from, $november);
        $this->assertSame([0, 50000, 150000], array_column($repeat['carrying_plan']['steps'], 'fx_minor'));
        $operations->revalue($company, $from->id, $november, $repeat['revision'], $owner->id);
        $this->assertBank($from, $december, 6000, 9900000);
        $this->assertBank($to, $december, 3000, 5100000);

        $sale = JournalEntry::where('source_type', 'bank_transfer')->whereDate('entry_date', '2026-12-02')->sole();
        $this->post('/accounting/journals/'.$sale->id.'/reverse', ['date' => $december, 'reason' => 'Synthetic reversal of tested conversion'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $reversal = $sale->reversal()->sole();
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $reversal->id, 'account_id' => $to->ledger_account_id,
            'debit_minor' => 1650000, 'native_amount_minor' => 1000]);
        $this->assertBank($to, $december, 4000, 6750000);
        $this->assertBank($local, $december, 0, 0);

        $journals = JournalEntry::with('lines')->orderBy('id')->get()->keyBy('id')->toArray();
        $this->rate($company, $owner, '1700', $november);
        $afterReversal = $operations->valuationPreview($company, $from, $november);
        $steps = $afterReversal['carrying_plan']['steps'];
        $this->assertSame(['withdrawal', 'withdrawal', 'valuation', 'reversal'], array_column($steps, 'kind'));
        $this->assertSame([0, 50000, 150000, -50000], array_column($steps, 'fx_minor'));
        $this->assertSame($reversal->id, $steps[3]['journal_id']);
        $operations->revalue($company, $from->id, $november, $afterReversal['revision'], $owner->id);
        $this->assertSame($journals, JournalEntry::with('lines')->whereKey(array_keys($journals))->orderBy('id')->get()->keyBy('id')->toArray());
        $this->assertBank($from, $december, 6000, 10200000);
        $this->assertBank($to, $december, 4000, 6800000);
        $this->assertBank($local, $december, 0, 0);
        $adjustment = app(BankCarryingReplay::class)->adjustmentsFor($reversal)->sole();
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $adjustment->id, 'account_id' => $to->ledger_account_id,
            'debit_minor' => 50000, 'native_amount_minor' => 0]);

        // Simulate legacy imported history with the authoritative reversal link missing.
        DB::table('journal_entries')->where('id', $reversal->id)->update(['reverses_entry_id' => null]);
        $count = JournalEntry::count();
        $this->rate($company, $owner, '1750', $november);
        $this->get('/banking?bank_account='.$from->id.'&period_end='.$november)->assertInertia(fn ($page) => $page
            ->where('closingValuation.message', 'A later reversal needs a verified original bank movement and matching reversal amounts before this earlier adjustment can post.'));
        $this->assertSame($count, JournalEntry::count());
    }

    public function test_quick_expense_reversal_uses_the_reviewed_bank_carrying_adjustment(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04 12:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $bank = $this->bank($company, '1007', 'USD');
        $end = '2026-11-30';
        $this->receipt($company, $bank, $owner, $end);
        $expense = app(QuickTransactionService::class)->post($company->id, [
            'type' => 'expense', 'currency' => 'USD', 'exchange_rate' => '1550', 'subtotal_minor' => 2000,
            'transaction_date' => '2026-12-02', 'description' => 'Synthetic software expense',
            'cash_account_id' => $bank->ledger_account_id, 'category_account_id' => Account::where('company_id', $company->id)->where('code', '6000')->sole()->id,
        ], $owner->id);
        $this->rate($company, $owner, '1600', $end);
        $operations = app(BankOperations::class);
        $operations->revalue($company, $bank->id, $end, $operations->valuationPreview($company, $bank, $end)['revision'], $owner->id);
        $reversal = app(TransactionCorrectionService::class)->reverse($expense, $owner, '2026-12-03', 'Synthetic duplicate software expense');
        $this->assertSame(100000, $reversal->metadata['cash_fx_minor']);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $reversal->id, 'account_id' => $bank->ledger_account_id,
            'debit_minor' => 3200000, 'native_amount_minor' => 2000]);
        $this->assertBank($bank, '2026-12-03', 10000, 16000000);

        foreach (['1650' => 16500000, '1700' => 17000000] as $rate => $carrying) {
            $this->rate($company, $owner, (string) $rate, $end);
            $preview = $operations->valuationPreview($company, $bank, $end);
            $this->assertSame(['withdrawal', 'reversal'], array_column($preview['carrying_plan']['steps'], 'kind'));
            $this->assertSame([100000, -100000], array_column($preview['carrying_plan']['steps'], 'fx_minor'));
            $operations->revalue($company, $bank->id, $end, $preview['revision'], $owner->id);
            $this->assertBank($bank, '2026-12-03', 10000, $carrying);
        }
        $this->assertSame(100000, $reversal->fresh()->metadata['cash_fx_minor']);
        $flow = app(FinancialStatementService::class)->cashFlow($company->id, '2026-12-01', '2026-12-03');
        $this->assertSame(0, $flow['net_cash_flows_minor']);
        $this->assertSame(0, $flow['exchange_effect_minor']);
        $this->assertTrue($flow['reconciled']);
    }

    public function test_statement_matching_uses_the_native_amount_and_keeps_the_original_journal(): void
    {
        [$company, $owner] = $this->companyFixture();
        $bank = $this->bank($company, '1007', 'USD');
        $other = $this->bank($company, '1008', 'USD');
        $date = $company->localNow()->toDateString();
        $this->receipt($company, $bank, $owner, $date);
        $this->receipt($company, $other, $owner, $date);
        $line = JournalEntry::where('source_type', 'payment')->firstOrFail()->lines()->where('account_id', $bank->ledger_account_id)->sole();
        $wrongLine = JournalEntry::where('source_type', 'payment')->latest('id')->firstOrFail()->lines()->where('account_id', $other->ledger_account_id)->sole();
        $this->post('/banking/'.$bank->id.'/import', ['file' => UploadedFile::fake()->createWithContent(
            'bank.csv', "date,amount,currency,reference\n$date,100.00,USD,first\n$date,100.00,USD,duplicate\n$date,150000.00,USD,wrong-value\n"
        )])->assertRedirect()->assertSessionHasNoErrors();
        $row = BankTransaction::where('reference', 'first')->sole();
        $duplicate = BankTransaction::where('reference', 'duplicate')->sole();
        $wrongValue = BankTransaction::where('reference', 'wrong-value')->sole();
        $path = '/banking/'.$bank->id.'/statement/';
        $this->get('/banking?bank_account='.$bank->id.'&match_row='.$row->id)->assertInertia(fn ($page) => $page
            ->where('statementMatch.row.id', $row->id)->has('statementMatch.lines', 1)->where('statementMatch.lines.0.id', $line->id));
        $payload = ['line_id' => $line->id, 'period_end' => $date, 'confirmed' => true];
        $this->putJson($path.$row->id.'/match', array_replace($payload, ['line_id' => $wrongLine->id]))->assertUnprocessable();
        $this->putJson($path.$wrongValue->id.'/match', $payload)->assertUnprocessable();
        $this->put('/banking/'.$other->id.'/statement/'.$row->id.'/match', $payload)->assertNotFound();
        $this->put($path.$row->id.'/match', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->putJson($path.$duplicate->id.'/match', $payload)->assertUnprocessable();
        $this->assertDatabaseHas('bank_transactions', ['id' => $row->id, 'status' => 'matched', 'matched_type' => 'journal_line', 'matched_id' => $line->id]);
        $this->delete($path.$row->id.'/match', ['reason' => 'Checked the reference against the other row.', 'period_end' => $date])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('bank_transactions', ['id' => $row->id, 'status' => 'unmatched', 'matched_id' => null]);
        foreach (['bank.statement.matched', 'bank.statement.unmatched'] as $event) {
            $this->assertDatabaseHas('audit_events', ['event' => $event, 'auditable_id' => $row->id, 'user_id' => $owner->id]);
        }
        $this->assertDatabaseCount('journal_entries', 2);
        $this->assertSame(10000, $line->fresh()->native_amount_minor);
    }

    private function bank(Company $company, string $code, string $currency): BankAccount
    {
        $account = Account::create(['company_id' => $company->id, 'code' => $code, 'name' => 'Bank ledger '.$code,
            'type' => 'asset', 'subtype' => 'bank', 'normal_balance' => 'debit', 'active' => true]);

        return BankAccount::create(['company_id' => $company->id, 'name' => $currency.' '.$code,
            'currency' => $currency, 'ledger_account_id' => $account->id]);
    }

    private function receipt(Company $company, BankAccount $bank, User $owner, string $date, string $rate = '1500', int $amount = 10000): void
    {
        app(PaymentService::class)->post($company->id, ['direction' => 'receipt', 'currency' => $bank->currency,
            'exchange_rate' => $rate, 'amount_minor' => $amount, 'cash_account_id' => $bank->ledger_account_id, 'payment_date' => $date], $owner->id);
    }

    private function assertBank(BankAccount $bank, string $date, int $native, int $functional): void
    {
        $position = app(NativeBankLedger::class)->position($bank, $date);
        $this->assertSame([$native, $functional], [$position['native'], $position['functional']]);
    }

    private function rate(Company $company, User $owner, string $rate, string $date, string $currency = 'USD'): CurrencyRate
    {
        return CurrencyRate::create(['company_id' => $company->id, 'currency' => $currency, 'base_currency' => 'NGN',
            'rate' => $rate, 'effective_date' => $date, 'description' => 'Synthetic closing quote', 'active' => true, 'created_by' => $owner->id]);
    }

    private function completeChecklist(AccountingPeriod $period, User $owner): void
    {
        foreach (array_keys(CloseService::ITEMS) as $key) {
            app(CloseService::class)->checklist($period, $key, true, $owner->id, 'Synthetic close review evidence');
        }
    }

    private function valuationRequest(string $revision): array
    {
        return ['revision' => $revision, 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function transferRequest(BankAccount $from, BankAccount $to, string $date, string $sent, string $received, string $reference): array
    {
        return ['date' => $date, 'from_bank' => $from->id, 'to_bank' => $to->id, 'sent' => $sent, 'received' => $received,
            'reference' => $reference, 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }
}
