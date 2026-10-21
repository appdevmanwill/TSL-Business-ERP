<?php

use App\Http\Middleware\IdempotentPosting;
use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\MigrationJob;
use App\Models\QuickTransaction;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentService;
use App\Services\JournalService;
use App\Services\MigrationStudioService;
use App\Services\QuickTransactionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): void {
    fwrite(STDERR, get_class($failure).': '.$failure->getMessage().PHP_EOL);
    exit(1);
});
if (! app()->environment('local') || config('database.connections.mysql.host') !== '127.0.0.1' || (int) config('database.connections.mysql.port') !== 33316 || config('database.connections.mysql.database') !== 'tsl_business_candidate') {
    throw new RuntimeException('Probe is restricted to the isolated local synthetic candidate.');
}

if (($argv[1] ?? '') === '--worker') {
    $file = $argv[2];
    $slot = (int) $argv[3];
    $job = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    $user = User::findOrFail($job['user_id']);
    if ($job['mode'] === 'sequence') {
        $job['payload']['idempotency_key'] = $job['keys'][$slot];
    }
    $request = Request::create('/transactions', 'POST', $job['payload'] ?? []);
    $request->setUserResolver(fn () => $user);
    config(['session.driver' => 'array', 'cache.default' => 'array']);
    $session = app('session')->driver('array');
    $session->start();
    $session->put('company_id', $job['company_id']);
    $request->setLaravelSession($session);
    $app->instance('request', $request);
    Auth::setUser($user);
    $request->setUserResolver(fn () => $user);
    $connection = (int) DB::selectOne('SELECT CONNECTION_ID() id')->id;
    file_put_contents($file.'.ready-'.$slot, 'ready');
    $deadline = microtime(true) + 30;
    while (! file_exists($file.'.go')) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Probe barrier timed out.');
        }usleep(10000);
    }
    $started = microtime(true);
    try {
        if (in_array($job['mode'], ['idempotency', 'sequence'], true)) {
            $response = (new IdempotentPosting)->handle($request, function () use ($job, $user) {
                usleep(250000);
                app(QuickTransactionService::class)->post($job['company_id'], $job['payload'], $user->id);

                return redirect('/transactions');
            });
            $result = ['status' => 'accepted', 'replay' => $response->headers->get('X-Idempotent-Replay') === 'true'];
        } elseif ($job['mode'] === 'document') {
            app(DocumentService::class)->post(BusinessDocument::where('company_id', $job['company_id'])->findOrFail($job['document_id']), $user->id);
            $result = ['status' => 'accepted'];
        } else {
            app(MigrationStudioService::class)->import(MigrationJob::where('company_id', $job['company_id'])->findOrFail($job['migration_jobs'][$slot]), now()->toDateString(), $user->id, app(JournalService::class));
            $result = ['status' => 'accepted'];
        }
    } catch (DomainException $exception) {
        $result = ['status' => 'rejected', 'reason' => $exception->getMessage()];
    }
    file_put_contents($file.'.result-'.$slot, json_encode($result + ['connection_id' => $connection, 'started' => $started, 'finished' => microtime(true)], JSON_THROW_ON_ERROR));
    exit;
}

