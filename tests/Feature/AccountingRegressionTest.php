<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\CloseService;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentService;
use App\Services\FinancialStatementService;
use App\Services\JournalService;
use App\Services\Money;
use App\Services\PaymentService;
use App\Services\PeriodLockService;
use App\Services\QuickTransactionService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AccountingRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 10, 20)->startOfDay());
    }

    private function fixture(): array
    {
        $owner = User::create(['name' => 'Synthetic Owner', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test', 'password' => 'synthetic-local-only', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Accounting Fixture', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);
        $account = fn (string $code) => Account::where('company_id', $company->id)->where('code', $code)->firstOrFail();

        return [$owner, $company, $account];
    }

    private function invoice(Company $company, int $amount = 10000, string $currency = 'NGN', string $rate = '1'): BusinessDocument
    {
        $service = app(DocumentService::class);

        return $service->post($service->create($company->id, [
            'type' => 'invoice', 'issue_date' => '2026-10-20', 'currency' => $currency, 'exchange_rate' => $rate,
            'lines' => [['description' => 'Synthetic service', 'quantity' => 1, 'unit_price_minor' => $amount]],
        ]));
    }

    public function test_decimal_amounts_reject_scientific_notation_and_do_not_silently_strip_text(): void
    {
        foreach (['1e3', 'garbage', '1,23', '(12.34)', 'NaN', 'INF'] as $input) {
            try {
                Money::fromDecimal($input);
                self::fail('Invalid input was accepted: '.$input);
            } catch (DomainException) {
                self::assertTrue(true);
            }
        }
        self::assertSame(123456, Money::fromDecimal('1,234.56'));
        self::assertSame(1, Money::fromDecimal('0.009'));
        self::assertSame(-1, Money::fromDecimal('-0.005'));
        self::assertSame(1111999816808600, Money::multiply(9007199254740000, '0.12345678'));
        self::assertSame('0', Money::toDecimal(0, 0));
    }

    public function test_missing_accounting_period_is_rejected(): void
    {
        [, $company] = $this->fixture();
        $this->expectException(DomainException::class);
        app(PeriodLockService::class)->assertOpen($company->id, '2025-01-01');
    }

    public function test_closed_fiscal_year_blocks_posting_even_when_month_is_open(): void
    {
        [, $company] = $this->fixture();
        FiscalYear::where('company_id', $company->id)->update(['status' => 'closed']);
        $this->expectException(DomainException::class);
        app(PeriodLockService::class)->assertOpen($company->id, '2026-10-20');
    }

    public function test_overlapping_accounting_periods_are_rejected(): void
    {
        [, $company] = $this->fixture();
        $period = AccountingPeriod::where('company_id', $company->id)->where('name', 'Oct 2026')->firstOrFail();
        $period->replicate()->save();
        $this->expectException(DomainException::class);
        app(PeriodLockService::class)->assertOpen($company->id, '2026-10-20');
    }

    public function test_quick_income_and_expense_vat_rounding_produces_exactly_balanced_fx_journals(): void
    {
        [, $company, $account] = $this->fixture();
        $tax = TaxCode::where('company_id', $company->id)->firstOrFail();
        foreach (['income' => '4000', 'expense' => '6000'] as $type => $code) {
            $transaction = app(QuickTransactionService::class)->post($company->id, [
                'type' => $type, 'transaction_date' => '2026-10-20', 'currency' => 'USD', 'exchange_rate' => '1.2',
                'subtotal_minor' => 7, 'cash_account_id' => $account('1000')->id, 'category_account_id' => $account($code)->id,
                'tax_code_id' => $tax->id, 'description' => 'Synthetic rounding fixture',
            ]);
            $entry = JournalEntry::where('source_type', 'quick_transaction')->where('source_id', $transaction->id)->firstOrFail();
            self::assertSame(10, (int) $entry->lines()->sum('debit_minor'));
            self::assertSame(10, (int) $entry->lines()->sum('credit_minor'));
        }
    }

    public function test_functional_currency_rate_cannot_create_artificial_fx(): void
    {
        [, $company, $account] = $this->fixture();
        $this->expectException(DomainException::class);
        app(PaymentService::class)->post($company->id, [
            'direction' => 'receipt', 'payment_date' => '2026-10-20', 'currency' => 'NGN', 'exchange_rate' => '2',
            'amount_minor' => 100, 'cash_account_id' => $account('1000')->id,
        ]);
    }

    public function test_same_currency_allocation_cannot_disguise_writeoff_as_fx(): void
    {
        [, $company, $account] = $this->fixture();
        $invoice = $this->invoice($company);
        try {
            app(PaymentService::class)->post($company->id, [
                'direction' => 'receipt', 'payment_date' => '2026-10-20', 'currency' => 'NGN', 'exchange_rate' => '1',
                'amount_minor' => 1, 'cash_account_id' => $account('1000')->id,
                'allocations' => [['document_id' => $invoice->id, 'document_amount_minor' => 10000, 'payment_amount_minor' => 1]],
            ]);
            self::fail('A disguised writeoff was accepted.');
        } catch (DomainException) {
            self::assertSame(10000, (int) $invoice->fresh()->balance_minor);
            self::assertSame(0, Payment::count());
        }
    }

    public function test_partial_payments_exhaust_original_carrying_value_without_minor_unit_residual(): void
    {
        [, $company, $account] = $this->fixture();
        $invoice = $this->invoice($company, 3, 'USD', '0.5');
        $allocatedBase = 0;
        for ($i = 0; $i < 3; $i++) {
            $payment = app(PaymentService::class)->post($company->id, [
                'direction' => 'receipt', 'payment_date' => '2026-10-20', 'currency' => 'USD', 'exchange_rate' => '1',
                'amount_minor' => 1, 'cash_account_id' => $account('1000')->id,
                'allocations' => [['document_id' => $invoice->id, 'document_amount_minor' => 1, 'payment_amount_minor' => 1]],
            ]);
            $allocatedBase += $payment->allocations->sum('base_allocated_minor');
        }
        self::assertSame(2, (int) $allocatedBase);
        self::assertSame(0, (int) $invoice->fresh()->balance_minor);
        self::assertSame(0, (int) $invoice->fresh()->metadata['base_balance_minor']);
        self::assertSame('paid', $invoice->fresh()->status);
        $receivable = app(FinancialStatementService::class)->trialBalance($company->id, '2026-10-20');
        self::assertSame(0, collect($receivable)->firstWhere('code', '1100')['balance_minor']);
    }

    public function test_payment_requires_a_cash_or_bank_account(): void
    {
        [, $company, $account] = $this->fixture();
        $this->expectException(DomainException::class);
        app(PaymentService::class)->post($company->id, [
            'direction' => 'receipt', 'payment_date' => '2026-10-20', 'currency' => 'NGN', 'exchange_rate' => '1',
            'amount_minor' => 100, 'cash_account_id' => $account('4000')->id,
        ]);
    }

    public function test_direct_reversal_of_document_journal_is_rejected_without_touching_subledger(): void
    {
        [, $company] = $this->fixture();
        $invoice = $this->invoice($company);
        $entry = JournalEntry::where('source_type', 'business_document')->where('source_id', $invoice->id)->firstOrFail();
        $this->expectException(DomainException::class);
        app(JournalService::class)->reverse($entry, '2026-10-20', 'Invalid correction path');
    }

    public function test_manual_reversal_preserves_both_entries_and_rejects_repeat(): void
    {
        [, $company, $account] = $this->fixture();
        $service = app(JournalService::class);
        $entry = $service->post($company->id, '2026-10-20', 'Synthetic capital', [
            ['account_id' => $account('1000')->id, 'debit_minor' => 100, 'credit_minor' => 0],
            ['account_id' => $account('3000')->id, 'debit_minor' => 0, 'credit_minor' => 100],
        ]);
        $reversal = $service->reverse($entry, '2026-10-20', 'Synthetic correction');
        self::assertSame($entry->id, $reversal->reverses_entry_id);
        self::assertSame('posted', $entry->fresh()->status);
        $this->expectException(DomainException::class);
        $service->reverse($entry, '2026-10-20', 'Duplicate correction');
    }

    public function test_balance_sheet_subtracts_accumulated_depreciation(): void
    {
        [, $company, $account] = $this->fixture();
        $service = app(JournalService::class);
        $service->post($company->id, '2026-10-20', 'Synthetic asset funding', [
            ['account_id' => $account('1500')->id, 'debit_minor' => 10000, 'credit_minor' => 0],
            ['account_id' => $account('3000')->id, 'debit_minor' => 0, 'credit_minor' => 10000],
        ]);
        $service->post($company->id, '2026-10-20', 'Synthetic depreciation', [
            ['account_id' => $account('6100')->id, 'debit_minor' => 1000, 'credit_minor' => 0],
            ['account_id' => $account('1510')->id, 'debit_minor' => 0, 'credit_minor' => 1000],
        ]);
        $balance = app(FinancialStatementService::class)->balanceSheet($company->id, '2026-10-20');
        self::assertSame(9000, $balance['assets_minor']);
        self::assertSame(9000, $balance['equity_minor']);
        self::assertTrue($balance['balanced']);
    }

    public function test_balance_sheet_includes_unclosed_prior_year_earnings(): void
    {
        [, $company, $account] = $this->fixture();
        $year = FiscalYear::create(['company_id' => $company->id, 'name' => 'FY2025', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
        AccountingPeriod::create(['company_id' => $company->id, 'fiscal_year_id' => $year->id, 'name' => 'Historical 2025', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
        app(JournalService::class)->post($company->id, '2025-06-01', 'Synthetic prior revenue', [
            ['account_id' => $account('1000')->id, 'debit_minor' => 2500, 'credit_minor' => 0],
            ['account_id' => $account('4000')->id, 'debit_minor' => 0, 'credit_minor' => 2500],
        ]);
        $balance = app(FinancialStatementService::class)->balanceSheet($company->id, '2026-10-20');
        self::assertSame(2500, $balance['prior_earnings_minor']);
        self::assertSame(0, $balance['current_earnings_minor']);
        self::assertTrue($balance['balanced']);
    }

    public function test_cashflow_uses_account_classification_and_reconciles_to_cash_ledger(): void
    {
        [, $company, $account] = $this->fixture();
        app(JournalService::class)->post($company->id, '2026-10-20', 'Capital loan asset misleading description', [
            ['account_id' => $account('1000')->id, 'debit_minor' => 5000, 'credit_minor' => 0],
            ['account_id' => $account('4000')->id, 'debit_minor' => 0, 'credit_minor' => 5000],
        ]);
        $flow = app(FinancialStatementService::class)->cashFlow($company->id, '2026-10-01', '2026-10-31');
        self::assertSame(5000, $flow['operating']);
        self::assertSame(0, $flow['financing']);
        self::assertSame(5000, $flow['closing_cash_minor']);
        self::assertTrue($flow['reconciled']);
    }

    public function test_close_requires_review_evidence_then_locks_and_reopen_invalidates_attestation(): void
    {
        [$owner, $company] = $this->fixture();
        $period = AccountingPeriod::where('company_id', $company->id)->where('name', 'Oct 2026')->firstOrFail();
        $service = app(CloseService::class);
        foreach (array_keys(CloseService::ITEMS) as $key) {
            $service->checklist($period, $key, true, $owner->id, 'Synthetic test review evidence');
        }
        $service->lock($period, $owner->id);
        self::assertSame('locked', $period->fresh()->status);
        $service->reopen($period, $owner->id);
        self::assertSame('open', $period->fresh()->status);
        self::assertSame(0, $period->checklist()->where('completed', true)->count());
    }
}
