<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\CurrentTaxPosting;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\CurrentTaxPostings;
use App\Services\FinancialStatementService;
use App\Services\JournalService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\RoleManagementService;
use App\Services\StatutoryTaxService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class CurrentTaxPostingTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_independent_current_tax_provision_and_correction_preserve_the_tax_basis_and_original_journal(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 24)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->reviewer($company, $owner);
        $chart = $this->chart($company);
        $this->sale($company, $owner);
        $return = app(StatutoryTaxService::class)->save($company, $owner, $this->input());
        $url = '/tax/calculations/'.$return->id.'/current-tax';
        $request = $chart + ['posting_on' => '2026-05-31', 'reference' => 'Synthetic Finance workpaper', 'confirmed' => true];
        $this->postJson($url, ['cit_account_id' => $chart['levy_account_id']] + $request)->assertUnprocessable();
        $this->post($url, $request)->assertRedirect('/tax/calculations/'.$return->id)->assertSessionHasNoErrors();
        $this->postJson($url, $request)->assertUnprocessable();
        $overlap = app(StatutoryTaxService::class)->save($company, $owner, [
            'period_start' => '2026-05-31', 'period_end' => '2026-06-01',
        ] + $this->input());
        $this->postJson('/tax/calculations/'.$overlap->id.'/current-tax', ['posting_on' => '2026-06-01'] + $request)->assertUnprocessable();
        $action = CurrentTaxPosting::sole();
        $this->assertSame('pending', $action->status);
        $this->assertSame(1, JournalEntry::count());
        $review = ['decision' => 'approve', 'review_reference' => 'Independent Finance decision', 'confirmed' => true];
        $this->postJson('/tax/current-tax/'.$action->id.'/review', $review)->assertUnprocessable();
        $this->signIn($company, $reviewer);
        $this->post('/tax/current-tax/'.$action->id.'/review', $review)->assertRedirect('/tax/calculations/'.$return->id)->assertSessionHasNoErrors();
        $this->postJson('/tax/current-tax/'.$action->id.'/review', $review)->assertUnprocessable();
        $action->refresh();
        $journal = $action->journal()->with('lines')->sole();
        $original = $journal->toArray();
        $this->assertSame('posted', $action->status);
        $this->assertSame(CurrentTaxPostings::PROVISION, $journal->source_type);
        $this->assertSame($reviewer->id, $journal->posted_by);
        $this->assertSame([340000, 0, 0], $journal->lines->pluck('debit_minor')->all());
        $this->assertSame([0, 300000, 40000], $journal->lines->pluck('credit_minor')->all());
        $statement = app(FinancialStatementService::class)->incomeStatement($company->id, '2026-01-01', '2026-05-31');
        $this->assertSame(1000000, $statement['profit_before_tax_minor']);
        $this->assertSame(660000, $statement['profit_minor']);
        $this->assertSame(340000, $statement['sections']['current_tax']['total_minor']);
        $recalculated = app(StatutoryTaxService::class)->calculate($company, $this->input());
        $this->assertSame($return->calculation['source_fingerprint'], $recalculated['source_fingerprint']);
        $this->assertSame($return->amount_minor, $recalculated['tax_total_minor']);
        $this->assertSame(1000000, $recalculated['accounting_profit_minor']);
        $this->signIn($company, $owner);
        $this->post('/tax/current-tax/'.$action->id.'/correct', ['posting_on' => '2026-06-01',
            'reference' => 'Synthetic revised assessment', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $correction = CurrentTaxPosting::where('corrects_id', $action->id)->sole();
        $this->signIn($company, $reviewer);
        $this->post('/tax/current-tax/'.$correction->id.'/review', $review)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($journal->id, $correction->fresh()->journal->reverses_entry_id);
        $this->assertSame([0, 300000, 40000], $correction->fresh()->journal->lines->pluck('debit_minor')->all());
        $this->assertSame($original, $journal->fresh('lines')->toArray());
        $this->assertSame(3, JournalEntry::count());
        $this->assertSame($return->calculation, $return->fresh()->calculation);
        Storage::fake('local');
        $archive = app(PrivateArtifacts::class)->absolute(app(CompanyExport::class)->create($company, $owner, 'company'));
        $inspector = app(PackageInspector::class);
        $manifest = $inspector->inspect($archive)['manifest'];
        $this->assertSame(2, $manifest['counts']['current_tax_postings']);
        $records = collect(iterator_to_array($inspector->rows($archive, $manifest)))
            ->where('entity', 'current_tax_postings')->pluck('record')->keyBy('ref');
        $exported = $records->get('current_tax_postings:'.$correction->id);
        $this->assertSame('current_tax_postings:'.$action->id, $exported['corrects_id']);
        $this->assertSame('journal_entries:'.$correction->fresh()->journal_entry_id, $exported['journal_entry_id']);
        $this->assertArrayNotHasKey('review_reference', $exported);
        $this->assertArrayNotHasKey('snapshot_sha256', $exported);
    }

    public function test_stale_calculation_and_manual_posting_to_current_tax_controls_are_rejected(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 24)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->reviewer($company, $owner);
        $chart = $this->chart($company);
        $this->sale($company, $owner);
        $return = app(StatutoryTaxService::class)->save($company, $owner, $this->input());
        $action = app(CurrentTaxPostings::class)->prepare($company, $owner, $return, $chart + [
            'posting_on' => '2026-05-31', 'reference' => 'Synthetic Finance workpaper',
        ]);
        $this->sale($company, $owner);
        $this->signIn($company, $reviewer);
        $this->postJson('/tax/current-tax/'.$action->id.'/review', [
            'decision' => 'approve', 'review_reference' => 'Independent Finance decision', 'confirmed' => true,
        ])->assertUnprocessable();
        $this->assertSame('pending', $action->fresh()->status);
        $this->assertSame(2, JournalEntry::count());
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Use the reviewed current-tax workflow');
        app(JournalService::class)->post($company->id, '2026-05-12', 'Synthetic out-of-workflow attempt', [
            ['account_id' => $chart['expense_account_id'], 'debit_minor' => 100],
            ['account_id' => $chart['cit_account_id'], 'credit_minor' => 100],
        ], 'manual_journal', userId: $owner->id);
    }

    public function test_zero_provision_records_independent_review_without_consuming_a_journal_number(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 24)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->reviewer($company, $owner);
        $return = app(StatutoryTaxService::class)->save($company, $owner, $this->input());
        $action = app(CurrentTaxPostings::class)->prepare($company, $owner, $return, [
            'posting_on' => '2026-05-31', 'reference' => 'Synthetic nil provision',
        ]);
        app(CurrentTaxPostings::class)->review($company, $reviewer, $action, [
            'decision' => 'approve', 'review_reference' => 'Synthetic nil provision review',
        ]);
        $this->assertSame(0, $return->amount_minor);
        $this->assertSame('posted', $action->fresh()->status);
        $this->assertNull($action->fresh()->journal_entry_id);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_reviewed_naira_tax_components_convert_separately_into_functional_currency(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 24)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $company->update(['base_currency' => 'USD']);
        $reviewer = $this->reviewer($company, $owner);
        $chart = $this->chart($company);
        $return = app(StatutoryTaxService::class)->save($company, $owner, [
            'profit_mode' => 'reviewed_ngn', 'reviewed_profit' => '100000.01', 'reviewed_depreciation' => '0',
            'conversion_reason' => 'Synthetic reviewed naira reconciliation',
        ] + $this->input());
        $request = $chart + ['posting_on' => '2026-05-31', 'reference' => 'Synthetic Finance currency workpaper',
            'exchange_rate' => '0.00070000', 'confirmed' => true];
        $this->postJson('/tax/calculations/'.$return->id.'/current-tax', ['exchange_rate' => '0.00000001'] + $request)->assertUnprocessable();
        $action = app(CurrentTaxPostings::class)->prepare($company, $owner, $return, $request);
        app(CurrentTaxPostings::class)->review($company, $reviewer, $action, [
            'decision' => 'approve', 'review_reference' => 'Synthetic independent currency review',
        ]);
        $action->refresh();
        $this->assertSame('USD', $action->currency);
        $this->assertSame(3000000, $action->cit_minor);
        $this->assertSame(400000, $action->levy_minor);
        $this->assertSame([0, 2100, 280], $action->journal->lines->pluck('credit_minor')->all());
        $this->assertSame([2380, 0, 0], $action->journal->lines->pluck('debit_minor')->all());
    }

    private function reviewer(Company $company, User $owner): User
    {
        $reviewer = User::create(['name' => 'Synthetic current-tax reviewer', 'username' => Str::random(15),
            'email' => Str::random(15).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($reviewer->id, ['status' => 'active']);
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic tax reviewer', 'slug' => 'synthetic_tax_posting_reviewer',
            'confirmed' => true, 'permissions' => ['tax.view', 'tax.manage', 'journals.post']]);
        $roles->assign($company, $owner, $reviewer, [$role->id]);

        return $reviewer;
    }

    private function signIn(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    private function chart(Company $company): array
    {
        $chart = [];
        foreach (CurrentTaxPostings::ACCOUNTS as $kind => $subtype) {
            $chart[$kind.'_account_id'] = Account::create(['company_id' => $company->id, 'code' => 'QA-'.$kind, 'name' => 'Synthetic '.$kind,
                'type' => $kind === 'expense' ? 'expense' : 'liability', 'normal_balance' => $kind === 'expense' ? 'debit' : 'credit',
                'subtype' => $subtype, 'active' => true])->id;
        }

        return $chart;
    }

    private function sale(Company $company, User $owner): void
    {
        $chart = Account::where('company_id', $company->id)->pluck('id', 'code');
        app(JournalService::class)->post($company->id, '2026-05-10', 'Synthetic trading revenue', [
            ['account_id' => $chart['1000'], 'debit_minor' => 1000000],
            ['account_id' => $chart['4000'], 'credit_minor' => 1000000],
        ], 'manual_journal', userId: $owner->id);
    }

    private function input(): array
    {
        return ['policy_version' => 'NG-CIT-2026-10-22-v1', 'period_start' => '2026-01-01', 'period_end' => '2026-05-31',
            'scope' => 'ordinary_resident_single_trade', 'turnover' => '200000000', 'fixed_assets' => '1000000', 'profit_mode' => 'ledger',
            'loss_brought_forward' => '0', 'allowance_brought_forward' => '0', 'franked_income' => '0', 'unrealised_net_gain' => '0',
            'adjustments' => [], 'assets' => [], 'confirmed' => true, 'loss_scope_confirmed' => true, 'calculation_uuid' => (string) Str::uuid()];
    }
}
