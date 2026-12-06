<?php

namespace App\Http\Controllers;

use App\Models\Webhook;
use App\Services\CompanyContext;
use App\Services\IntegrationKeys;
use App\Services\IntegrationWebhooks;
use App\Services\WebhookTransport;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

final class IntegrationWebhookController extends Controller
{
    public function index(Request $request, CompanyContext $context, WebhookTransport $transport)
    {
        $company = $context->current($request);
        abort_unless(IntegrationKeys::canManage($company, $request->user()), 403);
        $filter = $request->validate(['subscription' => 'nullable|integer|min:1']);
        $subscriptions = Webhook::where('company_id', $company->id)->whereNotNull('configured_at');
        $subscription = isset($filter['subscription'])
            ? (clone $subscriptions)->findOrFail($filter['subscription'], ['id', 'name']) : null;

        return Inertia::render('Admin/IntegrationWebhooks', [
            'subscriptions' => $subscriptions->latest('id')->paginate(15, ['id', 'name', 'url', 'events', 'active'])->withQueryString(),
            'selected' => $subscription,
            'deliveries' => $subscription?->deliveries()->whereNotNull('delivery_uuid')->latest('id')
                ->paginate(15, ['delivery_uuid', 'event', 'status', 'attempts', 'response_code', 'next_attempt_at', 'failure_reason', 'delivered_at'], 'delivery_page')
                ->withQueryString(),
            'events' => IntegrationWebhooks::EVENTS,
            'enabled' => $transport->enabled(),
            'hosts' => $transport->hosts(),
        ]);
    }

    public function store(Request $request, CompanyContext $context, IntegrationWebhooks $webhooks)
    {
        $company = $context->current($request);
        abort_unless(IntegrationKeys::canManage($company, $request->user()), 403);
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'url' => 'required|string|url:https|max:255',
            'events' => 'required|array|min:1|max:'.count(IntegrationWebhooks::EVENTS),
            'events.*' => ['required', 'string', 'distinct', Rule::in(array_keys(IntegrationWebhooks::EVENTS))],
            'confirmed' => 'accepted',
        ]);
        $secret = $webhooks->subscribe($company, $request->user(), $data['name'], $data['url'], $data['events']);

        return response()->json(['secret' => $secret], 201, ['Cache-Control' => 'private, no-store', 'Pragma' => 'no-cache']);
    }

    public function destroy(Request $request, CompanyContext $context, int $webhook, IntegrationWebhooks $webhooks)
    {
        $company = $context->current($request);
        abort_unless(IntegrationKeys::canManage($company, $request->user()), 403);
        $request->validate(['confirmed' => 'accepted']);
        $webhooks->revoke($company, $request->user(), $webhook);

        return back()->with('success', 'Webhook subscription revoked.');
    }
}
