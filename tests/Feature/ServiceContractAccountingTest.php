<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\ContractAmendment;
use App\Models\ContractAdvanceReview;
use App\Models\ContractFulfilmentReview;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\ServiceContract;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\AnnualFinancialBudget;
use App\Services\ContractFulfilment;
use App\Services\DocumentService;
use App\Services\JournalService;
use App\Services\PaymentService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\ProjectProfitability;
use App\Services\ProjectService;
use App\Services\QuickTransactionService;
use App\Services\RoleManagementService;
use App\Services\TransactionCorrectionService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class ServiceContractAccountingTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_reviewed_customer_advances_are_applied_without_counting_cash_or_contract_funding_twice(): void
    {
        [$company, $owner, $reviewer, $project, $contract] = $this->fixture(advanceReview: true);
        $this->activate($company, $owner, $reviewer, $contract);
        $path = '/service-contracts/'.$contract->id.'/advances';
        $receipt = app(PaymentService::class)->post($company->id, ['direction' => 'receipt', 'currency' => 'NGN', 'exchange_rate' => '1',
            'payment_date' => '2026-11-20', 'amount_minor' => 8000, 'cash_account_id' => $this->account($company, '1000')->id,
            'contact_id' => $project->contact_id, 'reference' => 'QA bank credit'], $owner->id);
        $original = $receipt->fresh('allocations')->toArray();
        $source = JournalEntry::where('source_type', 'payment')->where('source_id', $receipt->id)->sole();
        $sourceSnapshot = $source->fresh('lines')->toArray();
        $prepare = function (array $input, string $date) use ($path, $company, $owner, $reviewer): ContractAdvanceReview {
            $this->useAccount($company, $owner);
            $response = $this->post($path, $input + ['posting_on' => $date, 'reference' => 'QA receipt evidence '.$input['kind'],
                'reason' => 'Verified allocation against the signed service agreement', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()]);
            $response->assertRedirect()->assertSessionHasNoErrors();
            $row = ContractAdvanceReview::where('status', 'pending')->sole();
            $url = $path.'/'.$row->id.'/review';
            $this->postJson($url, $this->decision())->assertForbidden();
            $this->useAccount($company, $reviewer);
            $this->post($url, $this->decision())->assertRedirect()->assertSessionHasNoErrors();
            $this->useAccount($company, $owner);

            return $row->fresh();
        };
        $assigned = $prepare(['kind' => 'assign', 'payment_id' => $receipt->id, 'amount' => '80.00'], '2026-11-20');
        $this->assertSame(8000, $contract->fresh()->advance_minor);
        $this->assertPositions($company, 0, 0, -8000, 0, 0);
        $this->assertSame(8000, app(ProjectService::class)->actuals($project, '2026-11-20')['collected_base_minor']);
        $this->get('/reports/contract-revenue?view=deferred&as_of=2026-11-20')->assertInertia(fn (Assert $page) => $page
            ->where('report.reconciles', true)->where('report.months.11.advance_effect_minor', 8000)->where('rows.data.0.advance_minor', 8000));
        $this->recognize($company, $owner, $reviewer, $contract, '2026-11-21', '20');
        $this->assertPositions($company, 0, 0, -4000, -4000, 0);
        $released = $prepare(['kind' => 'release', 'parent_id' => $assigned->id, 'amount' => '10.00'], '2026-11-22');
        $this->assertSame('posted', $released->status);
        $this->assertSame(7000, $contract->fresh()->advance_minor);

        $service = app(DocumentService::class);
        $tax = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->sole();
        $invoice = $service->create($company->id, ['type' => 'invoice', 'issue_date' => '2026-11-23', 'currency' => 'NGN', 'exchange_rate' => '1',
            'contact_mode' => 'existing', 'contact_id' => $project->contact_id, 'project_id' => $project->id, 'service_contract_id' => $contract->id,
            'lines' => [['description' => 'Contract consideration', 'quantity' => '1', 'unit_price_minor' => 30000, 'tax_code_id' => $tax->id]]], $owner->id);
        try {
            $service->post($invoice, $owner->id);
            $this->fail('Full billing posted without accounting for the advance already assigned to this agreement.');
        } catch (DomainException $failure) {
            $this->assertStringContainsString('Reserve the applicable advance', $failure->getMessage());
        }
        $reservation = $prepare(['kind' => 'apply', 'parent_id' => $assigned->id, 'invoice_id' => $invoice->id, 'amount' => '70.00'], '2026-11-23');
        $this->assertSame('reserved', $reservation->status);
        $this->assertNull($reservation->journal_entry_id);
        $this->get('/documents/view/'.$invoice->id)->assertInertia(fn (Assert $page) => $page->where('reservedAdvanceMinor', 7000));
        $this->get($path)->assertInertia(fn (Assert $page) => $page->component('Contracts/Advances')->where('contract.advance_minor', 7000));
        $posted = $service->post($invoice, $owner->id);
        $this->assertSame(32250, $posted->total_minor);
        $this->assertSame(25250, $posted->balance_minor);
        $this->assertSame(7000, $posted->metadata['contract_advance_applied_minor']);
        $this->assertSame('posted', $reservation->fresh()->status);
        $this->assertSame(0, $contract->fresh()->advance_minor);
        $this->assertPositions($company, 25250, 0, -26000, -4000, -2250);

        $prepare(['kind' => 'reverse', 'parent_id' => $reservation->id, 'amount' => '20.00'], '2026-11-24');
        $this->assertSame(27250, $posted->fresh()->balance_minor);
        $this->postJson($path, ['kind' => 'settle', 'payment_id' => $receipt->id, 'invoice_id' => $invoice->id, 'amount' => '25.00',
            'posting_on' => '2026-11-23', 'reference' => 'QA backdated allocation', 'reason' => 'Attempt to use the later released amount',
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable()
            ->assertJsonPath('message', 'Use a date on or after the latest posted assignment or correction for this receipt.');
        $prepare(['kind' => 'settle', 'payment_id' => $receipt->id, 'invoice_id' => $invoice->id, 'amount' => '25.00'], '2026-11-25');
        $this->assertSame(24750, $posted->fresh()->balance_minor);
        $this->assertSame(7500, $posted->fresh()->metadata['contract_advance_applied_minor']);
        $this->assertPositions($company, 24750, 0, -26000, -4000, -2250);
        $this->assertSame(7500, app(ProjectService::class)->actuals($project, '2026-11-25')['collected_base_minor']);
        $this->assertSame($original, $receipt->fresh('allocations')->toArray());
        $this->assertSame($sourceSnapshot, $source->fresh('lines')->toArray());
        $archive = $this->companyArchive($company, $owner);
        $this->assertSame(5, $archive->where('entity', 'contract_advance_reviews')->count());
    }

    public function test_contract_cost_reviews_preserve_the_source_and_reconcile_transfer_and_recoverability(): void
    {
        [$company, $owner, $reviewer, $project, $contract] = $this->fixture();
        $this->activate($company, $owner, $reviewer, $contract);
        $path = '/service-contracts/'.$contract->id.'/costs';
        $this->post($path.'/account', ['code' => '1265', 'reference' => 'QA-APPROVED-COSTS', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $expense = $this->account($company, '5000');
        $cash = $this->account($company, '1000');
        $source = app(QuickTransactionService::class)->post($company->id, ['type' => 'expense', 'project_id' => $project->id,
            'currency' => 'NGN', 'exchange_rate' => '1', 'transaction_date' => '2026-11-20', 'subtotal_minor' => 10000,
            'cash_account_id' => $cash->id, 'category_account_id' => $expense->id, 'description' => 'Synthetic setup work'], $owner->id);
        $original = JournalEntry::where('source_type', 'quick_transaction')->where('source_id', $source->id)->sole();
        $before = $original->fresh('lines')->toArray();
        $origin = $original->lines()->where('account_id', $expense->id)->sole();
        $obligation = $contract->obligations()->firstOrFail();
        $this->get($path)->assertInertia(fn (Assert $page) => $page->component('Contracts/FulfilmentCosts')
            ->where('candidates.0.id', $origin->id)->where('position.carrying', 0));
        $request = fn (string $kind, int $day, array $input) => $input + ['kind' => $kind, 'posting_on' => '2026-11-'.$day,
            'reference' => 'QA-COST-'.$day, 'basis' => 'Reviewed direct setup cost and documented service transfer evidence',
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
        $postCost = function (array $payload) use ($company, $owner, $reviewer, $path): ContractFulfilmentReview {
            $this->useAccount($company, $owner);
            $this->post($path, $payload)->assertRedirect()->assertSessionHasNoErrors();
            $record = ContractFulfilmentReview::where('status', 'pending')->sole();
            $this->postJson($path.'/'.$record->id.'/review', $this->decision())->assertForbidden();
            $this->useAccount($company, $reviewer);
            $this->post($path.'/'.$record->id.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
            $this->useAccount($company, $owner);

            return $record->fresh();
        };
        $line = ['obligation_id' => $obligation->id, 'source_line_id' => $origin->id];
        $this->postJson($path, $request('capitalise', 21, ['amount' => '100.01'] + $line))->assertUnprocessable();
        $cap = $postCost($request('capitalise', 21, ['amount' => '60.00'] + $line));
        $this->assertSame(6000, $cap->carrying_minor);
        $this->postJson($path, $request('capitalise', 21, ['amount' => '40.01'] + $line))->assertUnprocessable();
        $this->assertDatabaseHas('journal_lines', ['journal_entry_id' => $cap->journal_entry_id, 'account_id' => $expense->id, 'credit_minor' => 6000]);
        $this->assertSame(4000, app(ProjectService::class)->actuals($project, '2026-11-21')['cost_minor']);
        $budgetService = app(AnnualFinancialBudget::class);
        $year = FiscalYear::where('company_id', $company->id)->whereDate('starts_on', '<=', '2026-11-21')->whereDate('ends_on', '>=', '2026-11-21')->sole();
        $budget = $budgetService->record($company, $owner, ['fiscal_year_id' => $year->id, 'project_id' => $project->id,
            'account_id' => $expense->id, 'amount' => '150.00', 'reference' => 'QA budget approval']);
        $this->assertSame(10000, $budgetService->usage($company, $budget, $year->starts_on->toDateString(), '2026-11-21', '2026-11-21')['actual_minor']);
        $corrections = app(TransactionCorrectionService::class);
        try {
            $corrections->reverse($source, $owner, '2026-11-22', 'Correct the original setup spend');
            $this->fail('The expense could be reversed while its contract cost remained open.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('Resolve the linked contract cost reviews', $error->getMessage());
        }

        $asset = ['capitalisation_id' => $cap->id];
        $this->assertSame(4500, $postCost($request('amortise', 22, ['transfer_percent' => '25'] + $asset))->carrying_minor);
        $this->assertSame(3000, $postCost($request('recoverability', 23, ['amount' => '30.00'] + $asset))->carrying_minor);
        $this->assertSame(2000, $postCost($request('amortise', 24, ['transfer_percent' => '50'] + $asset))->carrying_minor);
        $this->assertSame(3000, $postCost($request('recoverability', 25, ['amount' => '40.00'] + $asset))->carrying_minor);
        $this->get($path.'?as_of=2026-11-24')->assertInertia(fn (Assert $page) => $page->where('position.carrying', 2000)
            ->where('position.ledger', 2000)->where('position.amortised', 2500)->where('position.losses', 1500));
        $this->assertSame(0, $postCost($request('amortise', 26, ['transfer_percent' => '100'] + $asset))->carrying_minor);
        $this->assertSame(10000, app(ProjectService::class)->actuals($project, '2026-11-26')['cost_minor']);
        try {
            $corrections->reverse($source, $owner, '2026-11-25', 'Correct the original setup spend');
            $this->fail('A source reversal could precede the last related cost posting.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('Resolve the linked contract cost reviews', $error->getMessage());
        }
        $this->assertSame('posted', $corrections->reverse($source, $owner, '2026-11-27', 'Correct the original setup spend')->status);
        $this->assertSame($before, $original->fresh('lines')->toArray());
        $this->assertSame(0, (int) DB::table('journal_lines')->where('account_id', $this->account($company, '1265')->id)->selectRaw('SUM(debit_minor - credit_minor) AS net')->value('net'));
        $this->assertSame(6, JournalEntry::where('source_type', ContractFulfilment::SOURCE)->count());
        $archive = $this->companyArchive($company, $owner);
        $this->assertSame(6, $archive->where('entity', 'contract_fulfilment_reviews')->count());
    }

    public function test_reviewed_performance_and_billing_cross_contract_balances_without_reposting_receivables_or_vat(): void
    {
        [$company, $owner, $reviewer, $project, $contract] = $this->fixture();
        $url = '/service-contracts/'.$contract->id;
        $this->postJson($url.'/review', $this->decision())->assertForbidden();
        $this->useAccount($company, $reviewer);
        $this->post($url.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('journal_entries', 0);
        $this->useAccount($company, $owner);

        $advance = $this->billed($company, $owner, $project, '2026-11-20', 6000);
        $this->assertPositions($company, 6450, 0, -6000, 0, -450);
        $this->recognize($company, $owner, $reviewer, $contract, '2026-11-21', '50');
        $this->assertPositions($company, 6450, 4000, 0, -10000, -450);
        $next = $this->billed($company, $owner, $project, '2026-11-22', 10000);
        $this->assertPositions($company, 17200, 0, -6000, -10000, -1200);
        $this->billed($company, $owner, $project, '2026-11-23', 2000, $next);
        $this->assertPositions($company, 15050, 0, -4000, -10000, -1050);

        app(PaymentService::class)->post($company->id, ['direction' => 'receipt', 'currency' => 'NGN', 'exchange_rate' => '1',
            'payment_date' => '2026-11-24', 'amount_minor' => 6450, 'cash_account_id' => $this->account($company, '1000')->id,
            'contact_id' => $project->contact_id, 'allocations' => [['document_id' => $advance->id, 'document_amount_minor' => 6450, 'payment_amount_minor' => 6450]]], $owner->id);
        $this->assertSame('paid', $advance->fresh()->status);
        $this->assertPositions($company, 8600, 0, -4000, -10000, -1050);
        $this->recognize($company, $owner, $reviewer, $contract, '2026-11-25', '35');
        $this->assertPositions($company, 8600, 0, -7000, -7000, -1050);
        $this->recognize($company, $owner, $reviewer, $contract, '2026-11-26', '100', 1);
        $this->assertPositions($company, 8600, 3000, 0, -17000, -1050);
        $actuals = app(ProjectService::class);
        $this->assertSame(0, $actuals->actuals($project, '2026-11-20')['revenue_minor']);
        $this->assertSame(10000, $actuals->actuals($project, '2026-11-21')['revenue_minor']);
        $this->assertSame(17000, $actuals->actuals($project, '2026-11-26')['revenue_minor']);
        $margin = app(ProjectProfitability::class)->report($company->id, '2026-11-22', '2026-11-26');
        $this->assertSame(7000, $margin['projects'][0]['revenue_minor']);
        $this->assertSame(7000, $margin['clients'][0]['revenue_minor']);
        $this->get($url.'?as_of=2026-11-20')->assertInertia(fn (Assert $page) => $page->where('position.liability', 6000)
            ->where('position.asset', 0)->where('position.earned', 0)->where('position.billed', 6000));
        $this->get('/service-contracts')->assertInertia(fn (Assert $page) => $page->where('position.asset', 3000)->where('position.asset_ledger', 3000)
            ->where('position.liability', 0)->where('position.liability_ledger', 0));
        $this->get('/reports/contract-revenue?view=deferred&as_of=2026-11-25')->assertInertia(fn (Assert $page) => $page
            ->component('Reports/ContractRevenue')->has('report.months', 12)->where('report.reconciles', true)
            ->where('report.months.11.invoiced_minor', 16000)->where('report.months.11.credits_minor', 2000)
            ->where('report.months.11.earned_minor', 7000)->where('report.months.11.billing_effect_minor', 10000)
            ->where('report.months.11.recognition_effect_minor', -3000)->where('report.months.11.closing_minor', 7000)
            ->where('report.deferred_ledger_minor', 7000)->where('rows.data.0.billed_minor', 14000)->where('rows.data.0.remaining_minor', 23000));
        Storage::fake('local');
        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $path = app(PrivateArtifacts::class)->absolute($artifact);
        $manifest = app(PackageInspector::class)->inspect($path)['manifest'];
        $rows = collect(iterator_to_array(app(PackageInspector::class)->rows($path, $manifest)));
        $this->assertSame(6, $rows->where('entity', 'contract_movements')->count());
        $this->assertTrue($rows->firstWhere('entity', 'business_documents')['record']['metadata']['contract_billing']);
    }

    public function test_stale_recognition_milestone_rules_and_protected_journals_fail_safely(): void
    {
        [$company, $owner, $reviewer, $project, $contract] = $this->fixture();
        $url = '/service-contracts/'.$contract->id;
        try {
            $this->billed($company, $owner, $project, '2026-11-20', 6000);
            $this->fail('Pending agreements must not let linked sales post to ordinary income.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('pending service contract', $error->getMessage());
        }
        $this->useAccount($company, $reviewer);
        $this->post($url.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $this->postJson($url.'/performance', $this->performance($contract, '2026-11-22', '50', 1))->assertUnprocessable();
        $this->post($url.'/performance', $this->performance($contract, '2026-11-22', '50'))->assertRedirect()->assertSessionHasNoErrors();
        $pending = $contract->movements()->where('kind', 'recognition')->sole();
        $this->billed($company, $owner, $project, '2026-11-22', 5000);
        $this->useAccount($company, $reviewer);
        $this->postJson($url.'/performance/'.$pending->id.'/review', $this->decision())->assertUnprocessable();
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertDatabaseCount('journal_entries', 1);
        try {
            app(QuickTransactionService::class)->post($company->id, ['type' => 'income', 'project_id' => $project->id, 'currency' => 'NGN',
                'transaction_date' => '2026-11-22', 'subtotal_minor' => 1000, 'cash_account_id' => $this->account($company, '1000')->id,
                'category_account_id' => $this->account($company, '4000')->id, 'description' => 'Direct project bypass'], $owner->id);
            $this->fail('Direct project income must stay outside this billing workflow.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('Use contract billing', $error->getMessage());
        }
        try {
            app(JournalService::class)->post($company->id, '2026-11-22', 'Manual contract control override', [
                ['account_id' => $this->account($company, '1255')->id, 'debit_minor' => 100],
                ['account_id' => $this->account($company, '4000')->id, 'credit_minor' => 100],
            ], 'manual_journal', null, $owner->id);
            $this->fail('Manual entries cannot reach the controlled contract account.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('dedicated contract accounts', $error->getMessage());
        }
        $this->companyFixture();
        $this->get($url)->assertNotFound();
    }

    public function test_waterfall_carries_opening_deferrals_and_discloses_an_unlinked_posted_movement(): void
    {
        [$company, $owner, $reviewer, $project, $contract] = $this->fixture();
        $url = '/service-contracts/'.$contract->id;
        $this->useAccount($company, $reviewer);
        $this->post($url.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
        $this->billed($company, $owner, $project, '2026-11-20', 12000);
        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00:00 Africa/Lagos'));
        $this->recognize($company, $owner, $reviewer, $contract, '2026-12-01', '50');
        $this->travelTo(CarbonImmutable::parse('2027-11-28 12:00:00 Africa/Lagos'));
        $path = '/reports/contract-revenue?view=deferred&as_of=2027-11-28';
        $this->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page->where('report.from', '2026-12-01')
            ->where('report.months.0.opening_minor', 12000)->where('report.months.0.earned_minor', 10000)
            ->where('report.months.0.recognition_effect_minor', -10000)->where('report.months.0.closing_minor', 2000)
            ->where('report.months.11.opening_minor', 2000)->where('report.reconciles', true)
            ->where('report.unverified_movements', 0)->where('report.deferred_ledger_minor', 2000));
        $this->getJson('/reports/contract-revenue?view=deferred&as_of=2027-12-02')->assertUnprocessable();
        $movement = $contract->movements()->where('kind', 'recognition')->sole();
        $movement->update(['journal_entry_id' => null]);
        $this->get($path)->assertInertia(fn (Assert $page) => $page->where('report.reconciles', false)
            ->where('report.unverified_movements', 1)->where('report.months.0.deferred_difference_minor', 10000)
            ->where('report.deferred_minor', 12000)->where('report.deferred_ledger_minor', 2000));
        $this->assertDatabaseCount('journal_entries', 2);
        $this->companyFixture();
        $this->get($path)->assertInertia(fn (Assert $page) => $page->where('report', null)->where('rows.total', 0));
    }

    public function test_catch_up_posts_only_the_reviewed_difference_and_retains_original_transactions(): void
    {
        [$company, $owner, $reviewer, $project, $contract] = $this->fixture();
        $this->activate($company, $owner, $reviewer, $contract);
        $this->billed($company, $owner, $project, '2026-11-20', 11000);
        $this->recognize($company, $owner, $reviewer, $contract, '2026-11-21', '50');
        $originalEntries = DB::table('journal_entries')->orderBy('id')->get()->all();
        $originalLines = DB::table('journal_lines')->orderBy('id')->get()->all();
        $this->assertPositions($company, 11825, 0, -1000, -10000, -825);
        $payload = ['kind' => 'catch_up', 'changes' => [['obligation_id' => $contract->obligations()->firstOrFail()->id, 'amount' => '260.00']]];
        $amendment = $this->amend($contract, '2026-11-22', $payload);
        $reviewUrl = '/service-contracts/'.$contract->id.'/amendments/'.$amendment->id.'/review';
        $this->postJson($reviewUrl, $this->decision())->assertForbidden();
        $this->assertDatabaseCount('journal_entries', 2);
        $this->useAccount($company, $reviewer);
        $this->get('/service-contracts/'.$contract->id)->assertInertia(fn (Assert $page) => $page
            ->where('amendments.data.0.canReview', true)->where('amendments.data.0.adjustment_minor', 3000));
        $this->post($reviewUrl, $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($reviewUrl, $this->decision())->assertUnprocessable();
        $this->assertSame(36000, $contract->fresh()->price_minor);
        $this->assertPositions($company, 11825, 2000, 0, -13000, -825);
        $this->assertDatabaseHas('contract_movements', ['contract_amendment_id' => $amendment->id, 'kind' => 'recognition',
            'status' => 'posted', 'amount_minor' => 3000, 'asset_delta_minor' => 2000, 'liability_delta_minor' => -1000]);

        $this->useAccount($company, $owner);
        $stale = $this->amend($contract, '2026-11-25', ['changes' => [
            ['obligation_id' => $contract->obligations()->firstOrFail()->id, 'amount' => '240.00'],
        ]] + $payload);
        $this->billed($company, $owner, $project, '2026-11-24', 1000);
        $this->useAccount($company, $reviewer);
        $staleUrl = '/service-contracts/'.$contract->id.'/amendments/'.$stale->id.'/review';
        $this->postJson($staleUrl, $this->decision())->assertUnprocessable()->assertJsonFragment([
            'message' => 'The contract, billing or performance changed. Decline this amendment and prepare a new one.',
        ]);
        $this->post($staleUrl, ['decision' => 'decline', 'confirmed' => true, 'note' => 'Billing changed.'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('journal_entries', 4);
        $this->assertEquals($originalEntries, DB::table('journal_entries')->orderBy('id')->limit(count($originalEntries))->get()->all());
        $this->assertEquals($originalLines, DB::table('journal_lines')->orderBy('id')->limit(count($originalLines))->get()->all());
        $this->assertPositions($company, 12900, 1000, 0, -13000, -900);
        $this->assertSame(2, $this->companyArchive($company, $owner)->where('entity', 'contract_amendments')->count());
    }

    public function test_distinct_remaining_services_and_separately_billed_additions_preserve_agreement_history(): void
    {
        [$company, $owner, $reviewer, $project, $contract] = $this->fixture();
        $this->activate($company, $owner, $reviewer, $contract);
        $this->recognize($company, $owner, $reviewer, $contract, '2026-11-21', '50');
        $revised = ['description' => 'Revised service coverage', 'method' => 'progress', 'basis' => 'Approved price for remaining services', 'amount' => '150.00'];
        $retired = $contract->obligations()->firstOrFail();
        $prospective = $this->amend($contract, '2026-11-22', ['kind' => 'prospective', 'close_obligations' => [$retired->id], 'obligations' => [$revised]]);
        $this->approveAmendment($company, $owner, $reviewer, $contract, $prospective);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertSame('2026-11-22', $retired->fresh()->closed_on->toDateString());
        $this->assertSame(10000, $retired->fresh()->earned_minor);
        $this->assertSame(35000, $contract->fresh()->price_minor);
        $this->postJson('/service-contracts/'.$contract->id.'/performance', $this->performance($contract, '2026-11-23', '75'))
            ->assertUnprocessable();
        $this->recognize($company, $owner, $reviewer, $contract, '2026-11-23', '40', 2);

        $separate = $this->amend($contract, '2026-11-24', ['kind' => 'separate', 'obligations' => [[
            'description' => 'New network review', 'method' => 'milestone', 'basis' => 'Separate stand-alone selling price', 'amount' => '80.00',
        ]]]);
        $this->approveAmendment($company, $owner, $reviewer, $contract, $separate);
        $child = ServiceContract::findOrFail($separate->fresh()->result_contract_id);
        $this->assertSame($contract->id, $child->parent_contract_id);
        $this->assertSame(35000, $contract->fresh()->price_minor);
        $this->assertSame(8000, $child->price_minor);
        $this->get('/documents/invoice/create?new_draft=1&service_contract_id='.$child->id)->assertInertia(fn (Assert $page) => $page
            ->where('preselectedContractId', $child->id)->where('preselectedProjectId', $project->id)->has('serviceContracts', 2));

        try {
            $this->billed($company, $owner, $project, '2026-11-25', 5000);
            $this->fail('A project with two effective agreements requires invoice attribution.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('more than one active agreement', $error->getMessage());
        }
        $invoice = $this->billed($company, $owner, $project, '2026-11-25', 5000, contractId: $child->id);
        $credit = $this->billed($company, $owner, $project, '2026-11-26', 2000, $invoice);
        $this->assertDatabaseHas('contract_movements', ['business_document_id' => $credit->id, 'service_contract_id' => $child->id, 'kind' => 'credit']);
        $this->assertSame(0, $contract->fresh()->billed_minor);
        $this->assertSame(3000, $child->fresh()->billed_minor);
        $this->assertPositions($company, 3225, 16000, -3000, -16000, -225);
        $rows = $this->companyArchive($company, $owner);
        $this->assertSame(2, $rows->where('entity', 'contract_amendments')->count());
        $this->assertSame(3, $rows->where('entity', 'contract_amendment_lines')->count());
    }

    private function activate(Company $company, User $owner, User $reviewer, ServiceContract $contract): void
    {
        $this->useAccount($company, $reviewer);
        $this->post('/service-contracts/'.$contract->id.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
    }

    private function amend(ServiceContract $contract, string $date, array $payload): ContractAmendment
    {
        $this->post('/service-contracts/'.$contract->id.'/amendments', $payload + ['effective_on' => $date, 'reference' => 'QA-CHANGE-'.$date,
            'basis' => 'Signed customer approval and reviewed allocation', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasNoErrors();

        return ContractAmendment::where('pending_contract_id', $contract->id)->sole();
    }

    private function approveAmendment(Company $company, User $owner, User $reviewer, ServiceContract $contract, ContractAmendment $amendment): void
    {
        $this->useAccount($company, $reviewer);
        $this->post('/service-contracts/'.$contract->id.'/amendments/'.$amendment->id.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
    }

    private function companyArchive(Company $company, User $owner): Collection
    {
        Storage::fake('local');
        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $path = app(PrivateArtifacts::class)->absolute($artifact);
        $inspector = app(PackageInspector::class);

        return collect(iterator_to_array($inspector->rows($path, $inspector->inspect($path)['manifest'])));
    }

    private function fixture(bool $advanceReview = false): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $customer = Contact::create(['company_id' => $company->id, 'type' => 'customer', 'name' => 'Synthetic SLA customer']);
        $project = Project::create(['company_id' => $company->id, 'contact_id' => $customer->id, 'status' => 'active', 'code' => 'SLA-QA', 'name' => 'Synthetic SLA project',
            'currency' => 'NGN', 'budget_minor' => 10000, 'budget_exchange_rate' => '1']);
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic service reviewer', 'slug' => 'service_reviewer',
            'permissions' => ['contracts.view', 'contracts.review', 'journals.post', ...($advanceReview ? ['payments.view', 'payments.post'] : [])], 'confirmed' => true]);
        $reviewer = User::create(['name' => 'Synthetic independent reviewer', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test',
            'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($reviewer->id, ['status' => 'active']);
        $roles->assign($company, $owner, $reviewer, [$role->id]);
        $this->post('/service-contracts/controls', ['asset_code' => '1255', 'liability_code' => '2255', 'reference' => 'QA-CONTRACT-POLICY', 'confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/service-contracts', ['project_id' => $project->id, 'income_account_id' => $this->account($company, '4000')->id,
            'reference' => 'QA-SERVICE-01', 'allocation_basis' => 'Reviewed stand-alone prices', 'agreed_on' => '2026-11-18', 'starts_on' => '2026-11-21',
            'ends_on' => '2026-12-29', 'price' => '300.00', 'obligations' => [
                ['description' => 'Service coverage', 'method' => 'progress', 'basis' => 'Reviewed coverage period', 'amount' => '200.00'],
                ['description' => 'Network commissioning', 'method' => 'milestone', 'basis' => 'Customer acceptance evidence', 'amount' => '100.00'],
            ], 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();

        return [$company, $owner, $reviewer, $project, ServiceContract::sole()];
    }

    private function billed(Company $company, User $owner, Project $project, string $date, int $minor, ?BusinessDocument $original = null, ?int $contractId = null): BusinessDocument
    {
        $service = app(DocumentService::class);
        $tax = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->sole();
        $doc = $service->create($company->id, ['type' => $original ? 'sales_credit' : 'invoice', 'issue_date' => $date, 'currency' => 'NGN', 'exchange_rate' => '1',
            'contact_mode' => 'existing', 'contact_id' => $project->contact_id, 'project_id' => $project->id,
            'source_document_id' => $original?->id, 'service_contract_id' => $contractId,
            'lines' => [['description' => 'Contract consideration', 'quantity' => '1', 'unit_price_minor' => $minor, 'tax_code_id' => $tax->id]]], $owner->id);

        return $service->post($doc, $owner->id);
    }

    private function recognize(Company $company, User $owner, User $reviewer, ServiceContract $contract, string $date, string $percent, int $index = 0): void
    {
        $this->useAccount($company, $owner);
        $url = '/service-contracts/'.$contract->id.'/performance';
        $this->post($url, $this->performance($contract, $date, $percent, $index))->assertRedirect()->assertSessionHasNoErrors();
        $record = $contract->movements()->where('status', 'pending')->sole();
        $this->postJson($url.'/'.$record->id.'/review', $this->decision())->assertForbidden();
        $this->useAccount($company, $reviewer);
        $this->post($url.'/'.$record->id.'/review', $this->decision())->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $owner);
    }

    private function performance(ServiceContract $contract, string $date, string $percent, int $index = 0): array
    {
        return ['obligation_id' => $contract->obligations()->get()[$index]->id, 'posting_on' => $date, 'percent' => $percent,
            'evidence' => 'Synthetic delivery and review evidence', 'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function assertPositions(Company $company, int $ar, int $asset, int $liability, int $revenue, int $vat): void
    {
        foreach (['1100' => $ar, '1255' => $asset, '2255' => $liability, '4000' => $revenue, '2100' => $vat] as $code => $expected) {
            $sum = DB::table('journal_lines')->where('account_id', $this->account($company, (string) $code)->id)
                ->selectRaw('COALESCE(SUM(debit_minor - credit_minor), 0) AS net')->value('net');
            $this->assertSame($expected, (int) $sum, 'Account '.$code);
        }
    }

    private function account(Company $company, string $code): Account
    {
        return Account::where('company_id', $company->id)->where('code', $code)->sole();
    }

    private function useAccount(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    private function decision(): array
    {
        return ['decision' => 'approve', 'confirmed' => true];
    }
}
