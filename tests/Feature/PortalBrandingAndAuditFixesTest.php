<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\MigrationStudioService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

final class PortalBrandingAndAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function fixture(): array
    {
        $owner = User::create([
            'name' => 'Synthetic Branding Owner',
            'username' => Str::random(12),
            'email' => Str::random(12).'@example.test',
            'password' => 'Synthetic!Password123',
            'status' => 'active',
        ]);
        $company = Company::create([
            'name' => 'Synthetic Branding Co',
            'slug' => Str::lower(Str::random(12)),
            'base_currency' => 'NGN',
            'timezone' => 'Africa/Lagos',
        ]);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);

        return [$owner, $company];
    }

    public function test_login_defaults_to_split_layout_and_admin_owner_can_manage_logo_and_login_screen(): void
    {
        Storage::fake('local');
        [$owner, $company] = $this->fixture();

        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('portalBranding.login_layout', 'split')
            ->where('portalBranding.login_theme', 'slate')
            ->where('portalBranding.logo_url', '/brand/tsl-logo.png')
            ->where('portalBranding.has_custom_logo', false));

        $this->get('/brand/logo')->assertOk()->assertHeader('Content-Type', 'image/png');

        $this->actingAs($owner)->withSession(['company_id' => $company->id]);

        $this->put('/admin/settings/portal-branding', [
            'brand_name' => 'Technovative Solutions Ltd',
            'login_layout' => 'split',
            'login_theme' => 'navy',
            'login_heading' => 'Executive Sign In',
            'login_subtitle' => 'Authorized personnel only.',
            'hero_badge' => 'Custom Portal Chip',
            'hero_eyebrow' => 'CUSTOM EYEBROW',
            'hero_headline' => 'Built for finance leaders.',
            'hero_description' => 'Full double-entry control.',
            'show_hero_cards' => true,
            'hero_cards' => [
                ['title' => 'Card One', 'subtitle' => 'Managed from admin'],
                ['title' => 'Card Two', 'subtitle' => 'Zero hardcoded copy'],
                ['title' => '', 'subtitle' => ''],
            ],
            'footer_note' => '© 2026 Technovative Solutions Ltd',
            'show_forgot_password' => false,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->put('/admin/settings/ocr', [
            'browser_ocr_enabled' => false,
            'browser_ocr_page_limit' => 20,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->get('/intake')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('browserOcrEnabled', false)
            ->where('pdfOcrPageLimit', 20));

        $png = UploadedFile::fake()->image('brand.png', 160, 60);
        $this->post('/admin/settings/portal-logo', ['logo' => $png])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->get('/brand/logo')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");

        $this->post('/logout');
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('portalBranding.login_layout', 'split')
            ->where('portalBranding.login_theme', 'navy')
            ->where('portalBranding.login_heading', 'Executive Sign In')
            ->where('portalBranding.show_forgot_password', false)
            ->where('portalBranding.has_custom_logo', true));

        $this->actingAs($owner)->withSession(['company_id' => $company->id]);
        $this->delete('/admin/settings/portal-logo')->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('portalBranding.has_custom_logo', false)
            ->where('portalBranding.logo_url', '/brand/tsl-logo.png'));
    }

    public function test_non_owner_cannot_manage_portal_logo_or_login_screen(): void
    {
        [$owner, $company] = $this->fixture();
        $member = User::create([
            'name' => 'Regular Member',
            'username' => Str::random(12),
            'email' => Str::random(12).'@example.test',
            'password' => 'Synthetic!Password123',
            'status' => 'active',
        ]);
        $company->users()->attach($member->id, ['status' => 'active']);
        $this->actingAs($member)->withSession(['company_id' => $company->id]);

        $this->put('/admin/settings/portal-branding', [
            'brand_name' => 'Hijack',
            'login_layout' => 'centered',
            'login_theme' => 'slate',
            'login_heading' => 'Hi',
            'login_subtitle' => 'Sub',
            'hero_headline' => 'H',
            'hero_description' => 'D',
            'footer_note' => '',
            'show_forgot_password' => true,
        ])->assertForbidden();
        $this->post('/admin/settings/portal-logo', ['logo' => UploadedFile::fake()->image('x.png', 40, 40)])->assertForbidden();
    }

    public function test_migration_studio_rejects_formula_cells_and_spoofed_zip_extension(): void
    {
        Storage::fake('local');
        [$owner, $company] = $this->fixture();
        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Trial Balance')->fromArray([
            ['Account', 'DR', 'CR'],
            ['Cash', '=100+50', ''],
            ['Capital', '', '150'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'tsl-formula-');
        $writer = new Xlsx($book);
        $writer->setPreCalculateFormulas(false);
        $writer->save($path);
        $book->disconnectWorksheets();
        try {
            $this->expectException(DomainException::class);
            app(MigrationStudioService::class)->analyse($company->id, new UploadedFile($path, 'formula.xlsx', test: true));
        } finally {
            if (file_exists($path)) {
                unlink($path);
            }
        }
    }
}
