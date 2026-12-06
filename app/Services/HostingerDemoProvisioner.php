<?php

namespace App\Services;

use App\Domain\Accounting\LedgerInvariant;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TaxCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Fresh synthetic staging data only; never a migration or repair of existing books. */
final class HostingerDemoProvisioner
{
    public const REVIEW_PERMISSIONS = [
        'dashboard.view', 'accounting.view', 'transactions.view', 'documents.view',
        'payments.view', 'contacts.view', 'banking.view', 'projects.view',
        'assets.view', 'tax.view', 'reports.view', 'reports.export',
    ];

    public const ACCOUNTANT_WRITE_PERMISSIONS = [
        'transactions.post', 'documents.create', 'documents.post',
        'payments.post', 'contacts.manage', 'journals.post',
    ];

    /** @return array<string, mixed> Non-sensitive verification summary. */
    public function provision(array $credentials): array
    {
        $this->assertSafeRuntime();
        $accounts = $this->validateCredentials($credentials);

        return DB::transaction(function () use ($accounts): array {
            $this->assertEmptyApplicationDatabase();
            $date = now('Africa/Lagos')->toDateString();
            $users = [];
            foreach ($accounts as $key => $account) {
                $users[$key] = User::create($account + ['status' => 'active']);
            }

            $companies = [];
            foreach ([
                'review' => ['DEMO - TSL Synthetic Financial Review', 'tsl-demo-financial-review'],
                'sandbox' => ['DEMO - Disposable Accounting Sandbox', 'tsl-demo-accounting-sandbox'],
            ] as $key => [$name, $slug]) {
                $company = Company::create([
                    'name' => $name, 'legal_name' => $name, 'slug' => $slug,
                    'email' => 'synthetic-company@example.test', 'country_code' => 'NG',
                    'base_currency' => 'NGN', 'timezone' => 'Africa/Lagos',
                    'financial_year_start' => substr($date, 0, 4).'-01-01', 'active' => true,
                ]);
                app(CompanyBootstrapService::class)->bootstrap($company, $users['owner']);
                $users['owner']->companies()->updateExistingPivot($company->id, [
                    'is_default' => $key === 'review', 'status' => 'active',
                ]);
                $this->seedFinancialExamples($company, $users['owner'], $date);
                app(SettingService::class)->set($company->id, 'ai', 'ai_mode', 'off');
                app(SettingService::class)->set($company->id, 'ai', 'ai_chat_enabled', false);
                $companies[$key] = $company;
            }

            $this->attachClientRole($users['reviewer'], $companies['review'],
                'demo_financial_reviewer', 'Demo Financial Reviewer', self::REVIEW_PERMISSIONS);
            $this->attachClientRole($users['accountant'], $companies['sandbox'],
                'demo_accounting_tester', 'Demo Accounting Tester',
                [...self::REVIEW_PERMISSIONS, ...self::ACCOUNTANT_WRITE_PERMISSIONS]);
            app(SettingService::class)->set(null, 'auth', 'registration_enabled', false);

            $summary = [
                'status' => 'PASS', 'fixture' => 'TSL_HOSTINGER_SYNTHETIC_DEMO_V1',
                'as_of' => $date, 'synthetic_only' => true, 'ai_mode' => 'off',
                'paid_fallback' => false, 'registration_enabled' => false,
                'mail_transport' => config('mail.default'), 'accounts' => [], 'companies' => [],
            ];
            foreach ($users as $key => $user) {
                if (! Hash::check($accounts[$key]['password'], $user->password)) {
                    throw new RuntimeException('Demo password hash verification failed.');
                }
                $summary['accounts'][$key] = [
                    'id' => $user->id, 'username' => $user->username,
                    'company_ids' => $user->companies()->pluck('companies.id')->all(),
                    'permissions' => $user->roles()->with('permissions')->get()
                        ->flatMap->permissions->pluck('slug')->unique()->sort()->values()->all(),
                ];
            }
            foreach ($companies as $key => $company) {
                $summary['companies'][$key] = [
                    'id' => $company->id, 'name' => $company->name,
                    'currency' => 'NGN', 'ledger' => $this->verifyLedger($company, $date),
                ];
            }

            return $summary;
        });
    }

