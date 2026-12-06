<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankLedgerCutover;
use App\Models\BankReconciliation;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\BankLedgerCutovers;
use App\Services\FinancialStatementService;
use App\Services\JournalService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\FinancialHistoryValidator;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\RoleManagementService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;
use ZipArchive;

final class BankLedgerCutoverTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_reviewed_cutover_preserves_original_balances_and_opens_dedicated_ledgers(): void
    {
        [$company, $owner, $reviewer, $source, $banks, $targets] = $this->bankFixture();
        $prior = BankReconciliation::create(['bank_account_id' => $banks[0], 'period_end' => '2026-12-01',
            'statement_balance_minor' => 100000, 'ledger_balance_minor' => 100000, 'difference_minor' => 0,
            'status' => 'completed', 'currency' => 'NGN', 'completed_by' => $owner->id, 'completed_at' => now()])->fresh();
        $original = JournalEntry::sole();
        $originalLines = $original->lines()->orderBy('id')->get()->toArray();
        $payload = $this->plan($banks, $targets);
        $this->get('/banking/ledger-cutovers')->assertInertia(fn (Assert $page) => $page->component('Banking/LedgerCutovers')
            ->where('pools.0.balance_minor', 100000)->has('pools.0.banks', 2)->has('destinations', 2));
        $url = '/banking/ledger-cutovers/accounts/'.$source->id;
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $payload)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        $cutover = BankLedgerCutover::sole();
        $review = '/banking/ledger-cutovers/'.$cutover->id.'/review';
        $this->postJson($review, $this->approve())->assertForbidden();
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertSame($source->id, BankAccount::findOrFail($banks[0])->ledger_account_id);

        $this->useAccount($company, $reviewer);
        $this->get('/banking/ledger-cutovers')->assertInertia(fn (Assert $page) => $page
            ->where('history.data.0.canReview', true)->where('history.data.0.allocations.0.opening_balance_minor', 60000));
        $this->post($review, $this->approve())->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($review, $this->approve())->assertUnprocessable();
        $journal = JournalEntry::where('source_type', BankLedgerCutovers::SOURCE)->sole();
        $this->assertSame($reviewer->id, $journal->posted_by);
        $this->assertSame($original->getAttributes(), $original->fresh()->getAttributes());
        $this->assertSame($originalLines, $original->lines()->orderBy('id')->get()->toArray());
        $this->assertSame($prior->getAttributes(), $prior->fresh()->getAttributes());
        $this->assertSame(5000, $this->ledgerBalance($source));
        $this->assertSame(60000, $this->ledgerBalance($targets[0]));
        $this->assertSame(35000, $this->ledgerBalance($targets[1]));
        $flow = app(FinancialStatementService::class)->cashFlow($company->id, '2026-12-02', '2026-12-02');
        $this->assertSame(100000, $flow['closing_cash_minor']);
        $this->assertSame(0, $flow['exchange_effect_minor']);
        $this->assertSame(0, $flow['operating'] + $flow['investing'] + $flow['financing']);
        $this->assertTrue($flow['reconciled']);
        $this->assertDatabaseHas('bank_ledger_cutovers', ['journal_entry_id' => $journal->id, 'status' => 'approved', 'pending_account_id' => null]);

        $this->get('/banking?bank_account='.$banks[0].'&period_end=2026-12-01')->assertInertia(fn (Assert $page) => $page
            ->where('bankAccounts.0.ledger_balance_minor', null)->where('selectedReconciliation.ledger_balance_minor', 100000));
        $this->postJson('/banking/'.$banks[0].'/reconcile', ['period_end' => '2026-12-01', 'statement_balance' => '600.00'])->assertUnprocessable();
        $this->post('/banking/'.$banks[0].'/reconcile', ['period_end' => '2026-12-02', 'statement_balance' => '600.00'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('bank_reconciliations', ['bank_account_id' => $banks[0], 'period_end' => '2026-12-02', 'difference_minor' => 0, 'status' => 'completed']);
        $statement = BankTransaction::create(['bank_account_id' => $banks[0], 'transaction_date' => '2026-12-02', 'description' => 'Synthetic bank statement item',
            'amount_minor' => 60000, 'currency' => 'NGN', 'source' => 'csv', 'source_hash' => hash('sha256', 'cutover test statement'), 'status' => 'unmatched']);
        $openingLine = $journal->lines()->where('account_id', $targets[0]->id)->sole();
        $this->get('/banking?bank_account='.$banks[0].'&match_row='.$statement->id)->assertInertia(fn (Assert $page) => $page->has('statementMatch.lines', 0));
        $this->putJson('/banking/'.$banks[0].'/statement/'.$statement->id.'/match', [
            'line_id' => $openingLine->id, 'period_end' => '2026-12-02', 'confirmed' => true,
        ])->assertUnprocessable();
        $this->assertSame('unmatched', $statement->fresh()->status);
        $this->useAccount($company, $owner);
        $this->postJson('/banking/accounts', ['name' => 'Invalid reuse', 'ledger_account_id' => $source->id, 'currency' => 'NGN'])->assertUnprocessable();
        $this->postJson('/accounting/journals/'.$journal->id.'/reverse', ['date' => '2026-12-02', 'reason' => 'Attempt to reverse bank openings'])->assertUnprocessable();
        foreach ([$source, $targets[0]] as $ledger) {
            try {
                $this->postLedger($company, $ledger, '2026-12-01', 100);
                $this->fail('The ledger accepted a posting dated before the reviewed cutover.');
            } catch (DomainException $error) {
                $this->assertStringContainsString('posting date precedes', $error->getMessage());
            }
        }
        Storage::fake('local');
        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $archive = app(PrivateArtifacts::class)->absolute($artifact);
        $manifest = app(PackageInspector::class)->inspect($archive)['manifest'];
        $this->assertSame(1, $manifest['counts']['bank_ledger_cutovers']);
        $this->assertSame(2, $manifest['counts']['bank_cutover_allocations']);
        $this->assertArchiveRejectsChangedOpenings($archive);
    }

    public function test_stale_ledger_or_invalid_mapping_cannot_authorize_a_cutover(): void
    {
        [$company, $owner, $reviewer, $source, $banks, $targets] = $this->bankFixture();
        $url = '/banking/ledger-cutovers/accounts/'.$source->id;
        $payload = $this->plan($banks, $targets);
        $this->postJson($url, ['retained_balance' => '0.00'] + $payload)->assertUnprocessable()
            ->assertJsonPath('message', 'The statement openings and any retained cash must equal the posted shared ledger balance.');
        [$anotherCompany] = $this->companyFixture();
        $this->postJson($url, $payload)->assertNotFound();
        $foreign = $this->ledger($anotherCompany, '1007');
        $this->useAccount($company, $owner);
        $this->postJson($url, $this->plan($banks, [$targets[0], $foreign]))->assertUnprocessable();
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $cutover = BankLedgerCutover::sole();
        $this->postLedger($company, $source, '2026-12-02', 500);
        $this->postLedger($company, $source, '2026-12-02', -500);
        $this->assertSame(100000, $this->ledgerBalance($source));

        $this->useAccount($company, $reviewer);
        $review = '/banking/ledger-cutovers/'.$cutover->id.'/review';
        $this->postJson($review, $this->approve())->assertUnprocessable()
            ->assertJsonPath('message', 'The reviewed balance or bank mapping changed. Decline this cutover and prepare a new one.');
        $this->post($review, ['decision' => 'decline', 'note' => 'New postings require a fresh review.', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('declined', $cutover->fresh()->status);
        $this->assertSame($source->id, BankAccount::findOrFail($banks[1])->ledger_account_id);
        $this->assertSame(0, $this->ledgerBalance($targets[1]));
        $this->assertDatabaseCount('journal_entries', 3);
    }

    private function bankFixture(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $source = Account::where('company_id', $company->id)->where('code', '1000')->sole();
        $banks = [];
        foreach (['Synthetic First Bank', 'Synthetic Second Bank'] as $name) {
            $banks[] = DB::table('bank_accounts')->insertGetId(['company_id' => $company->id, 'ledger_account_id' => $source->id,
                'name' => $name, 'currency' => 'NGN', 'active' => true]);
        }
        $targets = [$this->ledger($company, '1007'), $this->ledger($company, '1008')];
        $reviewer = User::create(['name' => 'Synthetic independent opening reviewer', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic bank review', 'slug' => 'qa_bank_review',
            'permissions' => ['banking.view', 'banking.reconcile', 'journals.post'], 'confirmed' => true]);
        $company->users()->attach($reviewer->id, ['status' => 'active']);
        $roles->assign($company, $owner, $reviewer, [$role->id]);
        $this->postLedger($company, $source, '2026-12-01', 100000);

        return [$company, $owner, $reviewer, $source, $banks, $targets];
    }

    private function assertArchiveRejectsChangedOpenings(string $archive): void
    {
        $changed = dirname($archive).'/changed-bank-openings.zip';
        $this->assertTrue(copy($archive, $changed));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($changed));
        $entry = 'records/bank_cutover_allocations.jsonl';
        $records = explode("\n", trim($zip->getFromName($entry)));
        $updated = [];
        foreach ($records as $index => $record) {
            $row = json_decode($record, true, flags: JSON_THROW_ON_ERROR);
            $row['opening_balance_minor'] += $index === 0 ? 1 : -1;
            $updated[] = json_encode($row, JSON_THROW_ON_ERROR);
        }
        $data = implode("\n", $updated)."\n";
        $manifest = json_decode($zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['files'] as &$file) {
            if ($file['path'] === $entry) {
                $file['bytes'] = strlen($data);
                $file['sha256'] = hash('sha256', $data);
            }
        }
        unset($file);
        $zip->addFromString($entry, $data);
        $zip->setCompressionName($entry, ZipArchive::CM_STORE);
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $zip->close();

        $manifest = app(PackageInspector::class)->inspect($changed)['manifest'];
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Reviewed bank ledger openings do not reconcile');
        app(FinancialHistoryValidator::class)->check($changed, $manifest);
    }

    private function ledger(Company $company, string $code): Account
    {
        return Account::create(['company_id' => $company->id, 'code' => $code, 'name' => 'Synthetic dedicated ledger '.$code,
            'type' => 'asset', 'subtype' => 'bank', 'normal_balance' => 'debit', 'active' => true]);
    }

    private function plan(array $banks, array $targets): array
    {
        return ['effective_on' => '2026-12-02', 'reference' => 'QA-POOL-TIEOUT', 'retained_balance' => '50.00', 'retained_evidence' => 'Cash count reference',
            'allocations' => [
                ['bank_account_id' => $banks[0], 'target_account_id' => $targets[0]->id, 'opening_balance' => '600.00', 'statement_reference' => 'QA-FIRST-2026-12-02'],
                ['bank_account_id' => $banks[1], 'target_account_id' => $targets[1]->id, 'opening_balance' => '350.00', 'statement_reference' => 'QA-SECOND-2026-12-02'],
            ], 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function postLedger(Company $company, Account $account, string $date, int $amount): void
    {
        $counterpart = Account::where('company_id', $company->id)->where('code', '3000')->sole();
        app(JournalService::class)->post($company->id, $date, 'Synthetic ledger balance', [
            ['account_id' => $account->id, 'debit_minor' => max($amount, 0), 'credit_minor' => max(-$amount, 0)],
            ['account_id' => $counterpart->id, 'debit_minor' => max(-$amount, 0), 'credit_minor' => max($amount, 0)],
        ]);
    }

    private function ledgerBalance(Account $account): int
    {
        return (int) DB::table('journal_lines')->where('account_id', $account->id)->selectRaw('SUM(debit_minor-credit_minor) AS value')->value('value');
    }

    private function approve(): array
    {
        return ['decision' => 'approve', 'confirmed' => true];
    }

    private function useAccount(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }
}
