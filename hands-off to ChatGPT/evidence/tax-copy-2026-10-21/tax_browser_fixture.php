<?php

// Disposable metadata only. Refuse every real/hosted database and financial write.
use App\Models\Company;
use App\Models\TaxRegime;
use App\Models\TaxReturn;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$root = dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): void {
    fwrite(STDERR, get_class($failure).": Synthetic tax fixture action failed; private diagnostics withheld.\n");
    exit(1);
});
if (! app()->environment('local') || config('database.connections.mysql.host') !== '127.0.0.1'
    || (int) config('database.connections.mysql.port') !== 33316
    || config('database.connections.mysql.database') !== 'tsl_business_candidate'
    || config('services.ntk_ai.mode') !== 'off') {
    throw new RuntimeException('Isolated local AI-off candidate required.');
}
$path = storage_path('framework/testing/tax-copy-fixture.json');
$command = $argv[1] ?? '';
if ($command === 'prepare') {
    if (is_file($path)) {
        $previous = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (empty($previous['cleaned_up']) || ! str_starts_with($previous['slug'], 'synthetic-tax-copy-')
            || Company::whereKey($previous['company_id'])->exists()) {
            throw new RuntimeException('Existing fixture must be reviewed before another preparation.');
        }
    }
    $original = json_decode(file_get_contents(storage_path('framework/testing/browser-fixture.json')), true, flags: JSON_THROW_ON_ERROR);
    if (! str_starts_with($original['username'], 'synthetic-qa-')) {
        throw new RuntimeException('Synthetic owner required.');
    }
    if (TaxRegime::where('country_code', 'XZ')->exists()) {
        throw new RuntimeException('Reserved synthetic country has existing metadata.');
    }
    $owner = User::where('username', $original['username'])->firstOrFail();
    $company = DB::transaction(function () use ($owner) {
        $company = Company::create(['name' => 'Synthetic tax wording review', 'slug' => 'synthetic-tax-copy-'.Str::uuid(),
            'country_code' => 'XZ', 'base_currency' => 'NGN', 'timezone' => 'Africa/Lagos', 'active' => true]);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);
        return $company;
    });
    file_put_contents($path, json_encode(['company_id' => $company->id, 'slug' => $company->slug, 'regime_id' => null], JSON_THROW_ON_ERROR));
} else {
    $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $company = Company::findOrFail($fixture['company_id']);
    if (! str_starts_with($company->slug, 'synthetic-tax-copy-') || $company->slug !== $fixture['slug'] || $company->country_code !== 'XZ'
        || DB::table('journal_entries')->where('company_id', $company->id)->exists()) {
        throw new RuntimeException('Fixture identity or no-journal guard failed.');
    }
    if ($command === 'populate') {
        if ($fixture['regime_id'] || $company->id !== (int) $fixture['company_id']) {
            throw new RuntimeException('Fixture already populated.');
        }
        $regime = DB::transaction(function () use ($company) {
            $regime = TaxRegime::create(['country_code' => 'XZ', 'name' => 'Synthetic saved metadata', 'effective_from' => '2000-01-01',
                'rules' => ['scope' => 'DISPLAY ONLY', 'untrusted_note' => '<img src=x onerror=window.__taxCopyXss=1>'], 'active' => true]);
            TaxReturn::create(['company_id' => $company->id, 'tax_regime_id' => $regime->id, 'type' => 'vat',
                'period_start' => '2026-01-01', 'period_end' => '2026-01-31', 'amount_minor' => 12345, 'status' => 'draft',
                'calculation' => ['fixture' => 'SYNTHETIC SAVED RECORD; NOT A TAX COMPUTATION']]);
            return $regime;
        });
        $fixture['regime_id'] = $regime->id;
        file_put_contents($path, json_encode($fixture, JSON_THROW_ON_ERROR));
    } elseif ($command === 'cleanup') {
        DB::transaction(function () use ($company, $fixture) {
            $company->delete();
            if ($fixture['regime_id']) {
                TaxRegime::whereKey($fixture['regime_id'])->where('country_code', 'XZ')->where('name', 'Synthetic saved metadata')->delete();
            }
        });
        // Keep only non-secret fixture identity for audit; never remove shared/runtime data.
        $fixture['cleaned_up'] = true;
        file_put_contents($path, json_encode($fixture, JSON_THROW_ON_ERROR));
        echo json_encode(['status' => 'PASS', 'disposable_company_removed' => ! Company::whereKey($company->id)->exists(), 'financial_journals_created' => 0]).PHP_EOL;
        exit;
    } elseif ($command !== 'snapshot') {
        throw new RuntimeException('Unknown fixture action.');
    }
}
echo json_encode(['status' => 'PASS', 'company_id' => $company->id,
    'saved_regimes' => TaxRegime::where('country_code', 'XZ')->count(),
    'saved_returns' => TaxReturn::where('company_id', $company->id)->count(),
    'financial_journals_created' => DB::table('journal_entries')->where('company_id', $company->id)->count()]).PHP_EOL;
