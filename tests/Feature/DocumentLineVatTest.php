<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\TaxCode;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class DocumentLineVatTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private function code(Company $company, string $code): TaxCode
    {
        return TaxCode::where('company_id', $company->id)->where('code', $code)->sole();
    }

    private function account(Company $company, string $code): Account
    {
        return Account::where('company_id', $company->id)->where('code', $code)->sole();
    }

    private function payload(Company $company, array $lines, array $overrides = []): array
    {
        return $overrides + ['issue_date' => $company->localNow()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1',
            'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic VAT customer'], 'lines' => $lines,
            'idempotency_key' => (string) Str::uuid()];
    }

    private function journal(BusinessDocument $document): array
    {
        return JournalEntry::where('company_id', $document->company_id)->where('source_type', 'business_document')->where('source_id', $document->id)
            ->sole()->lines()->get()->groupBy('account_id')->map(fn ($lines) => $lines->sum('debit_minor') - $lines->sum('credit_minor'))->all();
    }

    public function test_mixed_invoice_freezes_per_line_vat_and_reverses_exact_original_allocations(): void
    {
        [$company, $owner] = $this->companyFixture();
        $regular = $this->code($company, 'VAT7.5');
        $secondControl = Account::create(['company_id' => $company->id, 'code' => '2188', 'name' => 'Synthetic second VAT control',
            'type' => 'liability', 'subtype' => 'tax', 'normal_balance' => 'credit', 'active' => true]);
        $reduced = TaxCode::create(['company_id' => $company->id, 'code' => 'QA-TAX-5', 'name' => 'Synthetic reduced VAT',
            'rate' => '.05', 'kind' => 'vat', 'usage' => 'sales', 'active' => true, 'version' => 1, 'output_account_id' => $secondControl->id]);
        $exempt = TaxCode::create(['company_id' => $company->id, 'code' => 'QA-EXEMPT', 'name' => 'Synthetic exempt',
            'rate' => '0', 'kind' => 'vat', 'usage' => 'both', 'active' => true, 'version' => 1]);
        $invoiceInput = $this->payload($company, [
            ['description' => 'Taxable hardware', 'quantity' => '1', 'unit_price' => '100.00', 'tax_code_id' => $regular->id],
            ['description' => 'Exempt service', 'quantity' => '1', 'unit_price' => '200.00', 'tax_code_id' => $exempt->id],
            ['description' => 'Second taxable supply', 'quantity' => '1', 'unit_price' => '40.00', 'tax_code_id' => $reduced->id],
        ], ['currency' => 'USD', 'exchange_rate' => '2.125', 'accounting' => ['tax_mode' => 'line', 'discount_type' => 'percentage', 'discount_value' => '10']]);
        $preview = $this->postJson('/documents/invoice/preview', $invoiceInput)->assertOk()
            ->assertJsonPath('subtotal_minor', 30600)->assertJsonPath('tax_minor', 855)->assertJsonPath('total_minor', 31455);
        self::assertStringContainsString('QA-EXEMPT', $preview->json('html'));
        self::assertStringContainsString('Pending Signature', $preview->json('html'));
        $this->post('/documents/invoice', $invoiceInput + ['expected_calculation_hash' => $preview->json('calculation_hash')])->assertRedirect()->assertSessionHasNoErrors();
        $source = BusinessDocument::where('type', 'invoice')->sole();
        self::assertSame([675, 0, 180], $source->lines()->pluck('tax_minor')->all());
        $this->post('/documents/view/'.$source->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $journal = $this->journal($source);
        self::assertSame(0, array_sum($journal));
        self::assertSame(66842, $journal[$this->account($company, '1100')->id]);
        self::assertSame(-1434, $journal[$regular->output_account_id]);
        self::assertSame(-383, $journal[$secondControl->id]);
        [$taxed, $untaxed, $second] = $source->fresh('lines')->lines->all();

        $forged = $this->payload($company, [['description' => 'Forged VAT', 'quantity' => '1', 'unit_price' => '50.00', 'tax_code_id' => $regular->id]],
            ['source_document_id' => $source->id]);
        $this->postJson('/documents/sales_credit', $forged)->assertUnprocessable();
        $regular->update(['rate' => '0.19', 'version' => 2, 'active' => false, 'output_account_id' => $secondControl->id]);
        $makeCredit = function (array $lines) use ($company, $source): BusinessDocument {
            $payload = $this->payload($company, $lines, ['source_document_id' => $source->id]);
            $this->post('/documents/sales_credit', $payload)->assertRedirect()->assertSessionHasNoErrors();

            return BusinessDocument::where('type', 'sales_credit')->latest('id')->firstOrFail();
        };
        $first = $makeCredit([['source_line_id' => $taxed->id, 'unit_price' => '30.00'], ['source_line_id' => $untaxed->id, 'unit_price' => '180.00']]);
        self::assertSame([225, 0], $first->lines()->pluck('tax_minor')->all());
        $stale = $makeCredit([['source_line_id' => $taxed->id, 'unit_price' => '60.00']]);
        $this->post('/documents/view/'.$first->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(478, $this->journal($first)[$this->account($company, '2100')->id]);
        $this->postJson('/documents/view/'.$stale->id.'/post')->assertUnprocessable();
        $last = $makeCredit([['source_line_id' => $taxed->id, 'unit_price' => '60.00'], ['source_line_id' => $second->id, 'unit_price' => '36.00']]);
        $this->post('/documents/view/'.$last->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(956, $this->journal($last)[$this->account($company, '2100')->id]);
        self::assertSame(383, $this->journal($last)[$secondControl->id]);
        self::assertSame(0, $source->fresh()->balance_minor);
        self::assertSame('paid', $source->fresh()->status);

        Storage::fake('local');
        $archive = app(PrivateArtifacts::class)->absolute(app(CompanyExport::class)->create($company, $owner, 'company'));
        $inspector = app(PackageInspector::class);
        $rows = collect(iterator_to_array($inspector->rows($archive, $inspector->inspect($archive)['manifest'])));
        $record = $rows->where('entity', 'business_document_lines')->firstWhere('record.ref', 'business_document_lines:'.$last->lines()->firstOrFail()->id)['record'];
        self::assertSame('business_document_lines:'.$taxed->id, $record['source_line_id']);
        self::assertSame('accounts:'.$this->account($company, '2100')->id, $record['metadata']['vat_posting']['account_id']);
    }

    public function test_tax_codes_are_scoped_to_company_date_and_document_use(): void
    {
        [$foreign] = $this->companyFixture();
        [$company] = $this->companyFixture();
        $own = $this->code($company, 'VAT7.5');
        $outside = $this->code($foreign, 'VAT7.5');
        $own->update(['usage' => 'purchase']);
        $line = ['description' => 'Controlled selection', 'quantity' => '1', 'unit_price' => '100.00'];
        $mode = ['accounting' => ['tax_mode' => 'line', 'discount_type' => 'none']];
        foreach ([$own, $outside] as $code) {
            $this->postJson('/documents/invoice/preview', $this->payload($company, [$line + ['tax_code_id' => $code->id]], $mode))->assertUnprocessable();
        }
        $own->update(['effective_from' => $company->localNow()->addDay()->toDateString()]);
        $this->postJson('/documents/bill/preview', $this->payload($company, [$line + ['tax_code_id' => $own->id]], $mode))->assertUnprocessable();
        $own->update(['effective_from' => null]);
        $input = $this->payload($company, [$line + ['tax_code_id' => $own->id],
            ['description' => 'No VAT charge', 'quantity' => '1', 'unit_price' => '100.00']], $mode);
        $this->post('/documents/bill', $input)->assertRedirect()->assertSessionHasNoErrors();
        $bill = BusinessDocument::where('type', 'bill')->sole();
        $this->post('/documents/view/'.$bill->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
        $journal = $this->journal($bill);
        self::assertSame(750, $journal[$own->input_account_id]);
        self::assertSame(-20750, $journal[$this->account($company, '2000')->id]);
        $input['accounting']['tax_code_id'] = $own->id;
        $this->postJson('/documents/bill/preview', $input)->assertUnprocessable();
    }
}
