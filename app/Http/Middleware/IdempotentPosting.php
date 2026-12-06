<?php

namespace App\Http\Middleware;

use App\Exceptions\UnsuccessfulPosting;
use App\Services\CompanyContext;
use Closure;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class IdempotentPosting
{
    public function handle(Request $request, Closure $next)
    {
        $key = $request->header('Idempotency-Key', $request->input('idempotency_key'));
        // Compatibility for legacy clients. The approved UI must reuse a UUID until success.
        if ($key === null) {
            return $next($request);
        }
        validator(['idempotency_key' => $key], ['idempotency_key' => 'required|uuid'])->validate();
        $company = app(CompanyContext::class)->current($request);
        $payload = $request->except(['_token', 'idempotency_key']);
        $normalize = function (array $value) use (&$normalize): array {
            if (! array_is_list($value)) {
                ksort($value);
            }
            foreach ($value as &$item) {
                if (is_array($item)) {
                    $item = $normalize($item);
                }
            }

            return $value;
        };
        $hash = hash('sha256', json_encode($normalize($payload), JSON_THROW_ON_ERROR));
        $identity = ['company_id' => $company->id, 'user_id' => $request->user()->id, 'operation' => $request->method().' '.$request->path(), 'request_key' => strtolower($key)];

        try {
            return DB::transaction(function () use ($request, $next, $identity, $hash) {
                // Upsert takes an exclusive duplicate-key lock; insert-ignore would leave shared locks that deadlock on upgrade.
                DB::table('posting_request_receipts')->upsert([$identity + ['payload_sha256' => $hash, 'created_at' => now(), 'updated_at' => now()]], array_keys($identity), ['request_key']);
                $receipt = DB::table('posting_request_receipts')->where($identity)->lockForUpdate()->first();
                if (! $receipt || ! hash_equals($receipt->payload_sha256, $hash)) {
                    throw new DomainException('This request key was already used with different values. Review before retrying.');
                }
                if ($receipt->response_status !== null) {
                    $response = redirect($receipt->response_location, $receipt->response_status)->header('X-Idempotent-Replay', 'true');
                    if ($receipt->success_message) {
                        $request->session()->flash('success', $receipt->success_message);
                    }

                    return $response;
                }
                $previousErrors = $request->session()->get('errors');
                $response = $next($request);
                $errors = $request->session()->get('errors');
                if (($response->exception ?? null) !== null || ! $response->isRedirect()
                    || ($errors !== $previousErrors && $errors?->any())) {
                    // The routing pipeline may render an exception before returning here.
                    // Failed requests must leave no receipt, so the same UUID can be corrected and retried.
                    throw new UnsuccessfulPosting($response);
                }
                DB::table('posting_request_receipts')->where('id', $receipt->id)->update(['response_status' => $response->getStatusCode(), 'response_location' => $response->headers->get('Location'), 'success_message' => $request->session()->get('success'), 'updated_at' => now()]);

                return $response;
            }, 3);
        } catch (UnsuccessfulPosting $failure) {
            return $failure->response;
        }
    }
}