$owner = User::create(['name' => 'Synthetic Concurrency Owner', 'username' => 'probe-'.Str::lower(Str::random(12)), 'email' => 'probe-'.Str::lower(Str::random(12)).'@example.test', 'password' => bin2hex(random_bytes(24)), 'status' => 'active']);
$company = Company::create(['name' => 'Synthetic Concurrency Probe', 'slug' => 'probe-'.Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
app(CompanyBootstrapService::class)->bootstrap($company, $owner);
$get = fn ($code) => Account::where('company_id', $company->id)->where('code', $code)->firstOrFail();
$folder = storage_path('framework/testing/concurrency-'.bin2hex(random_bytes(6)));
mkdir($folder, 0700, true);
$base = ['company_id' => $company->id, 'user_id' => $owner->id];
$jobs = [];
$jobs['idempotency'] = $base + ['mode' => 'idempotency', 'workers' => 3, 'payload' => ['idempotency_key' => (string) Str::uuid(), 'type' => 'income', 'transaction_date' => now()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1', 'cash_account_id' => $get('1000')->id, 'category_account_id' => $get('4000')->id, 'subtotal_minor' => 1000, 'description' => 'Synthetic concurrent receipt']];
$document = app(DocumentService::class)->create($company->id, ['type' => 'invoice', 'issue_date' => now()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [['description' => 'Synthetic concurrent invoice', 'quantity' => '1', 'unit_price_minor' => 1000]]], $owner->id);
$jobs['document'] = $base + ['mode' => 'document', 'workers' => 2, 'document_id' => $document->id];
$jobs['sequence'] = $base + ['mode' => 'sequence', 'workers' => 3, 'keys' => [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()], 'payload' => $jobs['idempotency']['payload']];
$source = "Account,DR,CR\nCash,10,\nShare Capital,,10\n";
$migrationIds = [];
for ($i = 0; $i < 2; $i++) {
    $path = $folder.'/source-'.$i.'.csv';
    file_put_contents($path, $source);
    $migration = app(MigrationStudioService::class)->analyse($company->id, new UploadedFile($path, 'synthetic.csv', test: true), $owner->id);
    foreach ($migration->items as $item) {
        $item->update(['mapped_account_id' => $get($item->debit_minor ? '1000' : '3000')->id, 'validation_status' => 'mapped']);
    }$migrationIds[] = $migration->id;
}
$jobs['migration'] = $base + ['mode' => 'migration', 'workers' => 2, 'migration_jobs' => $migrationIds];
$results = [];
foreach ($jobs as $mode => $job) {
    $file = $folder.'/'.$mode.'.json';
    file_put_contents($file, json_encode($job, JSON_THROW_ON_ERROR));
    $processes = [];
    for ($slot = 0; $slot < $job['workers']; $slot++) {
        $processes[$slot] = new Process([PHP_BINARY, __FILE__, '--worker', $file, (string) $slot], base_path());
        $processes[$slot]->setTimeout(90);
        $processes[$slot]->start();
    }
    $deadline = microtime(true) + 45;
    do {
        $ready = true;
        foreach (array_keys($processes) as $slot) {
            if (! file_exists($file.'.ready-'.$slot)) {
                $ready = false;
            }
        }if (! $ready) {
            usleep(10000);
        }if (microtime(true) > $deadline) {
            throw new RuntimeException('Workers did not reach barrier.');
        }
    } while (! $ready);
    file_put_contents($file.'.go', 'go');
    foreach ($processes as $slot => $process) {
        $process->wait();
        file_put_contents($file.'.output-'.$slot, $process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful() || ! file_exists($file.'.result-'.$slot)) {
            throw new RuntimeException('Probe worker failed: '.$process->getErrorOutput());
        }$results[$mode][] = json_decode(file_get_contents($file.'.result-'.$slot), true, flags: JSON_THROW_ON_ERROR);
    }
}
$accepted = fn ($mode) => count(array_filter($results[$mode], fn ($result) => $result['status'] === 'accepted'));
if ($accepted('idempotency') !== 3 || count(array_filter($results['idempotency'], fn ($result) => $result['replay'])) !== 2 || QuickTransaction::where('company_id', $company->id)->count() !== 4 || $accepted('document') !== 1 || $accepted('migration') !== 1 || JournalEntry::where('company_id', $company->id)->count() !== 6 || $accepted('sequence') !== 3 || QuickTransaction::where('company_id', $company->id)->distinct()->count('transaction_no') !== 4) {
    throw new RuntimeException('Concurrency invariant failed.');
}
$report = ['status' => 'PASS', 'scope' => 'Separate PHP processes and MySQL connections against real middleware and domain services; not an HTTP load test.', 'company_id' => $company->id, 'results' => $results, 'posted_journals' => 6, 'quick_transactions' => 4, 'distinct_migration_imports' => 1];
file_put_contents(base_path(getenv('TSL_SETTINGS_ACCEPTANCE') === '1' ? 'hands-off to ChatGPT/evidence/settings-pwa-integration-2026-10-21/concurrency-probe.json' : 'hands-off to ChatGPT/evidence/concurrency-probe.json'), json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo "PASS: concurrent request replay, document posting and duplicate-source import each produced one financial event; distinct simultaneous requests received unique sequential numbers.\n";
