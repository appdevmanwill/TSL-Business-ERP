<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\TaxReturn;
use App\Services\JournalService;
use App\Services\StatutoryTaxService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class StatutoryTaxPolicyTest extends TestCase
{
    use CreatesSyntheticCompany,RefreshDatabase;

    private function input(array $overrides = []): array
    {
        return $overrides + ['policy_version' => 'NG-CIT-2026-10-22-v1', 'period_start' => '2026-01-01', 'period_end' => '2026-12-31', 'scope' => 'ordinary_resident_single_trade', 'turnover' => '200000000', 'fixed_assets' => '1000000', 'profit_mode' => 'reviewed_ngn', 'reviewed_profit' => '10000000', 'reviewed_depreciation' => '1000000', 'conversion_reason' => 'Synthetic reviewed NGN reconciliation', 'loss_brought_forward' => '0', 'allowance_brought_forward' => '0', 'franked_income' => '0', 'unrealised_net_gain' => '0', 'adjustments' => [], 'assets' => [], 'confirmed' => true, 'loss_scope_confirmed' => true, 'calculation_uuid' => (string) Str::uuid()];
    }

    public function test_transparent_current_policy_adds_book_depreciation_and_computes_cit_and_development_without_journals(): void
    {
        [$c] = $this->companyFixture();
        $r = app(StatutoryTaxService::class)->calculate($c, $this->input());
        $this->assertSame(1100000000, $r['assessable_profit_minor']);
        $this->assertSame(330000000, $r['cit_minor']);
        $this->assertSame(44000000, $r['development_levy_minor']);
        $this->assertSame(0, $r['education_tax_minor']);
        $this->assertSame(0, JournalEntry::count());
        $this->assertSame(0, TaxReturn::count());
    }

    public function test_small_company_exemption_requires_both_inclusive_annual_thresholds(): void
    {
        [$c] = $this->companyFixture();
        $s = app(StatutoryTaxService::class);
        $small = $s->calculate($c, $this->input(['turnover' => '100000000', 'fixed_assets' => '250000000']));
        $this->assertSame('small', $small['classification']);
        $this->assertSame(0, $small['tax_total_minor']);
        foreach ([['turnover' => '100000000.01', 'fixed_assets' => '0'], ['turnover' => '0', 'fixed_assets' => '250000000.01']] as $change) {
            $r = $s->calculate($c, $this->input($change));
            $this->assertSame('other', $r['classification']);
            $this->assertGreaterThan(0, $r['cit_minor']);
        }
    }

    public function test_loss_then_allowance_utilisation_carries_unutilised_amounts_and_has_no_old_two_thirds_cap(): void
    {
        [$c] = $this->companyFixture();
        $r = app(StatutoryTaxService::class)->calculate($c, $this->input(['reviewed_profit' => '100', 'reviewed_depreciation' => '0', 'loss_brought_forward' => '20', 'allowance_brought_forward' => '100']));
        $this->assertSame(2000, $r['loss_used_minor']);
        $this->assertSame(8000, $r['allowance_used_minor']);
        $this->assertSame(2000, $r['allowance_carried_forward_minor']);
        $this->assertSame(0, $r['taxable_profit_minor']);
        $this->assertSame(400, $r['development_levy_minor']);
    }

    private function asset(array $overrides = []): array
    {
        return $overrides + ['name' => 'Synthetic tax equipment', 'class' => 2, 'cost' => '1000', 'prior_allowances' => '0', 'prior_years' => 0, 'pre_2026' => false, 'in_use' => true, 'qualifying_confirmed' => true, 'taxable_use_percent' => 100, 'acquired_on' => '2026-01-01'];
    }

    public function test_class_rates_initial_zero_residue_capping_and_transitional_remaining_life_are_reproducible(): void
    {
        [$c] = $this->companyFixture();
        $assets = [$this->asset(), $this->asset(['class' => 3, 'prior_allowances' => '950']), $this->asset(['class' => 2, 'cost' => '1000', 'prior_allowances' => '600', 'prior_years' => 4, 'pre_2026' => true, 'acquired_on' => '2021-01-01'])];
        $r = app(StatutoryTaxService::class)->calculate($c, $this->input(['assets' => $assets]));
        $this->assertSame([20000, 5000, 40000], array_column($r['capital_allowances'], 'annual_allowance_minor'));
        $this->assertSame([0, 0, 0], array_column($r['capital_allowances'], 'initial_allowance_minor'));
        $this->assertSame([80000, 0, 0], array_column($r['capital_allowances'], 'closing_residue_minor'));
    }

    public function test_short_basis_proration_and_qualification_guards_apply_before_taxable_use_share(): void
    {
        [$c] = $this->companyFixture();
        $s = app(StatutoryTaxService::class);
        $r = $s->calculate($c, $this->input(['period_end' => '2026-06-30', 'assets' => [$this->asset(['taxable_use_percent' => 50]), $this->asset(['in_use' => false]), $this->asset(['qualifying_confirmed' => false])]]));
        $this->assertSame(4959, $r['capital_allowances'][0]['annual_allowance_minor']);
        $this->assertSame(0, $r['capital_allowances'][1]['annual_allowance_minor']);
        $this->assertSame(0, $r['capital_allowances'][2]['annual_allowance_minor']);
    }

    public function test_large_domestic_effective_tax_floor_has_covered_tax_top_up_and_does_not_reapply_to_small_companies(): void
    {
        [$c] = $this->companyFixture();
        $r = app(StatutoryTaxService::class)->calculate($c, $this->input(['turnover' => '50000000000', 'reviewed_profit' => '1000', 'reviewed_depreciation' => '0', 'allowance_brought_forward' => '1000']));
        $this->assertTrue($r['minimum_applies']);
        $this->assertSame(4000, $r['development_levy_minor']);
        $this->assertSame(11000, $r['minimum_top_up_minor']);
        $this->assertSame(15000, $r['tax_total_minor']);
    }

    public function test_unknown_unverified_policy_and_wrong_basis_period_cannot_calculate(): void
    {
        [$c] = $this->companyFixture();
        $this->post('/tax/calculations', $this->input(['policy_version' => 'unverified']))->assertSessionHasErrors('policy_version');
        $this->expectException(DomainException::class);
        app(StatutoryTaxService::class)->calculate($c, $this->input(['period_start' => '2025-01-01', 'period_end' => '2025-12-31']));
    }

    public function test_saved_report_freezes_rules_and_inputs_and_retries_do_not_duplicate_or_post(): void
    {
        [$c,$a] = $this->companyFixture();
        $s = app(StatutoryTaxService::class);
        $input = $this->input();
        $saved = $s->save($c, $a, $input);
        $original = $saved->calculation;
        config(['statutory.policies.NG-CIT-2026-10-22-v1.cit_rate' => '0.01']);
        $again = $s->save($c, $a, $input);
        $this->assertSame($saved->id, $again->id);
        $this->assertSame($original, $again->calculation);
        $this->get('/tax/calculations/'.$saved->id)->assertOk();
        $this->get('/tax/calculations/'.$saved->id.'/download')->assertOk()->assertJsonPath('calculation.policy.cit_rate', '0.30');
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_calculation_reference_rejects_changed_reviewed_inputs_and_nested_unknown_fields(): void
    {
        [$c, $a] = $this->companyFixture();
        $input = $this->input();
        app(StatutoryTaxService::class)->save($c, $a, $input);
        $this->post('/tax/calculations', $this->input(['adjustments' => [['kind' => 'add_back', 'label' => 'Synthetic adjustment', 'amount' => '5', 'arbitrary' => 'unreviewed']]]))->assertSessionHasErrors('adjustments.0');
        $this->expectException(DomainException::class);
        app(StatutoryTaxService::class)->save($c, $a, ['turnover' => '500'] + $input);
    }

    public function test_ledger_mode_derives_profit_and_depreciation_from_posted_company_period_only(): void
    {
        [$c,$a] = $this->companyFixture();
        $ids = Account::where('company_id', $c->id)->pluck('id', 'code');
        app(JournalService::class)->post($c->id, '2026-10-22', 'Synthetic ledger profit', [['account_id' => $ids['1000'], 'debit_minor' => 10000, 'credit_minor' => 0], ['account_id' => $ids['4000'], 'debit_minor' => 0, 'credit_minor' => 10000]], 'manual_journal', null, $a->id);
        $r = app(StatutoryTaxService::class)->calculate($c, $this->input(['profit_mode' => 'ledger']));
        $this->assertSame(10000, $r['accounting_profit_minor']);
        $this->assertSame(64, strlen($r['source_fingerprint']));
        $this->assertSame(1, JournalEntry::count());
    }
}
