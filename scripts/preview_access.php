<?php

/** Local, synthetic owner preview only. Never print or pass passwords in arguments. */
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\DocumentService;
use App\Services\JournalService;
use App\Services\QuickTransactionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): void {
    // Avoid dumping database connection details, stdin or model data.
    $reason = get_class($failure) === RuntimeException::class
        ? $failure->getMessage() : 'An unexpected local error occurred ('.get_class($failure).'); no error detail or credential was disclosed.';
    fwrite(STDERR, 'Preview access failed: '.$reason.PHP_EOL);
    exit(1);
});
$mode = $argv[1] ?? 'status';
if (! in_array($mode, ['check-config', 'ensure', 'status', 'set-password'], true) || count($argv) > 2) {
    throw new RuntimeException('Use check-config, status, ensure or set-password; passwords must arrive through stdin.');
}
if (! app()->environment('local') || config('database.default') !== 'mysql'
    || config('database.connections.mysql.host') !== '127.0.0.1'
    || (int) config('database.connections.mysql.port') !== 33316
    || config('database.connections.mysql.database') !== 'tsl_business_candidate'
    || config('services.ntk_ai.mode') !== 'off'
    || config('services.ntk_ai.allow_paid_fallback')) {
    throw new RuntimeException('Only the existing isolated localhost candidate with AI off is allowed.');
}
if ($mode === 'check-config') {
    echo json_encode(['local_config_valid' => true, 'ai_mode' => 'off', 'paid_fallback' => false], JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
$path = storage_path('framework/testing/preview-demo-access.json');
$username = 'synthetic-preview-owner';
$email = 'synthetic-preview-owner@example.test';
$slug = 'synthetic-owner-preview';
$marker = 'TSL_LOCAL_SYNTHETIC_OWNER_PREVIEW_V1';

/** Protect an empty file before any secret is written. Refuse unsupported ACL setup. */
function protectPreviewSecret(string $path): void
{
    if (PHP_OS_FAMILY !== 'Windows') {
        if (! chmod($path, 0600)) {
            throw new RuntimeException('Cannot restrict preview credential permissions.');
        }

        return;
    }
    $owner = getenv('USERDOMAIN').'\\'.getenv('USERNAME');
    if (! getenv('USERDOMAIN') || ! getenv('USERNAME')) {
        throw new RuntimeException('Cannot identify the local Windows credential owner.');
    }
    $process = proc_open(['icacls.exe', $path, '/inheritance:r', '/grant:r', $owner.':F', '*S-1-5-18:F'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot configure the private preview credential ACL.');
    }
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('The private preview credential ACL could not be applied.');
    }
}

$existing = is_file($path);
if ($existing) {
    protectPreviewSecret($path);
    $access = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    if (($access['marker'] ?? null) !== $marker || ($access['username'] ?? null) !== $username) {
        throw new RuntimeException('Existing preview access is not this helper\'s reserved synthetic fixture.');
    }
    $owner = User::where('username', $username)->where('email', $email)->findOrFail($access['user_id']);
    $company = Company::where('slug', $slug)->where('name', 'Synthetic Owner Preview Business')->findOrFail($access['company_id']);
    if ($owner->isPlatformAdministrator() || ! $owner->isCompanyMember($company->id) || ! $owner->hasPermission($company->id, 'accounting.view')) {
        throw new RuntimeException('Reserved synthetic owner membership is inconsistent; no automatic repair was performed.');
    }
} elseif ($mode === 'status') {
    echo json_encode(['ready' => false, 'url' => 'http://127.0.0.1:8017/login', 'ai_mode' => 'off'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
} else {
    if ($mode === 'set-password' || User::where('username', $username)->orWhere('email', $email)->exists() || Company::where('slug', $slug)->exists()) {
        throw new RuntimeException('Reserved fixture exists without its private recovery file, or ensure must run first. Existing users were not changed.');
    }
    $file = fopen($path, 'x');
    if (! $file) {
        throw new RuntimeException('Preview credentials already exist or cannot be safely created.');
    }
    fclose($file);
    protectPreviewSecret($path);
    $access = DB::transaction(function () use ($username, $email, $slug, $marker, $path) {
        $password = bin2hex(random_bytes(24));
        $owner = User::create(['name' => 'Synthetic Preview Owner', 'display_name' => 'Preview Owner',
            'username' => $username, 'email' => $email, 'status' => 'active', 'password' => $password]);
        if ($owner->isPlatformAdministrator()) {
            throw new RuntimeException('Reserved preview identity unexpectedly overlaps platform administrator configuration. Nothing was provisioned.');
        }
        $company = Company::create(['name' => 'Synthetic Owner Preview Business', 'slug' => $slug,
            'base_currency' => 'NGN', 'timezone' => 'Africa/Lagos', 'country_code' => 'NG', 'active' => true]);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);
        $accounts = Account::where('company_id', $company->id)->get()->keyBy('code');
        $date = $company->localNow()->toDateString();
        app(JournalService::class)->post($company->id, $date, 'SYNTHETIC PREVIEW: opening owner capital', [
            ['account_id' => $accounts['1000']->id, 'debit_minor' => 10000000, 'credit_minor' => 0],
            ['account_id' => $accounts['3000']->id, 'debit_minor' => 0, 'credit_minor' => 10000000],
        ], 'manual_journal', null, $owner->id);
        $tax = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->firstOrFail();
        foreach ([['income', '4000', 1250000, 'Synthetic preview service income'], ['expense', '6000', 250000, 'Synthetic preview operating expense']] as [$type, $code, $amount, $description]) {
            app(QuickTransactionService::class)->post($company->id, ['type' => $type, 'transaction_date' => $date,
                'currency' => 'NGN', 'exchange_rate' => '1', 'subtotal_minor' => $amount, 'tax_code_id' => $tax->id,
                'cash_account_id' => $accounts['1000']->id, 'category_account_id' => $accounts[$code]->id,
                'description' => $description], $owner->id);
        }
        foreach ([['customer', 'Synthetic Preview Customer', 'invoice', 450000], ['supplier', 'Synthetic Preview Supplier', 'bill', 150000]] as [$type, $name, $documentType, $amount]) {
            $contact = Contact::create(['company_id' => $company->id, 'type' => $type, 'name' => $name, 'currency' => 'NGN']);
            app(DocumentService::class)->create($company->id, ['type' => $documentType, 'contact_id' => $contact->id,
                'issue_date' => $date, 'currency' => 'NGN', 'exchange_rate' => '1', 'notes' => 'Synthetic preview draft. No real customer or supplier.',
                'lines' => [['description' => 'Synthetic preview example', 'quantity' => '1', 'unit_price_minor' => $amount, 'tax_code_id' => $tax->id]]], $owner->id);
        }
        $access = ['marker' => $marker, 'url' => 'http://127.0.0.1:8017/login', 'username' => $username,
            'password' => $password, 'user_id' => $owner->id, 'company_id' => $company->id,
            'created_at' => now()->toIso8601String(), 'synthetic_only' => true];
        if (file_put_contents($path, json_encode($access, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new RuntimeException('Could not retain private preview access; fixture creation rolled back.');
        }

        return $access;
    });
    $owner = User::findOrFail($access['user_id']);
    $company = Company::findOrFail($access['company_id']);
}
if ($mode === 'set-password') {
    $password = rtrim(stream_get_contents(STDIN, 513), "\r\n");
    if (strlen($password) < 16 || strlen($password) > 128 || preg_match('/[\r\n\x00]/', $password)) {
        throw new RuntimeException('Choose a single-line password between 16 and 128 bytes. Nothing was changed.');
    }
    DB::transaction(function () use ($owner, $password, &$access, $path) {
        $owner->update(['password' => $password, 'remember_token' => null]);
        DB::table('sessions')->where('user_id', $owner->id)->delete();
        $access['password'] = $password;
        $access['password_changed_at'] = now()->toIso8601String();
        if (file_put_contents($path, json_encode($access, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new RuntimeException('Could not retain private preview access; password change rolled back.');
        }
    });
}
echo json_encode(['ready' => true, 'url' => $access['url'], 'username' => $username,
    'user_id' => $owner->id, 'company_id' => $company->id, 'company_name' => $company->name,
    'private_access_file' => $path, 'ai_mode' => 'off', 'paid_fallback' => false,
    'synthetic_only' => true, 'password_disclosed' => false], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
