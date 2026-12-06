<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\OemLicense;
use App\Models\Product;
use App\Models\User;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\ProcurementService;
use App\Services\RoleManagementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class OemLicenseWorkflowTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_reviewed_renewals_keep_the_original_term_and_track_due_dates_and_gaps(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-28 12:00:00', 'Africa/Lagos'));
        [$company, $owner] = $this->companyFixture();
        $supplier = $this->supplier($company);
        [$reviewer] = $this->member($company, $owner, ['procurement.view', 'procurement.approve']);
        $this->post('/procurement/licenses', $this->registration($supplier))->assertRedirect()->assertSessionHasNoErrors();
        $license = OemLicense::sole();
        $original = $license->terms()->sole();
        $originalAttributes = $original->getAttributes();
        $url = '/procurement/licenses/'.$license->id;

        $this->get('/procurement/licenses?state=due&search=ent-uku')->assertInertia(fn (Assert $page) => $page
            ->component('Procurement/OemLicenses')->has('licenses.data', 1)->where('licenses.data.0.state', 'due')
            ->where('licenses.data.0.renew_by_on', '2026-10-31')->where('licenses.data.0.seats', 10));
        $this->post('/procurement/licenses', ['entitlement_reference' => 'ent-uku-1'] + $this->registration($supplier))
            ->assertRedirect()->assertSessionHasErrors();
        $this->assertDatabaseCount('oem_licenses', 1);
        $this->post($url.'/renewals', $this->term('2026-11-30', '2027-11-30'))->assertRedirect()->assertSessionHasErrors();
        $this->assertDatabaseCount('oem_license_terms', 1);

        $renewal = $this->term('2026-12-02', '2027-12-01');
        $this->post($url.'/renewals', ['status' => 'approved', 'reviewed_by' => $owner->id] + $renewal)->assertRedirect()->assertSessionHasNoErrors();
        $pending = $license->pendingTerm()->sole();
        $this->assertNull($pending->reviewed_by);
        $this->post($url.'/renewals', $this->term('2027-12-02', '2028-12-01'))->assertRedirect()->assertSessionHasErrors();
        $urlReview = $url.'/renewals/'.$pending->id.'/review';
        $this->post($urlReview, ['decision' => 'approve', 'confirmed' => true])->assertForbidden();
        $this->get('/procurement/licenses?state=pending')->assertInertia(fn (Assert $page) => $page->has('licenses.data', 1)
            ->where('licenses.data.0.state', 'due')->where('licenses.data.0.pending_renewal', true));

        $this->useAccount($company, $reviewer);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->component('Procurement/OemLicense')->where('terms.data.0.can_review', true));
        $this->post($urlReview, ['decision' => 'decline', 'confirmed' => true, 'note' => 'Request contract evidence.'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('declined', $pending->fresh()->status);
        $this->useAccount($company, $owner);
        $this->post($url.'/renewals', ['evidence_reference' => 'OEM-RENEWAL-2026', 'seats' => 20, 'idempotency_key' => (string) Str::uuid()] + $renewal)
            ->assertRedirect()->assertSessionHasNoErrors();
        $accepted = $license->pendingTerm()->sole();
        $this->useAccount($company, $reviewer);
        $this->post($url.'/renewals/'.$accepted->id.'/review', ['decision' => 'approve', 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('license.state', 'active')->where('license.seats', 10)
            ->where('license.next_starts_on', '2026-12-02')->where('license.gap_starts_on', '2026-12-01')
            ->where('terms.data.0.status', 'approved')->where('terms.data.0.reviewer.name', $reviewer->name)->has('terms.data', 3));
        $this->assertEquals($originalAttributes, $original->fresh()->getAttributes());
        $this->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00', 'Africa/Lagos'));
        $this->get('/procurement/licenses?state=expired')->assertInertia(fn (Assert $page) => $page->has('licenses.data', 1)
            ->where('licenses.data.0.state', 'expired')->where('licenses.data.0.next_starts_on', '2026-12-02'));
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'Africa/Lagos'));
        $this->get('/procurement/licenses?state=active')->assertInertia(fn (Assert $page) => $page->has('licenses.data', 1)
            ->where('licenses.data.0.seats', 20)->where('licenses.data.0.ends_on', '2027-12-01'));
        $this->assertDatabaseHas('audit_events', ['company_id' => $company->id, 'event' => 'procurement.license_renewal_approved', 'user_id' => $reviewer->id]);
        $this->assertDatabaseCount('purchase_orders', 0);
        $this->assertDatabaseCount('business_documents', 0);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_scope_and_issued_order_provenance_are_checked_and_exported(): void
    {
        [$company, $owner] = $this->companyFixture();
        $supplier = $this->supplier($company);
        [$reviewer, $role] = $this->member($company, $owner, ['procurement.view', 'procurement.approve']);
        $procurement = app(ProcurementService::class);
        $procurement->setLimit($company, $owner, $role, 100000);
        $product = Product::create(['company_id' => $company->id, 'sku' => 'OEM-TEST', 'name' => 'Synthetic OEM SKU', 'type' => 'service', 'active' => true]);
        $request = $procurement->submit($company, $owner, ['supplier_id' => $supplier->id, 'purpose' => 'Synthetic acquisition', 'currency' => 'NGN', 'exchange_rate' => '1',
            'lines' => [['product_id' => $product->id, 'description' => 'Synthetic seats', 'quantity' => '10', 'unit_price' => '15.00',
                'account_id' => Account::where('company_id', $company->id)->where('code', '6000')->sole()->id]]]);
        $procurement->review($company, $reviewer, $request, true, null);
        $order = $procurement->issue($company, $owner, $request);
        $differentSupplier = $this->supplier($company);
        $this->post('/procurement/licenses', ['purchase_order_number' => $order->number] + $this->registration($differentSupplier))
            ->assertRedirect()->assertSessionHasErrors();
        $this->assertDatabaseCount('oem_licenses', 0);

        $this->post('/procurement/licenses', ['product_id' => $product->id, 'purchase_order_number' => strtolower($order->number)] + $this->registration($supplier))
            ->assertRedirect()->assertSessionHasNoErrors();
        $license = OemLicense::sole();
        $this->assertSame($order->id, $license->terms()->sole()->purchase_order_id);
        Storage::fake('local');
        $artifact = app(CompanyExport::class)->create($company, $owner, 'company');
        $path = app(PrivateArtifacts::class)->absolute($artifact);
        $manifest = app(PackageInspector::class)->inspect($path)['manifest'];
        $rows = collect(iterator_to_array(app(PackageInspector::class)->rows($path, $manifest)));
        $root = $rows->firstWhere('entity', 'oem_licenses')['record'];
        $term = $rows->firstWhere('entity', 'oem_license_terms')['record'];
        $this->assertSame('ENT-UKU-1', $root['entitlement_reference']);
        $this->assertArrayNotHasKey('reference_key', $root);
        $this->assertSame($root['ref'], $term['oem_license_id']);
        $this->assertSame($rows->firstWhere('entity', 'purchase_orders')['record']['ref'], $term['purchase_order_id']);

        [$foreign, $foreignOwner] = $this->companyFixture();
        $this->get('/procurement/licenses')->assertInertia(fn (Assert $page) => $page->has('licenses.data', 0));
        $this->get('/procurement/licenses/'.$license->id)->assertNotFound();
        $this->post('/procurement/licenses/'.$license->id.'/renewals', $this->term('2026-12-01', '2027-12-01'))->assertNotFound();
        $this->post('/procurement/licenses', $this->registration($supplier))->assertNotFound();
        [$reader] = $this->member($foreign, $foreignOwner, ['procurement.view']);
        $this->useAccount($foreign, $reader);
        $this->post('/procurement/licenses', $this->registration($this->supplier($foreign)))->assertForbidden();
        $this->assertDatabaseCount('oem_licenses', 1);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    private function supplier(Company $company): Contact
    {
        return Contact::create(['company_id' => $company->id, 'name' => 'Synthetic Licence Supplier', 'type' => 'supplier']);
    }

    private function registration(Contact $supplier): array
    {
        return ['supplier_id' => $supplier->id, 'name' => 'Synthetic endpoint licences', 'entitlement_reference' => 'ENT-UKU-1']
            + $this->term('2025-12-01', '2026-11-30');
    }

    private function term(string $start, string $end): array
    {
        return ['starts_on' => $start, 'ends_on' => $end, 'seats' => 10, 'evidence_reference' => 'OEM-ENTITLEMENT',
            'confirmed' => true, 'idempotency_key' => (string) Str::uuid()];
    }

    private function member(Company $company, User $owner, array $permissions): array
    {
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic licence role', 'slug' => 'license_'.Str::lower(Str::random(12)),
            'permissions' => $permissions, 'confirmed' => true]);
        $actor = User::create(['name' => 'Synthetic licence reviewer', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test',
            'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($actor->id, ['status' => 'active']);
        $roles->assign($company, $owner, $actor, [$role->id]);

        return [$actor, $role];
    }

    private function useAccount(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }
}
