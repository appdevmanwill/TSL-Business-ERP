<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\DocumentService;
use App\Services\IntegrationWebhooks;
use App\Services\PaymentService;
use App\Services\RoleManagementService;
use App\Services\WebhookDeliveryRunner;
use App\Services\WebhookTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class IntegrationWebhookTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private const URL = '/admin/settings/integrations/webhooks';

    private const RECEIVER = 'https://hooks.example.test/tsl';

    protected function setUp(): void
    {
        parent::setUp();
        if (! extension_loaded('curl')) {
            $this->markTestSkipped('The optional webhook transport requires PHP cURL.');
        }
        config(['tsl.webhook_hosts' => ['hooks.example.test']]);
    }

    public function test_posting_creates_only_committed_tenant_events_without_sending_or_replaying(): void
    {
        $this->partialMock(WebhookTransport::class)->shouldNotReceive('send');
        [$company, $owner] = $this->companyFixture();
        $secret = $this->subscribe(['invoice.posted', 'payment.posted']);
        $hook = Webhook::where('company_id', $company->id)->sole();
        $this->assertSame($secret, $hook->secret);
        $this->assertNotSame($secret, $hook->getRawOriginal('secret'));
        $this->assertStringNotContainsString($secret, AuditEvent::where('event', 'integration.webhook_created')->sole()->toJson());
        Webhook::create(['company_id' => $company->id, 'name' => 'Old subscription', 'url' => self::RECEIVER,
            'events' => ['invoice.posted'], 'secret' => str_repeat('a', 32)]);

        $invoice = $this->draft($company, $owner);
        $this->assertDatabaseCount('webhook_deliveries', 0);
        $documents = app(DocumentService::class);
        try {
            DB::transaction(function () use ($documents, $invoice, $owner) {
                $documents->post($invoice, $owner->id);
                $this->assertDatabaseCount('webhook_deliveries', 1);

                throw new RuntimeException('Rollback synthetic posting');
            });
        } catch (RuntimeException $error) {
            $this->assertSame('Rollback synthetic posting', $error->getMessage());
        }
        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertDatabaseCount('webhook_deliveries', 0);
        $this->assertDatabaseCount('journal_entries', 0);

        $posted = $documents->post($invoice, $owner->id);
        app(IntegrationWebhooks::class)->invoicePosted($posted);
        $event = $hook->deliveries()->sole();
        $this->assertSame('invoice.posted', $event->payload['type']);
        $this->assertSame($posted->id, $event->payload['data']['id']);
        $this->assertSame(47800, $event->payload['data']['balance_minor']);
        $this->assertArrayNotHasKey('contact_id', $event->payload['data']);
        $this->assertArrayNotHasKey('notes', $event->payload['data']);

        $payment = app(PaymentService::class)->post($company->id, ['direction' => 'receipt', 'currency' => 'NGN', 'exchange_rate' => '1',
            'payment_date' => $posted->issue_date->toDateString(), 'amount_minor' => 1200, 'reference' => 'Private bank reference',
            'cash_account_id' => Account::where('company_id', $company->id)->where('code', '1000')->sole()->id,
            'allocations' => [['document_id' => $posted->id, 'document_amount_minor' => 1200, 'payment_amount_minor' => 1200]]], $owner->id);
        $receiptEvent = $hook->deliveries()->where('event', 'payment.posted')->sole()->payload;
        $this->assertSame($payment->id, $receiptEvent['data']['id']);
        $this->assertSame(1200, $receiptEvent['data']['amount_minor']);
        $this->assertArrayNotHasKey('reference', $receiptEvent['data']);
        $this->assertSame(46600, (int) $posted->fresh()->balance_minor);
        $this->assertSame(2, JournalEntry::where('company_id', $company->id)->where('status', 'posted')->count());

        [$other, $otherOwner] = $this->companyFixture();
        $documents->post($this->draft($other, $otherOwner), $otherOwner->id);
        $this->assertDatabaseCount('webhook_deliveries', 2);
        $this->get(self::URL.'?subscription='.$hook->id)->assertNotFound();
        $this->deleteJson(self::URL.'/'.$hook->id, ['confirmed' => true])->assertNotFound();
        $roles = app(RoleManagementService::class);
        $role = $roles->save($other, $otherOwner, ['name' => 'QA Settings role', 'slug' => 'qa_webhook_settings',
            'permissions' => ['settings.manage'], 'confirmed' => true]);
        $other->users()->attach($owner->id, ['status' => 'active']);
        $roles->assign($other, $otherOwner, $owner, [$role->id]);
        $this->actingAs($owner)->withSession(['company_id' => $other->id, 'password_hash_web' => $owner->getAuthPassword()]);
        $this->get(self::URL)->assertForbidden();
        $this->postJson(self::URL, ['name' => 'Denied receiver', 'url' => self::RECEIVER, 'events' => ['invoice.posted'], 'confirmed' => true])
            ->assertForbidden();
    }

    public function test_webhooks_sign_the_exact_body_retry_with_the_same_id_and_stop_when_revoked(): void
    {
        [$company, $owner] = $this->companyFixture();
        $secret = $this->subscribe(['invoice.posted']);
        $hook = Webhook::where('company_id', $company->id)->sole();
        app(DocumentService::class)->post($this->draft($company, $owner), $owner->id);
        $delivery = $hook->deliveries()->sole();

        $requests = [];
        $this->partialMock(WebhookTransport::class)->shouldReceive('send')->twice()
            ->andReturnUsing(function (string $url, string $body, array $headers) use (&$requests, $delivery, $secret) {
                $this->assertSame(self::RECEIVER, $url);
                $this->assertContains('X-TSL-Webhook-Id: '.$delivery->delivery_uuid, $headers);
                $timestamp = (string) now()->timestamp;
                $this->assertContains('X-TSL-Webhook-Timestamp: '.$timestamp, $headers);
                $this->assertContains('X-TSL-Webhook-Signature: v1='.hash_hmac('sha256', "$timestamp.{$delivery->delivery_uuid}.$body", $secret), $headers);
                $this->assertSame($delivery->delivery_uuid, json_decode($body, true, flags: JSON_THROW_ON_ERROR)['id']);
                $requests[] = $body;

                return count($requests) === 1 ? 503 : 204;
            });
        $this->artisan('tsl:deliver-webhooks --limit=1')->expectsOutput('Webhook deliveries processed: 1')->assertSuccessful();
        $this->assertSame('pending', $delivery->fresh()->status);
        $runner = app(WebhookDeliveryRunner::class);
        $this->assertSame(0, $runner->deliverDue(1));
        $this->travel(61)->seconds();
        $this->assertSame(1, $runner->deliverDue(1));
        $this->assertSame($requests[0], $requests[1]);
        $this->assertSame('delivered', $delivery->fresh()->status);
        $this->assertSame(204, $delivery->fresh()->response_code);
        $this->assertNull($delivery->fresh()->response_body);

        app(DocumentService::class)->post($this->draft($company, $owner), $owner->id);
        $this->deleteJson(self::URL.'/'.$hook->id, ['confirmed' => true])->assertRedirect();
        $this->assertDatabaseHas('webhook_deliveries', ['webhook_id' => $hook->id, 'status' => 'cancelled', 'attempts' => 0]);
        $this->assertSame(0, $runner->deliverDue(2));
        $this->get(self::URL.'?subscription='.$hook->id)->assertInertia(fn (Assert $page) => $page
            ->where('subscriptions.data.0.active', false)->missing('subscriptions.data.0.secret')->has('deliveries.data', 2)->missing('deliveries.data.0.payload'));
    }

    public function test_webhook_destinations_and_legacy_rows_fail_closed(): void
    {
        [$company, $owner] = $this->companyFixture();
        $payload = ['name' => 'QA receiver', 'events' => ['invoice.posted'], 'confirmed' => true];
        foreach (['https://unapproved.example.test/tsl', 'https://hooks.example.test:8443/tsl', 'https://hooks.example.test/tsl?key=example'] as $url) {
            $this->postJson(self::URL, ['url' => $url] + $payload)->assertUnprocessable();
        }
        config(['tsl.webhook_hosts' => []]);
        $this->postJson(self::URL, ['url' => self::RECEIVER] + $payload)->assertUnprocessable();
        $this->assertDatabaseCount('webhooks', 0);
        config(['tsl.webhook_hosts' => ['hooks.example.test']]);
        $this->subscribe(['invoice.posted']);
        $hook = Webhook::where('company_id', $company->id)->sole();
        WebhookDelivery::create(['webhook_id' => $hook->id, 'event' => 'invoice.posted', 'payload' => [], 'status' => 'pending']);
        app(DocumentService::class)->post($this->draft($company, $owner), $owner->id);
        $dns = $this->partialMock(WebhookTransport::class)->shouldAllowMockingProtectedMethods();
        $dns->shouldReceive('dnsAddresses')->with('hooks.example.test')->once()->andReturn(['127.0.0.1']);
        $this->assertSame(1, app(WebhookDeliveryRunner::class)->deliverDue(10));
        $this->assertDatabaseHas('webhook_deliveries', ['webhook_id' => $hook->id, 'status' => 'failed', 'failure_reason' => 'destination_rejected']);
        $this->assertDatabaseHas('webhook_deliveries', ['webhook_id' => $hook->id, 'delivery_uuid' => null, 'attempts' => 0]);
    }

    public function test_interrupted_claim_can_be_retried_and_exhaustion_is_recorded(): void
    {
        [$company, $owner] = $this->companyFixture();
        $this->subscribe(['invoice.posted']);
        app(DocumentService::class)->post($this->draft($company, $owner), $owner->id);
        $delivery = WebhookDelivery::sole();
        $delivery->update(['status' => 'sending', 'attempts' => 4, 'next_attempt_at' => now()->addMinute()]);
        $this->partialMock(WebhookTransport::class)->shouldReceive('send')->once()->andReturn(503);
        $runner = app(WebhookDeliveryRunner::class);
        $this->assertSame(0, $runner->deliverDue(10));
        $this->travel(61)->seconds();
        $this->assertSame(1, $runner->deliverDue(10));
        $this->assertSame(5, $delivery->fresh()->attempts);
        $this->assertSame('failed', $delivery->fresh()->status);
        $this->assertSame(0, $runner->deliverDue(10));
    }

    private function subscribe(array $events): string
    {
        $response = $this->postJson(self::URL, ['name' => 'QA receiver', 'url' => self::RECEIVER, 'events' => $events, 'confirmed' => true])->assertCreated();
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        return $response->json('secret');
    }

    private function draft(Company $company, User $actor): BusinessDocument
    {
        $customer = Contact::create(['company_id' => $company->id, 'name' => 'Synthetic webhook customer', 'type' => 'customer']);

        return app(DocumentService::class)->create($company->id, ['type' => 'invoice', 'contact_mode' => 'existing', 'contact_id' => $customer->id,
            'issue_date' => $company->localNow()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1', 'notes' => 'Private service detail',
            'lines' => [['description' => 'Managed support', 'quantity' => '1', 'unit_price_minor' => 47800]]], $actor->id);
    }
}
