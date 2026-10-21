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
if (! app()->environment('local') || (int) config('database.connections.mysql.port') !== 33316 || config('database.connections.mysql.database') !== 'tsl_business_candidate') {
    throw new RuntimeException('Restore drill is limited to the isolated localhost candidate.');
}
$admin = json_decode(file_get_contents(storage_path('framework/testing/mysql-admin.json')), true, flags: JSON_THROW_ON_ERROR);
$pdo = new PDO('mysql:host=127.0.0.1;port=33316', $admin['username'], $admin['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$restore = 'tsl_restore_'.gmdate('Ymd_His').'_'.bin2hex(random_bytes(3));
$pdo->exec("CREATE DATABASE `$restore` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$folder = storage_path('framework/testing/restore-drills/'.$restore);
mkdir($folder, 0700, true);
$options = $folder.'/client.cnf';
$password = (string) config('database.connections.mysql.password');
file_put_contents($options, "[client]\nhost=127.0.0.1\nport=33316\nuser=tsl_candidate\npassword=\"$password\"\n");
$dump = new Process(['C:/Program Files/MySQL/MySQL Server 8.4/bin/mysqldump.exe', '--defaults-extra-file='.$options, '--single-transaction', '--set-gtid-purged=OFF', '--no-tablespaces', '--skip-comments', '--skip-dump-date', 'tsl_business_candidate']);
$dump->setTimeout(120);
try {
    $dump->mustRun();
    $sql = $dump->getOutput();
    file_put_contents($folder.'/database.sql', $sql);
} finally {
    unlink($options);
}
$target = new PDO('mysql:host=127.0.0.1;port=33316;dbname='.$restore, $admin['username'], $admin['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$target->exec($sql);
$source = new PDO('mysql:host=127.0.0.1;port=33316;dbname=tsl_business_candidate', $admin['username'], $admin['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$counts = [];
foreach ($source->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
    $original = (int) $source->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
    $restored = (int) $target->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
    if ($original !== $restored) {
        throw new RuntimeException('Restored row-count mismatch: '.$table);
    }
    $counts[$table] = $restored;
}
$ledger = [];
foreach ([$source, $target] as $connection) {
    $ledger[] = $connection->query('SELECT account_id,SUM(debit_minor) debit_minor,SUM(credit_minor) credit_minor FROM journal_lines GROUP BY account_id ORDER BY account_id')->fetchAll(PDO::FETCH_ASSOC);
}
if ($ledger[0] !== $ledger[1]) {
    throw new RuntimeException('Restored ledger totals differ.');
}
$archive = new ZipArchive;
$zipPath = $folder.'/private-files.zip';
$archive->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL);
$private = storage_path('app/private');
$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($private, FilesystemIterator::SKIP_DOTS)) as $file) {
    if (! $file->isFile() || $file->getFilename() === '.gitignore') {
        continue;
    }$relative = str_replace('\\', '/', substr($file->getPathname(), strlen($private) + 1));
    $files[$relative] = hash_file('sha256', $file->getPathname());
    $archive->addFile($file->getPathname(), $relative);
}
$archive->close();
if ($files) {
    $archive->open($zipPath);
    $restoreFiles = $folder.'/private-restored';
    $archive->extractTo($restoreFiles);
    $archive->close();
    foreach ($files as $name => $hash) {
        if (! hash_equals($hash, hash_file('sha256', $restoreFiles.'/'.$name))) {
            throw new RuntimeException('Restored attachment differs.');
        }
    }
}
$result = ['status' => 'PASS', 'environment' => 'isolated localhost MySQL 8.4', 'source_schema' => 'tsl_business_candidate', 'restore_schema' => $restore, 'table_counts' => $counts, 'ledger_totals_sha256' => hash('sha256', json_encode($ledger[0])), 'private_file_count' => count($files), 'private_file_hashes' => $files, 'database_dump_sha256' => hash_file('sha256', $folder.'/database.sql'), 'note' => 'Disposable restore schema and private local backup retained. No production access.'];
file_put_contents(base_path(getenv('TSL_SETTINGS_ACCEPTANCE') === '1' ? 'hands-off to ChatGPT/evidence/settings-pwa-integration-2026-10-21/restore-drill.json' : 'hands-off to ChatGPT/evidence/restore-drill.json'), json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo 'PASS: '.count($counts).' tables restored with matching counts and ledger totals; '.count($files)." private files verified.\n";
