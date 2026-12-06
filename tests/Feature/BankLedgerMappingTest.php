<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Services\JournalService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class BankLedgerMappingTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private function ledger(Company $company, string $code = '1000'): Account
    {
        return $code === '1000'
            ? Account::where('company_id', $company->id)->where('code', $code)->sole()
            : Account::create(['company_id' => $company->id, 'code' => $code, 'name' => 'Synthetic dedicated ledger '.$code,
                'type' => 'asset', 'subtype' => 'bank', 'normal_balance' => 'debit', 'active' => true]);
    }

    public function test_both_entry_points_only_accept_unassigned_tenant_ledgers(): void
    {
        [$company, $owner] = $this->companyFixture();
        $first = $this->ledger($company);
        $unused = $this->ledger($company, '1008');
        [$other] = $this->companyFixture();
        $foreign = $this->ledger($other);
        $this->actingAs($owner)->withSession(['company_id' => $company->id, 'password_hash_web' => $owner->getAuthPassword()]);
        $bank = ['name' => 'Synthetic Banking profile', 'currency' => 'NGN', 'ledger_account_id' => $first->id];
        $this->post('/banking/accounts', $bank)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson('/banking/accounts', $bank)->assertUnprocessable()->assertJsonPath('message', BankAccount::LEDGER_CLAIMED);
        $this->postJson('/banking/accounts', array_replace($bank, ['ledger_account_id' => $foreign->id]))->assertUnprocessable();

        $admin = ['name' => 'Synthetic Document Control profile', 'active' => false, 'ledger_account_id' => $first->id];
        $this->postJson('/admin/settings/documents/banks', $admin)->assertUnprocessable()->assertJsonPath('message', BankAccount::LEDGER_CLAIMED);
        foreach (['/banking', '/admin/settings/documents'] as $page) {
            $this->get($page)->assertInertia(fn ($props) => $props->has('ledgerAccounts', 1)->where('ledgerAccounts.0.id', $unused->id));
        }
        $this->post('/admin/settings/documents/banks', array_replace($admin, ['ledger_account_id' => $unused->id]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('bank_accounts', ['company_id' => $company->id, 'ledger_account_id' => $unused->id, 'active' => false]);
        $this->postJson('/banking/accounts', array_replace($bank, ['ledger_account_id' => $unused->id]))
            ->assertUnprocessable()->assertJsonPath('message', BankAccount::LEDGER_CLAIMED);
        $this->assertDatabaseCount('bank_accounts', 2);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_legacy_shared_ledger_is_flagged_while_history_and_display_settings_survive(): void
    {
        [$company, $owner] = $this->companyFixture();
        $ledger = $this->ledger($company);
        $dedicated = $this->ledger($company, '1008');
        $profile = BankAccount::create(['company_id' => $company->id, 'name' => 'Synthetic original bank',
            'currency' => 'NGN', 'ledger_account_id' => $ledger->id]);
        $peerId = DB::table('bank_accounts')->insertGetId(['company_id' => $company->id, 'name' => 'Synthetic inactive pooled bank',
            'currency' => 'NGN', 'ledger_account_id' => $ledger->id, 'active' => false]);
        $date = $company->localNow()->toDateString();
        $this->journal($company, $ledger, 32750);
        $journal = JournalEntry::sole()->getAttributes();
        $record = BankReconciliation::create(['bank_account_id' => $profile->id, 'period_end' => $date,
            'statement_balance_minor' => 32750, 'ledger_balance_minor' => 32750, 'difference_minor' => 0,
            'status' => 'completed', 'completed_by' => $owner->id, 'completed_at' => now()]);
        $recorded = $record->fresh()->getAttributes();
        $this->get('/banking?bank_account='.$profile->id.'&period_end='.$date)->assertOk()->assertInertia(fn ($page) => $page
            ->where('bankAccounts.0.shared_ledger', true)->where('bankAccounts.0.ledger_balance_minor', null)
            ->where('bankAccounts.1.shared_ledger', true)->where('bankAccounts.1.ledger_balance_minor', null)
            ->where('selectedReconciliation.status', 'completed')->where('selectedReconciliation.ledger_balance_minor', 32750));
        $this->get('/admin/settings/documents')->assertInertia(fn ($page) => $page->has('managedBanks', 2)
            ->where('managedBanks.0.shared_ledger', true)->where('managedBanks.1.shared_ledger', true)
            ->where('ledgerAccounts.0.id', $dedicated->id));
        $payload = ['period_end' => $date, 'statement_balance' => '327.50'];
        $this->postJson('/banking/'.$profile->id.'/reconcile', $payload)->assertUnprocessable()
            ->assertJsonPath('message', 'This ledger is shared by multiple bank profiles. Review a dedicated mapping and its opening balance before reconciling.');
        $this->postJson('/banking/'.$peerId.'/reconcile', $payload)->assertUnprocessable();
        $this->putJson('/admin/settings/documents/banks/'.$peerId, ['name' => 'Synthetic inactive pooled bank', 'active' => true])
            ->assertUnprocessable()->assertJsonPath('message', BankAccount::LEDGER_CLAIMED);
        $this->put('/admin/settings/documents/banks/'.$profile->id, ['name' => 'Display name corrected', 'active' => true, 'ledger_account_id' => $dedicated->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        try {
            $profile->fresh()->update(['ledger_account_id' => $dedicated->id]);
            $this->fail('The bank profile accepted an unreviewed ledger change.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('reviewed cutover', $error->getMessage());
        }
        $this->assertSame($ledger->id, $profile->fresh()->ledger_account_id);
        $this->assertSame('Display name corrected', $profile->fresh()->name);
        $this->assertSame($recorded, $record->fresh()->getAttributes());
        $this->assertSame($journal, JournalEntry::sole()->getAttributes());
    }

    public function test_dedicated_profiles_show_and_reconcile_only_their_own_balances(): void
    {
        [$company] = $this->companyFixture();
        $first = $this->ledger($company, '1007');
        $second = $this->ledger($company, '1008');
        $banks = [];
        foreach ([[$first, 30050], [$second, 51600]] as [$ledger, $balance]) {
            $banks[] = BankAccount::create(['company_id' => $company->id, 'name' => $ledger->name,
                'currency' => 'NGN', 'ledger_account_id' => $ledger->id]);
            $this->journal($company, $ledger, $balance);
        }
        $date = $company->localNow()->toDateString();
        $this->get('/banking?period_end='.$date)->assertInertia(fn ($page) => $page
            ->where('bankAccounts.0.shared_ledger', false)->where('bankAccounts.0.ledger_balance_minor', 30050)
            ->where('bankAccounts.1.shared_ledger', false)->where('bankAccounts.1.ledger_balance_minor', 51600));
        $this->post('/banking/'.$banks[0]->id.'/reconcile', ['period_end' => $date, 'statement_balance' => '300.50'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/banking/'.$banks[1]->id.'/reconcile', ['period_end' => $date, 'statement_balance' => '516.20'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('bank_reconciliations', ['bank_account_id' => $banks[0]->id, 'status' => 'completed', 'difference_minor' => 0]);
        $this->assertDatabaseHas('bank_reconciliations', ['bank_account_id' => $banks[1]->id, 'status' => 'draft', 'difference_minor' => 20]);
        $this->assertDatabaseCount('journal_entries', 2);
    }

    private function journal(Company $company, Account $ledger, int $amount): void
    {
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->sole();
        app(JournalService::class)->post($company->id, $company->localNow()->toDateString(), 'Synthetic bank ledger balance', [
            ['account_id' => $ledger->id, 'debit_minor' => $amount],
            ['account_id' => $equity->id, 'credit_minor' => $amount],
        ]);
    }
}
