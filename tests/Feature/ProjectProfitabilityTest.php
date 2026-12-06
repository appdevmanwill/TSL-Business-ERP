<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\FinancialStatementService;
use App\Services\ProjectService;
use App\Services\QuickTransactionService;
use App\Services\RoleManagementService;
use App\Services\TransactionCorrectionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class ProjectProfitabilityTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private const PATH = '/reports/project-profitability';

    public function test_dated_project_and_client_totals_reconcile_to_posted_ledger_and_disclose_unassigned_items(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-28 11:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $client = $this->client($company, 'Synthetic first client');
        $other = $this->client($company, 'Synthetic second client');
        $one = $this->project($company, 'QA-1', $client);
        $two = $this->project($company, 'QA-2', $client);
        $mixed = $this->project($company, 'QA-MIXED', $client);
        $unassigned = $this->project($company, 'QA-UNASSIGNED', null);
        $documents = app(DocumentService::class);

        $source = $documents->post($this->invoice($company, $owner, $client, 100000, $one), $owner->id);
        $documents->post($this->invoice($company, $owner, $client, 70000, $two), $owner->id);
        $documents->post($this->invoice($company, $owner, $client, 50000), $owner->id);
        $documents->post($this->invoice($company, $owner, $other, 30000, $mixed), $owner->id);
        $documents->post($this->invoice($company, $owner, null, 20000, $unassigned), $owner->id);
        $documents->post($this->invoice($company, $owner, null, 10000), $owner->id);
        $this->invoice($company, $owner, $client, 999000, $one);
        $documents->post($this->invoice($company, $owner, $client, 420000, $one, '2026-11-27'), $owner->id);
        $documents->post($documents->create($company->id, [
            'type' => 'sales_credit', 'issue_date' => '2026-11-25', 'source_document_id' => $source->id,
            'lines' => [['description' => 'Synthetic price credit', 'quantity' => '1', 'unit_price_minor' => 10000]],
        ], $owner->id), $owner->id);

        $accounts = Account::where('company_id', $company->id)->pluck('id', 'code');
        $quick = app(QuickTransactionService::class);
        $base = ['type' => 'expense', 'transaction_date' => '2026-11-25', 'currency' => 'NGN', 'exchange_rate' => '1',
            'cash_account_id' => $accounts['1000'], 'category_account_id' => $accounts['6000'], 'description' => 'Synthetic posted expense'];
        foreach ([[$one, 30000], [$two, 80000], [$mixed, 12000], [$unassigned, 5000], [null, 20000]] as [$project, $minor]) {
            $quick->post($company->id, ['project_id' => $project?->id, 'subtotal_minor' => $minor] + $base, $owner->id);
        }
        $income = $quick->post($company->id, ['type' => 'income', 'contact_id' => $client->id, 'category_account_id' => $accounts['4000'],
            'subtotal_minor' => 15000] + $base, $owner->id);
        app(TransactionCorrectionService::class)->reverse($income, $owner, '2026-11-27', 'Synthetic receipt cancelled after report period.');

        [$foreign, $foreignOwner] = $this->companyFixture();
        $foreignClient = $this->client($foreign, 'Synthetic foreign client');
        $documents->post($this->invoice($foreign, $foreignOwner, $foreignClient, 300000), $foreignOwner->id);
        $this->useAccount($company, $owner);
        $journalCount = JournalEntry::where('company_id', $company->id)->count();
        $period = '?from=2026-11-01&to=2026-11-26';
        $this->get(self::PATH.$period)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Reports/ProjectProfitability')->where('rows.total', 4)
            ->where('rows.data.0.id', $two->id)->where('rows.data.0.profit_minor', -10000)
            ->where('rows.data.1.id', $unassigned->id)->where('rows.data.1.client', null)
            ->where('rows.data.2.id', $mixed->id)->where('rows.data.2.client_conflict', true)
            ->where('rows.data.2.client', null)->where('rows.data.3.margin_percent', 66.7)
            ->where('summaries.unassigned_project.revenue_minor', 75000)->where('summaries.unassigned_project.cost_minor', 20000)
            ->where('summaries.unassigned_client.revenue_minor', 60000)->where('summaries.unassigned_client.cost_minor', 37000)
            ->where('summaries.ledger.profit_minor', 138000));
        $this->get(self::PATH.$period.'&view=clients')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 1)->where('rows.data.0.id', $client->id)->where('rows.data.0.project_count', 2)
            ->where('rows.data.0.revenue_minor', 225000)->where('rows.data.0.cost_minor', 110000)
            ->where('rows.data.0.margin_percent', 51.1)->where('rows.data.0.profit_minor', 115000));
        $this->get(self::PATH.$period.'&search=QA-MIXED&page=99999')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.current_page', 1)->where('rows.total', 1)->where('rows.data.0.id', $mixed->id)
            ->where('summaries.ledger.profit_minor', 138000));

        $gl = app(FinancialStatementService::class)->incomeStatement($company->id, '2026-11-01', '2026-11-26');
        $this->assertSame([285000, 147000, 138000], [$gl['revenue'], $gl['expenses'], $gl['profit_minor']]);
        $project = app(ProjectService::class)->actuals($one, '2026-11-26');
        $this->assertSame([90000, 30000, 60000], [$project['revenue_minor'], $project['cost_minor'], $project['profit_minor']]);
        $this->get(self::PATH.'?from=2026-11-27&to=2026-11-27&view=clients')->assertInertia(fn (Assert $page) => $page
            ->where('rows.data.0.revenue_minor', 405000)->where('rows.data.0.cost_minor', 0));
        $this->assertSame($journalCount, JournalEntry::where('company_id', $company->id)->count());
    }

    public function test_report_requires_finance_project_and_client_visibility_in_the_active_company(): void
    {
        [$company, $owner] = $this->companyFixture();
        $roles = app(RoleManagementService::class);
        $limited = User::create(['name' => 'Synthetic limited user', 'username' => Str::random(15),
            'email' => Str::random(15).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($limited->id, ['status' => 'active']);
        $role = $roles->save($company, $owner, ['slug' => 'test_limited_report', 'name' => 'Test limited report',
            'permissions' => ['reports.view', 'projects.view'], 'confirmed' => true]);
        $roles->assign($company, $owner, $limited, [$role->id]);
        $this->useAccount($company, $limited);
        $this->get(self::PATH.'?view=clients')->assertForbidden();
        $this->useAccount($company, $owner);
        $this->getJson(self::PATH.'?from=2026-11-26&to=2026-11-25')->assertUnprocessable();
        $this->get(self::PATH)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rows.total', 0)->where('summaries.ledger.profit_minor', 0)->where('summaries.ledger.margin_percent', null));
    }

    private function client(Company $company, string $name): Contact
    {
        return Contact::create(['company_id' => $company->id, 'type' => 'customer', 'name' => $name]);
    }

    private function project(Company $company, string $code, ?Contact $client): Project
    {
        return Project::create(['company_id' => $company->id, 'code' => $code, 'name' => 'Synthetic '.$code, 'contact_id' => $client?->id,
            'status' => 'active', 'currency' => 'NGN', 'budget_minor' => 300000, 'budget_exchange_rate' => '1']);
    }

    private function invoice(Company $company, User $actor, ?Contact $client, int $minor, ?Project $project = null, string $date = '2026-11-24'): BusinessDocument
    {
        return app(DocumentService::class)->create($company->id, ['type' => 'invoice', 'issue_date' => $date,
            'currency' => 'NGN', 'exchange_rate' => '1', 'project_id' => $project?->id,
            'lines' => [['description' => 'Synthetic services', 'quantity' => '1', 'unit_price_minor' => $minor]],
        ] + ($client ? ['contact_mode' => 'existing', 'contact_id' => $client->id]
            : ['contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic one-time buyer']]), $actor->id);
    }

    private function useAccount(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }
}
