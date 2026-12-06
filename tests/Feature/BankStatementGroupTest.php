<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Services\BankStatementMatching;
use App\Services\JournalService;
use App\Services\PaymentService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\FinancialHistoryValidator;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;
use ZipArchive;

final class BankStatementGroupTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_grouped_statement_reconciliation_uses_exact_signed_lines_and_preserves_existing_claims(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 4)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $bank = $this->bank($company, '1007', 'NGN');
        $other = $this->bank($company, '1008', 'NGN');
        $lines = [
            $this->journalLine($company, $bank, '2026-12-02', 10000),
            $this->journalLine($company, $bank, '2026-12-03', 3000),
            $this->journalLine($company, $bank, '2026-12-04', -500),
        ];
        $wrongLedger = $this->journalLine($company, $other, '2026-12-04', -500);
        $batch = $this->statement($bank, 12500);
        $single = $this->statement($bank, 10000);
        $url = '/banking/'.$bank->id.'/statement/';
        $search = '/banking?bank_account='.$bank->id.'&match_row='.$batch->id;
        $posted = JournalEntry::with('lines')->orderBy('id')->get()->toArray();

        $this->get($search)->assertInertia(fn ($page) => $page->where('statementMatch.grouped', false)->has('statementMatch.lines', 0));
        $this->get($search.'&match_mode=group&match_from=2026-12-02&match_date=2026-12-04')->assertInertia(fn ($page) => $page
            ->where('statementMatch.grouped', true)->has('statementMatch.lines', 3)
            ->where('statementMatch.lines.0.amount_minor', 10000)->where('statementMatch.lines.2.amount_minor', -500));
        $this->putJson($url.$batch->id.'/match', ['line_ids' => [$lines[0], $lines[1]]] + $this->confirmed())->assertUnprocessable();
        $this->putJson($url.$batch->id.'/match', ['line_ids' => [$lines[0], $lines[1], $wrongLedger]] + $this->confirmed())->assertUnprocessable();
        $this->putJson($url.$batch->id.'/match', ['line_ids' => [$lines[0], $lines[0]]] + $this->confirmed())->assertUnprocessable();
        $this->assertDatabaseCount('bank_statement_match_lines', 0);
        $this->put($url.$batch->id.'/match', ['line_ids' => $lines] + $this->confirmed())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('bank_transactions', ['id' => $batch->id, 'status' => 'matched',
            'matched_type' => BankStatementMatching::GROUP, 'matched_id' => null]);
        $this->assertSame($lines, DB::table('bank_statement_match_lines')->where('bank_transaction_id', $batch->id)
            ->orderBy('journal_line_id')->pluck('journal_line_id')->all());
        $this->get($search)->assertInertia(fn ($page) => $page->has('statementMatch.lines', 3));
        $this->putJson($url.$single->id.'/match', ['line_id' => $lines[0]] + $this->confirmed())->assertUnprocessable();
        $this->assertSame($posted, JournalEntry::with('lines')->orderBy('id')->get()->toArray());

        Storage::fake('local');
        $archive = app(PrivateArtifacts::class)->absolute(app(CompanyExport::class)->create($company, $owner, 'company'));
        $manifest = app(PackageInspector::class)->inspect($archive)['manifest'];
        $this->assertSame(3, $manifest['counts']['bank_statement_match_lines']);
        $this->assertArchiveRejectsWrongLedger($archive, $wrongLedger);

        $this->delete($url.$batch->id.'/match', ['reason' => 'Checked the original bank batch reference.', 'period_end' => '2026-12-04'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('bank_statement_match_lines', 0);
        $this->assertSame('unmatched', $batch->fresh()->status);
        $audit = AuditEvent::where('event', 'bank.statement.unmatched')->where('auditable_id', $batch->id)->sole();
        $this->assertSame($lines, $audit->before['journal_line_ids']);
        $this->put($url.$single->id.'/match', ['line_id' => $lines[0]] + $this->confirmed())->assertRedirect()->assertSessionHasNoErrors();
        $this->putJson($url.$batch->id.'/match', ['line_ids' => $lines] + $this->confirmed())->assertUnprocessable();
        $this->assertSame($posted, JournalEntry::with('lines')->orderBy('id')->get()->toArray());
    }

    public function test_foreign_groups_use_native_amounts_and_stay_within_the_company(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 4)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $bank = $this->bank($company, '1007', 'USD');
        $lines = [];
        foreach ([['2026-12-03', '1500', 10000], ['2026-12-04', '1600', 5000]] as [$date, $rate, $amount]) {
            $payment = app(PaymentService::class)->post($company->id, ['direction' => 'receipt', 'payment_date' => $date,
                'amount_minor' => $amount, 'currency' => 'USD', 'exchange_rate' => $rate, 'cash_account_id' => $bank->ledger_account_id], $owner->id);
            $lines[] = JournalEntry::where('source_type', 'payment')->where('source_id', $payment->id)->sole()
                ->lines()->where('account_id', $bank->ledger_account_id)->sole()->id;
        }
        $row = $this->statement($bank, 15000);
        $url = '/banking/'.$bank->id.'/statement/'.$row->id.'/match';
        $this->companyFixture();
        $this->putJson($url, ['line_ids' => $lines] + $this->confirmed())->assertNotFound();
        $this->actingAs($owner)->withSession(['company_id' => $company->id, 'password_hash_web' => $owner->getAuthPassword()]);
        $this->put($url, ['line_ids' => $lines] + $this->confirmed())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('bank_statement_match_lines', 2);
        $this->assertDatabaseCount('journal_entries', 2);
    }

    private function bank(Company $company, string $code, string $currency): BankAccount
    {
        $account = Account::create(['company_id' => $company->id, 'code' => $code, 'name' => 'Synthetic bank ledger '.$code,
            'type' => 'asset', 'subtype' => 'bank', 'normal_balance' => 'debit', 'active' => true]);

        return BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => $account->id, 'name' => 'Synthetic '.$code,
            'currency' => $currency]);
    }

    private function journalLine(Company $company, BankAccount $bank, string $date, int $amount): int
    {
        $counterpart = Account::where('company_id', $company->id)->where('code', '4000')->sole();
        $entry = app(JournalService::class)->post($company->id, $date, 'Synthetic bank line', [
            ['account_id' => $bank->ledger_account_id, 'debit_minor' => max(0, $amount), 'credit_minor' => max(0, -$amount)],
            ['account_id' => $counterpart->id, 'debit_minor' => max(0, -$amount), 'credit_minor' => max(0, $amount)],
        ], 'manual_journal');

        return $entry->lines()->where('account_id', $bank->ledger_account_id)->sole()->id;
    }

    private function statement(BankAccount $bank, int $amount): BankTransaction
    {
        return BankTransaction::create(['bank_account_id' => $bank->id, 'transaction_date' => '2026-12-04', 'description' => 'Synthetic bank statement',
            'amount_minor' => $amount, 'currency' => $bank->currency, 'source' => 'csv', 'source_hash' => hash('sha256', (string) Str::uuid()),
            'status' => 'unmatched']);
    }

    private function confirmed(): array
    {
        return ['confirmed' => true, 'period_end' => '2026-12-04'];
    }

    private function assertArchiveRejectsWrongLedger(string $archive, int $wrongLedger): void
    {
        $changed = dirname($archive).'/changed-group.zip';
        $this->assertTrue(copy($archive, $changed));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($changed));
        $entry = 'records/bank_statement_match_lines.jsonl';
        $records = explode("\n", trim($zip->getFromName($entry)));
        $replacement = json_decode($records[0], true, flags: JSON_THROW_ON_ERROR);
        $replacement['journal_line_id'] = 'journal_lines:'.$wrongLedger;
        $records[0] = json_encode($replacement, JSON_THROW_ON_ERROR);
        $data = implode("\n", $records)."\n";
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
        try {
            app(FinancialHistoryValidator::class)->check($changed, $manifest);
            $this->fail('A statement match from another ledger passed financial inspection.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('Grouped bank statement matches do not reconcile', $error->getMessage());
        }
    }
}
