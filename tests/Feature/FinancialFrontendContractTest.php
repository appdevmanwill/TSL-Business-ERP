<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Permission;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentService;
use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class FinancialFrontendContractTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 10, 20)->startOfDay());
    }

    private function fixture(): array
    {
        $owner = User::create(['name' => 'Synthetic Contract Owner', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => 'SyntheticContract!123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Contract Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);

        return [$owner, $company, fn (string $code) => Account::where('company_id', $company->id)->where('code', $code)->firstOrFail()];
    }

    public function test_credit_form_receives_original_accounts_tax_and_remaining_buckets_without_other_tenants(): void
    {
        [, $company, $account] = $this->fixture();
        $tax = TaxCode::where('company_id', $company->id)->firstOrFail();
        $service = app(DocumentService::class);
        $source = $service->post($service->create($company->id, [
            'type' => 'invoice', 'issue_date' => '2026-10-01', 'currency' => 'NGN', 'exchange_rate' => '1',
            'lines' => [['description' => 'Synthetic other income', 'account_id' => $account('4100')->id,
                'quantity' => '1', 'unit_price_minor' => 10000, 'tax_code_id' => $tax->id]],
        ]));
        $service->post($service->create($company->id, [
            'type' => 'sales_credit', 'source_document_id' => $source->id, 'issue_date' => '2026-10-02',
            'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [['description' => 'Synthetic partial credit',
                'account_id' => $account('4100')->id, 'quantity' => '1', 'unit_price_minor' => 2000, 'tax_code_id' => $tax->id]],
        ]));
        $other = Company::create(['name' => 'Other Synthetic Tenant', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($other);
        $service->post($service->create($other->id, ['type' => 'invoice', 'issue_date' => '2026-10-01',
            'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [['description' => 'Other tenant secret', 'quantity' => '1', 'unit_price_minor' => 500]]]));

        $this->get('/documents/sales_credit/create?source_document_id='.$source->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Documents/Form')
                ->has('sourceDocuments', 1)->where('preselectedSourceId', $source->id)
                ->where('sourceDocuments.0.id', $source->id)
                ->where('sourceDocuments.0.balance_minor', 8600)
                ->where('sourceDocuments.0.lines.0.resolved_account_id', $account('4100')->id)
                ->where('sourceDocuments.0.lines.0.tax_code_id', $tax->id)
                ->where('sourceDocuments.0.credit_context.provenance_available', true)
                ->where('sourceDocuments.0.credit_context.remaining_accounts.0.remaining_subtotal_minor', 8000)
                ->where('sourceDocuments.0.credit_context.remaining_tax_minor', 600)
                ->missing('sourceDocuments.0.metadata'));
    }

    public function test_historical_reconciliation_uses_requested_date_and_returns_saved_server_result(): void
    {
        [$owner, $company, $account] = $this->fixture();
        $bank = BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => $account('1000')->id, 'name' => 'Synthetic Bank', 'currency' => 'NGN']);
        foreach (['2026-01-02' => 100000, '2026-10-02' => 20000] as $date => $amount) {
            app(JournalService::class)->post($company->id, $date, 'Synthetic bank funding', [
                ['account_id' => $account('1000')->id, 'debit_minor' => $amount, 'credit_minor' => 0],
                ['account_id' => $account('3000')->id, 'debit_minor' => 0, 'credit_minor' => $amount],
            ], null, null, $owner->id);
        }
        $this->get('/banking?bank_account='.$bank->id.'&period_end=2026-01-31')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Banking/Index')
                ->where('balanceDate', '2026-01-31')->where('bankAccounts.0.ledger_balance_minor', 100000)
                ->where('selectedReconciliation', null));
        $this->post('/banking/'.$bank->id.'/reconcile', ['period_end' => '2026-01-31', 'statement_balance' => '1000.01'])
            ->assertSessionHasNoErrors()->assertRedirect('/banking?bank_account='.$bank->id.'&period_end=2026-01-31');
        $this->get('/banking?bank_account='.$bank->id.'&period_end=2026-01-31')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('selectedReconciliation.statement_balance_minor', 100001)
                ->where('selectedReconciliation.ledger_balance_minor', 100000)
                ->where('selectedReconciliation.difference_minor', 1)->where('selectedReconciliation.status', 'draft'));
    }

    public function test_historical_bank_date_cannot_reveal_another_company_reconciliation(): void
    {
        [, $company, $account] = $this->fixture();
        $other = Company::create(['name' => 'Other Synthetic Bank Tenant', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($other);
        $bank = BankAccount::create(['company_id' => $other->id,
            'ledger_account_id' => Account::where('company_id', $other->id)->where('code', '1000')->value('id'),
            'name' => 'Other tenant bank', 'currency' => 'NGN']);
        $this->get('/banking?bank_account='.$bank->id.'&period_end=2026-01-31')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('selected', null)->where('selectedReconciliation', null)->has('bankAccounts', 0));
        $this->get('/banking?period_end=2026-02-30')->assertSessionHasErrors('period_end');
    }

    public function test_credit_context_requires_document_view_permission_in_addition_to_create(): void
    {
        [$owner, $company] = $this->fixture();
        $permission = Permission::where('slug', 'documents.view')->firstOrFail();
        foreach ($owner->roles()->wherePivot('company_id', $company->id)->get() as $role) {
            $role->permissions()->detach($permission->id);
        }
        $this->get('/documents/invoice/create')->assertOk();
        $this->get('/documents/sales_credit/create')->assertForbidden();
    }

    public function test_ui_string_ids_support_two_document_partial_final_and_cross_currency_settlements(): void
    {
        [, $company, $account] = $this->fixture();
        $contact = Contact::create(['company_id' => $company->id, 'name' => 'Synthetic UI Contact', 'type' => 'both']);
        $documents = app(DocumentService::class);
        $make = fn (string $currency = 'NGN', string $rate = '1', int $net = 10000) => $documents->post($documents->create($company->id, [
            'type' => 'invoice', 'contact_id' => $contact->id, 'issue_date' => '2026-10-20', 'currency' => $currency, 'exchange_rate' => $rate,
            'lines' => [['description' => 'Synthetic real-form settlement fixture', 'quantity' => '1', 'unit_price_minor' => $net]],
        ]));
        $first = $make();
        $second = $make();
        $payload = ['direction' => 'receipt', 'contact_id' => (string) $contact->id, 'payment_date' => '2026-10-20',
            'currency' => 'NGN', 'exchange_rate' => '1.00000000', 'cash_account_id' => (string) $account('1000')->id];
        $this->post('/payments', $payload + ['amount' => '50.00', 'allocations' => [
            ['document_id' => (string) $first->id, 'document_amount' => '20.00', 'payment_amount' => '20.00'],
            ['document_id' => (string) $second->id, 'document_amount' => '30.00', 'payment_amount' => '30.00'],
        ]])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(8000, (int) $first->fresh()->balance_minor);
        self::assertSame(7000, (int) $second->fresh()->balance_minor);
        $this->post('/payments', $payload + ['amount' => '150.00', 'allocations' => [
            ['document_id' => (string) $first->id, 'document_amount' => '80.00', 'payment_amount' => '80.00'],
            ['document_id' => (string) $second->id, 'document_amount' => '70.00', 'payment_amount' => '70.00'],
        ]])->assertRedirect()->assertSessionHasNoErrors();
        foreach ([$first, $second] as $document) {
            self::assertSame('paid', $document->fresh()->status);
            self::assertSame(0, (int) $document->fresh()->balance_minor);
            self::assertSame(0, $document->fresh()->metadata['base_balance_minor']);
        }
        $foreign = $make('USD', '1500', 1000);
        $this->post('/payments', $payload + ['amount' => '15000.00', 'allocations' => [
            ['document_id' => (string) $foreign->id, 'document_amount' => '10.00', 'payment_amount' => '15000.00'],
        ]])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('paid', $foreign->fresh()->status);
        self::assertSame(0, (int) $foreign->fresh()->balance_minor);
        $allocation = $foreign->allocations()->firstOrFail();
        self::assertSame(1500000, (int) $allocation->base_allocated_minor);
        self::assertSame(0, (int) $allocation->fx_gain_loss_minor);
        self::assertSame(0, (int) JournalLine::where('account_id', $account('1100')->id)->selectRaw('SUM(debit_minor-credit_minor) balance')->value('balance'));
        self::assertSame(6, JournalEntry::count());
        foreach (JournalEntry::with('lines')->get() as $entry) {
            self::assertSame((int) $entry->lines->sum('debit_minor'), (int) $entry->lines->sum('credit_minor'));
        }
    }
}
