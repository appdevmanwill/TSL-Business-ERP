<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\TaxCode;
use App\Models\User;
use App\Models\VatRemittanceReview;
use App\Services\DocumentService;
use App\Services\JournalService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\RoleManagementService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

final class MonthlyTaxScheduleTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private function account(Company $company, string $code): int
    {
        return Account::where('company_id', $company->id)->where('code', $code)->sole()->id;
    }

    private function book(Company $company, User $owner, string $type, string $date, int $minor): void
    {
        $code = TaxCode::where('company_id', $company->id)->where('code', 'VAT7.5')->sole();
        $service = app(DocumentService::class);
        $document = $service->create($company->id, ['type' => $type, 'issue_date' => $date, 'currency' => 'NGN', 'exchange_rate' => '1',
            'contact_mode' => 'manual', 'customer' => ['name' => 'Synthetic tax schedule party'],
            'lines' => [['description' => 'Synthetic taxable activity', 'quantity' => '1', 'unit_price_minor' => $minor, 'tax_code_id' => $code->id]]], $owner->id);
        $service->post($document, $owner->id);
    }

    private function login(Company $company, User $actor): void
    {
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);
    }

    public function test_monthly_vat_keeps_ledger_periods_and_reviewed_cash_evidence_separate(): void
    {
        $this->travelTo(now()->setDate(2026, 3, 25)->setTime(12, 0));
        [$company, $owner] = $this->companyFixture();
        $this->book($company, $owner, 'invoice', '2026-01-25', 10000);
        $this->book($company, $owner, 'invoice', '2026-02-08', 20000);
        $this->book($company, $owner, 'bill', '2026-02-18', 8000);
        $vat = $this->account($company, '2100');
        $cash = $this->account($company, '1000');
        $journals = app(JournalService::class);
        $payment = $journals->post($company->id, '2026-03-10', 'Synthetic VAT payment', [
            ['account_id' => $vat, 'debit_minor' => 700], ['account_id' => $cash, 'credit_minor' => 700],
        ], 'manual_journal', userId: $owner->id);
        $original = $payment->fresh('lines')->toArray();
        $this->get('/tax/monthly?month=2026-02&as_of=2026-03-25')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Tax/MonthlySchedule')->where('schedule.through', '2026-02-28')->where('schedule.vat.output_minor', 1500)
            ->where('schedule.vat.input_minor', 600)->where('schedule.vat.linked_to_month_minor', 0)
            ->where('schedule.vat.accounts.1.opening_minor', 750)->where('schedule.vat.accounts.1.closing_minor', 2250));

        $url = '/tax/monthly/vat-remittances';
        $input = ['month' => '2026-02', 'journal_number' => $payment->entry_no, 'authority' => 'Synthetic authority',
            'receipt_reference' => 'QA-VAT-RECEIPT', 'receipt_amount' => '7.00', 'confirmed' => true];
        $this->postJson($url, ['receipt_amount' => '6.99'] + $input)->assertUnprocessable();
        $this->postJson($url, ['month' => '2026-04'] + $input)->assertUnprocessable();
        $this->post($url, $input)->assertRedirect('/tax/monthly?month=2026-02')->assertSessionHasNoErrors();
        $record = VatRemittanceReview::sole();
        $this->assertSame('pending', $record->status);
        $this->get('/tax/monthly?month=2026-02&as_of=2026-03-25')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Tax/MonthlySchedule')->where('evidence.data.0.paid_on', '2026-03-10'));
        $this->postJson($url, $input)->assertUnprocessable();
        $decision = ['decision' => 'confirm', 'review_reference' => 'Synthetic independent review of the receipt', 'confirmed' => true];
        $this->postJson($url.'/'.$record->id.'/review', $decision)->assertUnprocessable();
        $reviewer = User::create(['name' => 'Synthetic VAT reviewer', 'username' => Str::random(15), 'email' => Str::random(15).'@example.test',
            'password' => Str::random(40), 'status' => 'active']);
        $company->users()->attach($reviewer->id, ['status' => 'active']);
        $roles = app(RoleManagementService::class);
        $role = $roles->save($company, $owner, ['name' => 'Synthetic tax reviewer', 'slug' => 'synthetic_tax_reviewer', 'confirmed' => true,
            'permissions' => ['tax.view', 'tax.manage', 'journals.post']]);
        $roles->assign($company, $owner, $reviewer, [$role->id]);
        $this->login($company, $reviewer);
        $this->post($url.'/'.$record->id.'/review', $decision)->assertRedirect('/tax/monthly?month=2026-02')->assertSessionHasNoErrors();
        $download = fn (string $month, string $date) => $this->getJson('/tax/monthly/download?month='.$month.'&as_of='.$date)
            ->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="tax-schedule-'.$month.'.json"');
        $download('2026-02', '2026-03-09')->assertJsonPath('vat.linked_to_month_minor', 0);
        $download('2026-02', '2026-03-10')->assertJsonPath('vat.linked_to_month_minor', 700)
            ->assertJsonPath('vat.accounts.1.confirmed_remittances_minor', 0)->assertJsonPath('vat.accounts.1.closing_minor', 2250);
        $download('2026-03', '2026-03-10')->assertJsonPath('vat.linked_to_month_minor', 0)
            ->assertJsonPath('vat.accounts.1.confirmed_remittances_minor', 700)->assertJsonPath('vat.accounts.1.closing_minor', 1550);
        self::assertSame($original, $payment->fresh('lines')->toArray());
        self::assertSame(4, JournalEntry::where('company_id', $company->id)->count());

        try {
            $journals->reverse($payment, '2026-02-18', 'Synthetic early reversal to reject', $owner->id);
            self::fail('The reversal preceded the confirmed cash payment.');
        } catch (DomainException $error) {
            self::assertStringContainsString('cannot precede', $error->getMessage());
        }
        $journals->reverse($payment, '2026-03-18', 'Synthetic confirmation that payment was returned', $owner->id);
        $download('2026-02', '2026-03-18')->assertJsonPath('vat.linked_to_month_minor', 0);
        $download('2026-03', '2026-03-18')->assertJsonPath('vat.accounts.1.confirmed_remittances_minor', 0)
            ->assertJsonPath('vat.accounts.1.closing_minor', 2250);
        self::assertSame('confirmed', $record->fresh()->status);
        $this->assertDatabaseHas('audit_events', ['event' => 'vat.remittance_evidence_reviewed', 'company_id' => $company->id, 'user_id' => $reviewer->id]);

        Storage::fake('local');
        $archive = app(PrivateArtifacts::class)->absolute(app(CompanyExport::class)->create($company, $owner, 'company'));
        $inspector = app(PackageInspector::class);
        $manifest = $inspector->inspect($archive)['manifest'];
        self::assertSame(1, $manifest['counts']['vat_remittance_reviews']);
        $rows = collect(iterator_to_array($inspector->rows($archive, $manifest)));
        $row = $rows->firstWhere('entity', 'vat_remittance_reviews')['record'];
        self::assertSame('journal_entries:'.$payment->id, $row['journal_entry_id']);
        self::assertArrayNotHasKey('receipt_key', $row);
        self::assertArrayNotHasKey('review_reference', $row);
    }
}
