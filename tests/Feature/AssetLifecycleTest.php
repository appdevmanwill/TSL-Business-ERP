<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Services\AssetRegisterService;
use App\Services\FinancialStatementService;
use App\Services\FixedAssetService;
use App\Services\JournalService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class AssetLifecycleTest extends TestCase
{
    use CreatesSyntheticCompany,RefreshDatabase;

    private function input(int $company, array $overrides = []): array
    {
        $ids = Account::where('company_id', $company)->pluck('id', 'code');

        return $overrides + ['name' => 'Synthetic Equipment', 'category' => 'Equipment', 'asset_account_id' => $ids['1500'], 'accum_depr_account_id' => $ids['1510'], 'depr_expense_account_id' => $ids['6100'], 'cash_account_id' => $ids['1000'], 'acquired_on' => '2026-01-01', 'cost' => '1200', 'residual_value' => '0', 'useful_life_months' => 12, 'currency' => 'NGN', 'exchange_rate' => '1', 'mode' => 'cash_purchase', 'confirmed' => true, 'reference' => 'Synthetic verified purchase'];
    }

    public function test_cash_acquisition_posts_once_depreciation_catches_up_and_disposal_preserves_history(): void
    {
        [$c,$a] = $this->companyFixture();
        $asset = app(AssetRegisterService::class)->create($c, $a, $this->input($c->id));
        $this->assertSame(1, JournalEntry::count());
        $this->assertNotNull($asset->acquisition_line_id);
        $this->assertSame(30000, app(FixedAssetService::class)->depreciate($asset, '2026-03-31', $a->id));
        $this->assertSame(0, app(FixedAssetService::class)->depreciate($asset, '2026-03-31', $a->id));
        $ids = Account::where('company_id', $c->id)->pluck('id', 'code');
        app(AssetRegisterService::class)->dispose($asset, $a, ['date' => '2026-04-01', 'proceeds' => '1000', 'cash_account_id' => $ids['1000'], 'gain_account_id' => $ids['4100'], 'loss_account_id' => $ids['6000'], 'reason' => 'Synthetic asset sale reviewed', 'confirmed' => true]);
        $this->assertSame('disposed', $asset->fresh()->status);
        $this->assertSame(30000, $asset->fresh()->accumulated_depreciation_minor);
        $this->assertSame(3, JournalEntry::count());
        $this->assertSame(120000, $asset->fresh()->cost_minor);
    }

    public function test_http_acquisition_retry_uses_one_asset_and_one_journal_and_changed_payload_is_rejected(): void
    {
        [$c, $a] = $this->companyFixture();
        $input = $this->input($c->id) + ['idempotency_key' => (string) Str::uuid()];
        $this->post('/assets', $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/assets', $input)->assertRedirect()->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertSame(1, FixedAsset::count());
        $this->assertSame(1, JournalEntry::count());
        $this->postJson('/assets', ['cost' => '2400'] + $input)->assertUnprocessable();
        $this->assertSame(1, JournalEntry::count());
    }

    public function test_disposal_cash_proceeds_are_investing_and_reconcile_to_cash_movement(): void
    {
        [$c, $a] = $this->companyFixture();
        $asset = app(AssetRegisterService::class)->create($c, $a, $this->input($c->id));
        $ids = Account::where('company_id', $c->id)->pluck('id', 'code');
        app(AssetRegisterService::class)->dispose($asset, $a, ['date' => '2026-04-01', 'proceeds' => '1000', 'cash_account_id' => $ids['1000'], 'gain_account_id' => $ids['4100'], 'loss_account_id' => $ids['6000'], 'reason' => 'Synthetic reviewed disposal', 'confirmed' => true]);
        $flow = app(FinancialStatementService::class)->cashFlow($c->id, '2026-04-01', '2026-04-01');
        $this->assertSame(100000, $flow['investing']);
        $this->assertTrue($flow['reconciled']);
        $this->assertTrue($flow['classification_complete']);
    }

    public function test_existing_capitalisation_link_does_not_create_another_journal_and_cannot_be_reused(): void
    {
        [$c,$a] = $this->companyFixture();
        $ids = Account::where('company_id', $c->id)->pluck('id', 'code');
        $j = app(JournalService::class)->post($c->id, '2026-01-01', 'Existing purchase', [['account_id' => $ids['1500'], 'debit_minor' => 120000, 'credit_minor' => 0], ['account_id' => $ids['1000'], 'debit_minor' => 0, 'credit_minor' => 120000]], 'manual_journal', null, $a->id);
        $line = $j->lines()->where('account_id', $ids['1500'])->value('id');
        $s = app(AssetRegisterService::class);
        $s->create($c, $a, $this->input($c->id, ['mode' => 'existing_journal', 'acquisition_line_id' => $line]));
        $this->assertSame(1, JournalEntry::count());
        $this->expectException(DomainException::class);
        $s->create($c, $a, $this->input($c->id, ['mode' => 'existing_journal', 'acquisition_line_id' => $line]));
    }

    public function test_native_currency_and_policy_version_are_snapshotted_and_later_default_changes_do_not_rewrite_depreciation(): void
    {
        [$c,$a] = $this->companyFixture();
        $s = app(AssetRegisterService::class);
        $policy = $s->policy($c, $a, ['code' => 'EQUIPMENT', 'name' => 'Equipment', 'effective_from' => '2026-01-01', 'useful_life_months' => 12, 'tax_class' => 2, 'confirmed' => true]);
        $asset = $s->create($c, $a, $this->input($c->id, ['currency' => 'USD', 'exchange_rate' => '1500', 'cost' => '1', 'useful_life_months' => 12, 'policy_id' => $policy->id]));
        $this->assertSame(150000, $asset->cost_minor);
        $this->assertSame(100, $asset->native_cost_minor);
        $s->policy($c, $a, ['code' => 'EQUIPMENT', 'name' => 'Equipment revised', 'effective_from' => '2026-02-01', 'useful_life_months' => 60, 'tax_class' => 2, 'confirmed' => true]);
        $this->assertSame(1, $asset->fresh()->policy_snapshot['version']);
        $this->assertSame(12500, app(FixedAssetService::class)->depreciate($asset, '2026-01-31', $a->id));
    }

    public function test_opening_register_is_explicitly_unposted_and_archive_preserves_asset_and_depreciation_authority(): void
    {
        [$c,$a] = $this->companyFixture();
        $s = app(AssetRegisterService::class);
        $asset = $s->create($c, $a, $this->input($c->id, ['mode' => 'opening_register']));
        $this->assertSame(0, JournalEntry::count());
        $s->archive($asset, $a);
        $this->assertSame('archived', $asset->fresh()->status);
        try {
            app(FixedAssetService::class)->depreciate($asset, '2026-01-31', $a->id);
            $this->fail('Unlinked opening register depreciated.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('capitalisation', $error->getMessage());
        }
        $this->assertDatabaseHas('fixed_assets', ['id' => $asset->id]);
        $this->delete('/assets/'.$asset->id)->assertNotFound();
    }

    public function test_other_company_cannot_change_asset_status_and_depreciation_blocks_closed_period(): void
    {
        [$c,$a] = $this->companyFixture();
        $asset = app(AssetRegisterService::class)->create($c, $a, $this->input($c->id));
        [$other] = $this->companyFixture();
        $this->post('/assets/'.$asset->id.'/archive', ['confirmed' => true])->assertNotFound();
        AccountingPeriod::where('company_id', $c->id)->where('starts_on', '2026-01-01')->update(['status' => 'locked']);
        $this->expectException(DomainException::class);
        app(FixedAssetService::class)->depreciate($asset, '2026-01-31', $a->id);
    }
}