    private function assertSafeRuntime(): void
    {
        if (PHP_SAPI !== 'cli' || ! app()->environment(['staging', 'testing'])
            || config('tsl.demo_enabled') !== true
            || config('services.ntk_ai.mode') !== 'off'
            || (bool) config('services.ntk_ai.allow_paid_fallback')
            || ! in_array(config('mail.default'), ['log', 'array'], true)) {
            throw new RuntimeException('Synthetic provisioning requires explicit staging demo mode, CLI, AI off and inert mail.');
        }
    }

    private function assertEmptyApplicationDatabase(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasTable('companies') || ! Schema::hasTable('migrations')) {
            throw new RuntimeException('The isolated demo schema must be migrated before provisioning.');
        }
        // A permission catalogue is harmless; no other pre-existing records are adopted.
        foreach (Schema::getTableListing(null, false) as $table) {
            if (! in_array($table, ['migrations', 'permissions', 'sqlite_sequence'], true)
                && DB::table($table)->exists()) {
                throw new RuntimeException('Refusing to provision a database containing existing application records.');
            }
        }
    }

    /** Validate privately; exception messages deliberately omit supplied values. */
    private function validateCredentials(array $credentials): array
    {
        $accounts = $credentials['accounts'] ?? null;
        if (! is_array($accounts) || count($accounts) !== 3
            || array_diff(['owner', 'accountant', 'reviewer'], array_keys($accounts))) {
            throw new RuntimeException('Private credential input must contain exactly the three required demo accounts.');
        }
        $clean = $seenUsernames = $seenEmails = $seenPasswords = [];
        foreach (['owner', 'accountant', 'reviewer'] as $key) {
            $account = $accounts[$key];
            if (! is_array($account)) {
                throw new RuntimeException('Invalid demo account input.');
            }
            foreach (['name', 'username', 'email', 'password'] as $field) {
                if (! isset($account[$field]) || ! is_string($account[$field]) || str_contains($account[$field], "\0")) {
                    throw new RuntimeException('Missing or invalid demo account field.');
                }
            }
            $username = strtolower($account['username']);
            $email = strtolower($account['email']);
            $domain = substr(strrchr($email, '@') ?: '', 1);
            if (trim($account['name']) === '' || mb_strlen($account['name']) > 255
                || ! preg_match('/\A[a-z0-9][a-z0-9_-]{2,99}\z/D', $username)
                || ! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255
                || (! str_ends_with($domain, '.test') && ! str_ends_with($domain, '.invalid')
                    && ! in_array($domain, ['example.com', 'example.net', 'example.org'], true))
                || strlen($account['password']) < 16 || strlen($account['password']) > 72
                || preg_match('/[\r\n]/', $account['password'])
                || in_array($username, $seenUsernames, true) || in_array($email, $seenEmails, true)
                || in_array($account['password'], $seenPasswords, true)) {
                throw new RuntimeException('Demo credentials must be distinct, synthetic and valid with bcrypt-safe unique passwords.');
            }
            $clean[$key] = ['name' => trim($account['name']), 'username' => $username,
                'email' => $email, 'password' => $account['password']];
            $seenUsernames[] = $username;
            $seenEmails[] = $email;
            $seenPasswords[] = $account['password'];
        }

        return $clean;
    }

    private function attachClientRole(User $user, Company $company, string $slug, string $name, array $permissions): void
    {
        $role = Role::create(['company_id' => $company->id, 'slug' => $slug, 'name' => $name, 'system' => true]);
        $permissionIds = Permission::whereIn('slug', $permissions)->pluck('id');
        if ($permissionIds->count() !== count($permissions)) {
            throw new RuntimeException('Required demo permissions are missing from the permission catalogue.');
        }
        $role->permissions()->sync($permissionIds);
        $user->companies()->attach($company->id, ['is_default' => true, 'status' => 'active']);
        $user->roles()->attach($role->id, ['company_id' => $company->id]);
    }

    private function seedFinancialExamples(Company $company, User $owner, string $date): void
    {
        $accounts = Account::where('company_id', $company->id)->get()->keyBy('code');
        app(JournalService::class)->post($company->id, $date, 'DEMO SAMPLE: invented opening owner capital', [
            ['account_id' => $accounts['1000']->id, 'debit_minor' => 10000000, 'credit_minor' => 0],
            ['account_id' => $accounts['3000']->id, 'debit_minor' => 0, 'credit_minor' => 10000000],
        ], 'manual_journal', null, $owner->id, ['synthetic_demo' => true]);
        $tax = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->firstOrFail();
        foreach ([['income', '4000', 1250000], ['expense', '6000', 250000]] as [$type, $code, $amount]) {
            app(QuickTransactionService::class)->post($company->id, [
                'type' => $type, 'transaction_date' => $date, 'currency' => 'NGN', 'exchange_rate' => '1',
                'subtotal_minor' => $amount, 'tax_code_id' => $tax->id, 'cash_account_id' => $accounts['1000']->id,
                'category_account_id' => $accounts[$code]->id, 'description' => 'DEMO SAMPLE: invented '.$type,
                'reference' => 'SYNTHETIC-DEMO-'.strtoupper($type),
            ], $owner->id);
        }
        BankAccount::create(['company_id' => $company->id, 'ledger_account_id' => $accounts['1000']->id,
            'name' => 'DEMO - Synthetic cash account (no bank connection)', 'currency' => 'NGN', 'active' => true]);
        foreach ([['customer', 'invoice', 450000], ['supplier', 'bill', 150000]] as [$type, $documentType, $amount]) {
            $contact = Contact::create(['company_id' => $company->id, 'type' => $type,
                'name' => 'DEMO - Invented '.$type, 'email' => $type.'@example.test', 'currency' => 'NGN']);
            app(DocumentService::class)->create($company->id, [
                'type' => $documentType, 'contact_id' => $contact->id, 'issue_date' => $date,
                'currency' => 'NGN', 'exchange_rate' => '1',
                'notes' => 'DEMO SAMPLE DATA ONLY. Draft example; no real customer or financial obligation.',
                'lines' => [['description' => 'DEMO - Invented service', 'quantity' => '1',
                    'unit_price_minor' => $amount, 'tax_code_id' => $tax->id]],
            ], $owner->id);
        }
    }

    /** Assert independent fixed expectations, not merely that debits equal credits. */
    private function verifyLedger(Company $company, string $date): array
    {
        $entries = JournalEntry::where('company_id', $company->id)->with('lines')->get();
        $debit = $credit = 0;
        foreach ($entries as $entry) {
            if ($entry->status !== 'posted') {
                throw new RuntimeException('Unexpected unposted demo journal.');
            }
            $totals = LedgerInvariant::assertBalanced($entry->lines->map(fn ($line) => [
                'debit_minor' => (int) $line->debit_minor, 'credit_minor' => (int) $line->credit_minor,
            ])->all());
            $debit += $totals['debit_minor'];
            $credit += $totals['credit_minor'];
        }
        $statements = app(FinancialStatementService::class);
        $trial = collect($statements->trialBalance($company->id, $date))->keyBy('code');
        $income = $statements->incomeStatement($company->id, substr($date, 0, 4).'-01-01', $date);
        $balance = $statements->balanceSheet($company->id, $date);
        $cash = $statements->cashFlow($company->id, substr($date, 0, 4).'-01-01', $date);
        $expected = ['1000' => 11075000, '1150' => 18750, '2100' => 93750,
            '3000' => 10000000, '4000' => 1250000, '6000' => 250000];
        foreach ($expected as $code => $minor) {
            if (($trial->get((string) $code)['balance_minor'] ?? null) !== $minor) {
                throw new RuntimeException('Synthetic demo ledger account expectation failed.');
            }
        }
        if ($entries->count() !== 3 || $debit !== 11612500 || $credit !== 11612500
            || $income['revenue'] !== 1250000 || $income['expenses'] !== 250000 || $income['profit_minor'] !== 1000000
            || ! $balance['balanced'] || $balance['assets_minor'] !== 11093750
            || $balance['liabilities_minor'] !== 93750 || $balance['equity_minor'] !== 11000000
            || ! $cash['reconciled'] || $cash['closing_cash_minor'] !== 11075000
            || BusinessDocument::where('company_id', $company->id)->where('status', 'draft')->count() !== 2) {
            throw new RuntimeException('Synthetic demo financial statement expectation failed.');
        }

        return ['status' => 'PASS', 'posted_journals' => 3, 'draft_documents' => 2,
            'debit_minor' => $debit, 'credit_minor' => $credit, 'accounts_minor' => $expected,
            'revenue_minor' => 1250000, 'expense_minor' => 250000, 'profit_minor' => 1000000,
            'assets_minor' => 11093750, 'liabilities_minor' => 93750, 'equity_minor' => 11000000,
            'cash_minor' => 11075000, 'balance_sheet_balanced' => true, 'cashflow_reconciled' => true];
    }
}
