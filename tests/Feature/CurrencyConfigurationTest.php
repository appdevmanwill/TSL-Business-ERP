<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\CurrencyRate;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\PaymentService;
use App\Services\QuickTransactionService;
use App\Services\SettingService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CurrencyConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_transaction_and_payment_choices_use_company_rates_and_disabling_does_not_rewrite_history(): void
    {
        $this->withoutVite();
        $owner = User::create(['name' => 'Synthetic currency owner', 'username' => Str::random(12), 'email' => Str::random(12).'@example.test', 'password' => 'synthetic-only', 'status' => 'active']);
        $company = Company::create(['name' => 'Currency fixture', 'slug' => Str::random(12), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);
        CurrencyRate::create(['company_id' => $company->id, 'base_currency' => 'NGN', 'currency' => 'USD', 'rate' => '1500.12345678', 'effective_date' => $company->localNow()->toDateString(), 'active' => true]);
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);
        foreach (['/transactions', '/payments'] as $url) {
            $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('currencyConfiguration.currencyRates.0.currency', 'USD')
                ->where('currencyConfiguration.currencyRates.0.rate', '1500.12345678'));
        }
        $account = fn (string $code) => Account::where('company_id', $company->id)->where('code', $code)->value('id');
        $data = ['type' => 'income', 'transaction_date' => $company->localNow()->toDateString(), 'currency' => 'USD', 'exchange_rate' => '1500.12345678', 'subtotal_minor' => 100,
            'cash_account_id' => $account('1000'), 'category_account_id' => $account('4000'), 'description' => 'Synthetic FX income'];
        $transaction = app(QuickTransactionService::class)->post($company->id, $data, $owner->id);
        app(SettingService::class)->set($company->id, 'documents', 'document_enabled_currencies', ['NGN']);
        foreach (['transaction', 'payment'] as $operation) {
            try {
                if ($operation === 'transaction') {
                    app(QuickTransactionService::class)->post($company->id, $data, $owner->id);
                } else {
                    app(PaymentService::class)->post($company->id, ['direction' => 'receipt', 'payment_date' => $data['transaction_date'], 'currency' => 'USD', 'exchange_rate' => '1500', 'amount_minor' => 100, 'cash_account_id' => $account('1000')], $owner->id);
                }
                self::fail('Disabled currency must reject new operations.');
            } catch (DomainException $error) {
                self::assertStringContainsString('Enable this currency', $error->getMessage());
            }
        }
        self::assertSame('1500.12345678', $transaction->fresh()->exchange_rate);
        self::assertSame(1, JournalEntry::count());
    }
}
