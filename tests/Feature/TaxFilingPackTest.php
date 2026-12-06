<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\TaxCode;
use App\Models\TaxFilingPack;
use App\Models\User;
use App\Services\CurrentTaxPostings;
use App\Services\DocumentService;
use App\Services\RoleManagementService;
use App\Services\StatutoryTaxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class TaxFilingPackTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_vat_workbook_requires_independent_review_and_keeps_frozen_evidence_and_receipt(): void
    {
        $this->travelTo(now()->setDate(2026, 3, 25)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $company->update(['tin' => '000123']);
        $reviewer = $this->reviewer($company, $owner);
        $this->invoice($company, $owner, 20000);
        $input = $this->monthly();
        $decision = $this->approval();
        $this->postJson('/tax/filing', ['month' => '2026-03'] + $input)->assertUnprocessable();
        $this->post('/tax/filing', $input)->assertRedirect()->assertSessionHasNoErrors();
        $old = TaxFilingPack::sole();
        $path = '/tax/filing/'.$old->id;
        $this->postJson('/tax/filing', ['authority' => 'synthetic authority'] + $input)->assertUnprocessable();
        $this->postJson($path.'/review', $decision)->assertUnprocessable();
        $this->get($path.'/download')->assertForbidden();
        $this->postJson($path.'/receipt', ['receipt_reference' => 'ACK-0001', 'receipt_date' => '2026-03-20', 'confirmed' => true])->assertUnprocessable();
        $this->get($path.'?sheet=3')->assertOk()->assertInertia(fn ($page) => $page->component('Tax/Filing')
            ->where('selected.tin', '000123')->where('selected.preview.rows.data.0.4', '000987')->where('canReview', false));
        $this->invoice($company, $owner, 10000);
        $ledger = JournalEntry::where('company_id', $company->id)->with('lines')->orderBy('id')->get()->toArray();
        $this->login($company, $reviewer);
        $this->postJson($path.'/review', $decision)->assertUnprocessable()->assertJsonFragment(['message' => 'The source evidence changed. Decline this workbook and prepare a fresh one.']);
        $this->post($path.'/review', ['decision' => 'decline'] + $decision)->assertRedirect($path)->assertSessionHasNoErrors();

        $this->login($company, $owner);
        $this->post('/tax/filing', $input)->assertRedirect()->assertSessionHasNoErrors();
        $pack = TaxFilingPack::latest('id')->firstOrFail();
        $path = '/tax/filing/'.$pack->id;
        $this->login($company, $reviewer);
        $this->post($path.'/review', $decision)->assertRedirect($path)->assertSessionHasNoErrors();
        $this->get($path.'/download')->assertForbidden();
        $receipt = ['receipt_reference' => 'ACK-0001', 'receipt_date' => '2026-03-20', 'confirmed' => true];
        $this->postJson($path.'/receipt', ['receipt_date' => '2026-02-27'] + $receipt)->assertUnprocessable();
        $this->post($path.'/receipt', $receipt)->assertRedirect($path)->assertSessionHasNoErrors();
        $this->post($path.'/receipt', $receipt)->assertRedirect($path)->assertSessionHasNoErrors();
        $this->postJson($path.'/receipt', ['receipt_reference' => 'OTHER'] + $receipt)->assertUnprocessable();
        $this->login($company, $owner);
        $download = $this->get($path.'/download')->assertOk()->assertDownload('tax-filing-workbook-'.$pack->id.'.xlsx');
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
        $sheetPath = tempnam(sys_get_temp_dir(), 'filing-');
        $this->assertNotFalse($sheetPath);
        try {
            file_put_contents($sheetPath, $download->streamedContent());
            $workbook = IOFactory::load($sheetPath);
            $this->assertSame(['Read me', 'VAT summary', 'VAT controls', 'VAT ledger', 'Trade lines', 'VAT payment evidence'], $workbook->getSheetNames());
            $this->assertSame('000123', $workbook->getSheetByName('Read me')->getCell('B5')->getValue());
            $this->assertSame('22.50', $workbook->getSheetByName('VAT summary')->getCell('B2')->getValue());
            $item = $workbook->getSheetByName('Trade lines')->getCell('I2');
            $this->assertSame('=1+1', $item->getValue());
            $this->assertSame(DataType::TYPE_STRING, $item->getDataType());
            $workbook->disconnectWorksheets();
        } finally {
            unlink($sheetPath);
        }
        $this->assertDatabaseHas('audit_events', ['company_id' => $company->id, 'event' => 'tax.filing_workbook.receipt_recorded', 'user_id' => $reviewer->id]);
        $this->assertDatabaseCount('tax_filing_packs', 2);
        $this->assertSame('ACK-0001', $pack->fresh()->receipt_reference);
        $this->assertSame($ledger, JournalEntry::where('company_id', $company->id)->with('lines')->orderBy('id')->get()->toArray());
        $this->postJson('/tax/filing', $input)->assertUnprocessable();
        $this->post('/tax/filing', ['as_of' => '2026-03-25'] + $input)->assertRedirect()->assertSessionHasNoErrors();
        $revision = TaxFilingPack::latest('id')->firstOrFail();
        $this->assertSame($pack->id, $revision->supersedes_id);
        $this->login($company, $reviewer);
        $this->post('/tax/filing/'.$revision->id.'/review', $decision)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson('/tax/filing/'.$revision->id.'/receipt', ['receipt_reference' => 'ack-0001'] + $receipt)->assertUnprocessable();
        $this->assertSame('ACK-0001', $pack->fresh()->receipt_reference);
        $this->companyFixture();
        $this->get($path)->assertNotFound();
        $this->get($path.'/download')->assertNotFound();
        $this->postJson($path.'/review', $decision)->assertNotFound();
        $this->postJson($path.'/receipt', $receipt)->assertNotFound();
    }

    public function test_company_tax_workbook_requires_an_approved_provision_and_freezes_the_policy_and_amounts(): void
    {
        $this->travelTo(now()->setDate(2026, 3, 25)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $reviewer = $this->reviewer($company, $owner);
        $return = app(StatutoryTaxService::class)->save($company, $owner, ['policy_version' => 'NG-CIT-2026-10-22-v1',
            'period_start' => '2026-01-01', 'period_end' => '2026-02-28', 'scope' => 'ordinary_resident_single_trade', 'turnover' => '0',
            'fixed_assets' => '0', 'profit_mode' => 'ledger', 'loss_brought_forward' => '0', 'allowance_brought_forward' => '0', 'franked_income' => '0',
            'unrealised_net_gain' => '0', 'adjustments' => [], 'assets' => [], 'confirmed' => true, 'loss_scope_confirmed' => true,
            'calculation_uuid' => (string) Str::uuid()]);
        $base = ['kind' => 'company_tax', 'tax_return_id' => $return->id] + $this->monthly();
        $this->postJson('/tax/filing', $base)->assertUnprocessable();
        $provision = app(CurrentTaxPostings::class)->prepare($company, $owner, $return, ['posting_on' => '2026-02-28', 'reference' => 'Synthetic zero provision']);
        app(CurrentTaxPostings::class)->review($company, $reviewer, $provision, $this->approval());
        $this->get('/tax/filing?calculation='.$return->id)->assertOk()->assertInertia(fn ($page) => $page->where('calculations.0.id', $return->id));
        $this->post('/tax/filing', $base)->assertRedirect()->assertSessionHasNoErrors();
        $pack = TaxFilingPack::sole();
        $this->assertSame($return->calculation['policy_sha256'], $pack->snapshot['sheets'][0]['rows'][2][1]);
        $this->assertSame($return->calculation['source_fingerprint'], $pack->snapshot['sheets'][0]['rows'][3][1]);
        $this->assertSame(['cit', '0.00', '0.00', '0.00', '0.00', '0.00'], $pack->snapshot['sheets'][3]['rows'][0]);
        $this->login($company, $reviewer);
        $path = '/tax/filing/'.$pack->id;
        $this->post($path.'/review', $this->approval())->assertRedirect($path)->assertSessionHasNoErrors();
        $this->assertSame('approved', $pack->fresh()->status);
        DB::table('tax_filing_packs')->where('id', $pack->id)->update(['snapshot_sha256' => str_repeat('0', 64)]);
        $this->login($company, $owner);
        $this->getJson($path.'/download')->assertUnprocessable();
        $this->assertDatabaseCount('journal_entries', 0);
    }

    private function monthly(): array
    {
        return ['kind' => 'vat', 'month' => '2026-02', 'as_of' => '2026-03-23', 'authority' => 'Synthetic Authority',
            'reference' => 'Synthetic Finance filing workpaper', 'confirmed' => true];
    }

    private function approval(): array
    {
        return ['decision' => 'approve', 'review_reference' => 'Synthetic independent filing review', 'confirmed' => true];
    }

    private function invoice(Company $company, User $owner, int $minor): void
    {
        $documents = app(DocumentService::class);
        $code = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->sole();
        $document = $documents->create($company->id, ['type' => 'invoice', 'issue_date' => '2026-02-08', 'currency' => 'NGN', 'exchange_rate' => '1',
            'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic Tax Customer', 'tax_id' => '000987'], 'lines' => [
                ['description' => '=1+1', 'quantity' => '1', 'unit_price_minor' => $minor, 'tax_code_id' => $code->id],
            ]], $owner->id);
        $documents->post($document, $owner->id);
    }

    private function reviewer(Company $company, User $owner): User
    {
        $user = User::create(['name' => 'Synthetic filing reviewer', 'username' => Str::random(15), 'email' => Str::random(15).'@example.test',
            'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($user->id, ['status' => 'active']);
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic filing reviewer', 'slug' => 'synthetic_filing_reviewer', 'confirmed' => true,
            'permissions' => ['tax.view', 'tax.manage', 'journals.post']]);
        $roles->assign($company, $owner, $user, [$role->id]);

        return $user;
    }

    private function login(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }
}
