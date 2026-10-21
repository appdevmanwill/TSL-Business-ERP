<?php

declare(strict_types=1);

// Read-only local configuration inspection. Never emit endpoint or credential values.
$root = dirname(__DIR__, 4);
require $root.'/vendor/autoload.php';

try {
    $app = require $root.'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $client = $app->make(App\Services\AIEngineClient::class);
    $results = [
        'app_environment' => $app->environment(),
        'configuration_cached' => $app->configurationIsCached(),
        'ai_mode' => (string) config('services.ntk_ai.mode', 'off'),
        'endpoint_configured' => trim((string) config('services.ntk_ai.url')) !== '',
        'token_configured' => trim((string) config('services.ntk_ai.token')) !== '',
        'free_first' => (bool) config('services.ntk_ai.free_first', true),
        'allow_paid_fallback' => (bool) config('services.ntk_ai.allow_paid_fallback', false),
        'effective_modes' => array_combine(['off', 'chat', 'assist', 'agent'], array_map($client->effectiveMode(...), ['off', 'chat', 'assist', 'agent'])),
        'outbound_requests_performed' => 0,
        'source_changes_performed' => false,
    ];
    echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, "Configuration probe failed; no private diagnostics emitted.\n");
    exit(1);
}
