<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\DeferredTaxReview;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\DeferredTaxReviews;
use App\Services\FinancialStatementService;
use App\Services\JournalService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\RoleManagementService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class DeferredTaxTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_reviewed_schedule_keeps_asset_and_liability_gross_and_posts_only_the_change(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 24)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->reviewer($company, $owner);
        $accounts = $this->books($company, $owner);
        $input = $this->input($accounts);
        $this->postJson('/tax/deferred', array_replace($input, ['items' => array_replace($input['items'], [
            1 => array_replace($input['items'][1], ['recognized_amount' => '101']),
        ])]))->assertUnprocessable();
        $this->post('/tax/deferred', $input)->assertRedirect()->assertSessionHasNoErrors();
        $first = DeferredTaxReview::sole();
        $this->assertSame('pending', $first->status);
        $this->assertSame(3, JournalEntry::count());
        $this->assertSame([17000, 10000, 7000, 2100], array_values($first->items()->where('code', 'ASSET')->sole()
            ->only(['book_minor', 'tax_basis_minor', 'difference_minor', 'liability_minor'])));
        $this->postJson('/tax/deferred/'.$first->id.'/review', $this->decision())->assertUnprocessable();
        $this->login($company, $reviewer);
        $this->post('/tax/deferred/'.$first->id.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $first->refresh();
        $booked = $first->journal->load('lines')->toArray();
        $this->assertLine($first, $accounts['asset_account_id'], 1525, 0);
        $this->assertLine($first, $accounts['liability_account_id'], 0, 2250);
        $this->assertLine($first, $accounts['expense_account_id'], 575, 0);
        $this->assertLine($first, $accounts['oci_account_id'], 150, 0);
        $this->getJson('/tax/deferred/'.$first->id.'/download')->assertOk()->assertJsonPath('basis.target.expense.unrecognized', 1525);
        $statements = app(FinancialStatementService::class);
        $initial = $statements->incomeStatement($company->id, '2026-01-01', '2026-05-31');
        $this->assertSame(575, $initial['sections']['deferred_tax']['total_minor']);
        $this->assertSame(-150, $initial['sections']['deferred_tax_oci']['total_minor']);
        $this->assertSame($initial['profit_minor'] + 575, $initial['profit_before_tax_minor']);

        $this->login($company, $owner);
        $revised = $input;
        $revised['reported_on'] = '2026-06-15';
        $revised['items'][0]['tax_basis'] = '175.00';
        $revised['items'][0]['recognized_amount'] = '5.00';
        $revised['items'][0]['recognition_reference'] = 'Synthetic future taxable profits';
        $revised['items'][1]['recognized_amount'] = '0';
        $revised['items'][2]['tax_basis'] = '10.00';
        $revised['items'][3]['tax_basis'] = '0';
        $revised['items'][3]['recognized_amount'] = '';
        $missing = $revised;
        array_pop($missing['items']);
        $this->postJson('/tax/deferred', $missing)->assertUnprocessable();
        $this->post('/tax/deferred', $revised)->assertRedirect()->assertSessionHasNoErrors();
        $second = DeferredTaxReview::whereKeyNot($first->id)->sole();
        $this->login($company, $reviewer);
        $this->post('/tax/deferred/'.$second->id.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $second->refresh();
        $this->assertLine($second, $accounts['asset_account_id'], 0, 1375);
        $this->assertLine($second, $accounts['liability_account_id'], 2250, 0);
        $this->assertLine($second, $accounts['expense_account_id'], 0, 725);
        $this->assertLine($second, $accounts['oci_account_id'], 0, 150);
        $this->assertSame($booked, $first->fresh()->journal->load('lines')->toArray());
        $this->assertSame(5, JournalEntry::count());
        $balance = $statements->balanceSheet($company->id, '2026-06-15');
        $this->assertTrue($balance['balanced']);

        $this->login($company, $owner);
        $this->post('/tax/deferred', $revised)->assertRedirect()->assertSessionHasNoErrors();
        $unchanged = DeferredTaxReview::latest('id')->firstOrFail();
        $this->assertSame($second->id, $unchanged->prior_review_id);
        $this->login($company, $reviewer);
        $this->post('/tax/deferred/'.$unchanged->id.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($unchanged->fresh()->journal_entry_id);
        $this->assertSame(5, JournalEntry::count());

        Storage::fake('local');
        $archive = app(PrivateArtifacts::class)->absolute(app(CompanyExport::class)->create($company, $owner, 'company'));
        $inspector = app(PackageInspector::class);
        $manifest = $inspector->inspect($archive)['manifest'];
        $this->assertSame(3, $manifest['counts']['deferred_tax_reviews']);
        $this->assertSame(12, $manifest['counts']['deferred_tax_items']);
        $records = collect(iterator_to_array($inspector->rows($archive, $manifest)));
        $this->assertArrayNotHasKey('basis_reference', $records->firstWhere('entity', 'deferred_tax_items')['record']);
        $this->assertArrayNotHasKey('review_reference', $records->firstWhere('entity', 'deferred_tax_reviews')['record']);
    }

    public function test_approval_requires_current_posted_books_and_dedicated_accounts_are_guarded(): void
    {
        $this->travelTo(now()->setDate(2026, 6, 24)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->reviewer($company, $owner);
        $accounts = $this->books($company, $owner);
        $this->post('/tax/deferred', $this->input($accounts))->assertRedirect()->assertSessionHasNoErrors();
        $review = DeferredTaxReview::sole();
        $journals = app(JournalService::class);
        $journals->post($company->id, '2026-04-10', 'Synthetic correction to asset carrying amount', [
            ['account_id' => $accounts['fixed'], 'debit_minor' => 1000],
            ['account_id' => $accounts['capital'], 'credit_minor' => 1000],
        ], 'manual_journal', userId: $owner->id);
        $this->login($company, $reviewer);
        $this->postJson('/tax/deferred/'.$review->id.'/review', $this->decision())->assertUnprocessable();
        $this->assertSame('pending', $review->fresh()->status);
        $this->assertSame(4, JournalEntry::count());
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Use the reviewed deferred tax workflow');
        $journals->post($company->id, '2026-05-31', 'Synthetic bypass attempt', [
            ['account_id' => $accounts['asset_account_id'], 'debit_minor' => 100],
            ['account_id' => $accounts['expense_account_id'], 'credit_minor' => 100],
        ], 'manual_journal', userId: $owner->id);
    }

    private function books(Company $company, User $owner): array
    {
        $chart = Account::where('company_id', $company->id)->pluck('id', 'code');
        $journals = app(JournalService::class);
        foreach ([[20000, '1500', '3000'], [3000, '6100', '1510'], [10000, '6000', '2000']] as [$amount, $debit, $credit]) {
            $journals->post($company->id, '2026-05-01', 'Synthetic deferred tax source', [
                ['account_id' => $chart[$debit], 'debit_minor' => $amount],
                ['account_id' => $chart[$credit], 'credit_minor' => $amount],
            ], 'manual_journal', userId: $owner->id);
        }
        $accounts = ['fixed' => $chart['1500'], 'contra' => $chart['1510'], 'payable' => $chart['2000'], 'capital' => $chart['3000']];
        foreach (DeferredTaxReviews::ACCOUNTS as $kind => $subtype) {
            $accounts[$kind.'_account_id'] = Account::create(['company_id' => $company->id, 'code' => 'QA-'.$kind,
                'name' => 'Synthetic deferred '.$kind, 'subtype' => $subtype, 'type' => in_array($kind, ['oci', 'equity'], true) ? 'equity' : $kind,
                'normal_balance' => in_array($kind, ['asset', 'expense'], true) ? 'debit' : 'credit', 'active' => true])->id;
        }

        return $accounts;
    }

    private function input(array $accounts): array
    {
        $fields = ['authority' => 'Synthetic tax authority', 'rate_percent' => '30', 'basis_reference' => 'Synthetic enacted rate and tax workpaper',
            'attribution' => 'expense', 'exception' => false];
        $mapping = array_intersect_key($accounts, array_flip(array_map(fn ($kind) => $kind.'_account_id', array_keys(DeferredTaxReviews::ACCOUNTS))));

        return $mapping + ['reported_on' => '2026-05-31', 'reference' => 'Synthetic deferred tax workpaper', 'confirmed' => true, 'items' => [
            ['code' => 'ASSET', 'description' => 'Synthetic fixed asset', 'kind' => 'asset', 'source_account_id' => $accounts['fixed'],
                'source_offset_account_id' => $accounts['contra'], 'tax_basis' => '100.00'] + $fields,
            ['code' => 'PAYABLE', 'description' => 'Synthetic liability', 'kind' => 'liability', 'source_account_id' => $accounts['payable'],
                'tax_basis' => '0', 'recognized_amount' => '50.00', 'recognition_reference' => 'Synthetic recoverable amount'] + $fields,
            ['code' => 'OCI', 'description' => 'Synthetic OCI item', 'kind' => 'asset', 'carrying_amount' => '10.00',
                'tax_basis' => '5.00', 'attribution' => 'oci'] + $fields,
            ['code' => 'CREDIT', 'description' => 'Synthetic unused tax credit', 'kind' => 'credit',
                'tax_basis' => '0.50', 'recognized_amount' => '0.25', 'recognition_reference' => 'Synthetic recoverable credit'] + $fields,
        ]];
    }

    private function decision(): array
    {
        return ['decision' => 'approve', 'review_reference' => 'Synthetic independent deferred tax review', 'confirmed' => true];
    }

    private function assertLine(DeferredTaxReview $review, int $account, int $debit, int $credit): void
    {
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $review->journal_entry_id, 'account_id' => $account,
            'debit_minor' => $debit, 'credit_minor' => $credit]);
    }

    private function reviewer(Company $company, User $owner): User
    {
        $actor = User::create(['name' => 'Synthetic deferred tax reviewer', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($actor->id, ['status' => 'active']);
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic deferred tax reviewer', 'slug' => 'synthetic_deferred_tax_reviewer',
            'permissions' => ['tax.view', 'tax.manage', 'journals.post'], 'confirmed' => true]);
        $roles->assign($company, $owner, $actor, [$role->id]);

        return $actor;
    }

    private function login(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }
}
