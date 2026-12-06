<?php

use Illuminate\Contracts\Console\Kernel;

/** CLI-only client-test update. Never accepts a web request or a reset/seed instruction. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$options = getopt('', ['backup-dir:', 'maintenance:']);
$backup = isset($options['backup-dir']) ? realpath($options['backup-dir']) : false;
$root = dirname(__DIR__, 2);
$web = dirname($root);
if (! $backup || ! is_dir($backup) || str_starts_with(str_replace('\\', '/', $backup).'/', str_replace('\\', '/', $web).'/')) {
    fwrite(STDERR, "Provide --backup-dir pointing to the verified coordinated backup outside public_html.\n");
    exit(1);
}
// The operator records these only after completing and verifying both backups.
$required = ['DATABASE_BACKUP_VERIFIED.txt', 'FILES_BACKUP_VERIFIED.txt'];
foreach ($required as $name) {
    if (! is_file($backup.'/'.$name) || filesize($backup.'/'.$name) < 20) {
        fwrite(STDERR, "Backup evidence missing: $name. No migrations executed.\n");
        exit(1);
    }
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$environment = dirname($web).'/.tsl-config';
if (! is_file($environment.'/.env')) {
    fwrite(STDERR, "Existing protected .tsl-config/.env is unavailable. No migrations executed.\n");
    exit(1);
}
$app->useEnvironmentPath($environment);
$app->usePublicPath($web);
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
if (isset($options['maintenance'])) {
    if (! in_array($options['maintenance'], ['down', 'up'], true)) {
        fwrite(STDERR, "Maintenance mode must be down or up.\n");
        exit(1);
    }
    $exit = $kernel->call($options['maintenance']);
    echo $kernel->output();
    exit($exit);
}
// Application boot and migration execution share exactly the existing environment.
foreach (['optimize:clear' => [], 'migrate' => ['--force' => true], 'package:discover' => [],
    'config:cache' => [], 'route:cache' => [], 'view:cache' => [], 'migrate:status' => []] as $command => $arguments) {
    $exit = $kernel->call($command, $arguments);
    echo $kernel->output();
    if ($exit !== 0) {
        fwrite(STDERR, "Update stopped at $command. Preserve database/files and diagnose before retry.\n");
        exit($exit);
    }
}
echo "Migration and cache checks passed. Perform the documented HTTPS acceptance checks before removing maintenance.\n";
