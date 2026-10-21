<?php

// Disposable local acceptance fixtures; this script refuses all other databases.
use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\MigrationJob;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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
    throw new RuntimeException('Only the explicitly isolated local candidate is allowed.');
}
$path = storage_path('framework/testing/browser-fixture.json');
$fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
$owner = User::where('username', $fixture['username'])->firstOrFail();
$company = Company::findOrFail($fixture['company_id']);
if (in_array('--tamper-migration', $argv, true) || in_array('--restore-migration', $argv, true)) {
    $uuid = $argv[2] ?? '';
    $job = MigrationJob::where('company_id', $company->id)->where('uuid', $uuid)->firstOrFail();
    if ($job->source_filename !== 'synthetic-trial-balance.csv' || $job->status !== 'review') {
        throw new RuntimeException('Tamper probe is restricted to an unimported synthetic browser fixture.');
    }
    $disk = Storage::disk('local');
    $recovery = storage_path('framework/testing/synthetic-tamper-'.$job->uuid.'.csv');
    if (in_array('--tamper-migration', $argv, true)) {
        if (file_exists($recovery) || ! hash_equals($job->source_sha256, hash('sha256', $disk->get($job->source_path)))) {
            throw new RuntimeException('Source or recovery state is not pristine.');
        }
        file_put_contents($recovery, $disk->get($job->source_path));
        $disk->put($job->source_path, file_get_contents($recovery)."\nSYNTHETIC TAMPER PROBE\n");
    } else {
        $original = file_get_contents($recovery);
        if (! hash_equals($job->source_sha256, hash('sha256', $original))) {
            throw new RuntimeException('Recovery source hash failed.');
        }
        $disk->put($job->source_path, $original);
        unlink($recovery);
    }
    echo json_encode(['source_sha256' => $job->source_sha256, 'stored_sha256' => hash('sha256', $disk->get($job->source_path))], JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
if (in_array('--snapshot', $argv, true)) {
    $entries = DB::table('journal_entries')->where('company_id', $company->id)->pluck('id');
    $totals = DB::table('journal_lines')->whereIn('journal_entry_id', $entries)->selectRaw('SUM(debit_minor) debit, SUM(credit_minor) credit')->first();
    echo json_encode(['company_id' => $company->id, 'entries' => $entries->count(), 'debit_minor' => (int) $totals->debit,
        'credit_minor' => (int) $totals->credit, 'balanced' => (int) $totals->debit === (int) $totals->credit,
        'documents' => BusinessDocument::where('company_id', $company->id)->get(['id', 'type', 'number', 'status', 'balance_minor', 'total_minor']),
        'transactions' => DB::table('quick_transactions')->where('company_id', $company->id)->get(['id', 'type', 'description', 'subtotal_minor', 'tax_minor', 'total_minor']),
        'reconciliations' => DB::table('bank_reconciliations')->whereIn('bank_account_id', DB::table('bank_accounts')->where('company_id', $company->id)->select('id'))->get(),
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
if (empty($fixture['privacy_second_company_id'])) {
    $second = Company::create(['name' => 'Synthetic Company B Privacy', 'slug' => 'synthetic-b-'.Str::lower(Str::random(10)), 'base_currency' => 'NGN']);
    app(CompanyBootstrapService::class)->bootstrap($second, $owner);
    $fixture['privacy_second_company_id'] = $second->id;
}
if (empty($fixture['privacy_other_username'])) {
    $other = User::create(['name' => 'Synthetic Separate Account', 'username' => 'synthetic-other-'.Str::lower(Str::random(10)),
        'email' => Str::random(14).'@example.test', 'password' => $secret = bin2hex(random_bytes(20)), 'status' => 'active']);
    $otherCompany = Company::create(['name' => 'Synthetic Separate Account Company', 'slug' => 'synthetic-other-'.Str::lower(Str::random(10)), 'base_currency' => 'NGN']);
    app(CompanyBootstrapService::class)->bootstrap($otherCompany, $other);
    $fixture += ['privacy_other_username' => $other->username, 'privacy_other_password' => $secret, 'privacy_other_company_id' => $otherCompany->id];
}
if (empty($fixture['privacy_attachment_id'])) {
    $doc = BusinessDocument::where('company_id', $company->id)->first() ?? app(DocumentService::class)->create($company->id,
        ['type' => 'quote', 'issue_date' => now()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1',
            'lines' => [['description' => 'Synthetic privacy fixture', 'quantity' => '1', 'unit_price_minor' => 100]]], $owner->id);
    $private = storage_path('framework/testing/synthetic-private-evidence.txt');
    file_put_contents($private, 'Synthetic private financial evidence. No real customer data.');
    $attachment = app(AttachmentService::class)->store($company->id, $doc, new UploadedFile($private, 'synthetic-private-evidence.txt', 'text/plain', null, true), $owner->id);
    $fixture['privacy_attachment_id'] = $attachment->id;
}
$fixture['company_name'] = $company->name;
$fixture['privacy_private_marker'] = 'Synthetic Acceptance Business';
$fixture['tax_output_account_id'] = Account::where('company_id', $company->id)->where('code', '2100')->value('id');
$fixture['equity_account_id'] = Account::where('company_id', $company->id)->where('code', '3000')->value('id');
$fixture['today'] = now()->toDateString();
$fixture['bank_csv_path'] = storage_path('framework/testing/synthetic-bank.csv');
file_put_contents($fixture['bank_csv_path'], "date,description,amount,reference\n".now()->toDateString().",Synthetic acceptance statement,107.50,SYN-BANK-ACCEPT\n");
$fixture['migration_csv_path'] = storage_path('framework/testing/synthetic-trial-balance.csv');
file_put_contents($fixture['migration_csv_path'], "Account,Debit,Credit\nCash & Bank,123.45,0\nShare Capital,0,123.45\nSYNTHETIC RUN ".Str::uuid().",0,0\n");
$fixture['attachment_path'] = storage_path('framework/testing/synthetic-upload.txt');
file_put_contents($fixture['attachment_path'], 'Synthetic UI upload evidence for post-integration acceptance.');
file_put_contents($path, json_encode($fixture, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo "Extended synthetic fixtures retained privately for company/account boundaries, statements, mapping and attachments.\n";
