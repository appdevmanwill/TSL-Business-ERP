<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\AuditEvent;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Product;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\RoleManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class IntegrationAccessTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private const KEYS = '/admin/settings/integrations';

    public function test_owner_can_issue_and_revoke_a_scoped_key_without_storing_the_secret(): void
    {
        [$company, $owner] = $this->companyFixture();
        $payload = ['name' => 'QA catalog connector', 'scopes' => ['catalog.read'], 'days' => 7, 'confirmed' => true];
        $this->postJson(self::KEYS, array_replace($payload, ['scopes' => ['*']]))->assertUnprocessable()->assertJsonValidationErrors('scopes.0');
        $this->postJson(self::KEYS, array_replace($payload, ['confirmed' => false]))->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $response = $this->postJson(self::KEYS, $payload)->assertCreated();
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $secret = $response->json('token');
        $this->assertMatchesRegularExpression('/^tsl_[a-f0-9]{64}$/D', $secret);
        $key = ApiKey::where('company_id', $company->id)->sole();
        $this->assertSame(hash('sha256', $secret), $key->token_hash);
        $this->assertSame($owner->id, AuditEvent::where('event', 'integration.key_issued')->sole()->user_id);
        $this->assertStringNotContainsString($secret, AuditEvent::where('event', 'integration.key_issued')->sole()->toJson());
        $this->get(self::KEYS)->assertInertia(fn (Assert $page) => $page->component('Admin/IntegrationKeys')
            ->where('keys.data.0.prefix', $key->prefix)->missing('keys.data.0.token_hash'));

        $this->getJson('/api/v1/catalog')->assertUnauthorized();
        $this->getJson('/api/v1/catalog', $this->bearer($secret))->assertOk();
        $this->getJson('/api/v1/invoices', $this->bearer($secret))->assertForbidden();
        $this->assertNotNull($key->fresh()->last_used_at);

        $this->deleteJson(self::KEYS.'/'.$key->id, ['confirmed' => true])->assertRedirect();
        $this->assertFalse($key->fresh()->active);
        $this->deleteJson(self::KEYS.'/'.$key->id, ['confirmed' => true])->assertRedirect();
        $this->assertSame(1, AuditEvent::where('event', 'integration.key_revoked')->count());
        $this->getJson('/api/v1/catalog', $this->bearer($secret))->assertUnauthorized();
    }

    public function test_api_lists_only_scoped_company_data_and_respects_expiry(): void
    {
        [$company, $owner] = $this->companyFixture();
        $secret = $this->postJson(self::KEYS, ['name' => 'QA integration', 'scopes' => ['catalog.read', 'invoices.read'], 'days' => 7, 'confirmed' => true])
            ->assertCreated()->json('token');
        $headers = $this->bearer($secret);
        $first = $this->product($company, 'ACTIVE-1');
        $this->product($company, 'RETIRED', false);
        $second = $this->product($company, 'ACTIVE-2');
        $posted = $this->invoice($company, $owner, true);
        $this->invoice($company, $owner, false);

        [$other, $otherOwner] = $this->companyFixture();
        $foreign = $this->invoice($other, $otherOwner, true);
        $this->product($other, 'OTHER-TENANT');
        $this->getJson('/api/v1/catalog?limit=1&company_id='.$other->id, $headers)->assertOk()
            ->assertJsonPath('data.0.sku', $first->sku)->assertJsonPath('next_after_id', $first->id);
        $this->getJson('/api/v1/catalog?after_id='.$first->id, $headers)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.sku', $second->sku)->assertJsonPath('next_after_id', null);
        $this->getJson('/api/v1/catalog?limit=101', $headers)->assertUnprocessable()->assertJsonValidationErrors('limit');
        $this->getJson('/api/v1/invoices?company_id='.$other->id, $headers)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $posted->id)->assertJsonPath('data.0.total_minor', 47800)
            ->assertJsonPath('data.0.balance_minor', 47800)->assertJsonMissingPath('data.0.notes')->assertJsonMissingPath('data.0.contact_id')
            ->assertJsonMissing(['id' => $foreign->id]);

        $key = ApiKey::where('company_id', $company->id)->sole();
        $key->update(['abilities' => ['*']]);
        $this->getJson('/api/v1/invoices', $headers)->assertForbidden();
        $key->update(['abilities' => ['catalog.read', 'invoices.read']]);

        $this->travel(8)->days();
        $this->getJson('/api/v1/catalog', $headers)->assertUnauthorized();
        $this->travelBack();
        $company->update(['active' => false]);
        $this->getJson('/api/v1/catalog', $headers)->assertUnauthorized();
    }

    public function test_delegated_settings_role_and_unrelated_owner_cannot_manage_keys(): void
    {
        [$company, $owner] = $this->companyFixture();
        $this->postJson(self::KEYS, ['name' => 'QA key', 'scopes' => ['catalog.read'], 'days' => 7, 'confirmed' => true])->assertCreated();
        $key = ApiKey::where('company_id', $company->id)->sole();
        [, $reviewer] = $this->companyFixture();
        $this->deleteJson(self::KEYS.'/'.$key->id, ['confirmed' => true])->assertNotFound();

        $roles = app(RoleManagementService::class);
        $access = $roles->save($company, $owner, ['name' => 'Synthetic Settings Reviewer', 'slug' => 'qa_settings_reviewer',
            'permissions' => ['settings.manage'], 'confirmed' => true]);
        $company->users()->attach($reviewer->id, ['status' => 'active']);
        $roles->assign($company, $owner, $reviewer, [$access->id]);
        $this->withSession(['company_id' => $company->id])->get(self::KEYS)->assertForbidden();
        $this->postJson(self::KEYS, ['name' => 'QA denied', 'scopes' => ['catalog.read'], 'days' => 7, 'confirmed' => true])->assertForbidden();
        $this->assertTrue($key->fresh()->active);
    }

    private function bearer(string $secret): array
    {
        return ['Authorization' => 'Bearer '.$secret];
    }

    private function product(Company $company, string $sku, bool $active = true): Product
    {
        return Product::create(['company_id' => $company->id, 'sku' => $sku, 'name' => $sku, 'type' => 'service', 'sale_price_minor' => 12345, 'active' => $active]);
    }

    private function invoice(Company $company, User $owner, bool $posted): BusinessDocument
    {
        $contact = Contact::create(['company_id' => $company->id, 'name' => 'Synthetic integration customer '.Str::random(6), 'type' => 'customer']);
        $service = app(DocumentService::class);
        $invoice = $service->create($company->id, ['type' => 'invoice', 'contact_mode' => 'existing', 'contact_id' => $contact->id,
            'issue_date' => $company->localNow()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1', 'notes' => 'Private operations note',
            'lines' => [['description' => 'Managed support', 'quantity' => '1', 'unit_price_minor' => 47800]]], $owner->id);

        return $posted ? $service->post($invoice, $owner->id) : $invoice;
    }
}
