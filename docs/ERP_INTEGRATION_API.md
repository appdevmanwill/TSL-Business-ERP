# TSL Business integration API

Open **Settings → Integration access** as an active company owner. Give each integration a name, a lifetime and only the data permissions it needs. Save the key from the one-time display in the integration’s secret store. Revoke it from the same page when access is no longer needed. For rotation, configure and verify a replacement first, then revoke the old key.

Send the key in the `Authorization: Bearer` header over HTTPS and request JSON with `Accept: application/json`. The issuing company determines the data scope. Successful responses include `Cache-Control: private, no-store`.

| Request | Required permission | Response fields |
| --- | --- | --- |
| `GET /api/v1/catalog` | `catalog.read` | `id`, `sku`, `name`, `type`, `currency`, `sale_price_minor` for active products and services |
| `GET /api/v1/invoices` | `invoices.read` | `id`, `number`, `issue_date`, `due_date`, `status`, `currency`, `total_minor`, `balance_minor` for posted and paid customer invoices |

Amounts are integers in the currency’s minor units. Dates use `YYYY-MM-DD`. `due_date` can be `null`. Read the `data` array from each response. To continue, pass `next_after_id` as `after_id` on the next request. A `null` cursor ends the list. `limit` defaults to 50 and accepts 1 to 100. The cursor traverses record IDs and pages reflect the data at the time of each request.

```sh
curl --fail-with-body \
  --header "Authorization: Bearer ${TSL_API_KEY}" \
  --header 'Accept: application/json' \
  "${TSL_BASE_URL}/api/v1/invoices?limit=50"
```

Handle `401` as an invalid, expired or revoked key and `403` as a missing permission. Correct the requested parameters on `422`. Wait for the `Retry-After` interval on `429` before retrying.

## Signed webhooks

A hosting administrator sets `TSL_WEBHOOK_HOSTS` to the comma-separated hostnames approved to receive events and enables PHP cURL for the scheduler. Delivery is disabled while the list is blank. The receiver URL uses HTTPS on port 443, with the path specified directly. The sender verifies TLS, pins a checked public DNS answer for each attempt and treats redirect responses as failures. [libcurl hostname resolution](https://curl.se/libcurl/c/CURLOPT_RESOLVE.html)

From **Settings → Integration access → Webhooks**, a company owner selects the events, enters the approved receiver URL and confirms the subscription. Save the signing secret from the one-time display. The receiver validates events using that secret. Revoke the subscription to stop future attempts and keep its delivery history.

| Event | `data` fields |
| --- | --- |
| `invoice.posted` | `id`, `number`, `issue_date`, `currency`, `total_minor`, `balance_minor` |
| `payment.posted` | `id`, `number`, `direction`, `payment_date`, `currency`, `amount_minor` |

Each JSON body has `id`, `type`, `occurred_at` and `data`. The UUID in `id` identifies one delivery and stays the same on retries. `occurred_at` is the UTC posting timestamp. The posting transaction saves the event alongside the ledger change. The scheduled `tsl:deliver-webhooks` command sends committed events and stores the result.

Receivers verify `X-TSL-Webhook-Signature` using HMAC-SHA256. Read `X-TSL-Webhook-Timestamp` as a Unix timestamp in seconds and `X-TSL-Webhook-Id` as the delivery UUID. Sign the timestamp, a dot, the UUID, a dot and the **raw request body bytes** in that order. Compare the result safely with the hexadecimal digest after `v1=`. Enforce a timestamp tolerance such as five minutes, check that the body ID matches the signed header ID, and deduplicate by that ID after accepting the event. Return a `2xx` status for a successful delivery or an already-processed ID.

Network failures and HTTP `408`, `425`, `429` and `5xx` trigger up to four retries, after roughly 1, 5, 15 and 60 minutes. Each attempt signs a fresh timestamp. Other unsuccessful responses end automatic delivery. The subscription page shows status, attempts and HTTP response codes. A receiver can use the invoice API to reconcile its data after an outage.
