<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\TaxCode;
use App\Services\ClassificationDefaults;
use App\Services\DocumentService;
use App\Services\TaxCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class FinanceControlTest extends TestCase
{
    use CreatesSyntheticCompany,RefreshDatabase;

    public function test_new_defaults_change_only_new_document_line_classifications(): void
    {
        [$c,$a] = $this->companyFixture();
        $data = ['type' => 'invoice', 'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [['description' => 'Saved selection', 'quantity' => '1', 'unit_price_minor' => 10000]]];
        $old = app(DocumentService::class)->create($c->id, $data, $a->id);
        $ids = Account::where('company_id', $c->id)->pluck('id', 'code');
        $defaults = app(ClassificationDefaults::class)->values($c->id);
        $this->put('/admin/settings/finance/defaults', $defaults + ['confirmed' => true])->assertRedirect();
        app(ClassificationDefaults::class)->save($c, $a, array_replace($defaults, ['invoice' => $ids['4100'], 'confirmed' => true]));
        $new = app(DocumentService::class)->create($c->id, $data, $a->id);
        $this->assertSame($ids['4000'], $old->lines()->first()->account_id);
        $this->assertSame($ids['4100'], $new->lines()->first()->account_id);
    }

    public function test_taxcode_revision_keeps_saved_line_rate_snapshot_and_new_uses_updated_rate(): void
    {
        [$c,$a] = $this->companyFixture();
        $tax = TaxCode::where('company_id', $c->id)->firstOrFail();
        $data = ['type' => 'invoice', 'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [['description' => 'VAT work', 'quantity' => '1', 'unit_price_minor' => 10000, 'tax_code_id' => $tax->id]]];
        $old = app(DocumentService::class)->create($c->id, $data, $a->id);
        app(DocumentService::class)->post($old, $a->id);
        $snapshot = $old->fresh()->presentation_snapshot;
        app(TaxCodeService::class)->save($c, $a, ['code' => $tax->code, 'name' => 'Reviewed revised VAT', 'percent' => '10', 'usage' => 'both', 'output_account_id' => $tax->output_account_id, 'input_account_id' => $tax->input_account_id, 'active' => true, 'confirmed' => true], $tax);
        $new = app(DocumentService::class)->create($c->id, $data, $a->id);
        $this->assertSame(750, $old->fresh()->tax_minor);
        $this->assertSame($snapshot, $old->fresh()->presentation_snapshot);
        $this->assertSame('0.075000', $old->lines()->first()->metadata['tax']['rate']);
        $this->assertSame(1000, $new->tax_minor);
        $this->assertSame(2, $tax->fresh()->version);
    }

    public function test_taxcode_date_and_sales_purchase_use_are_enforced_at_domain_boundary(): void
    {
        [$c,$a] = $this->companyFixture();
        $tax = TaxCode::where('company_id', $c->id)->firstOrFail();
        $tax->update(['effective_from' => '2026-11-01', 'usage' => 'purchase']);
        $this->expectException(\DomainException::class);
        app(DocumentService::class)->create($c->id, ['type' => 'invoice', 'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1', 'lines' => [['description' => 'Invalid tax code', 'quantity' => '1', 'unit_price_minor' => 10000, 'tax_code_id' => $tax->id]]], $a->id);
    }

    public function test_defaults_reject_control_accounts_and_cross_company_taxcode_edit(): void
    {
        [$c,$a] = $this->companyFixture();
        $defaults = app(ClassificationDefaults::class)->values($c->id);
        $defaults['invoice'] = Account::where('company_id', $c->id)->where('subtype', 'cash')->value('id');
        $this->put('/admin/settings/finance/defaults', $defaults + ['confirmed' => true])->assertNotFound();
        $tax = TaxCode::where('company_id', $c->id)->firstOrFail();
        [$other] = $this->companyFixture();
        $this->put('/admin/settings/finance/tax-codes/'.$tax->id, [])->assertNotFound();
    }
}
