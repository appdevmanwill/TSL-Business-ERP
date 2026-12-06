<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\BankAccount;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\CurrentTaxSettlement;
use App\Models\JournalEntry;
use App\Models\PaymentReview;
use App\Models\TaxCode;
use App\Models\TaxFilingPack;
use App\Models\User;
use App\Models\WithholdingEntry;
use App\Models\WithholdingRemittance;
use App\Models\WithholdingRemittanceReturn;
use App\Models\WithholdingRule;
use App\Services\CurrentTaxPostings;
use App\Services\CurrentTaxSettlements;
use App\Services\DocumentService;
use App\Services\FinancialStatementService;
use App\Services\Money;
use App\Services\NativeBankLedger;
use App\Services\PaymentService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\FinancialHistoryValidator;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\RoleManagementService;
use App\Services\StatutoryTaxService;
use App\Services\TaxFilingData;
use App\Services\WithholdingRemittanceReturns;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;
use ZipArchive;

final class WithholdingSettlementTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_reviewed_customer_credits_and_cash_settle_a_provision_then_reverse_as_linked_journals(): void
    {
        $this->travelTo(now()->setDate(2026, 2, 20)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $rule = $this->publish($company, 'receipt');
        $invoice = $this->document($company, $owner, 'invoice');
        $reviewer = $this->member($company, $owner, ['payments.view', 'payments.post', 'tax.view', 'tax.manage', 'journals.post']);
        $this->post('/payments', $this->settlement($company, $invoice, $rule, 'receipt', 'NGN', '102.50'))
            ->assertRedirect('/payments/review')->assertSessionHasNoErrors();
        $payment = PaymentReview::sole();
        $this->useAccount($company, $reviewer);
        $this->post('/payments/review/'.$payment->id.'/approve', $this->approval($payment))->assertRedirect()->assertSessionHasNoErrors();
        $credit = WithholdingEntry::sole();
        $paymentJournal = JournalEntry::where('source_type', 'payment')->with('lines')->sole();
        $originalPayment = $paymentJournal->toArray();

        $this->travelTo(now()->setDate(2026, 3, 20)->setTime(12, 0));
        $this->useAccount($company, $owner);
        [$posting, $chart, $return] = $this->currentProvision($company, $owner, $reviewer);
        $approval = ['decision' => 'approve', 'review_reference' => 'Synthetic independent tax review', 'confirmed' => true];
        $url = '/tax/current-tax/'.$posting->id.'/settlements';
        $source = ['kind' => 'credit', 'settled_on' => '2026-03-10', 'authority' => $credit->authority,
            'reference' => 'Authority confirmed credit 1', 'source_currency' => 'NGN', 'source_amount' => '2.00',
            'cit_amount' => '2.00', 'withholding_entry_id' => $credit->id, 'confirmed' => true];
        $this->postJson($url, ['authority' => 'Wrong authority'] + $source)->assertUnprocessable();
        $this->postJson($url, ['levy_amount' => '1.00', 'cit_amount' => '1.00'] + $source)->assertUnprocessable();
        $this->post($url, $source)->assertRedirect('/tax/calculations/'.$return->id)->assertSessionHasNoErrors();
        $this->postJson($url, $source)->assertUnprocessable();
        $settlement = CurrentTaxSettlement::sole();
        $this->post($url, ['reference' => 'Authority confirmed credit 2'] + $source)->assertRedirect()->assertSessionHasNoErrors();
        $competing = CurrentTaxSettlement::whereKeyNot($settlement->id)->sole();
        $this->assertDatabaseCount('journal_entries', 3);
        $this->postJson('/tax/current-tax-settlements/'.$settlement->id.'/review', $approval)->assertUnprocessable();
        $this->useAccount($company, $reviewer);
        $this->get('/tax/calculations/'.$return->id)->assertOk()->assertInertia(fn ($page) => $page->has('taxSettlements.history.data', 2)
            ->where('taxSettlements.history.data.1.booked_source_base_minor', 200)->where('taxSettlements.history.data.1.can_review', true));
        $this->post('/tax/current-tax-settlements/'.$settlement->id.'/review', $approval)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson('/tax/current-tax-settlements/'.$competing->id.'/review', $approval)->assertUnprocessable();
        $this->post('/tax/current-tax-settlements/'.$competing->id.'/review', ['decision' => 'decline'] + $approval)
            ->assertRedirect()->assertSessionHasNoErrors();
        $creditJournal = $settlement->fresh()->journal;
        $this->assertLine($creditJournal, $chart['cit_account_id'], 200, 0);
        $this->assertLine($creditJournal, $credit->account_id, 0, 200);
        $this->assertSame(['minor' => 300, 'base_minor' => 300], app(CurrentTaxSettlements::class)->creditBalance($credit));
        $this->getJson('/tax/monthly/download?month=2026-02&as_of=2026-03-20')->assertOk()
            ->assertJsonPath('withholding.deductions.0.applied_minor', 200)->assertJsonPath('withholding.deductions.0.open_minor', 300)
            ->assertJsonPath('withholding.reconciliation.0.recorded_minor', 500);
        $this->getJson('/tax/monthly/download?month=2026-03&as_of=2026-03-20')->assertOk()
            ->assertJsonPath('withholding.reconciliation.0.recorded_minor', 300)->assertJsonPath('withholding.reconciliation.0.difference_minor', 0);

        $this->useAccount($company, $owner);
        $correction = ['posting_on' => '2026-03-15', 'reference' => 'Synthetic provision correction', 'confirmed' => true];
        $this->postJson('/tax/current-tax/'.$posting->id.'/correct', $correction)->assertUnprocessable();
        $cash = ['kind' => 'cash', 'settled_on' => '2026-03-11', 'authority' => $credit->authority,
            'reference' => 'Authority bank payment 1', 'source_currency' => 'NGN', 'source_amount' => '140.00',
            'cit_amount' => '100.00', 'levy_amount' => '40.00', 'cash_account_id' => $this->account($company, '1000')->id,
            'exchange_rate' => '1', 'confirmed' => true];
        $this->post($url, $cash)->assertRedirect()->assertSessionHasNoErrors();
        $cashAction = CurrentTaxSettlement::where('kind', 'cash')->sole();
        $this->useAccount($company, $reviewer);
        $this->post('/tax/current-tax-settlements/'.$cashAction->id.'/review', $approval)->assertRedirect()->assertSessionHasNoErrors();
        $cashJournal = $cashAction->fresh()->journal;
        $this->assertLine($cashJournal, $chart['cit_account_id'], 10000, 0);
        $this->assertLine($cashJournal, $chart['levy_account_id'], 4000, 0);
        $this->assertLine($cashJournal, $cash['cash_account_id'], 0, 14000);
        $this->assertSame(['minor' => 19800, 'base_minor' => 19800], app(CurrentTaxSettlements::class)->balance($posting)['cit']);
        $this->assertSame(-14000, app(FinancialStatementService::class)->cashFlow($company->id, '2026-03-01', '2026-03-20')['operating']);

        $this->useAccount($company, $owner);
        $filing = ['kind' => 'withholding', 'month' => '2026-02', 'as_of' => '2026-03-10', 'authority' => $credit->authority,
            'reference' => 'Synthetic reconciled withholding evidence', 'confirmed' => true];
        $this->postJson('/tax/filing', ['authority' => 'Unknown authority'] + $filing)->assertUnprocessable();
        $this->post('/tax/filing', $filing)->assertRedirect()->assertSessionHasNoErrors();
        $whtPack = TaxFilingPack::where('kind', 'withholding')->sole();
        $this->assertSame(['5.00', '5.00', '0.00', '2.00', '3.00'], array_slice($whtPack->snapshot['sheets'][0]['rows'][0], 3));
        $this->assertSame([$credit->id, 'receipt', $credit->authority], array_slice($whtPack->snapshot['sheets'][1]['rows'][0], 0, 3));
        $this->assertSame('2.00', $whtPack->snapshot['sheets'][1]['rows'][0][15]);
        $this->post('/tax/filing', ['kind' => 'company_tax', 'tax_return_id' => $return->id] + $filing)->assertRedirect()->assertSessionHasNoErrors();
        $citPack = TaxFilingPack::where('kind', 'company_tax')->sole();
        $this->assertSame(['cit', '300.00', '300.00', '2.00', '298.00', '298.00'], $citPack->snapshot['sheets'][3]['rows'][0]);
        $this->assertCount(1, $citPack->snapshot['sheets'][4]['rows']);
        $this->assertSame($credit->id, $citPack->snapshot['sheets'][4]['rows'][0][7]);
        $this->useAccount($company, $reviewer);
        foreach ([$whtPack, $citPack] as $workbook) {
            $this->post('/tax/filing/'.$workbook->id.'/review', $approval)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('approved', $workbook->fresh()->status);
        }

        foreach ([$settlement, $cashAction] as $prior) {
            $this->useAccount($company, $owner);
            $this->post('/tax/current-tax-settlements/'.$prior->id.'/correct', ['settled_on' => '2026-03-15',
                'reference' => 'Synthetic authority correction', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
            $reversal = CurrentTaxSettlement::where('corrects_id', $prior->id)->sole();
            $this->useAccount($company, $reviewer);
            $this->post('/tax/current-tax-settlements/'.$reversal->id.'/review', $approval)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($prior->fresh()->journal_entry_id, $reversal->fresh()->journal->reverses_entry_id);
        }
        $this->assertSame(['minor' => 30000, 'base_minor' => 30000], app(CurrentTaxSettlements::class)->balance($posting)['cit']);
        $this->assertSame(['minor' => 500, 'base_minor' => 500], app(CurrentTaxSettlements::class)->creditBalance($credit));
        $this->assertSame($originalPayment, $paymentJournal->fresh('lines')->toArray());
        $this->getJson('/tax/monthly/download?month=2026-03&as_of=2026-03-20')->assertOk()
            ->assertJsonPath('withholding.reconciliation.0.recorded_minor', 500)->assertJsonPath('withholding.reconciliation.0.difference_minor', 0);
        Storage::fake('local');
        $archive = app(PrivateArtifacts::class)->absolute(app(CompanyExport::class)->create($company, $owner, 'company'));
        $inspector = app(PackageInspector::class);
        $manifest = $inspector->inspect($archive)['manifest'];
        $this->assertSame(5, $manifest['counts']['current_tax_settlements']);
        $archived = collect(iterator_to_array($inspector->rows($archive, $manifest)))->where('entity', 'current_tax_settlements')
            ->pluck('record')->keyBy('ref')->get('current_tax_settlements:'.$settlement->id);
        $this->assertSame('withholding_entries:'.$credit->id, $archived['withholding_entry_id']);
        $this->assertSame('journal_entries:'.$creditJournal->id, $archived['journal_entry_id']);
        $this->assertArrayNotHasKey('review_reference', $archived);
        $this->assertArrayNotHasKey('review_basis', $archived);

        $this->useAccount($company, $owner);
        $nextInvoice = $this->document($company, $owner, 'invoice');
        $this->post('/payments', $this->settlement($company, $nextInvoice, $rule, 'receipt', 'NGN', '102.50'))
            ->assertRedirect('/payments/review')->assertSessionHasNoErrors();
        $nextReview = PaymentReview::where('status', 'pending')->sole();
        $this->useAccount($company, $reviewer);
        $this->post('/payments/review/'.$nextReview->id.'/approve', $this->approval($nextReview))->assertRedirect()->assertSessionHasNoErrors();
        $nextCredit = WithholdingEntry::whereKeyNot($credit->id)->sole();
        $this->useAccount($company, $owner);
        $this->post($url, ['settled_on' => '2026-03-20', 'withholding_entry_id' => $nextCredit->id] + $source)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($url, ['settled_on' => '2026-03-20'] + $source)->assertUnprocessable();
    }

    public function test_foreign_cash_settlement_and_correction_reconcile_native_bank_and_cash_flow(): void
    {
        $this->travelTo(now()->setDate(2026, 3, 20)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->member($company, $owner, ['tax.view', 'tax.manage', 'journals.post']);
        [$posting, $chart] = $this->currentProvision($company, $owner, $reviewer);
        $ledger = Account::create(['company_id' => $company->id, 'code' => 'QA-USD', 'name' => 'Synthetic dollar bank',
            'type' => 'asset', 'subtype' => 'bank', 'normal_balance' => 'debit', 'active' => true]);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Synthetic USD profile',
            'currency' => 'USD', 'ledger_account_id' => $ledger->id]);
        app(PaymentService::class)->post($company->id, ['direction' => 'receipt', 'currency' => 'USD', 'exchange_rate' => '1500',
            'amount_minor' => 10000, 'cash_account_id' => $ledger->id, 'payment_date' => '2026-03-03'], $owner->id);
        $settlements = app(CurrentTaxSettlements::class);
        $banks = app(NativeBankLedger::class);
        $basis = $banks->position($bank, '2026-03-09');
        $action = $settlements->prepare($company, $owner, $posting, ['kind' => 'cash', 'settled_on' => '2026-03-10',
            'authority' => 'Synthetic tax authority', 'reference' => 'Synthetic USD authority payment', 'source_currency' => 'USD',
            'source_amount' => '0.20', 'cit_amount' => '250.00', 'cash_account_id' => $ledger->id, 'exchange_rate' => '1600']);
        $approval = ['decision' => 'approve', 'review_reference' => 'Synthetic independent foreign payment review'];
        $settlements->review($company, $reviewer, $action, $approval);
        $journal = $action->fresh()->journal;
        $this->assertSame(2000, $journal->metadata['cash_fx_minor']);
        $this->assertLine($journal, $chart['cit_account_id'], 25000, 0);
        $this->assertLine($journal, $ledger->id, 0, 30000);
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $journal->id, 'account_id' => $ledger->id,
            'native_currency' => 'USD', 'native_amount_minor' => -20]);
        $position = $banks->position($bank, '2026-03-10');
        $this->assertSame([9980, 14970000], [$position['native'], $position['functional']]);
        $cashFlow = app(FinancialStatementService::class)->cashFlow($company->id, '2026-03-10', '2026-03-10');
        $this->assertSame([-32000, 2000, true], [$cashFlow['operating'], $cashFlow['exchange_effect_minor'], $cashFlow['reconciled']]);
        $correction = $settlements->correct($company, $owner, $action, [
            'settled_on' => '2026-03-11', 'reference' => 'Synthetic foreign authority return',
        ]);
        $settlements->review($company, $reviewer, $correction, $approval);
        $this->assertSame($journal->id, $correction->fresh()->journal->reverses_entry_id);
        $restored = $banks->position($bank, '2026-03-11');
        $this->assertSame([$basis['native'], $basis['functional']], [$restored['native'], $restored['functional']]);
        $cashFlow = app(FinancialStatementService::class)->cashFlow($company->id, '2026-03-10', '2026-03-11');
        $this->assertSame([0, 0, true], [$cashFlow['operating'], $cashFlow['exchange_effect_minor'], $cashFlow['reconciled']]);
        Storage::fake('local');
        $archive = app(PrivateArtifacts::class)->absolute(app(CompanyExport::class)->create($company, $owner, 'company'));
        $this->assertSame(2, app(PackageInspector::class)->inspect($archive)['manifest']['counts']['current_tax_settlements']);
    }

    private function currentProvision(Company $company, User $owner, User $reviewer): array
    {
        $chart = [];
        foreach (CurrentTaxPostings::ACCOUNTS as $kind => $subtype) {
            $chart[$kind.'_account_id'] = Account::create(['company_id' => $company->id, 'code' => 'QA-'.$kind,
                'name' => 'Synthetic current tax '.$kind, 'type' => $kind === 'expense' ? 'expense' : 'liability',
                'subtype' => $subtype, 'normal_balance' => $kind === 'expense' ? 'debit' : 'credit', 'active' => true])->id;
        }
        $return = app(StatutoryTaxService::class)->save($company, $owner, [
            'policy_version' => 'NG-CIT-2026-10-22-v1', 'period_start' => '2026-01-01', 'period_end' => '2026-02-28',
            'scope' => 'ordinary_resident_single_trade', 'turnover' => '200000000', 'fixed_assets' => '1000000', 'profit_mode' => 'reviewed_ngn',
            'reviewed_profit' => '1000.00', 'reviewed_depreciation' => '0', 'conversion_reason' => 'Synthetic workpaper',
            'loss_brought_forward' => '0', 'allowance_brought_forward' => '0', 'franked_income' => '0', 'unrealised_net_gain' => '0',
            'adjustments' => [], 'assets' => [], 'confirmed' => true, 'loss_scope_confirmed' => true, 'calculation_uuid' => (string) Str::uuid(),
        ]);
        $service = app(CurrentTaxPostings::class);
        $posting = $service->prepare($company, $owner, $return, $chart + [
            'posting_on' => '2026-02-28', 'reference' => 'Synthetic provision workpaper',
        ]);
        $service->review($company, $reviewer, $posting, ['decision' => 'approve', 'review_reference' => 'Synthetic independent provision review']);

        return [$posting->fresh(), $chart, $return];
    }

    public function test_supplier_withholding_requires_review_and_remits_the_control_balance_once(): void
    {
        [$company, $owner] = $this->companyFixture();
        $bill = $this->document($company, $owner, 'bill');
        $date = $company->localNow()->toDateString();
        $rule = $this->publish($company, 'payment');
        $input = $this->settlement($company, $bill, $rule, 'payment', 'NGN', '102.50');
        $preparer = $this->member($company, $owner, ['payments.view', 'payments.prepare']);
        $reviewer = $this->member($company, $owner, ['payments.view', 'payments.post']);

        $this->useAccount($company, $preparer);
        $this->post('/payments', $input)->assertRedirect('/payments/review')->assertSessionHasNoErrors();
        $review = PaymentReview::sole();
        $this->assertSame(10750, $bill->fresh()->balance_minor);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('withholding_entries', 0);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->postJson('/payments/review/'.$review->id.'/approve', $this->approval($review))->assertForbidden();

        $this->useAccount($company, $reviewer);
        $this->get('/payments/review')->assertInertia(fn ($page) => $page
            ->where('reviews.data.0.snapshot.allocations.0.withholding.amount_minor', 500)
            ->where('reviews.data.0.snapshot.allocations.0.withholding.basis_minor', 10000)
            ->where('reviews.data.0.snapshot.allocations.0.withholding.evidence_reference', 'Synthetic deduction reference')
            ->where('reviews.data.0.snapshot.intent.amount_minor', 10250));
        $approval = $this->approval($review);
        $this->post('/payments/review/'.$review->id.'/approve', $approval)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/payments/review/'.$review->id.'/approve', $approval)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');

        $source = $bill->fresh();
        $this->assertSame(['paid', 0, 750, 10750], [$source->status, $source->balance_minor, $source->tax_minor, $source->total_minor]);
        $deduction = WithholdingEntry::sole();
        $paymentJournal = JournalEntry::where('source_type', 'payment')->sole();
        $this->assertSame([$rule->id, 'payment', 'NGN', 10000, 500, 500, null], [
            $deduction->withholding_rule_id, $deduction->direction, $deduction->currency,
            $deduction->basis_minor, $deduction->amount_minor, $deduction->base_amount_minor, $deduction->withholding_remittance_id,
        ]);
        $this->assertSame([10750, 10250, 500], array_values($deduction->allocation->only([
            'document_amount_minor', 'payment_amount_minor', 'withholding_minor',
        ])));
        $this->assertLine($paymentJournal, $this->account($company, '2000')->id, 10750, 0);
        $this->assertLine($paymentJournal, $this->account($company, '1000')->id, 0, 10250);
        $this->assertLine($paymentJournal, $rule->account_id, 0, 500);

        $remit = ['deductions' => [$deduction->id], 'date' => $date, 'cash_account_id' => $this->account($company, '1000')->id,
            'evidence_reference' => 'Synthetic authority receipt', 'amount' => '5.00', 'exchange_rate' => '1',
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
        $this->postJson('/tax/withholding/remittances', $remit)->assertForbidden();
        $this->useAccount($company, $owner);
        $this->get('/tax/withholding')->assertInertia(fn ($page) => $page->where('deductions.data.0.id', $deduction->id));
        $this->postJson('/tax/withholding/remittances', array_replace($remit, ['amount' => '4.99']))->assertUnprocessable();
        $this->post('/tax/withholding/remittances', $remit)->assertRedirect('/tax/withholding?status=remitted')->assertSessionHasNoErrors();
        $this->post('/tax/withholding/remittances', $remit)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        $this->postJson('/tax/withholding/remittances', array_replace($remit, ['idempotency_key' => (string) Str::uuid()]))->assertUnprocessable();
        $remittance = WithholdingRemittance::sole();
        $this->assertSame($remittance->id, $deduction->fresh()->withholding_remittance_id);
        $journal = JournalEntry::where('source_type', 'withholding_remittance')->sole();
        $this->assertLine($journal, $rule->account_id, 500, 0);
        $this->assertLine($journal, $this->account($company, '1000')->id, 0, 500);
        $this->assertDatabaseHas('audit_events', ['company_id' => $company->id, 'event' => 'tax.withholding.remitted', 'user_id' => $owner->id]);
        $this->assertDatabaseCount('journal_entries', 3);

        Storage::fake('local');
        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $path = app(PrivateArtifacts::class)->absolute($artifact);
        $manifest = app(PackageInspector::class)->inspect($path)['manifest'];
        app(FinancialHistoryValidator::class)->check($path, $manifest);
        $records = collect(iterator_to_array(app(PackageInspector::class)->rows($path, $manifest)));
        $this->assertSame(500, $records->firstWhere('entity', 'payment_allocations')['record']['withholding_minor']);
        $this->assertSame('Synthetic deduction reference', $records->firstWhere('entity', 'withholding_entries')['record']['evidence_reference']);
        $this->assertSame('withholding_remittances:'.$remittance->id, $records->firstWhere('entity', 'withholding_entries')['record']['withholding_remittance_id']);
    }

    public function test_monthly_schedule_separates_deduction_cohort_from_later_remittance_cash(): void
    {
        $this->travelTo(now()->setDate(2026, 2, 20)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $bill = $this->document($company, $owner, 'bill');
        $rule = $this->publish($company, 'payment');
        $reviewer = $this->member($company, $owner, ['payments.view', 'payments.post']);
        $this->post('/payments', $this->settlement($company, $bill, $rule, 'payment', 'NGN', '102.50'))
            ->assertRedirect('/payments/review')->assertSessionHasNoErrors();
        $review = PaymentReview::sole();
        $this->useAccount($company, $reviewer);
        $this->post('/payments/review/'.$review->id.'/approve', $this->approval($review))->assertRedirect()->assertSessionHasNoErrors();
        $deduction = WithholdingEntry::sole();
        $this->travelTo(now()->setDate(2026, 3, 15)->setTime(12, 0));
        $this->useAccount($company, $owner);
        $this->post('/tax/withholding/remittances', ['deductions' => [$deduction->id], 'date' => '2026-03-12',
            'cash_account_id' => $this->account($company, '1000')->id, 'evidence_reference' => 'Synthetic later remittance',
            'amount' => '5.00', 'exchange_rate' => '1', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->getJson('/tax/monthly/download?month=2026-02&as_of=2026-03-11')->assertOk()
            ->assertJsonPath('withholding.deductions.0.authority', $rule->authority)->assertJsonPath('withholding.deductions.0.open_minor', 500);
        $this->getJson('/tax/monthly/download?month=2026-02&as_of=2026-03-12')->assertOk()
            ->assertJsonPath('withholding.deductions.0.remitted_minor', 500)->assertJsonPath('withholding.deductions.0.open_minor', 0)
            ->assertJsonCount(0, 'withholding.cash_remittances')->assertJsonPath('withholding.reconciliation.0.recorded_minor', 500)
            ->assertJsonPath('withholding.reconciliation.0.ledger_minor', 500)->assertJsonPath('withholding.reconciliation.0.difference_minor', 0);
        $this->getJson('/tax/monthly/download?month=2026-03&as_of=2026-03-15')->assertOk()
            ->assertJsonCount(0, 'withholding.deductions')->assertJsonPath('withholding.cash_remittances.0.amount_minor', 500)
            ->assertJsonPath('withholding.reconciliation.0.ledger_minor', 0);
        $this->get('/tax/withholding?status=all&month=2026-02')->assertInertia(fn ($page) => $page
            ->where('month', '2026-02')->where('deductions.data.0.id', $deduction->id));
        $this->get('/tax/withholding?status=all&month=2026-03')->assertInertia(fn ($page) => $page->has('deductions.data', 0));
    }

    public function test_independent_remittance_return_reopens_deductions_and_preserves_as_of_reporting_and_receipts(): void
    {
        $this->travelTo(now()->setDate(2026, 2, 20)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $bill = $this->document($company, $owner, 'bill');
        $rule = $this->publish($company, 'payment');
        $reviewer = $this->member($company, $owner, ['payments.view', 'payments.post', 'tax.view', 'tax.manage', 'journals.post']);
        $this->approveSupplierDeduction($company, $owner, $reviewer, $this->settlement($company, $bill, $rule, 'payment', 'NGN', '102.50'));
        $deduction = WithholdingEntry::sole();
        $cash = $this->account($company, '1000');
        $receiving = Account::create(['company_id' => $company->id, 'code' => '1017', 'name' => 'Synthetic receiving bank',
            'type' => 'asset', 'subtype' => 'bank', 'normal_balance' => 'debit', 'active' => true]);
        $this->post('/tax/withholding/remittances', $this->remittancePayload($deduction, $cash, '2026-02-20', 'QA-ORIGINAL-NGN'))
            ->assertRedirect()->assertSessionHasNoErrors();
        $remittance = WithholdingRemittance::sole();
        $original = $remittance->journal()->sole();
        $originalSnapshot = $original->fresh('lines')->toArray();
        $deductionSnapshot = $deduction->fresh()->getAttributes();
        $this->travelTo(now()->setDate(2026, 3, 20)->setTime(12, 0));
        $archiveScope = ['kind' => 'withholding', 'period_start' => '2026-02-01', 'as_of' => '2026-03-09', 'authority' => $rule->authority];
        $workbook = app(TaxFilingData::class)->build($company, $archiveScope);

        $path = '/tax/withholding/remittances/'.$remittance->id.'/returns';
        $payload = $this->returnPayload($receiving, '2026-03-10');
        $this->postJson($path, ['cash_amount' => '4.99'] + $payload)->assertUnprocessable();
        $this->post($path, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($path, $payload)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        $record = WithholdingRemittanceReturn::sole();
        $decision = '/tax/withholding/remittance-returns/'.$record->id.'/review';
        $this->postJson($decision, $this->confirmReturn())->assertForbidden();
        $this->assertDatabaseCount('journal_entries', 3);
        $this->useAccount($company, $reviewer);
        $this->get('/tax/withholding?status=remitted')->assertInertia(fn ($page) => $page
            ->where('remittances.data.0.return.canReview', true)->where('deductions.data.0.remittance.evidence_reference', 'QA-ORIGINAL-NGN'));
        $period = AccountingPeriod::where('company_id', $company->id)->whereDate('starts_on', '2026-03-01')->sole();
        $period->update(['status' => 'locked']);
        $this->postJson($decision, $this->confirmReturn())->assertUnprocessable();
        $period->update(['status' => 'open']);
        $this->post($decision, $this->confirmReturn())->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($decision, $this->confirmReturn())->assertUnprocessable();
        $journal = JournalEntry::where('source_type', WithholdingRemittanceReturns::SOURCE)->sole();
        $this->assertSame($original->id, $journal->reverses_entry_id);
        $this->assertLine($journal, $receiving->id, 500, 0);
        $this->assertLine($journal, $rule->account_id, 0, 500);
        $this->assertSame($originalSnapshot, $original->fresh('lines')->toArray());
        $this->assertSame($deductionSnapshot, $deduction->fresh()->getAttributes());
        $this->assertSame('paid', $bill->fresh()->status);
        $this->assertSame($workbook, app(TaxFilingData::class)->build($company, $archiveScope));

        $this->get('/tax/withholding')->assertInertia(fn ($page) => $page->where('deductions.data.0.id', $deduction->id)
            ->where('deductions.data.0.remittance', null)->where('remittances.data.0.return.status', 'approved'));
        $this->getJson('/tax/monthly/download?month=2026-02&as_of=2026-03-09')
            ->assertJsonPath('withholding.deductions.0.remitted_minor', 500)->assertJsonPath('withholding.reconciliation.0.recorded_minor', 0);
        $this->getJson('/tax/monthly/download?month=2026-02&as_of=2026-03-10')
            ->assertJsonPath('withholding.deductions.0.open_minor', 500)->assertJsonPath('withholding.reconciliation.0.difference_minor', 0);
        $this->getJson('/tax/monthly/download?month=2026-03&as_of=2026-03-10')
            ->assertJsonPath('withholding.cash_returns.0.amount_minor', 500)->assertJsonPath('withholding.reconciliation.0.recorded_minor', 500)
            ->assertJsonPath('withholding.reconciliation.0.difference_minor', 0);
        $march = app(TaxFilingData::class)->build($company, ['period_start' => '2026-03-01', 'as_of' => '2026-03-20'] + $archiveScope);
        $this->assertSame('QA-BANK-RETURN', collect($march['sheets'])->firstWhere('name', 'Cash returned in month')['rows'][0][4]);
        $this->postJson('/tax/withholding/remittances', $this->remittancePayload($deduction, $cash, '2026-03-09', 'QA-TOO-EARLY'))
            ->assertUnprocessable();
        $this->post('/tax/withholding/remittances', $this->remittancePayload($deduction, $cash, '2026-03-15', 'QA-REPLACEMENT-NGN'))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($deductionSnapshot, $deduction->fresh()->getAttributes());
        $this->getJson('/tax/monthly/download?month=2026-03&as_of=2026-03-20')
            ->assertJsonPath('withholding.cash_returns.0.amount_minor', 500)->assertJsonPath('withholding.cash_remittances.0.amount_minor', 500)
            ->assertJsonPath('withholding.reconciliation.0.recorded_minor', 0)->assertJsonPath('withholding.reconciliation.0.difference_minor', 0);
        $this->get('/tax/withholding?status=remitted')->assertInertia(fn ($page) => $page
            ->where('deductions.data.0.remittance.evidence_reference', 'QA-REPLACEMENT-NGN'));
        $replacement = WithholdingRemittance::latest('id')->firstOrFail();
        $this->postJson('/tax/withholding/remittances/'.$replacement->id.'/returns', $this->returnPayload($receiving, '2026-03-20'))
            ->assertUnprocessable()->assertJsonPath('message', 'This cash return reference is already recorded.');

        Storage::fake('local');
        $path = app(PrivateArtifacts::class)->absolute(app(CompanyExport::class)->create($company, $owner, 'company'));
        $manifest = app(PackageInspector::class)->inspect($path)['manifest'];
        $this->assertSame(2, $manifest['counts']['withholding_remittance_items']);
        $this->assertSame(1, $manifest['counts']['withholding_remittance_returns']);
    }

    public static function cashReturnSplits(): array
    {
        return ['one full return' => [[500]], 'two partial returns' => [[175, 325]]];
    }

    #[DataProvider('cashReturnSplits')]
    public function test_foreign_return_reverses_the_original_cash_carrying_value_and_exchange_effect(array $splits): void
    {
        $this->travelTo(now()->setDate(2026, 3, 20)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $cash = Account::create(['company_id' => $company->id, 'code' => '1017', 'name' => 'Synthetic USD remittance bank',
            'type' => 'asset', 'subtype' => 'bank', 'normal_balance' => 'debit', 'active' => true]);
        $bank = BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => $cash->id, 'name' => 'Synthetic USD account', 'currency' => 'USD']);
        app(PaymentService::class)->post($company->id, ['direction' => 'receipt', 'payment_date' => '2026-03-20',
            'currency' => 'USD', 'exchange_rate' => '1500', 'amount_minor' => 40000, 'cash_account_id' => $cash->id], $owner->id);
        $bill = $this->document($company, $owner, 'bill', 'USD');
        $rule = $this->publish($company, 'payment');
        $reviewer = $this->member($company, $owner, ['payments.view', 'payments.post', 'tax.view', 'tax.manage', 'journals.post']);
        $this->approveSupplierDeduction($company, $owner, $reviewer, ['exchange_rate' => '1500', 'cash_account_id' => $cash->id]
            + $this->settlement($company, $bill, $rule, 'payment', 'USD', '102.50'));
        $deduction = WithholdingEntry::sole();
        $before = app(NativeBankLedger::class)->position($bank, '2026-03-20');
        $this->travelTo(now()->setDate(2026, 3, 25)->setTime(12, 0));
        $this->post('/tax/withholding/remittances', ['exchange_rate' => '1600']
            + $this->remittancePayload($deduction, $cash, '2026-03-21', 'QA-ORIGINAL-USD'))->assertRedirect()->assertSessionHasNoErrors();
        $remittance = WithholdingRemittance::sole();
        $item = DB::table('withholding_remittance_items')->where('remittance_id', $remittance->id)->sole();
        foreach ($splits as $minor) {
            $this->useAccount($company, $owner);
            $specific = $minor === 500 ? [] : ['allocations' => [['item_id' => $item->id, 'amount' => Money::toDecimal($minor)]]];
            $this->post('/tax/withholding/remittances/'.$remittance->id.'/returns', ['cash_amount' => Money::toDecimal($minor),
                'evidence_reference' => 'QA-USD-RETURN-'.$minor] + $specific + $this->returnPayload($cash, '2026-03-22'))
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->useAccount($company, $reviewer);
            $record = WithholdingRemittanceReturn::where('status', 'pending')->sole();
            $this->post('/tax/withholding/remittance-returns/'.$record->id.'/review', $this->confirmReturn())
                ->assertRedirect()->assertSessionHasNoErrors();
            $journal = $record->fresh()->journal;
            $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $journal->id, 'account_id' => $cash->id, 'debit_minor' => $minor * 1500,
                'native_currency' => 'USD', 'native_amount_minor' => $minor]);
            $this->assertLine($journal, $rule->account_id, 0, $minor * 1500);
        }
        $after = app(NativeBankLedger::class)->position($bank, '2026-03-22');
        $this->assertSame([$before['native'], $before['functional']], [$after['native'], $after['functional']]);
        $flow = app(FinancialStatementService::class)->cashFlow($company->id, '2026-03-21', '2026-03-22');
        $this->assertSame(0, $flow['net_cash_flows_minor']);
        $this->assertSame(0, $flow['exchange_effect_minor']);
        $this->assertTrue($flow['reconciled']);
    }

    public function test_partial_returns_reopen_only_the_allocated_amount_and_allow_multiple_receipts(): void
    {
        $this->travelTo(now()->setDate(2026, 2, 20)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $rule = $this->publish($company, 'payment');
        $reviewer = $this->member($company, $owner, ['payments.view', 'payments.post', 'tax.view', 'tax.manage', 'journals.post']);
        foreach (range(1, 2) as $number) {
            $bill = $this->document($company, $owner, 'bill');
            $this->approveSupplierDeduction($company, $owner, $reviewer, $this->settlement($company, $bill, $rule, 'payment', 'NGN', '102.50'));
            $this->assertSame('paid', $bill->fresh()->status);
        }
        [$first, $second] = WithholdingEntry::orderBy('id')->get()->all();
        $cash = $this->account($company, '1000');
        $this->post('/tax/withholding/remittances', ['deductions' => [$first->id, $second->id], 'amount' => '10.00']
            + $this->remittancePayload($first, $cash, '2026-02-20', 'QA-ORIGINAL-BATCH'))->assertRedirect()->assertSessionHasNoErrors();
        $original = WithholdingRemittance::sole();
        $oldJournal = $original->journal()->sole();
        $before = $oldJournal->fresh('lines')->toArray();
        $originalItems = DB::table('withholding_remittance_items')->where('remittance_id', $original->id)->pluck('id', 'deduction_id');
        $this->travelTo(now()->setDate(2026, 3, 20)->setTime(12, 0));

        $url = '/tax/withholding/remittances/'.$original->id.'/returns';
        $payload = ['allocations' => [['item_id' => $originalItems[$first->id], 'amount' => '2.00']], 'cash_amount' => '2.00']
            + $this->returnPayload($cash, '2026-03-10');
        $this->postJson($url, ['cash_amount' => '2.01'] + $payload)->assertUnprocessable();
        $this->postJson($url, ['allocations' => [['item_id' => 999999, 'amount' => '2.00']]] + $payload)->assertUnprocessable();
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $returned = WithholdingRemittanceReturn::sole();
        $this->useAccount($company, $reviewer);
        $this->get('/tax/withholding')->assertInertia(fn ($page) => $page->has('deductions.data', 0)
            ->where('remittances.data.0.return.items.0.amount_minor', 200)->where('remittances.data.0.return.canReview', true));
        $this->post('/tax/withholding/remittance-returns/'.$returned->id.'/review', $this->confirmReturn())
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertLine($returned->fresh()->journal, $rule->account_id, 0, 200);
        $this->get('/tax/withholding')->assertInertia(fn ($page) => $page->has('deductions.data', 1)
            ->where('deductions.data.0.id', $first->id)->where('deductions.data.0.outstanding_minor', 200));
        $this->getJson('/tax/monthly/download?month=2026-02&as_of=2026-03-09')->assertJsonPath('withholding.deductions.0.remitted_minor', 1000);
        $this->getJson('/tax/monthly/download?month=2026-02&as_of=2026-03-10')->assertJsonPath('withholding.deductions.0.remitted_minor', 800)
            ->assertJsonPath('withholding.deductions.0.open_minor', 200);
        $this->getJson('/tax/monthly/download?month=2026-03&as_of=2026-03-10')->assertJsonPath('withholding.cash_returns.0.amount_minor', 200)
            ->assertJsonPath('withholding.reconciliation.0.difference_minor', 0);
        $workbook = ['kind' => 'withholding', 'authority' => $rule->authority, 'period_start' => '2026-02-01'];
        $beforeReturn = app(TaxFilingData::class)->build($company, ['as_of' => '2026-03-09'] + $workbook);
        $afterReturn = app(TaxFilingData::class)->build($company, ['as_of' => '2026-03-10'] + $workbook);
        $this->assertSame('Credit used by evidence date', collect($beforeReturn['sheets'])->firstWhere('name', 'Withholding detail')['columns'][15]);
        $detail = collect($afterReturn['sheets'])->firstWhere('name', 'Withholding detail');
        $this->assertSame('Remitted by evidence date', $detail['columns'][16]);
        $this->assertSame('3.00', $detail['rows'][0][16]);
        $this->assertSame('5.00', $detail['rows'][1][16]);

        $this->useAccount($company, $owner);
        $replacement = ['amount' => '2.00'] + $this->remittancePayload($first, $cash, '2026-03-12', 'QA-REPLACEMENT-PART');
        $this->postJson('/tax/withholding/remittances', ['date' => '2026-03-09'] + $replacement)->assertUnprocessable();
        $this->post('/tax/withholding/remittances', $replacement)->assertRedirect()->assertSessionHasNoErrors();
        $secondPayload = ['allocations' => [['item_id' => $originalItems[$second->id], 'amount' => '1.25']], 'cash_amount' => '1.25',
            'evidence_reference' => 'QA-SECOND-RETURN'] + $this->returnPayload($cash, '2026-03-14');
        $this->postJson($url, ['allocations' => [['item_id' => $originalItems[$first->id], 'amount' => '3.01']]] + $secondPayload)->assertUnprocessable();
        $this->post($url, $secondPayload)->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $reviewer);
        $this->post('/tax/withholding/remittance-returns/'.WithholdingRemittanceReturn::latest('id')->firstOrFail()->id.'/review', $this->confirmReturn())
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/tax/withholding')->assertInertia(fn ($page) => $page->has('deductions.data', 1)
            ->where('deductions.data.0.id', $second->id)->where('deductions.data.0.outstanding_minor', 125));
        $this->assertSame($before, $oldJournal->fresh('lines')->toArray());
        $this->assertSame($original->id, $first->fresh()->withholding_remittance_id);

        Storage::fake('local');
        $path = app(PrivateArtifacts::class)->absolute(app(CompanyExport::class)->create($company, $owner, 'company'));
        $manifest = app(PackageInspector::class)->inspect($path)['manifest'];
        app(FinancialHistoryValidator::class)->check($path, $manifest);
        $this->assertSame(3, $manifest['counts']['withholding_remittance_items']);
        $this->assertSame(2, $manifest['counts']['withholding_remittance_return_items']);

        $modified = dirname($path).'/changed-return.zip';
        $this->assertTrue(copy($path, $modified));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($modified));
        $entry = 'records/withholding_remittance_return_items.jsonl';
        $lines = explode("\n", trim($zip->getFromName($entry)));
        $changed = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
        $changed['base_amount_minor']++;
        $lines[0] = json_encode($changed, JSON_THROW_ON_ERROR);
        $body = implode("\n", $lines)."\n";
        foreach ($manifest['files'] as &$file) {
            if ($file['path'] === $entry) {
                $file['bytes'] = strlen($body);
                $file['sha256'] = hash('sha256', $body);
            }
        }
        unset($file);
        $zip->addFromString($entry, $body);
        $zip->setCompressionName($entry, ZipArchive::CM_STORE);
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $zip->close();
        $verified = app(PackageInspector::class)->inspect($modified)['manifest'];
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Withholding remittances and returns do not reconcile');
        app(FinancialHistoryValidator::class)->check($modified, $verified);
    }

    private function approveSupplierDeduction(Company $company, User $owner, User $reviewer, array $payload): void
    {
        $this->post('/payments', $payload)->assertRedirect('/payments/review')->assertSessionHasNoErrors();
        $review = PaymentReview::where('company_id', $company->id)->where('status', 'pending')->sole();
        $this->useAccount($company, $reviewer);
        $this->post('/payments/review/'.$review->id.'/approve', $this->approval($review))->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
    }

    private function remittancePayload(WithholdingEntry $deduction, Account $cash, string $date, string $evidence): array
    {
        return ['deductions' => [$deduction->id], 'date' => $date, 'cash_account_id' => $cash->id, 'evidence_reference' => $evidence,
            'amount' => '5.00', 'exchange_rate' => '1', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function returnPayload(Account $cash, string $date): array
    {
        return ['returned_on' => $date, 'cash_account_id' => $cash->id, 'cash_amount' => '5.00', 'evidence_reference' => 'QA-BANK-RETURN',
            'reason' => 'Confirmed the rejected remittance was returned in full.', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function confirmReturn(): array
    {
        return ['decision' => 'approve', 'confirmed' => true];
    }

    public function test_customer_credit_in_document_currency_preserves_vat_and_records_only_actual_cash(): void
    {
        [$company, $owner] = $this->companyFixture();
        $rule = $this->publish($company, 'receipt');
        $invoice = $this->document($company, $owner, 'invoice', 'USD');
        $input = $this->settlement($company, $invoice, $rule, 'receipt', 'NGN', '164000.00');
        $this->postJson('/payments', $input)->assertUnprocessable()->assertJsonPath('message', 'Enter the documented conversion rate for the withholding currency.');
        $input['allocations'][0]['withholding']['exchange_rate'] = '1600';
        $this->post('/payments', $input)->assertRedirect('/payments/review')->assertSessionHasNoErrors();
        $review = PaymentReview::sole();
        $reviewer = $this->member($company, $owner, ['payments.view', 'payments.post']);
        $this->useAccount($company, $reviewer);
        $this->post('/payments/review/'.$review->id.'/approve', $this->approval($review))->assertRedirect()->assertSessionHasNoErrors();
        $credit = WithholdingEntry::sole();
        $this->assertSame(['USD', 500, 800000, 'receipt'], [$credit->currency, $credit->amount_minor, $credit->base_amount_minor, $credit->direction]);
        $this->assertSame(['paid', 750, 10750, 0], [$invoice->fresh()->status, $invoice->fresh()->tax_minor, $invoice->fresh()->total_minor, $invoice->fresh()->balance_minor]);
        $journal = JournalEntry::where('source_type', 'payment')->sole();
        $this->assertLine($journal, $this->account($company, '1000')->id, 16400000, 0);
        $this->assertLine($journal, $this->account($company, '1100')->id, 0, 16125000);
        $this->assertLine($journal, $rule->account_id, 800000, 0);
        $this->assertLine($journal, $this->account($company, '6900')->id, 0, 1075000);
        $date = $company->localNow()->toDateString();
        $flow = app(FinancialStatementService::class)->cashFlow($company->id, $date, $date);
        $this->assertSame(16400000, $flow['operating']);
        $this->assertTrue($flow['reconciled']);
        $this->useAccount($company, $owner);
        $this->get('/tax/withholding?status=credits')->assertInertia(fn ($page) => $page->where('deductions.data.0.id', $credit->id));
    }

    public function test_expired_rules_wrong_authority_scope_and_direct_posting_are_blocked(): void
    {
        [$company, $owner] = $this->companyFixture();
        $bill = $this->document($company, $owner, 'bill');
        $rule = $this->publish($company, 'payment');
        $input = $this->settlement($company, $bill, $rule, 'payment', 'NGN', '102.50');
        $excess = $input;
        $excess['allocations'][0]['withholding']['basis'] = '100.01';
        $this->postJson('/payments', $excess)->assertUnprocessable();
        $wrongNet = $input;
        $wrongNet['amount'] = $wrongNet['allocations'][0]['payment_amount'] = '102.00';
        $this->postJson('/payments', $wrongNet)->assertUnprocessable();
        $wrongCompany = $input;
        $wrongCompany['allocations'][0]['withholding']['rule_id'] = $rule->id + 100;
        $this->postJson('/payments', $wrongCompany)->assertUnprocessable();
        try {
            app(PaymentService::class)->post($company->id, [
                'direction' => 'payment', 'payment_date' => $input['payment_date'], 'currency' => 'NGN', 'amount_minor' => 10250,
                'exchange_rate' => '1', 'cash_account_id' => $input['cash_account_id'],
                'allocations' => [['document_id' => $bill->id, 'document_amount_minor' => 10750, 'payment_amount_minor' => 10250,
                    'withholding' => ['rule_id' => $rule->id, 'basis_minor' => 10000, 'evidence_reference' => 'Synthetic ledger evidence']]],
            ], $owner->id);
            $this->fail('Direct posting bypassed withholding review.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('independent review', $error->getMessage());
        }
        $this->post('/payments', $input)->assertRedirect('/payments/review')->assertSessionHasNoErrors();
        $review = PaymentReview::sole();
        $this->put('/tax/withholding/rules/'.$rule->id.'/end', [
            'effective_to' => $company->localNow()->subDay()->toDateString(), 'confirmed' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $reviewer = $this->member($company, $owner, ['payments.view', 'payments.post']);
        $this->useAccount($company, $reviewer);
        $this->postJson('/payments/review/'.$review->id.'/approve', $this->approval($review))->assertUnprocessable();
        $this->assertDatabaseCount('withholding_entries', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(10750, $bill->fresh()->balance_minor);
    }

    private function publish(Company $company, string $direction): WithholdingRule
    {
        $account = Account::create(['company_id' => $company->id, 'code' => $direction === 'payment' ? '2261' : '1161',
            'name' => 'Synthetic withholding', 'type' => $direction === 'payment' ? 'liability' : 'asset', 'subtype' => 'tax',
            'normal_balance' => $direction === 'payment' ? 'credit' : 'debit', 'active' => true]);
        $rule = ['direction' => $direction, 'code' => 'TEST-WHT', 'name' => 'Synthetic service rule',
            'authority' => 'Synthetic tax authority', 'account_id' => $account->id, 'rate_percent' => '5.00',
            'effective_from' => $company->localNow()->subMonth()->toDateString(), 'policy_reference' => 'Synthetic approval memo', 'confirmed' => true];
        $vat = $this->account($company, $direction === 'payment' ? '2100' : '1150');
        $this->postJson('/tax/withholding/rules', array_replace($rule, ['account_id' => $vat->id]))->assertUnprocessable();
        $this->post('/tax/withholding/rules', $rule)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson('/tax/withholding/rules', $rule)->assertUnprocessable();
        $this->postJson('/admin/settings/finance/tax-codes', [
            'code' => 'VAT-WHT-REJECT', 'name' => 'Synthetic incompatible VAT control', 'percent' => '7.5', 'usage' => 'both',
            'input_account_id' => $direction === 'receipt' ? $account->id : $this->account($company, '1150')->id,
            'output_account_id' => $direction === 'payment' ? $account->id : $this->account($company, '2100')->id,
            'active' => true, 'confirmed' => true,
        ])->assertUnprocessable()->assertJsonPath('message', 'Choose VAT accounts separate from the withholding controls.');

        return WithholdingRule::where('company_id', $company->id)->where('direction', $direction)->sole();
    }

    private function document(Company $company, User $owner, string $type, string $currency = 'NGN'): BusinessDocument
    {
        $service = app(DocumentService::class);
        $tax = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->sole();

        return $service->post($service->create($company->id, [
            'type' => $type, 'issue_date' => $company->localNow()->toDateString(), 'currency' => $currency,
            'exchange_rate' => $currency === 'NGN' ? '1' : '1500', 'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic service company'],
            'lines' => [['description' => 'Synthetic professional service', 'quantity' => '1', 'unit_price_minor' => 10000, 'tax_code_id' => $tax->id]],
        ], $owner->id), $owner->id);
    }

    private function settlement(Company $company, BusinessDocument $document, WithholdingRule $rule, string $direction, string $currency, string $cash): array
    {
        return ['direction' => $direction, 'payment_date' => $company->localNow()->toDateString(), 'currency' => $currency,
            'exchange_rate' => '1', 'amount' => $cash, 'cash_account_id' => $this->account($company, '1000')->id,
            'allocations' => [['document_id' => $document->id, 'document_amount' => '107.50', 'payment_amount' => $cash,
                'withholding' => ['rule_id' => $rule->id, 'basis' => '100.00', 'evidence_reference' => 'Synthetic deduction reference']]]];
    }

    private function approval(PaymentReview $review): array
    {
        return ['expected_revision' => $review->revision(), 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function assertLine(JournalEntry $entry, int $account, int $debit, int $credit): void
    {
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $entry->id, 'account_id' => $account,
            'debit_minor' => $debit, 'credit_minor' => $credit]);
    }

    private function member(Company $company, User $owner, array $permissions): User
    {
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic withholding permissions', 'slug' => 'wht_'.Str::lower(Str::random(10)),
            'permissions' => $permissions, 'confirmed' => true]);
        $actor = User::create(['name' => 'Synthetic payment user', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test',
            'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($actor->id, ['status' => 'active']);
        $roles->assign($company, $owner, $actor, [$role->id]);

        return $actor;
    }

    private function useAccount(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    private function account(Company $company, string $code): Account
    {
        return Account::where('company_id', $company->id)->where('code', $code)->sole();
    }
}
