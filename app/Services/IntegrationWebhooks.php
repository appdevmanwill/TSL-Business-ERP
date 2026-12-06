<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Payment;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IntegrationWebhooks
{
    public const EVENTS = [
        'invoice.posted' => 'Customer invoice posted',
        'payment.posted' => 'Receipt or payment posted',
    ];

    public function __construct(private WebhookTransport $transport, private AuditService $audit) {}

    public function subscribe(Company $company, User $user, string $name, string $url, array $events): string
    {
        abort_unless(IntegrationKeys::canManage($company, $user), 403);
        $host = $this->transport->approvedHost($url);

        return DB::transaction(function () use ($company, $user, $name, $url, $host, $events) {
            $secret = 'tsl_wh_'.bin2hex(random_bytes(32));
            $webhook = Webhook::create(['company_id' => $company->id, 'name' => $name, 'url' => $url,
                'secret' => $secret, 'events' => array_values($events), 'active' => true, 'configured_at' => now()]);
            $this->audit->record('integration.webhook_created', $webhook, after: $webhook->only(['name', 'events']) + ['hostname' => $host],
                companyId: $company->id, userId: $user->id);

            return $secret;
        });
    }

    public function revoke(Company $company, User $user, int $id): void
    {
        abort_unless(IntegrationKeys::canManage($company, $user), 403);

        DB::transaction(function () use ($company, $user, $id) {
            $webhook = Webhook::where('company_id', $company->id)->whereNotNull('configured_at')->lockForUpdate()->findOrFail($id);
            if ($webhook->active) {
                $webhook->update(['active' => false]);
                $webhook->deliveries()->where('status', 'pending')->whereNotNull('delivery_uuid')
                    ->update(['status' => 'cancelled', 'next_attempt_at' => null, 'failure_reason' => 'subscription_inactive']);
                $this->audit->record('integration.webhook_revoked', $webhook, after: ['active' => false], companyId: $company->id, userId: $user->id);
            }
        });
    }

    public function invoicePosted(BusinessDocument $invoice): void
    {
        if ($invoice->type !== 'invoice' || ! $this->transport->enabled()) {
            return;
        }
        $this->record($invoice->company_id, 'invoice.posted', $invoice->id, $invoice->posted_at->toISOString(), [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'issue_date' => $invoice->issue_date->toDateString(),
            'currency' => $invoice->currency,
            'total_minor' => SupportedMinor::amount($invoice->total_minor),
            'balance_minor' => SupportedMinor::amount($invoice->balance_minor),
        ]);
    }

    public function paymentPosted(Payment $payment): void
    {
        if (! $this->transport->enabled()) {
            return;
        }
        $this->record($payment->company_id, 'payment.posted', $payment->id, $payment->posted_at->toISOString(), [
            'id' => $payment->id,
            'number' => $payment->payment_no,
            'direction' => $payment->direction,
            'payment_date' => $payment->payment_date->toDateString(),
            'currency' => $payment->currency,
            'amount_minor' => SupportedMinor::amount($payment->amount_minor),
        ]);
    }

    private function record(int $company, string $event, int $source, string $timestamp, array $data): void
    {
        $subscriptions = Webhook::where('company_id', $company)->where('active', true)->whereNotNull('configured_at')
            ->whereJsonContains('events', $event)->orderBy('id')->sharedLock()->get(['id']);
        foreach ($subscriptions as $webhook) {
            $delivery = (string) Str::uuid();
            $webhook->deliveries()->firstOrCreate(['source_key' => "$event:$source"], [
                'delivery_uuid' => $delivery, 'event' => $event, 'status' => 'pending', 'next_attempt_at' => now(),
                'payload' => ['id' => $delivery, 'type' => $event, 'occurred_at' => $timestamp, 'data' => $data],
            ]);
        }
    }
}
