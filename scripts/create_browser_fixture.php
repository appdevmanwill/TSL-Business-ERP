<?php

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Contact;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

// Synthetic local acceptance data only. Generated login details remain ignored and local.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): void {
    fwrite(STDERR, get_class($failure).': '.$failure->getMessage().PHP_EOL);
    exit(1);
});
if (! app()->environment('local') || (int) config('database.connections.mysql.port') !== 33316 || config('database.connections.mysql.database') !== 'tsl_business_candidate') {
    throw new RuntimeException('Only the isolated candidate database is allowed.');
}
$secretFile = storage_path('framework/testing/browser-fixture.json');
if (file_exists($secretFile) && User::where('username', json_decode(file_get_contents($secretFile), true)['username'])->exists()) {
    echo "Existing synthetic browser fixture retained.\n";
    exit;
}
$owner = User::create(['name' => 'Synthetic QA Owner', 'username' => 'synthetic-qa-'.Str::lower(Str::random(8)), 'email' => 'synthetic-'.Str::lower(Str::random(8)).'@example.test', 'password' => $password = bin2hex(random_bytes(20)), 'status' => 'active']);
$company = Company::create(['name' => 'Synthetic Acceptance Business', 'slug' => 'synthetic-'.Str::lower(Str::random(8)), 'base_currency' => 'NGN']);
app(CompanyBootstrapService::class)->bootstrap($company, $owner);
$cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();
$income = Account::where('company_id', $company->id)->where('code', '4000')->firstOrFail();
$expense = Account::where('company_id', $company->id)->where('code', '6000')->firstOrFail();
$vat = TaxCode::where('company_id', $company->id)->firstOrFail();
$contact = Contact::create(['company_id' => $company->id, 'type' => 'both', 'name' => 'Synthetic Customer Supplier', 'email' => 'synthetic-contact@example.test']);
$bank = BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => $cash->id, 'name' => 'Synthetic Bank', 'currency' => 'NGN', 'active' => true]);
file_put_contents($secretFile, json_encode(['username' => $owner->username, 'password' => $password, 'company_id' => $company->id, 'cash_account_id' => $cash->id, 'income_account_id' => $income->id, 'expense_account_id' => $expense->id, 'contact_id' => $contact->id, 'tax_code_id' => $vat->id, 'bank_id' => $bank->id], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo "Synthetic local browser owner, company and master records created; generated login details saved privately.\n";
