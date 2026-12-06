<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Standard response hardening; application access follows normal account policies. */
final class DemoSafeguards
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // These supplement real access controls. Preserve the existing financial
        // response cache policy and avoid a CSP that could break compiled assets.
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        return $response;
    }
}
