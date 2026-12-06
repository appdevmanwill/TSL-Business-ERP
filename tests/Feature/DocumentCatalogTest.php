<?php

namespace Tests\Feature;

use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Product;
use App\Services\DocumentService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\RoleManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class DocumentCatalogTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private function item(Company $company, string $sku, bool $active = true): Product
    {
        return Product::create(['company_id' => $company->id, 'sku' => $sku, 'name' => 'Synthetic catalog service',
            'type' => 'service', 'sale_price_minor' => 52500, 'purchase_price_minor' => 18750, 'active' => $active]);
    }

    private function body(Company $company, array $lines): array
    {
        return ['issue_date' => $company->localNow()->toDateString(), 'currency' => 'NGN', 'exchange_rate' => '1',
            'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic buyer'], 'lines' => $lines, 'idempotency_key' => (string) Str::uuid()];
    }

    public function test_search_hides_foreign_and_archived_items_and_withholds_purchase_prices_from_sales(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$foreign, $sales] = $this->companyFixture();
        $item = $this->item($company, 'CATALOG-SVC');
        $this->item($company, 'CATALOG-ARCHIVED', false);
        $this->item($foreign, 'CATALOG-FOREIGN');
        $company->users()->attach($sales->id, ['status' => 'active']);
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic Sales', 'slug' => 'qa_document_sales', 'confirmed' => true,
            'permissions' => ['documents.view', 'documents.create', 'portability.export_own']]);
        $roles->assign($company, $owner, $sales, [$role->id]);
        $this->actingAs($sales)->withSession(['company_id' => $company->id, 'password_hash_web' => $sales->getAuthPassword()]);
        $this->getJson('/documents/catalog/search?q=CATALOG&type=invoice')->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $item->id)->assertJsonPath('items.0.price_minor', 52500);
        $this->getJson('/documents/catalog/search?q=CATALOG&type=bill')->assertOk()
            ->assertJsonMissingPath('items.0.price_minor');
        $this->getJson('/documents/catalog/search?q=%25%25&type=invoice')->assertOk()->assertJsonCount(0, 'items');
        $this->getJson('/documents/catalog/search?q=a&type=invoice')->assertUnprocessable();
        $body = $this->body($company, [['product_id' => $item->id, 'description' => $item->name, 'quantity' => '1', 'unit_price' => '525.00']]);
        $this->post('/documents/invoice', $body)->assertRedirect()->assertSessionHasNoErrors();
        Storage::fake('local');
        $export = app(CompanyExport::class)->create($company, $sales, 'own');
        $archive = app(PrivateArtifacts::class)->absolute($export);
        $inspector = app(PackageInspector::class);
        $rows = collect(iterator_to_array($inspector->rows($archive, $inspector->inspect($archive)['manifest'])));
        $catalog = $rows->where('entity', 'products')->sole()['record'];
        self::assertSame('CATALOG-SVC', $catalog['sku']);
        self::assertArrayNotHasKey('purchase_price_minor', $catalog);
    }

    public function test_preview_save_reopen_and_copy_keep_catalog_identity_without_changing_document_amounts(): void
    {
        [$company, $owner] = $this->companyFixture();
        $item = $this->item($company, 'CATALOG-KEEP');
        $body = $this->body($company, [
            ['product_id' => $item->id, 'description' => 'Custom managed service details', 'quantity' => '2', 'unit_price' => '511.75'],
            ['description' => 'Additional support', 'quantity' => '1', 'unit_price' => '123.45'],
        ]);
        $body['accounting'] = ['discount_type' => 'percentage', 'discount_value' => '10'];
        $preview = $this->postJson('/documents/quote/preview', $body)->assertOk()->assertJsonPath('subtotal_minor', 103225);
        $body['expected_calculation_hash'] = $preview->json('calculation_hash');
        $this->post('/documents/quote', $body)->assertRedirect()->assertSessionHasNoErrors();
        $quote = BusinessDocument::where('company_id', $company->id)->sole();
        $line = $quote->lines()->firstOrFail();
        self::assertSame($item->id, $line->product_id);
        self::assertSame('CATALOG-KEEP', $line->sku_snapshot);
        self::assertSame('Custom managed service details', $line->description);
        self::assertNull($quote->lines()->reorder('id', 'desc')->firstOrFail()->product_id);
        $copy = app(DocumentService::class)->duplicate($quote, $owner->id);
        self::assertSame($quote->total_minor, $copy->total_minor);
        self::assertSame($item->id, $copy->lines()->firstOrFail()->product_id);
        $item->update(['sku' => 'CATALOG-RENAMED', 'active' => false]);
        unset($body['expected_calculation_hash']);
        $this->put('/documents/view/'.$quote->id, $body)->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('CATALOG-KEEP', $quote->fresh('lines')->lines->first()->sku_snapshot);
        self::assertSame(103225, $quote->fresh()->total_minor);
        $this->get('/documents/view/'.$quote->id.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_direct_preview_and_creation_reject_forged_product_links(): void
    {
        [$foreign] = $this->companyFixture();
        [$company] = $this->companyFixture();
        $outside = $this->item($foreign, 'CATALOG-OUTSIDE');
        $archived = $this->item($company, 'CATALOG-DISABLED', false);
        foreach ([$outside, $archived] as $item) {
            $body = $this->body($company, [['product_id' => $item->id, 'description' => 'Forged selection', 'quantity' => '1', 'unit_price' => '500.00']]);
            $this->postJson('/documents/invoice/preview', $body)->assertUnprocessable();
            $this->postJson('/documents/invoice', $body)->assertUnprocessable();
        }
        self::assertSame(0, BusinessDocument::where('company_id', $company->id)->count());
    }
}
