<?php

use App\Http\Middleware\ApiKeyAuth;
use App\Http\Middleware\ApplyRuntimeSettings;
use App\Http\Middleware\EnsureCompanyContext;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\IdempotentPosting;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php', health: '/up')->withMiddleware(function (Middleware $m): void {
    $m->web(append: [ApplyRuntimeSettings::class, HandleInertiaRequests::class]);
    $m->alias(['permission' => EnsurePermission::class, 'company' => EnsureCompanyContext::class, 'api.key' => ApiKeyAuth::class, 'posting.idempotent' => IdempotentPosting::class]);
})->withExceptions(function (Exceptions $e): void {
    $e->render(function (DomainException $exception, Request $request) {
        if ($request->expectsJson()) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return back()->withErrors(['accounting' => $exception->getMessage()]);
    });
})->create();
