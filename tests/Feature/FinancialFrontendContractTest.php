<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Company;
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
}
