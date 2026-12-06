<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Contact;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\Portability\RestoreInspection;
use App\Services\Portability\RestoreMapping;
use App\Services\Portability\RestoreRecords;
use App\Services\ProjectChangeOrders;
use App\Services\ProjectPurchaseBudget;
use App\Services\ProjectService;
use App\Services\RoleManagementService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class ProjectChangeOrdersTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_finance_review_applies_dated_planning_changes_without_touching_posted_history(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'Africa/Lagos'));
        [$company, $owner, $project] = $this->project();
        $finance = $this->member($company, $owner, ['owner']);
        $reviewer = $this->member($company, $owner, ['projects.view', 'projects.approve_changes']);
        $invoice = $this->postInvoice($company, $owner, $project);
        $journal = DB::table('journal_entries')->where('source_type', 'business_document')->where('source_id', $invoice->id)->sole();
        $ledger = DB::table('journal_lines')->where('journal_entry_id', $journal->id)->get()->all();
        $invoiceState = $invoice->fresh()->getAttributes();
        $url = '/projects/'.$project->id;

        $this->get($url.'/edit')->assertInertia(fn (Assert $page) => $page->where('project.terms_locked', true));
        $this->putJson($url, $this->editFields($project) + ['contract_value' => '4200.00', 'status' => 'cancelled', 'terms_locked' => false])
            ->assertUnprocessable()->assertJsonValidationErrors(['terms']);
        $this->assertSame('active', $project->fresh()->status);
        $this->post($url.'/changes', ['contract_value' => '4200.00', 'budget' => '1200.00', 'budget_exchange_rate' => '950', 'ends_on' => '2026-12-20'] + $this->proposal($project))
            ->assertRedirect()->assertSessionHasNoErrors();
        $change = $project->changeOrders()->sole();
        $reviewPath = $url.'/changes/'.$change->id.'/review';
        $this->assertSame(100000, $project->fresh()->budget_minor);
        $this->postJson($reviewPath, ['decision' => 'approve', 'confirmed' => true])->assertForbidden();
        $this->useAccount($company, $reviewer);
        $this->get($url.'/changes')->assertInertia(fn (Assert $page) => $page->where('orders.data.0.can_review', true)->where('orders.data.0.can_approve', false));
        $this->postJson($reviewPath, ['decision' => 'approve', 'confirmed' => true])->assertForbidden();
        $this->useAccount($company, $finance);
        $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00', 'Africa/Lagos'));
        $this->post($reviewPath, ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($reviewPath, ['decision' => 'approve', 'confirmed' => true])->assertForbidden();

        $this->get($url.'?as_of=2026-11-22')->assertInertia(fn (Assert $page) => $page->where('actuals.budget_base_minor', 90000000)
            ->where('actuals.contract_base_minor', 360000000)->where('actuals.revenue_minor', 10000)
            ->where('actuals.terms.ends_on', '2026-12-01')->where('actuals.days_remaining', 9));
        $this->get($url.'?as_of=2026-11-23')->assertInertia(fn (Assert $page) => $page->where('actuals.budget_base_minor', 114000000)
            ->where('actuals.contract_base_minor', 399000000)->where('actuals.revenue_minor', 10000)
            ->where('actuals.terms.ends_on', '2026-12-20')->where('actuals.days_remaining', 27));
        $this->assertSame(90000000, app(ProjectPurchaseBudget::class)->position($company, $project->fresh(), '2026-11-22')['ceiling_minor']);
        $this->assertSame(114000000, app(ProjectPurchaseBudget::class)->position($company, $project->fresh(), '2026-11-23')['ceiling_minor']);
        $this->assertSame(100000, $change->fresh()->original_terms['budget_minor']);
        $this->assertSame('2026-11-23', $change->fresh()->effective_on->toDateString());
        $this->assertSame($invoiceState, $invoice->fresh()->getAttributes());
        $this->assertEquals($ledger, DB::table('journal_lines')->where('journal_entry_id', $journal->id)->get()->all());
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseHas('audit_events', ['company_id' => $company->id, 'event' => 'project.change_approved', 'user_id' => $finance->id]);
    }

    public function test_scope_only_changes_reject_stale_terms_and_keep_declined_and_approved_evidence(): void
    {
        [$company, $owner, $project] = $this->project();
        $reviewer = $this->member($company, $owner, ['projects.view', 'projects.approve_changes']);
        $url = '/projects/'.$project->id.'/changes';
        $first = $this->proposal($project);
        $this->post($url, $first)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, ['reference' => 'PENDING-OTHER'] + $this->proposal($project))->assertRedirect()->assertSessionHasErrors();
        $declined = $project->changeOrders()->sole();
        $this->useAccount($company, $reviewer);
        $this->post($url.'/'.$declined->id.'/review', ['decision' => 'decline', 'note' => 'Obtain a signed client reference.', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('declined', $declined->fresh()->status);
        $this->useAccount($company, $owner);
        $this->post($url, $this->proposal($project))->assertRedirect()->assertSessionHasNoErrors();
        $approved = $project->changeOrders()->where('status', 'pending')->sole();
        $this->useAccount($company, $reviewer);
        $this->post($url.'/'.$approved->id.'/review', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals($approved->fresh()->original_terms, $approved->fresh()->proposed_terms);
        $this->assertSame(2, $project->changeOrders()->count());
        $this->useAccount($company, $owner);
        $this->post($url, ['reference' => 'STALE-TERMS', 'idempotency_key' => (string) Str::uuid()] + $first)->assertRedirect()->assertSessionHasErrors();
        $this->post($url, $this->proposal($project))->assertRedirect()->assertSessionHasErrors();
        $this->assertSame(2, $project->changeOrders()->count());
        $this->post($url, ['reference' => 'CLIENT-CHANGE-43'] + $this->proposal($project))->assertRedirect()->assertSessionHasNoErrors();
        $pending = $project->changeOrders()->where('status', 'pending')->sole();
        $replacement = Contact::create(['company_id' => $company->id, 'name' => 'Another synthetic customer', 'type' => 'customer']);
        $this->put('/projects/'.$project->id, ['contact_id' => $replacement->id] + $this->editFields($project))->assertRedirect()->assertSessionHasNoErrors();
        $this->useAccount($company, $reviewer);
        $this->postJson($url.'/'.$pending->id.'/review', ['decision' => 'approve', 'confirmed' => true])->assertUnprocessable();
        $this->assertSame('pending', $pending->fresh()->status);
        $this->companyFixture();
        $this->get($url)->assertNotFound();
        $this->postJson($url, $this->proposal($project))->assertNotFound();
        $this->postJson($url.'/'.$approved->id.'/review', ['decision' => 'approve', 'confirmed' => true])->assertNotFound();
    }

    public function test_company_archive_retains_change_history_and_creator_export_cannot_restore_current_only(): void
    {
        [$company, $owner, $project] = $this->project();
        $this->postInvoice($company, $owner, $project);
        $this->post('/projects/'.$project->id.'/changes', $this->proposal($project))->assertRedirect()->assertSessionHasNoErrors();
        Storage::fake('local');
        foreach (['company', 'own'] as $scope) {
            $artifact = app(CompanyExport::class)->create($company, $owner, $scope);
            $path = app(PrivateArtifacts::class)->absolute($artifact);
            $manifest = app(PackageInspector::class)->inspect($path)['manifest'];
            $rows = collect(iterator_to_array(app(PackageInspector::class)->rows($path, $manifest)))->keyBy('record.ref');
            $root = $rows->firstWhere('entity', 'projects')['record'];
            $this->assertTrue((bool) $root['has_project_changes']);
            if ($scope === 'company') {
                $row = $rows->firstWhere('entity', 'project_change_orders')['record'];
                $this->assertSame($root['ref'], $row['project_id']);
                $this->assertSame(100000, $row['original_terms']['budget_minor']);
                $this->assertSame('CLIENT-CHANGE-42', $row['reference']);
            } else {
                $this->assertNull($rows->firstWhere('entity', 'project_change_orders'));
                $inspection = app(RestoreInspection::class)->inspect($company, $owner, new UploadedFile($path, 'project.zip', 'application/zip', null, true));
                $this->assertSame('reviewed', $inspection->status);
                $mapping = app(RestoreMapping::class);
                $page = $mapping->page($company, $owner, $inspection, 1);
                $entry = collect($page['data'])->firstWhere('source_ref', $root['ref']);
                $this->assertSame('exact', $entry->classification);
                $this->assertNotContains('new', $entry->allowed_choices);
                $this->expectException(DomainException::class);
                $this->expectExceptionMessage('Use a managed backup to restore this project');
                app(RestoreRecords::class)->units($company, $owner, 'master', $manifest, $rows->all(), [$root['ref'] => 'new']);
            }
        }
    }

    private function project(): array
    {
        [$company, $owner] = $this->companyFixture();
        $customer = Contact::create(['company_id' => $company->id, 'name' => 'Synthetic network customer', 'type' => 'customer']);
        $project = app(ProjectService::class)->save($company, $owner, ['code' => 'SYN-CHANGE', 'name' => 'Synthetic network extension', 'currency' => 'USD',
            'budget' => '1000', 'contract_value' => '4000', 'budget_exchange_rate' => '900', 'status' => 'active', 'starts_on' => '2026-10-01',
            'ends_on' => '2026-12-01', 'contact_id' => $customer->id, 'manager_id' => $owner->id]);

        return [$company, $owner, $project];
    }

    private function editFields(Project $project): array
    {
        return $project->only(['code', 'name', 'currency', 'contact_id', 'manager_id']);
    }

    private function proposal(Project $project): array
    {
        return ['reference' => 'CLIENT-CHANGE-42', 'evidence_on' => '2026-11-19', 'scope_change' => 'Connect the additional branch to the existing network.',
            'contract_value' => '4000.00', 'budget' => '1000.00', 'budget_exchange_rate' => '900', 'starts_on' => '2026-10-01', 'ends_on' => '2026-12-01',
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid(), 'terms_revision' => app(ProjectChangeOrders::class)->revision($project, ProjectChangeOrders::snapshot($project->fresh()))];
    }

    private function postInvoice(Company $company, User $owner, Project $project)
    {
        $documents = app(DocumentService::class);
        $doc = $documents->create($company->id, ['type' => 'invoice', 'issue_date' => '2026-11-19', 'currency' => 'NGN', 'exchange_rate' => '1',
            'project_id' => $project->id, 'lines' => [['description' => 'Network survey', 'quantity' => '1', 'unit_price_minor' => 10000]]], $owner->id);
        $documents->post($doc, $owner->id);

        return $doc;
    }

    private function member(Company $company, User $owner, array $permissions): User
    {
        $roles = app(RoleManagementService::class);
        $role = $permissions === ['owner'] ? Role::where('company_id', $company->id)->where('slug', 'owner')->sole() : $roles->save($company, $owner, [
            'name' => 'Synthetic project change reviewer', 'slug' => 'project_review_'.Str::lower(Str::random(8)), 'permissions' => $permissions, 'confirmed' => true,
        ]);
        $user = User::create(['name' => 'Synthetic project change reviewer', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test',
            'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($user->id, ['status' => 'active']);
        $roles->assign($company, $owner, $user, [$role->id]);

        return $user;
    }

    private function useAccount(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }
}
