<?php

use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): void {
    fwrite(STDERR, get_class($failure).': '.$failure->getMessage().PHP_EOL);
    exit(1);
});
if ((int) config('database.connections.mysql.port') !== 33316 || config('database.connections.mysql.database') !== 'tsl_business_candidate') {
    throw new RuntimeException('Only the isolated candidate configuration may select the disposable MySQL test schema.');
}
$xml = file_get_contents(base_path('phpunit.xml'));
$xml = str_replace('name="DB_CONNECTION" value="sqlite"', 'name="DB_CONNECTION" value="mysql"', $xml);
$xml = str_replace('name="DB_DATABASE" value=":memory:"', 'name="DB_DATABASE" value="tsl_business_tests"', $xml);
$xml = str_replace('bootstrap="vendor/autoload.php"', 'bootstrap="'.str_replace('\\', '/', base_path('vendor/autoload.php')).'"', $xml);
$xml = str_replace('<directory>tests/', '<directory>'.str_replace('\\', '/', base_path('tests')).'/', $xml);
$config = storage_path('framework/testing/phpunit.mysql.xml');
file_put_contents($config, $xml);
$process = new Process([PHP_BINARY, base_path('vendor/phpunit/phpunit/phpunit'), '--configuration', $config, '--no-progress'], base_path(), ['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'AI_MODE' => 'off', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'tsl_business_tests', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '33316', 'DB_USERNAME' => config('database.connections.mysql.username'), 'DB_PASSWORD' => config('database.connections.mysql.password')]);
$process->setTimeout(600);
$code = $process->run(fn ($type, $buffer) => print ($buffer));
exit($code);
