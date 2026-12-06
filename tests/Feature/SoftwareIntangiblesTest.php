<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SoftwareIntangible;
use App\Models\User;
use App\Services\BusinessAnalysisService;
use App\Services\FinancialStatementService;
use App\Services\JournalService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\Portability\RestoreRecords;
use App\Services\SoftwareAssetLifecycle;
use App\Services\SoftwareIntangibles;
use App\Services\StatutoryTaxService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class SoftwareIntangiblesTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private function accounts(Company $company): array
    {
        $ids = [];
        foreach (SoftwareIntangibles::ACCOUNT_ROLES as $key => [$subtype, $type, $normal, $label]) {
            $ids[$key] = Account::create(['company_id' => $company->id, 'code' => 'QA-'.$subtype,
                'name' => $label, 'type' => $type, 'subtype' => $subtype, 'normal_balance' => $normal, 'active' => true])->id;
        }

        return $ids;
    }

    private function reviewer(Company $company, array $permissions = ['assets.view', 'assets.post', 'accounting.view']): User
    {
        $user = User::create(['name' => 'Software Finance reviewer', 'username' => Str::random(15),
            'email' => Str::random(15).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Software reviewer', 'slug' => Str::lower(Str::random(12))]);
        $role->permissions()->attach(Permission::whereIn('slug', $permissions)->pluck('id'));
        $company->users()->attach($user->id, ['status' => 'active']);
        $user->roles()->attach($role->id, ['company_id' => $company->id]);

        return $user;
    }

    private function signIn(User $actor, Company $company): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    private function cost(Company $company, User $actor, int $account, string $date, int $amount): JournalEntry
    {
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->value('id');

        return app(JournalService::class)->post($company->id, $date, 'Synthetic verified source', [
            ['account_id' => $account, 'debit_minor' => $amount], ['account_id' => $cash, 'credit_minor' => $amount],
        ], 'manual_journal', userId: $actor->id);
    }

    private function input(array $accounts, array $sources, bool $developed = false): array
    {
        if (! $developed) {
            unset($accounts['wip_account_id']);
        }

        return $accounts + ['origin' => $developed ? 'developed' : 'purchased', 'name' => 'Synthetic software platform',
            'reference' => 'QA-SOFTWARE-01', 'recognition_basis' => 'Documented control, measurable attributable costs and probable business benefits.',
            'available_on' => '2026-02-01', 'useful_life_months' => 12, 'source_line_ids' => $sources, 'cost_confirmed' => true]
            + ($developed ? ['criteria_met_on' => '2026-01-10', 'development_criteria' => array_fill_keys(array_keys(SoftwareIntangibles::DEVELOPMENT_CRITERIA), true)] : []);
    }

    private function review(): array
    {
        return ['decision' => 'approve', 'review_reference' => 'Synthetic independent decision and cost reconciliation', 'confirmed' => true];
    }

    private function lifecycleAsset(Company $company, User $owner, User $reviewer): SoftwareIntangible
    {
        $accounts = $this->accounts($company);
        $journal = $this->cost($company, $owner, $accounts['asset_account_id'], '2026-01-02', 36500);
        $asset = app(SoftwareIntangibles::class)->prepare($company, $owner, $this->input($accounts, [$journal->lines()->first()->id]));
        app(SoftwareIntangibles::class)->review($company, $asset, $reviewer, $this->review());

        return $asset->fresh();
    }

    private function lifecycleEvidence(string $kind, string $on, array $data = []): array
    {
        return $data + ['kind' => $kind, 'effective_on' => $on, 'evidence_reference' => 'QA-FINANCE-APPRAISAL',
            'assessment' => 'Synthetic evidence reviewed against changed conditions and the accounting period.', 'confirmed' => true];
    }

    private function impairmentAccounts(Company $company): array
    {
        return [
            'impairment_account_id' => Account::create(['company_id' => $company->id, 'code' => 'QA-ACIMP', 'name' => 'Accumulated software impairment',
                'type' => 'asset', 'subtype' => 'software_accum_impairment', 'normal_balance' => 'credit', 'active' => true])->id,
            'impairment_expense_id' => Account::create(['company_id' => $company->id, 'code' => 'QA-IMP', 'name' => 'Software impairment expense',
                'type' => 'expense', 'subtype' => 'software_impairment', 'normal_balance' => 'debit', 'active' => true])->id,
        ];
    }

    public function test_software_life_change_impairment_reversal_and_disposal_reconcile_without_rewriting_prior_journals(): void
    {
        Storage::fake('local');
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->reviewer($company);
        $asset = $this->lifecycleAsset($company, $owner, $reviewer);
        $lifecycle = app(SoftwareAssetLifecycle::class);
        $book = app(SoftwareIntangibles::class);
        $post = fn (string $on) => $book->amortise($company, $asset, $reviewer, ['posting_on' => $on, 'confirmed' => true]);
        $decide = function (array $proposal) use ($lifecycle, $company, $asset, $owner, $reviewer) {
            $action = $lifecycle->prepare($company, $asset, $owner, $proposal);
            $lifecycle->review($company, $asset, $action, $reviewer, $this->review());

            return $action->fresh();
        };

        self::assertSame(2800, $post('2026-02-28'));
        $original = $asset->amortisations()->sole()->journal_entry_id;
        $originalJournal = JournalEntry::with('lines')->findOrFail($original)->toArray();
        $life = $decide($this->lifecycleEvidence('life_change', '2026-03-01', ['remaining_life_months' => 12]));
        self::assertNull($life->journal_entry_id);
        self::assertSame('2027-03-01', $life->schedule_ends_on->toDateString());
        self::assertSame(12, $asset->fresh()->useful_life_months);
        self::assertSame(33700, $life->carrying_after_minor);
        $mappings = $this->impairmentAccounts($company);
        $impairment = $decide($this->lifecycleEvidence('impairment', '2026-03-01', $mappings + ['recoverable' => '200.00']));
        self::assertSame(13700, $impairment->impairment_after_minor);
        self::assertSame(20000, $impairment->carrying_after_minor);
        self::assertSame(13700, JournalEntry::findOrFail($impairment->journal_entry_id)->lines()
            ->where('account_id', $mappings['impairment_expense_id'])->sole()->debit_minor);
        self::assertSame(1699, $post('2026-03-31'));
        $reversal = $decide($this->lifecycleEvidence('reversal', '2026-04-01', ['recoverable' => '1000.00']));
        self::assertSame(30838, $reversal->unimpaired_before_minor);
        self::assertSame(30838, $reversal->carrying_after_minor);
        self::assertSame(1163, $reversal->impairment_after_minor);
        self::assertSame(12537, JournalEntry::findOrFail($reversal->journal_entry_id)->lines()
            ->where('account_id', $mappings['impairment_expense_id'])->sole()->credit_minor);
        $expense = Account::where('company_id', $company->id)->where('code', '6000')->sole();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->sole();
        $disposed = $decide($this->lifecycleEvidence('disposal', '2026-04-01', ['proceeds' => '200.00', 'cash_account_id' => $cash->id,
            'loss_account_id' => $expense->id]));
        self::assertSame('disposed', $asset->fresh()->status);
        self::assertSame('2026-04-01', $asset->fresh()->disposed_on->toDateString());
        self::assertSame(0, $disposed->carrying_after_minor);
        $journal = JournalEntry::findOrFail($disposed->journal_entry_id);
        self::assertSame(10838, $journal->lines()->where('account_id', $expense->id)->sole()->debit_minor);
        self::assertSame(1163, $journal->lines()->where('account_id', $mappings['impairment_account_id'])->sole()->debit_minor);
        self::assertSame($originalJournal, JournalEntry::with('lines')->findOrFail($original)->toArray());
        $reports = app(FinancialStatementService::class);
        self::assertSame(20000, $reports->cashFlow($company->id, '2026-04-01', '2026-04-01')['investing']);
        self::assertSame(0, collect(app(BusinessAnalysisService::class)->supplementary($company, '2026-01-01', '2026-04-01')['notes'])
            ->firstWhere('name', 'software_intangibles')['total_minor']);
        self::assertTrue($reports->balanceSheet($company->id, '2026-04-01')['balanced']);
        $archive = app(CompanyExport::class)->create($company, $owner, 'company');
        $path = app(PrivateArtifacts::class)->absolute($archive);
        $inspector = app(PackageInspector::class);
        $manifest = $inspector->inspect($path)['manifest'];
        self::assertSame(4, $manifest['counts']['software_asset_actions']);
        foreach ($inspector->rows($path, $manifest) as $item) {
            if (($item['record']['ref'] ?? null) === 'software_asset_actions:'.$disposed->id) {
                self::assertSame('journal_entries:'.$journal->id, $item['record']['journal_entry_id']);
                self::assertArrayNotHasKey('assessment', $item['record']);
                self::assertArrayNotHasKey('review_reference', $item['record']);
            }
        }
        $this->expectException(DomainException::class);
        $post('2026-04-02');
    }

    public function test_lifecycle_actions_require_a_current_cutoff_independent_review_and_open_period(): void
    {
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->reviewer($company);
        $asset = $this->lifecycleAsset($company, $owner, $reviewer);
        $url = '/assets/software/'.$asset->id;
        $input = $this->lifecycleEvidence('life_change', '2026-03-01', ['remaining_life_months' => 18]);
        $this->postJson($url.'/actions', $input)->assertUnprocessable();
        app(SoftwareIntangibles::class)->amortise($company, $asset, $reviewer, ['posting_on' => '2026-02-28', 'confirmed' => true]);
        $this->from($url)->post($url.'/actions', $input)->assertRedirect($url)->assertSessionHasNoErrors();
        $action = $asset->lifecycleActions()->sole();
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('pendingAction.id', $action->id)
            ->where('canReviewAction', false)->where('canPrepareAction', false));
        $this->postJson($url.'/actions', $input)->assertUnprocessable();
        $reviewUrl = $url.'/actions/'.$action->id.'/review';
        $this->postJson($reviewUrl, $this->review())->assertUnprocessable();
        $this->signIn($reviewer, $company);
        $this->postJson($url.'/amortise', ['posting_on' => '2026-03-01', 'confirmed' => true])->assertUnprocessable();
        $period = AccountingPeriod::where('company_id', $company->id)->where('starts_on', '2026-03-01')->sole();
        $period->update(['status' => 'locked']);
        $this->postJson($reviewUrl, $this->review())->assertUnprocessable();
        self::assertSame('pending', $action->fresh()->status);
        self::assertSame(2, JournalEntry::count());
        $this->from($url)->post($reviewUrl, ['decision' => 'decline'] + $this->review())->assertRedirect($url)->assertSessionHasNoErrors();
        self::assertSame('declined', $action->fresh()->status);
        $period->update(['status' => 'open']);
        self::assertSame(3100, app(SoftwareIntangibles::class)->amortise($company, $asset, $reviewer, ['posting_on' => '2026-03-31', 'confirmed' => true]));
    }

    public function test_purchased_software_links_the_existing_cost_and_posts_only_amortisation(): void
    {
        [$company, $owner] = $this->companyFixture();
        $accounts = $this->accounts($company);
        $source = $this->cost($company, $owner, $accounts['asset_account_id'], '2026-01-02', 36500);
        $line = $source->lines()->where('account_id', $accounts['asset_account_id'])->sole();
        $this->get('/assets/software')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Assets/Software')
            ->where('candidates.0.id', $line->id)->where('canPrepare', true));
        $this->post('/assets/software', $this->input($accounts, [$line->id]))->assertRedirect()->assertSessionHasNoErrors();
        $asset = SoftwareIntangible::sole();
        $url = '/assets/software/'.$asset->id;
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('asset.status', 'pending')->where('canReview', false));
        $this->postJson($url.'/review', $this->review())->assertUnprocessable();
        $this->signIn($this->reviewer($company), $company);
        $this->from($url)->post($url.'/review', $this->review())->assertRedirect($url)->assertSessionHasNoErrors();
        self::assertSame('active', $asset->fresh()->status);
        self::assertNull($asset->fresh()->recognition_journal_id);
        self::assertSame($line->id, (int) $asset->costs()->sole()->claimed_line_id);
        self::assertSame(1, JournalEntry::count());

        $this->postJson($url.'/amortise', ['posting_on' => '2026-01-31', 'confirmed' => true])->assertUnprocessable();
        foreach (['2026-02-28', '2026-02-28', '2026-03-31'] as $date) {
            $this->from($url)->post($url.'/amortise', ['posting_on' => $date, 'confirmed' => true])->assertRedirect($url)->assertSessionHasNoErrors();
        }
        self::assertSame(5900, $asset->fresh()->amortised_minor);
        self::assertSame([2800, 3100], $asset->amortisations()->orderBy('posting_on')->pluck('amount_minor')->map(fn ($value) => (int) $value)->all());
        self::assertSame(3, JournalEntry::count());
        $statements = app(FinancialStatementService::class);
        self::assertSame(-36500, $statements->cashFlow($company->id, '2026-01-01', '2026-03-31')['investing']);
        self::assertTrue($statements->balanceSheet($company->id, '2026-03-31')['balanced']);
        $analysis = app(BusinessAnalysisService::class)->supplementary($company, '2026-01-01', '2026-03-31');
        $notes = collect($analysis['notes'])->keyBy('name');
        self::assertSame(30600, $notes['software_intangibles']['total_minor']);
        self::assertSame(0, $notes['property_plant_equipment']['total_minor']);

        $tax = app(StatutoryTaxService::class);
        $taxInput = ['policy_version' => 'NG-CIT-2026-10-22-v1', 'period_start' => '2026-01-01', 'period_end' => '2026-03-31',
            'scope' => 'ordinary_resident_single_trade', 'turnover' => '0', 'fixed_assets' => '0', 'profit_mode' => 'ledger',
            'loss_brought_forward' => '0', 'allowance_brought_forward' => '0', 'franked_income' => '0', 'unrealised_net_gain' => '0',
            'adjustments' => [], 'assets' => [], 'confirmed' => true, 'loss_scope_confirmed' => true];
        try {
            $tax->calculate($company, $taxInput);
            self::fail('Tax review accepted software amortisation without a treatment reference.');
        } catch (DomainException $error) {
            self::assertStringContainsString('reviewed tax treatment', $error->getMessage());
        }
        $report = $tax->calculate($company, ['software_treatment_reference' => 'Synthetic Finance reconciliation',
            'adjustments' => [['kind' => 'add_back', 'label' => 'Synthetic software treatment', 'amount' => '59.00']]] + $taxInput);
        self::assertSame(5900, $report['book_software_amortisation_minor']);
        self::assertSame(0, $report['depreciation_add_back_minor']);
        self::assertSame(5900, $report['other_add_back_minor']);
        self::assertSame(0, $report['adjusted_profit_minor']);
    }

    public function test_development_costs_require_eligibility_and_open_period_and_cannot_be_claimed_twice(): void
    {
        [$company, $owner] = $this->companyFixture();
        $accounts = $this->accounts($company);
        $wip = $accounts['wip_account_id'];
        $preCriteria = $this->cost($company, $owner, $wip, '2026-01-09', 1200)->lines()->where('account_id', $wip)->sole();
        $eligible = $this->cost($company, $owner, $wip, '2026-01-22', 36500);
        $line = $eligible->lines()->where('account_id', $wip)->sole();
        $research = Account::where('company_id', $company->id)->where('code', '6000')->sole();
        $expensed = $this->cost($company, $owner, $research->id, '2026-01-22', 3000)->lines()->where('account_id', $research->id)->sole();
        $this->postJson('/assets/software', $this->input($accounts, [$preCriteria->id], true))->assertUnprocessable();
        $this->postJson('/assets/software', $this->input($accounts, [$expensed->id], true))->assertUnprocessable();
        $input = $this->input($accounts, [$line->id], true);
        $unqualified = $input;
        $unqualified['development_criteria']['benefits'] = false;
        $this->postJson('/assets/software', $unqualified)->assertUnprocessable()->assertJsonValidationErrors('development_criteria.benefits');
        self::assertSame(0, SoftwareIntangible::count());

        $service = app(SoftwareIntangibles::class);
        $first = $service->prepare($company, $owner, $input);
        $second = $service->prepare($company, $owner, $input);
        $reviewer = $this->reviewer($company);
        $this->signIn($reviewer, $company);
        $period = AccountingPeriod::where('company_id', $company->id)->where('starts_on', '2026-02-01')->sole();
        $period->update(['status' => 'locked']);
        $this->postJson('/assets/software/'.$first->id.'/review', $this->review())->assertUnprocessable();
        self::assertSame('pending', $first->fresh()->status);
        self::assertNull($first->costs()->sole()->claimed_line_id);
        self::assertSame(3, JournalEntry::count());
        $period->update(['status' => 'open']);
        $service->review($company, $first, $reviewer, $this->review());
        $journal = JournalEntry::findOrFail($first->fresh()->recognition_journal_id);
        self::assertSame(SoftwareIntangibles::RECOGNITION, $journal->source_type);
        self::assertSame(36500, $journal->lines()->where('account_id', $wip)->sole()->credit_minor);
        self::assertSame(36500, $journal->lines()->where('account_id', $accounts['asset_account_id'])->sole()->debit_minor);
        $this->postJson('/assets/software/'.$second->id.'/review', $this->review())->assertUnprocessable();
        self::assertSame('pending', $second->fresh()->status);
        self::assertSame(4, JournalEntry::count());
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('software asset uses this cost');
        app(JournalService::class)->reverse($eligible, '2026-02-02', 'Synthetic reversal cause', $owner->id);
    }

    public function test_control_accounts_tenant_and_permissions_are_enforced(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$foreign, $foreignOwner] = $this->companyFixture();
        $local = $this->accounts($company);
        $foreignAccounts = $this->accounts($foreign);
        $foreignSource = $this->cost($foreign, $foreignOwner, $foreignAccounts['asset_account_id'], '2026-01-02', 25000);
        $this->signIn($owner, $company);
        $this->postJson('/assets/software', $this->input($local, [$foreignSource->lines()->first()->id]))->assertUnprocessable();
        $asset = app(SoftwareIntangibles::class)->prepare($foreign, $foreignOwner, $this->input($foreignAccounts, [$foreignSource->lines()->first()->id]));
        $this->get('/assets/software/'.$asset->id)->assertNotFound();
        $this->postJson('/assets/software/'.$asset->id.'/review', $this->review())->assertNotFound();
        $reader = $this->reviewer($company, ['assets.view', 'assets.manage']);
        $this->signIn($reader, $company);
        $this->get('/assets/software')->assertOk()->assertInertia(fn (Assert $page) => $page->where('canPrepare', false)->has('candidates', 0));
        $this->postJson('/assets/software', $this->input($local, [$foreignSource->lines()->first()->id]))->assertForbidden();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('authorised software asset');
        $this->cost($company, $owner, $local['expense_account_id'], '2026-01-02', 25000);
    }

    public function test_company_zip_retains_recorded_cost_and_amortisation_links_for_inspection(): void
    {
        Storage::fake('local');
        [$company, $owner] = $this->companyFixture();
        $accounts = $this->accounts($company);
        $journal = $this->cost($company, $owner, $accounts['asset_account_id'], '2026-01-02', 36500);
        $line = $journal->lines()->where('account_id', $accounts['asset_account_id'])->sole();
        $service = app(SoftwareIntangibles::class);
        $asset = $service->prepare($company, $owner, $this->input($accounts, [$line->id]));
        $reviewer = $this->reviewer($company);
        $service->review($company, $asset, $reviewer, $this->review());
        $service->amortise($company, $asset, $reviewer, ['posting_on' => '2026-02-28', 'confirmed' => true]);
        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $path = app(PrivateArtifacts::class)->absolute($artifact);
        $inspector = app(PackageInspector::class);
        $manifest = $inspector->inspect($path)['manifest'];
        $rows = [];
        foreach ($inspector->rows($path, $manifest) as $row) {
            $rows[$row['record']['ref']] = $row;
        }
        $cost = collect($rows)->firstWhere('entity', 'software_intangible_costs')['record'];
        $amortisation = collect($rows)->firstWhere('entity', 'software_amortisations')['record'];
        $software = $rows[$cost['software_intangible_id']]['record'];
        self::assertSame('journal_lines:'.$line->id, $cost['claimed_line_id']);
        self::assertSame(36500, $software['cost_minor']);
        self::assertSame(2800, $software['amortised_minor']);
        self::assertArrayNotHasKey('recognition_basis', $software);
        self::assertSame($amortisation['ref'], $rows[$amortisation['journal_entry_id']]['record']['source_id']);
        [$target, $actor] = $this->companyFixture();
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('managed backup');
        app(RestoreRecords::class)->units($target, $actor, 'historical', $manifest, $rows, [$amortisation['journal_entry_id'] => 'new']);
    }
}
