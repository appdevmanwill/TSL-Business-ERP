<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AssetCustodyEvent;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\FixedAsset;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\AssetRegisterService;
use App\Services\FixedAssetService;
use App\Services\Portability\CompanyExport;
use App\Services\Portability\PackageInspector;
use App\Services\Portability\PrivateArtifacts;
use App\Services\Portability\RestoreRecords;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class AssetCustodyTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    private function asset(Company $company, User $owner, array $overrides = []): FixedAsset
    {
        $accounts = Account::where('company_id', $company->id)->pluck('id', 'code');

        return app(AssetRegisterService::class)->create($company, $owner, $overrides + [
            'name' => 'Synthetic Laptop', 'category' => 'Hardware', 'serial_number' => 'AB_12%', 'location' => 'Original office',
            'custodian' => 'Legacy custodian', 'asset_account_id' => $accounts['1500'], 'accum_depr_account_id' => $accounts['1510'],
            'depr_expense_account_id' => $accounts['6100'], 'cash_account_id' => $accounts['1000'], 'acquired_on' => '2026-01-01',
            'cost' => '1200', 'useful_life_months' => 12, 'mode' => 'cash_purchase', 'confirmed' => true,
            'reference' => 'Synthetic acquisition evidence',
        ]);
    }

    private function employee(Company $company, string $number, string $name, bool $active = true): Employee
    {
        return Employee::create(['company_id' => $company->id, 'employee_no' => $number, 'name' => $name, 'active' => $active,
            'email' => 'private-payroll-only@example.test', 'basic_salary_minor' => 8432100]);
    }

    private function input(?Employee $employee, ?int $prior = null, array $overrides = []): array
    {
        return $overrides + ['action' => $employee ? 'assign' : 'return', 'employee_id' => $employee?->id, 'expected_event_id' => $prior,
            'occurred_on' => '2026-04-02', 'location' => 'Engineering desk', 'reference' => 'Synthetic signed custody form'];
    }

    private function member(Company $company, array $permissions): User
    {
        $user = User::create(['name' => 'Synthetic restricted user', 'username' => Str::random(15),
            'email' => Str::random(15).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Asset QA reader', 'slug' => Str::lower(Str::random(12))]);
        $role->permissions()->attach(Permission::whereIn('slug', $permissions)->pluck('id'));
        $company->users()->attach($user->id, ['status' => 'active']);
        $user->roles()->attach($role->id, ['company_id' => $company->id]);

        return $user;
    }

    public function test_handover_and_offboarding_return_preserve_custody_and_posted_ledger(): void
    {
        [$company, $owner] = $this->companyFixture();
        $asset = $this->asset($company, $owner);
        $path = '/assets/'.$asset->id.'/custody';
        app(FixedAssetService::class)->depreciate($asset, '2026-03-31', $owner->id);
        $financialState = fn () => array_diff_key($asset->fresh()->getRawOriginal(), array_flip(['custodian', 'location', 'updated_at']));
        $assetBefore = $financialState();
        $ledger = fn () => array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(), ['journal_entries', 'journal_lines']);
        $before = $ledger();
        $first = $this->employee($company, 'QA-007', 'Synthetic Engineer');
        $second = $this->employee($company, 'QA-014', 'Synthetic Analyst');
        $this->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Assets/Custody')
            ->where('asset.custodian', 'Legacy custodian')->where('current', null)->has('history.data', 0));
        $this->post($path, $this->input($first))->assertRedirect($path)->assertSessionHasNoErrors();
        $initial = $asset->custodyEvents()->sole();
        self::assertSame('Legacy custodian', $initial->previous_custodian);
        self::assertSame('QA-007', $initial->employee_number);
        $this->post($path, $this->input($second, $initial->id, ['location' => 'Remote office']))
            ->assertRedirect($path)->assertSessionHasNoErrors();
        $handover = $asset->currentCustody()->firstOrFail();
        self::assertSame('QA-007', $handover->previous_employee_number);
        $first->update(['active' => false]);
        $this->get('/assets?needs_return=1')->assertOk()->assertInertia(fn (Assert $page) => $page->has('assets.data', 0));
        $second->update(['active' => false, 'name' => 'Synthetic renamed analyst']);
        $this->get('/assets?needs_return=1&q=QA-014')->assertOk()->assertInertia(fn (Assert $page) => $page->has('assets.data', 1)
            ->where('assets.data.0.current_custody.employee.active', false)->where('assets.data.0.custodian', 'Synthetic Analyst'));
        $this->post($path, $this->input(null, $handover->id, ['location' => 'IT store']))
            ->assertRedirect($path)->assertSessionHasNoErrors();
        $return = $asset->currentCustody()->firstOrFail();
        self::assertSame('Synthetic Analyst', $return->previous_custodian);
        self::assertSame('Remote office', $return->previous_location);
        self::assertSame('QA-014', $return->previous_employee_number);
        self::assertNull($asset->fresh()->custodian);
        self::assertSame('IT store', $asset->fresh()->location);
        self::assertSame($assetBefore, $financialState());
        self::assertSame($before, $ledger());
        self::assertSame(3, AuditEvent::where('event', 'asset.custody_recorded')->where('auditable_id', $asset->id)->count());
        $this->get('/assets?needs_return=1')->assertOk()->assertInertia(fn (Assert $page) => $page->has('assets.data', 0));
        $this->get('/assets?'.http_build_query(['q' => 'AB_12%']))->assertOk()->assertInertia(fn (Assert $page) => $page->has('assets.data', 1)
            ->where('assets.data.0.id', $asset->id));
    }

    public function test_stale_requests_cross_company_inactive_employees_and_nonchronological_entries_are_rejected(): void
    {
        [$company, $owner] = $this->companyFixture();
        [$other] = $this->companyFixture();
        $this->actingAs($owner)->withSession(['company_id' => $company->id, 'password_hash_web' => $owner->getAuthPassword()]);
        $asset = $this->asset($company, $owner);
        $local = $this->employee($company, 'QA-001', 'Synthetic Local');
        $inactive = $this->employee($company, 'QA-002', 'Synthetic Inactive', false);
        $foreign = $this->employee($other, 'QA-001', 'Synthetic Foreign');
        $path = '/assets/'.$asset->id.'/custody';
        foreach ([
            [$inactive, 'employee_id', []], [$foreign, 'employee_id', []],
            [$local, 'occurred_on', ['occurred_on' => '2025-12-31']],
            [$local, 'occurred_on', ['occurred_on' => $company->localNow()->addDay()->toDateString()]],
        ] as [$employee, $error, $input]) {
            $this->postJson($path, $this->input($employee, null, $input))->assertUnprocessable()->assertJsonValidationErrors($error);
        }
        $this->post($path, $this->input($local))->assertRedirect($path)->assertSessionHasNoErrors();
        $first = $asset->custodyEvents()->sole();
        $this->postJson($path, $this->input($local))->assertUnprocessable()->assertJsonValidationErrors('custody');
        $this->postJson($path, $this->input($local, $first->id))->assertUnprocessable()->assertJsonValidationErrors('custody');
        $this->postJson($path, $this->input(null, $first->id, ['occurred_on' => '2026-04-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('occurred_on');
        app(AssetRegisterService::class)->archive($asset, $owner);
        $this->postJson($path, $this->input($local, $first->id, ['location' => 'Another site']))
            ->assertUnprocessable()->assertJsonValidationErrors('custody');
        $this->post($path, $this->input(null, $first->id))->assertRedirect($path)->assertSessionHasNoErrors();
        $this->postJson($path, $this->input(null, $asset->currentCustody()->value('asset_custody_events.id')))
            ->assertUnprocessable()->assertJsonValidationErrors('custody');
        self::assertSame(2, $asset->custodyEvents()->count());
    }

    public function test_asset_permissions_keep_custody_private_and_the_employee_picker_minimal(): void
    {
        [$company, $owner] = $this->companyFixture();
        $asset = $this->asset($company, $owner);
        $employee = $this->employee($company, 'QA-001', 'Synthetic Staff');
        $path = '/assets/'.$asset->id.'/custody';
        $this->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page->has('employees', 1)
            ->has('employees.0', fn (Assert $row) => $row->where('id', $employee->id)->where('name', 'Synthetic Staff')->where('employee_no', 'QA-001')));
        $reader = $this->member($company, ['assets.view']);
        $this->actingAs($reader)->withSession(['company_id' => $company->id, 'password_hash_web' => $reader->getAuthPassword()]);
        $this->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page->where('canManage', false)->has('employees', 0));
        $this->postJson($path, $this->input($employee))->assertForbidden();
        [$other] = $this->companyFixture();
        $this->get($path)->assertNotFound();
        $this->postJson($path, $this->input($employee))->assertNotFound();
        $this->get('/assets?q=AB')->assertOk()->assertInertia(fn (Assert $page) => $page->has('assets.data', 0));
        self::assertSame(0, $asset->custodyEvents()->count());
    }

    public function test_authorised_company_export_preserves_custody_evidence_for_inspection_without_restoring_it(): void
    {
        Storage::fake('local');
        [$company, $owner] = $this->companyFixture();
        $asset = $this->asset($company, $owner);
        $originalCustodian = str_repeat('c', 255);
        $originalLocation = str_repeat('l', 255);
        $legacyEmployeeNumber = str_repeat('0', 254).'7';
        $legacyEmployeeName = str_repeat('e', 255);
        $asset->update(['custodian' => $originalCustodian, 'location' => $originalLocation]);
        $employee = $this->employee($company, $legacyEmployeeNumber, $legacyEmployeeName);
        $this->post('/assets/'.$asset->id.'/custody', $this->input($employee))->assertRedirect()->assertSessionHasNoErrors();
        $export = app(CompanyExport::class);
        $inspector = app(PackageInspector::class);
        $locator = app(PrivateArtifacts::class);
        $path = $locator->absolute($export->create($company, $owner, 'company'));
        $manifest = $inspector->inspect($path)['manifest'];
        $rows = [];
        foreach ($inspector->rows($path, $manifest) as $item) {
            $rows[$item['record']['ref']] = $item;
        }
        $event = collect($rows)->firstWhere('entity', 'asset_custody_events')['record'];
        self::assertSame($legacyEmployeeNumber, $event['employee_number']);
        self::assertSame($legacyEmployeeName, $event['custodian']);
        self::assertSame($originalCustodian, $event['previous_custodian']);
        self::assertSame($originalLocation, $event['previous_location']);
        self::assertSame('Synthetic signed custody form', $event['reference']);
        self::assertArrayNotHasKey('employee_id', $event);
        self::assertArrayNotHasKey('basic_salary_minor', $event);
        self::assertTrue($rows[$event['fixed_asset_id']]['record']['has_custody_history']);
        self::assertSame('actors:'.$owner->id, $event['recorded_by']);

        $limited = $this->member($company, ['portability.export_company']);
        $limitedPath = $locator->absolute($export->create($company, $limited, 'company'));
        $sections = $inspector->inspect($limitedPath)['manifest']['sections'];
        self::assertNotContains('asset_custody_events', $sections);
        self::assertNotContains('employees', $sections);
        self::assertSame(1, AssetCustodyEvent::count());
        [$target, $receiver] = $this->companyFixture();
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('equipment custody history');
        app(RestoreRecords::class)->units($target, $receiver, 'historical', $manifest, $rows, [$event['fixed_asset_id'] => 'new']);
    }
}
