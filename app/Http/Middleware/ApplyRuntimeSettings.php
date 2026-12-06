<?php

namespace App\Http\Middleware;

use App\Services\CompanyContext;
use App\Services\SettingService;
use App\Support\SafeSmtpHost;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ApplyRuntimeSettings
{
    private const MAIL_KEYS = [
        'mail.mailers.smtp.host' => 'smtp_host',
        'mail.mailers.smtp.port' => 'smtp_port',
        'mail.mailers.smtp.username' => 'smtp_username',
        'mail.mailers.smtp.password' => 'smtp_password',
        'mail.from.address' => 'from_email',
        'mail.from.name' => 'from_name',
    ];

    public function handle(Request $request, Closure $next)
    {
        if (! $request->user() || $request->user()->status !== 'active') {
            return $next($request);
        }

        try {
            $company = app(CompanyContext::class)->current($request);
        } catch (HttpExceptionInterface $exception) {
            if (! in_array($exception->getStatusCode(), [403, 404], true)) {
                throw $exception;
            }
            // Leave access enforcement to route middleware. In particular, a
            // revoked company context must still permit logout or company switch.
            return $next($request);
        }
        $settings = app(SettingService::class);
        $original = [];
        $overrides = [];
        $tenantSmtpHost = $settings->get($company->id, 'smtp_host');
        $hasTenantSmtp = $tenantSmtpHost !== null && SafeSmtpHost::isSafe((string) $tenantSmtpHost);
        if ($hasTenantSmtp) {
            // A tenant-chosen SMTP host must never receive platform credentials
            // or be silently replaced by a platform DSN URL.
            foreach (['mail.mailers.smtp.url', 'mail.mailers.smtp.username', 'mail.mailers.smtp.password'] as $configKey) {
                $original[$configKey] = config($configKey);
                $overrides[$configKey] = null;
            }
        }
        foreach (self::MAIL_KEYS as $configKey => $settingKey) {
            $original[$configKey] = config($configKey);
            if (str_starts_with($configKey, 'mail.mailers.smtp.') && ! $hasTenantSmtp) {
                continue;
            }
            $value = $settings->get($company->id, $settingKey);
            if ($value !== null) {
                $overrides[$configKey] = $value;
            }
        }

        // SMTP transport instances contain credentials. Do not retain one across
        // tenant switches or requests in a long-running application worker.
        Mail::purge('smtp');
        try {
            config($overrides);
            return $next($request);
        } finally {
            Mail::purge('smtp');
            config($original);
        }
    }
}
