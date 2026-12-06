<?php

namespace App\Services;

use App\Models\WebhookDelivery;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;

final class WebhookDeliveryRunner
{
    private const RETRY_MINUTES = [1, 5, 15, 60];

    private const MAX_ATTEMPTS = 5;

    public function __construct(private WebhookTransport $transport) {}

    public function deliverDue(int $limit): int
    {
        if (! $this->transport->enabled()) {
            return 0;
        }
        $due = WebhookDelivery::whereNotNull('delivery_uuid')->whereIn('status', ['pending', 'sending'])
            ->where('next_attempt_at', '<=', now())->orderBy('next_attempt_at')->orderBy('id')->limit($limit)->get();
        $processed = 0;
        foreach ($due as $delivery) {
            if ($this->process($delivery)) {
                $processed++;
            }
        }

        return $processed;
    }

    private function process(WebhookDelivery $delivery): bool
    {
        $claim = WebhookDelivery::whereKey($delivery->id)->where('status', $delivery->status)
            ->where('attempts', $delivery->attempts)->where('next_attempt_at', '<=', now());
        if ($delivery->attempts >= self::MAX_ATTEMPTS) {
            return (bool) $claim->update(['status' => 'failed', 'failure_reason' => 'attempt_interrupted', 'next_attempt_at' => null]);
        }
        $attempt = $delivery->attempts + 1;
        if (! $claim->update(['status' => 'sending', 'attempts' => $attempt, 'next_attempt_at' => now()->addMinutes(2)])) {
            return false;
        }

        $webhook = $delivery->webhook()->whereNotNull('configured_at')->where('active', true)
            ->whereHas('company', fn ($query) => $query->where('active', true))->first();
        $reason = 'subscription_inactive';
        $code = null;
        $status = 'cancelled';
        if ($webhook) {
            $status = 'failed';
            try {
                $timestamp = (string) now()->timestamp;
                $body = json_encode($delivery->payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $id = $delivery->delivery_uuid;
                $signature = hash_hmac('sha256', "$timestamp.$id.$body", $webhook->secret);
                $code = $this->transport->send($webhook->url, $body, [
                    'Content-Type: application/json',
                    'X-TSL-Webhook-Id: '.$id,
                    'X-TSL-Webhook-Timestamp: '.$timestamp,
                    'X-TSL-Webhook-Signature: v1='.$signature,
                ]);
                $reason = $code === null ? 'transport_unavailable' : 'receiver_response';
                if ($code >= 200 && $code < 300) {
                    $status = 'delivered';
                    $reason = null;
                } elseif ($attempt < self::MAX_ATTEMPTS && ($code === null || in_array($code, [408, 425, 429], true) || $code >= 500)) {
                    $status = 'pending';
                }
            } catch (DomainException) {
                $reason = 'destination_rejected';
            } catch (DecryptException) {
                $reason = 'signing_unavailable';
            }
        }
        WebhookDelivery::whereKey($delivery->id)->where('status', 'sending')->where('attempts', $attempt)
            ->update(['status' => $status, 'response_code' => $code, 'failure_reason' => $reason,
                'delivered_at' => $status === 'delivered' ? now() : null,
                'next_attempt_at' => $status === 'pending' ? now()->addMinutes(self::RETRY_MINUTES[$attempt - 1]) : null]);

        return true;
    }
}
