<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\JournalEntry;
use App\Models\TaxCode;
use App\Services\BusinessAnalysisService;
use App\Services\DocumentLifecycleService;
use App\Services\DocumentService;
use App\Services\FinancialStatementService;
use App\Services\JournalService;
use App\Services\PaymentService;
use App\Services\QuickTransactionService;
use App\Services\TransactionCorrectionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class BusinessAnalysisTest extends TestCase
{
    use CreatesSyntheticCompany,RefreshDatabase;

    private function doc(int $company, int $actor, array $overrides = []): BusinessDocument
    {
        return app(DocumentService::class)->create($company, $overrides + ['type' => 'invoice', 'issue_date' => '2026-01-01', 'due_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1', 'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic buyer'], 'lines' => [['description' => 'Synthetic work', 'quantity' => '1', 'unit_price_minor' => 10000]]], $actor);
    }

    private function postDocument(BusinessDocument $doc, int $actor): BusinessDocument
    {
        return app(DocumentService::class)->post($doc, $actor);
    }

    public function test_inclusive_aging_bucket_boundaries_and_no_due_date_are_native_currency_only(): void
    {
        [$c,$a] = $this->companyFixture();
        foreach (['invoice', 'bill'] as $type) {
            foreach ([0, 1, 30, 31, 60, 61, 90, 91, 120, 121, 160] as $days) {
                $this->postDocument($this->doc($c->id, $a->id, [
                    'type' => $type, 'due_date' => CarbonImmutable::parse('2026-10-22')->subDays($days)->toDateString(),
                ]), $a->id);
            }
            $this->postDocument($this->doc($c->id, $a->id, ['type' => $type, 'due_date' => null, 'currency' => 'USD', 'exchange_rate' => '1500']), $a->id);
            $aging = app(BusinessAnalysisService::class)->aging($c->id, '2026-10-22', $type);
            $currencies = collect($aging['currencies'])->keyBy('currency');
            $this->assertSame(['current' => 10000, '1_30' => 20000, '31_60' => 20000, '61_90' => 20000,
                '91_120' => 20000, 'over_120' => 20000], $currencies['NGN']['buckets']);
            $this->assertSame(10000, $currencies['USD']['buckets']['current']);
            $this->assertSame(10000, $currencies['USD']['total_minor']);
            $buckets = collect($aging['rows'])->where('currency', 'NGN')->pluck('bucket', 'days_overdue');
            $this->assertSame('91_120', $buckets[120]);
            $this->assertSame('over_120', $buckets[121]);
            $this->assertSame(12, $aging['row_count']);
        }
    }

    public function test_as_of_aging_uses_dated_allocations_and_credits_even_when_invoice_is_paid_now(): void
    {
        [$c,$a] = $this->companyFixture();
        $doc = $this->postDocument($this->doc($c->id, $a->id), $a->id);
        $cash = Account::where('company_id', $c->id)->where('subtype', 'cash')->value('id');
        app(PaymentService::class)->post($c->id, ['direction' => 'receipt', 'payment_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1', 'amount_minor' => 10000, 'cash_account_id' => $cash, 'allocations' => [['document_id' => $doc->id, 'document_amount_minor' => 10000, 'payment_amount_minor' => 10000]]], $a->id);
        $s = app(BusinessAnalysisService::class);
        $this->assertSame(10000, $s->aging($c->id, '2026-10-21')['currencies'][0]['total_minor']);
        $this->assertSame([], $s->aging($c->id, '2026-10-22')['currencies']);
    }

    public function test_quotes_unposted_invoices_and_cancelled_records_are_excluded_from_ar_and_current_conversion_is_not_open_pipeline(): void
    {
        [$c,$a] = $this->companyFixture();
        $source = $this->doc($c->id, $a->id, ['type' => 'quote']);
        app(DocumentService::class)->post($source, $a->id);
        $this->assertSame(10000, app(BusinessAnalysisService::class)->pipeline($c->id, '2026-10-22')['totals']['NGN']);
        $invoice = app(DocumentService::class)->convertToInvoice($source, $a->id);
        $this->assertSame([], app(BusinessAnalysisService::class)->aging($c->id, '2026-10-22')['currencies']);
        $this->assertSame([], app(BusinessAnalysisService::class)->pipeline($c->id, '2026-10-22')['totals']);
        app(DocumentLifecycleService::class)->cancelUnposted($invoice, $a, 'Synthetic reconversion required');
        $this->assertSame(10000, app(BusinessAnalysisService::class)->pipeline($c->id, '2026-10-22')['totals']['NGN']);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_cash_operating_receipt_excludes_vat_and_does_not_double_recognise_accrual_revenue(): void
    {
        [$c,$a] = $this->companyFixture();
        $tax = TaxCode::where('company_id', $c->id)->value('id');
        $doc = $this->postDocument($this->doc($c->id, $a->id, ['lines' => [['description' => 'VAT service', 'quantity' => '1', 'unit_price_minor' => 10000, 'tax_code_id' => $tax]]]), $a->id);
        app(PaymentService::class)->post($c->id, ['direction' => 'receipt', 'payment_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1', 'amount_minor' => 4300, 'cash_account_id' => Account::where('company_id', $c->id)->where('subtype', 'cash')->value('id'), 'allocations' => [['document_id' => $doc->id, 'document_amount_minor' => 4300, 'payment_amount_minor' => 4300]]], $a->id);
        $r = app(BusinessAnalysisService::class)->supplementary($c, '2026-01-01', '2026-10-22');
        $this->assertSame(10000, $r['cash_comparison']['revenue_earned_minor']);
        $this->assertSame(4000, $r['cash_comparison']['operating_result']['income_minor']);
        $this->assertSame(4300, $r['cash_comparison']['payment_currencies'][0]['amount_minor']);
    }

    public function test_dated_quick_correction_preserves_original_cash_period_and_reverses_in_actual_correction_period(): void
    {
        [$c,$a] = $this->companyFixture();
        $ids = Account::where('company_id', $c->id)->pluck('id', 'code');
        $tx = app(QuickTransactionService::class)->post($c->id, ['type' => 'income', 'transaction_date' => '2026-10-10', 'currency' => 'NGN', 'exchange_rate' => '1', 'cash_account_id' => $ids['1000'], 'category_account_id' => $ids['4000'], 'subtotal_minor' => 10000, 'description' => 'Synthetic correction source'], $a->id);
        app(TransactionCorrectionService::class)->reverse($tx, $a, '2026-10-20', 'Synthetic exact reversal');
        $s = app(BusinessAnalysisService::class);
        $original = $s->supplementary($c, '2026-10-10', '2026-10-10')['cash_comparison'];
        $correction = $s->supplementary($c, '2026-10-20', '2026-10-20')['cash_comparison'];
        $this->assertSame('receipt', $original['payment_currencies'][0]['direction']);
        $this->assertSame('payment', $correction['payment_currencies'][0]['direction']);
        $this->assertSame(-10000, $correction['operating_result']['income_minor']);
        $this->assertSame(0, $s->supplementary($c, '2026-10-01', '2026-10-22')['cash_comparison']['revenue_earned_minor']);
    }

    public function test_equity_opening_contributions_drawings_and_period_profit_reconcile_to_balance_sheet(): void
    {
        [$c,$a] = $this->companyFixture();
        $ids = Account::where('company_id', $c->id)->pluck('id', 'code');
        $j = app(JournalService::class);
        $j->post($c->id, '2026-01-01', 'Synthetic capital', [['account_id' => $ids['1000'], 'debit_minor' => 50000, 'credit_minor' => 0], ['account_id' => $ids['3000'], 'debit_minor' => 0, 'credit_minor' => 50000]], 'manual_journal', null, $a->id);
        $j->post($c->id, '2026-10-01', 'Synthetic drawings', [['account_id' => $ids['3000'], 'debit_minor' => 2000, 'credit_minor' => 0], ['account_id' => $ids['1000'], 'debit_minor' => 0, 'credit_minor' => 2000]], 'manual_journal', null, $a->id);
        $this->postDocument($this->doc($c->id, $a->id, ['issue_date' => '2026-10-22']), $a->id);
        $r = app(BusinessAnalysisService::class)->supplementary($c, '2026-10-01', '2026-10-22');
        $this->assertSame(50000, $r['equity']['opening_minor']);
        $this->assertSame(-2000, $r['equity']['movement_minor']);
        $this->assertSame(58000, $r['equity']['closing_minor']);
        $this->assertTrue($r['equity']['reconciles']);
        $note = collect($r['notes'])->firstWhere('name', 'equity');
        $this->assertSame(58000, $note['total_minor']);
        $this->assertSame(10000, $note['unclosed_earnings_minor']);
        $this->get('/reports/accounts/'.$ids['4000'].'?from=2026-10-01&to=2026-10-22')->assertOk()->assertInertia(fn ($p) => $p->where('movement', 10000));
    }

    public function test_direct_staff_operating_and_ppe_notes_partition_the_posted_statement_without_double_counting(): void
    {
        [$c, $a] = $this->companyFixture();
        $ids = Account::where('company_id', $c->id)->pluck('id', 'code');
        $staff = Account::create(['company_id' => $c->id, 'code' => '6200', 'name' => 'Synthetic payroll', 'type' => 'expense', 'subtype' => 'payroll', 'normal_balance' => 'debit', 'active' => true]);
        app(JournalService::class)->post($c->id, '2026-10-22', 'Synthetic detailed costs', [['account_id' => $ids['5000'], 'debit_minor' => 1000, 'credit_minor' => 0], ['account_id' => $staff->id, 'debit_minor' => 2000, 'credit_minor' => 0], ['account_id' => $ids['6000'], 'debit_minor' => 3000, 'credit_minor' => 0], ['account_id' => $ids['1500'], 'debit_minor' => 5000, 'credit_minor' => 0], ['account_id' => $ids['1000'], 'debit_minor' => 0, 'credit_minor' => 11000]], 'manual_journal', null, $a->id);
        $r = app(BusinessAnalysisService::class)->supplementary($c, '2026-10-01', '2026-10-22');
        $notes = collect($r['notes'])->keyBy('name');
        $this->assertSame(1000, $notes['direct_costs']['total_minor']);
        $this->assertSame(2000, $notes['staff_costs']['total_minor']);
        $this->assertSame(3000, $notes['operating_costs']['total_minor']);
        $this->assertSame(5000, $notes['property_plant_equipment']['total_minor']);
        $this->assertSame(6000, app(FinancialStatementService::class)->incomeStatement($c->id, '2026-10-01', '2026-10-22')['expenses']);
    }

    public function test_aging_detail_pagination_retains_complete_scope_totals(): void
    {
        [$c,$a] = $this->companyFixture();
        for ($i = 0; $i < 51; $i++) {
            $this->postDocument($this->doc($c->id, $a->id), $a->id);
        }$s = app(BusinessAnalysisService::class);
        $first = $s->aging($c->id, '2026-10-22');
        $second = $s->aging($c->id, '2026-10-22', 'invoice', null, 2);
        $this->assertCount(50, $first['rows']);
        $this->assertCount(1, $second['rows']);
        $this->assertSame(510000, $second['currencies'][0]['total_minor']);
        $this->assertSame(2, $second['last_page']);
    }
}
