<?php

// Destructive schema verification is restricted to the named disposable TEST schema.
use App\Support\PermissionCatalog;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): void {
    fwrite(STDERR, get_class($failure).': '.$failure->getMessage().PHP_EOL);
    exit(1);
});
if (! app()->environment('local') || config('database.connections.mysql.host') !== '127.0.0.1'
    || (int) config('database.connections.mysql.port') !== 33316
    || config('database.connections.mysql.database') !== 'tsl_business_candidate') {
    throw new RuntimeException('Only the isolated candidate configuration may select the disposable test schema.');
}
config(['database.default' => 'mysql', 'database.connections.mysql.database' => 'tsl_business_tests']);
DB::purge('mysql');
if (DB::connection('mysql')->getDatabaseName() !== 'tsl_business_tests') {
    throw new RuntimeException('Test schema guard failed.');
}
echo "Guard verified: 127.0.0.1:33316 / tsl_business_tests (disposable).\n";
$result = Artisan::call('migrate:fresh', ['--database' => 'mysql', '--seed' => true, '--force' => true]);
echo Artisan::output();
if ($result !== 0 || DB::table('permissions')->count() !== count(PermissionCatalog::SLUGS) || DB::table('users')->count() !== 0) {
    throw new RuntimeException('Fresh test migrations/seeding did not satisfy the empty-user permission catalogue contract.');
}
echo 'PASS: fresh MySQL migrations and permission-only seed; no demo credentials or users.'.PHP_EOL;
