<?php

// Synthetic shell acceptance only; private logins never leave ignored runtime storage.
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): void {
    fwrite(STDERR, 'Synthetic preview acceptance preparation failed; private diagnostics withheld.'.PHP_EOL);
    exit(1);
});
if (! app()->environment('local') || config('database.default') !== 'mysql'
    || config('database.connections.mysql.host') !== '127.0.0.1'
    || (int) config('database.connections.mysql.port') !== 33316
    || config('database.connections.mysql.database') !== 'tsl_business_candidate'
    || config('services.ntk_ai.mode') !== 'off' || config('services.ntk_ai.allow_paid_fallback')) {
    throw new RuntimeException('Isolated AI-off candidate required.');
}
$access = json_decode(file_get_contents(storage_path('framework/testing/preview-demo-access.json')), true, flags: JSON_THROW_ON_ERROR);
$owner = User::where('username', 'synthetic-preview-owner')->findOrFail($access['user_id']);
$company = Company::where('slug', 'synthetic-owner-preview')->findOrFail($access['company_id']);
$path = storage_path('framework/testing/preview-acceptance.json');
if (! is_file($path)) {
    if (User::where('username', 'synthetic-preview-limited')->exists() || Company::where('slug', 'synthetic-preview-second')->exists()) {
        throw new RuntimeException('Unexpected reserved fixture collision.');
    }
    $handle = fopen($path, 'x');
    fclose($handle);
    $identity = getenv('USERDOMAIN').'\\'.getenv('USERNAME');
    $process = proc_open(['icacls.exe', $path, '/inheritance:r', '/grant:r', $identity.':F', '*S-1-5-18:F'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($process) || ! getenv('USERNAME') || ! getenv('USERDOMAIN')) {
        throw new RuntimeException('Private ACL unavailable.');
    }
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Private ACL failed.');
    }
    $fixture = DB::transaction(function () use ($owner, $company, $path) {
        $second = Company::create(['name' => 'Synthetic Preview Second Company', 'slug' => 'synthetic-preview-second',
            'country_code' => 'NG', 'base_currency' => 'NGN', 'timezone' => 'Africa/Lagos', 'active' => true]);
        app(CompanyBootstrapService::class)->bootstrap($second, $owner);
        $limited = User::create(['name' => 'Synthetic Preview Read Only', 'username' => 'synthetic-preview-limited',
            'email' => 'synthetic-preview-limited@example.test', 'status' => 'active', 'password' => $password = bin2hex(random_bytes(24))]);
        $limited->companies()->attach($company->id, ['is_default' => true, 'status' => 'active']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Synthetic preview read only', 'slug' => 'synthetic-preview-read-only']);
        $role->permissions()->sync(Permission::whereIn('slug', ['dashboard.view', 'reports.view', 'transactions.view'])->pluck('id'));
        $limited->roles()->attach($role->id, ['company_id' => $company->id]);
        $data = ['marker' => 'SYNTHETIC_PREVIEW_ACCEPTANCE_V1', 'company_id' => $company->id,
            'second_company_id' => $second->id, 'limited_username' => $limited->username, 'limited_password' => $password];
        file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX);

        return $data;
    });
} else {
    $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    if (($fixture['marker'] ?? null) !== 'SYNTHETIC_PREVIEW_ACCEPTANCE_V1' || $fixture['company_id'] !== $company->id) {
        throw new RuntimeException('Unexpected fixture identity.');
    }
}
$image = imagecreatetruecolor(96, 96);
imagefill($image, 0, 0, imagecolorallocate($image, 20, 70, 140));
imagestring($image, 5, 20, 38, 'DEMO', imagecolorallocate($image, 255, 255, 255));
imagepng($image, storage_path('framework/testing/preview-company-logo.png'));
$replacement = imagecreatetruecolor(64, 64);
imagefill($replacement, 0, 0, imagecolorallocate($replacement, 20, 100, 70));
imagestring($replacement, 5, 12, 24, 'DEMO', imagecolorallocate($replacement, 255, 255, 255));
imagepng($replacement, storage_path('framework/testing/preview-company-logo-replacement.png'));
echo json_encode(['status' => 'PASS', 'company_id' => $company->id, 'second_company_id' => $fixture['second_company_id'],
    'ai_mode' => 'off', 'passwords_exported' => false, 'data_scope' => 'Dedicated synthetic preview only']).PHP_EOL;
