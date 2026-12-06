<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentPresentationService;
use App\Services\DocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class ContactManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    private function fixture(): array
    {
        $owner = User::create(['name' => 'Synthetic contact owner', 'username' => Str::random(16), 'email' => Str::random(16).'@example.test', 'password' => 'Synthetic!Password123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic company', 'slug' => Str::lower(Str::random(16)), 'base_currency' => 'NGN', 'timezone' => 'Africa/Lagos']);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);

        return [$owner, $company];
    }

    private function contact(Company $company, array $attributes = []): Contact
    {
        return Contact::create($attributes + ['company_id' => $company->id, 'type' => 'customer', 'name' => 'Synthetic original customer',
            'email' => 'original@example.test', 'phone' => '+23400000000', 'address' => 'Synthetic original address', 'tax_id' => 'ORIGINAL-TAX',
            'currency' => 'NGN', 'payment_terms_days' => 30, 'metadata' => ['contact_person' => 'Original Person', 'preserved' => 'keep']]);
    }

    private function login(User $user, Company $company): void
    {
        $this->flushSession();
        $this->actingAs($user)->withSession(['company_id' => $company->id])->from('/contacts');
    }

    private function payload(array $changes = []): array
    {
        return $changes + ['type' => 'both', 'name' => 'Synthetic revised customer', 'contact_person' => 'Revised Person',
            'email' => 'revised@example.test', 'phone' => '+23411111111', 'address' => 'Synthetic revised address',
            'tax_id' => 'REVISED-TAX', 'currency' => 'USD', 'payment_terms_days' => 14];
    }

    public function test_contact_creation_is_bounded_owned_and_audited(): void
    {
        [$owner, $company] = $this->fixture();
        $this->login($owner, $company);
        $this->post('/contacts', $this->payload(['registration_number' => '000042-AB', 'entity_type' => 'company']))
            ->assertRedirect('/contacts')->assertSessionHasNoErrors();
        $contact = Contact::where('company_id', $company->id)->firstOrFail();
        self::assertSame('Revised Person', $contact->metadata['contact_person']);
        self::assertSame('REVISED-TAX', $contact->tax_id);
        self::assertSame('000042-AB', $contact->registration_number);
        self::assertSame('company', $contact->entity_type);
        self::assertSame(14, $contact->payment_terms_days);
        $event = AuditEvent::where('company_id', $company->id)->where('event', 'contact.created')->firstOrFail();
        self::assertSame($owner->id, $event->user_id);
        self::assertSame('Synthetic revised customer', $event->after['name']);
        self::assertSame('000042-AB', $event->after['registration_number']);
        self::assertSame('company', $event->after['entity_type']);
    }

    public function test_contact_update_preserves_metadata_and_records_before_after_audit(): void
    {
        [$owner, $company] = $this->fixture();
        $contact = $this->contact($company);
        $this->login($owner, $company);
        $this->put('/contacts/'.$contact->id, $this->payload())->assertRedirect('/contacts')->assertSessionHasNoErrors();
        $saved = $contact->fresh();
        self::assertSame('Synthetic revised customer', $saved->name);
        self::assertSame('Revised Person', $saved->metadata['contact_person']);
        self::assertSame('keep', $saved->metadata['preserved']);
        self::assertSame($company->id, $saved->company_id);
        $event = AuditEvent::where('company_id', $company->id)->where('event', 'contact.updated')->firstOrFail();
        self::assertSame('Synthetic original customer', $event->before['name']);
        self::assertSame('Synthetic revised customer', $event->after['name']);
    }

    public function test_update_permission_does_not_follow_directory_visibility_and_foreign_contacts_stay_private(): void
    {
        [$owner, $company] = $this->fixture();
        [, $foreign] = $this->fixture();
        $contact = $this->contact($company);
        $foreignContact = $this->contact($foreign);
        $reader = User::create(['name' => 'Synthetic directory reader', 'username' => Str::random(16), 'email' => Str::random(16).'@example.test', 'password' => 'Synthetic!Password123', 'status' => 'active']);
        $company->users()->attach($reader->id, ['status' => 'active']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Directory reader', 'slug' => 'directory-reader']);
        $role->permissions()->attach(Permission::where('slug', 'contacts.view')->value('id'));
        $reader->roles()->attach($role->id, ['company_id' => $company->id]);
        $this->login($reader, $company);
        $this->get('/contacts')->assertOk();
        $this->post('/contacts', $this->payload())->assertForbidden();
        $this->put('/contacts/'.$contact->id, $this->payload())->assertForbidden();
        $this->login($owner, $company);
        $this->put('/contacts/'.$foreignContact->id, $this->payload())->assertNotFound();
        self::assertSame('Synthetic original customer', $contact->fresh()->name);
        self::assertSame('Synthetic original customer', $foreignContact->fresh()->name);
        self::assertSame(0, AuditEvent::where('event', 'contact.updated')->count());
    }

    public function test_legacy_edit_omits_new_fields_without_clearing_them(): void
    {
        [$owner, $company] = $this->fixture();
        $contact = $this->contact($company, ['registration_number' => 'BN 000009', 'entity_type' => 'sole_proprietor']);
        $this->login($owner, $company);
        $this->put('/contacts/'.$contact->id, $this->payload())->assertRedirect('/contacts')->assertSessionHasNoErrors();
        self::assertSame('BN 000009', $contact->fresh()->registration_number);
        self::assertSame('sole_proprietor', $contact->fresh()->entity_type);

        $this->put('/contacts/'.$contact->id, $this->payload(['registration_number' => null, 'entity_type' => null]))
            ->assertRedirect('/contacts')->assertSessionHasNoErrors();
        self::assertNull($contact->fresh()->registration_number);
        self::assertNull($contact->fresh()->entity_type);
        $event = AuditEvent::where('company_id', $company->id)->where('event', 'contact.updated')->latest('id')->firstOrFail();
        self::assertSame('BN 000009', $event->before['registration_number']);
        self::assertNull($event->after['registration_number']);
    }

    public function test_invalid_fields_and_company_or_metadata_injection_do_not_partially_update_contact(): void
    {
        [$owner, $company] = $this->fixture();
        $contact = $this->contact($company);
        $this->login($owner, $company);
        foreach (['name' => str_repeat('a', 256), 'phone' => str_repeat('1', 101), 'address' => str_repeat('a', 2001),
            'tax_id' => str_repeat('a', 101), 'contact_person' => str_repeat('a', 256), 'currency' => 'XYZ',
            'payment_terms_days' => -1, 'type' => 'owner', 'email' => 'invalid-email', 'company_id' => 9999,
            'metadata' => ['preserved' => 'tamper'], 'credit_limit_minor' => 999999,
            'registration_number' => str_repeat('X', 101), 'entity_type' => 'unrecognized'] as $key => $value) {
            $this->put('/contacts/'.$contact->id, $this->payload([$key => $value]))->assertSessionHasErrors($key);
        }
        foreach (["RC\n0001", 123] as $registration) {
            $this->putJson('/contacts/'.$contact->id, $this->payload(['registration_number' => $registration]))
                ->assertUnprocessable()->assertJsonValidationErrors('registration_number');
        }
        self::assertSame('Synthetic original customer', $contact->fresh()->name);
        self::assertSame('keep', $contact->fresh()->metadata['preserved']);
        self::assertSame(0, AuditEvent::where('event', 'contact.updated')->count());
    }

    public function test_master_contact_edit_keeps_approved_document_customer_and_presentation_snapshots_unchanged(): void
    {
        [$owner, $company] = $this->fixture();
        $contact = $this->contact($company);
        $document = app(DocumentService::class)->create($company->id, ['type' => 'quote', 'contact_id' => $contact->id,
            'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1',
            'lines' => [['description' => 'Synthetic historical service', 'quantity' => '1', 'unit_price_minor' => 10000]]], $owner->id);
        app(DocumentService::class)->post($document, $owner->id);
        $before = $document->fresh()->only(['customer_snapshot', 'presentation_snapshot', 'presentation', 'total_minor', 'status', 'contact_id']);
        $this->login($owner, $company);
        $this->put('/contacts/'.$contact->id, $this->payload(['registration_number' => 'RC 000777', 'entity_type' => 'company']))
            ->assertRedirect('/contacts')->assertSessionHasNoErrors();
        self::assertSame($before, $document->fresh()->only(array_keys($before)));
        $html = app(DocumentPresentationService::class)->html($document->fresh()->load('lines'));
        self::assertStringContainsString('Synthetic original customer', $html);
        self::assertStringNotContainsString('Synthetic revised customer', $html);
        self::assertStringNotContainsString('RC 000777', $html);
    }

    public function test_directory_search_and_type_filters_are_company_scoped_and_apply_before_pagination(): void
    {
        [$owner, $company] = $this->fixture();
        [, $foreign] = $this->fixture();
        $this->contact($company, ['name' => 'Synthetic 50% Client', 'type' => 'both', 'registration_number' => 'BN-00_13%X', 'entity_type' => 'company']);
        $this->contact($company, ['name' => 'Synthetic supplier', 'type' => 'supplier', 'registration_number' => 'BN-00Y130X']);
        $this->contact($foreign, ['name' => 'Synthetic 50% foreign', 'type' => 'both', 'registration_number' => 'BN-00_13%X']);
        $this->login($owner, $company);
        $this->get('/contacts?type=customer&q=50%25')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Contacts/Index')->has('contacts.data', 1)->where('contacts.total', 1)->where('contacts.data.0.name', 'Synthetic 50% Client')
            ->where('filters.type', 'customer')->where('filters.q', '50%'));
        $this->get('/contacts?type=supplier')->assertOk()->assertInertia(fn (Assert $page) => $page->has('contacts.data', 2));
        $this->get('/contacts?'.http_build_query(['q' => 'BN-00_13%X']))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('contacts.data', 1)->where('contacts.data.0.registration_number', 'BN-00_13%X')
            ->where('contacts.data.0.entity_type', 'company')->where('entityTypes.company', 'Company'));
        $this->get('/contacts?type=owner')->assertSessionHasErrors('type');
    }

    public function test_document_start_links_only_preselect_owned_contacts_of_the_appropriate_type(): void
    {
        [$owner, $company] = $this->fixture();
        [, $foreign] = $this->fixture();
        $customer = $this->contact($company, ['currency' => 'USD', 'registration_number' => 'RC 000777', 'entity_type' => 'company']);
        $supplier = $this->contact($company, ['name' => 'Synthetic supplier', 'type' => 'supplier']);
        $foreignContact = $this->contact($foreign);
        $this->login($owner, $company);
        foreach (['quote', 'proforma', 'invoice'] as $type) {
            $this->get('/documents/'.$type.'/create?contact_id='.$customer->id)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('preselectedContactId', $customer->id)->where('contacts.0.currency', 'USD')
                ->missing('contacts.0.registration_number')->missing('contacts.0.entity_type'));
            $this->get('/documents/'.$type.'/create?contact_id='.$supplier->id)->assertNotFound();
            $this->get('/documents/'.$type.'/create?contact_id='.$foreignContact->id)->assertNotFound();
        }
        $this->get('/documents/bill/create?contact_id='.$supplier->id)->assertOk()->assertInertia(fn (Assert $page) => $page->where('preselectedContactId', $supplier->id));
        $this->get('/documents/bill/create?contact_id='.$customer->id)->assertNotFound();
    }
}
