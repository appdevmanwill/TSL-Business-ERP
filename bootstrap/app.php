<?php

use App\Exceptions\FinancialRangeException;
use App\Http\Middleware\ApiKeyAuth;
use App\Http\Middleware\ApplyRuntimeSettings;
use App\Http\Middleware\AuditAccessDenial;
use App\Http\Middleware\AuditExport;
use App\Http\Middleware\DemoSafeguards;
use App\Http\Middleware\EnsureCompanyContext;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\IdempotentPosting;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Inertia\Inertia;

$app = Application::configure(basePath: dirname(__DIR__))->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php', health: '/up')->withMiddleware(function (Middleware $m): void {
    $m->prepend(DemoSafeguards::class);
    $m->append(AuditAccessDenial::class);
    // Recovery payloads preserve incomplete controls and intentional multiline whitespace.
    $m->trimStrings(except: ['settings.smtp_password', fn (Request $request) => $request->is('document-drafts/*')]);
    $m->convertEmptyStringsToNull(except: [fn (Request $request) => $request->is('document-drafts/*')]);
    $m->web(append: [ApplyRuntimeSettings::class, HandleInertiaRequests::class]);
    $m->alias(['permission' => EnsurePermission::class, 'company' => EnsureCompanyContext::class, 'api.key' => ApiKeyAuth::class,
        'posting.idempotent' => IdempotentPosting::class, 'audit.export' => AuditExport::class]);
})->withExceptions(function (Exceptions $e): void {
    $e->dontFlash(['settings.smtp_password', 'beneficiary', 'ai_api_key']);
    $e->render(function (FinancialRangeException $exception, Request $request) {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            $response = response()->json(['message' => $exception->getMessage()], 422);
        } elseif ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            // A back redirect for an unavailable report would repeatedly load the same GET.
            $response = Inertia::render('Errors/FinancialRange', ['message' => $exception->getMessage()])->toResponse($request);
            $response->setStatusCode(422);
        } else {
            $response = back()->withErrors(['accounting' => $exception->getMessage()]);
        }
        $response->headers->set('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');

        return $response;
    });
    $e->render(function (DomainException $exception, Request $request) {
        if ($request->expectsJson()) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return back()->withErrors(['accounting' => $exception->getMessage()]);
    });
})->create();

// Allow CLI artisan and Hostinger cron jobs to discover the protected sibling .tsl-config/.env automatically.
if (! is_file(dirname(__DIR__).'/.env')) {
    $hostingerConfig = dirname(__DIR__, 3).'/.tsl-config';
    if (is_file($hostingerConfig.'/.env')) {
        $app->useEnvironmentPath($hostingerConfig);
    }
    $hostingerPublic = dirname(__DIR__, 2);
    if (basename(dirname(__DIR__)) === '_tsl_private_app' && is_file($hostingerPublic.'/index.php')) {
        $app->usePublicPath($hostingerPublic);
    }
}

return $app;
