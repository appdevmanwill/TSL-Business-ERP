<?php

namespace Tests\Feature;

use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CompanyLogoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
    }

    private function fixture(): array
    {
        $owner = User::create(['name' => 'Synthetic Branding Owner', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => 'Synthetic!Password123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Branded Company', 'slug' => Str::lower(Str::random(12)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);

        return [$owner, $company];
    }

    private function upload(User $owner, Company $company, string $extension = 'png'): string
    {
        $this->actingAs($owner)->withSession(['company_id' => $company->id])->from('/admin/settings')
            ->post('/admin/settings/company-logo', ['logo' => UploadedFile::fake()->image('untrusted-name.'.$extension, 32, 32)])
            ->assertRedirect('/admin/settings')->assertSessionHasNoErrors();
        $path = $company->fresh()->logo_path;
        self::assertStringStartsWith('companies/'.$company->id.'/branding/', $path);
        Storage::disk('local')->assertExists($path);

        return $path;
    }

    public function test_owner_upload_is_private_scoped_and_never_exposes_storage_path_in_props(): void
    {
        [$owner, $company] = $this->fixture();
        $path = $this->upload($owner, $company);
        $url = $company->fresh()->logoUrl();
        self::assertSame('/companies/'.$company->id.'/logo?v='.substr(hash('sha256', $path), 0, 16), $url);
        self::assertStringNotContainsString($path, $url);
        $this->get('/admin/settings')->assertOk()->assertInertia(fn ($page) => $page
            ->where('company.logo_url', $url)->missing('company.logo_path')
            ->where('companyRecord.logo_url', $url)->missing('companyRecord.logo_path'));
        $response = $this->get('/companies/'.$company->id.'/logo')->assertOk()
            ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        self::assertStringContainsString('private', $response->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertSame(Storage::disk('local')->path($path), $response->baseResponse->getFile()->getPathname());
        self::assertSame(1, AuditEvent::where('event', 'company.logo.updated')->where('company_id', $company->id)->count());
    }

    public function test_png_jpeg_and_webp_replacements_remove_previous_managed_files_and_removal_clears_branding(): void
    {
        [$owner, $company] = $this->fixture();
        $previous = null;
        $previousUrl = null;
        foreach (['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'] as $extension => $mime) {
            $current = $this->upload($owner, $company, $extension);
            $url = $company->fresh()->logoUrl();
            self::assertStringNotContainsString($current, $url);
            if ($previous) {
                Storage::disk('local')->assertMissing($previous);
                self::assertNotSame($previousUrl, $url, 'A replacement must refresh a rendered image without exposing its private path.');
            }
            $this->get($url)->assertOk()->assertHeader('Content-Type', $mime);
            $previous = $current;
            $previousUrl = $url;
        }
        $this->delete('/admin/settings/company-logo')->assertRedirect()->assertSessionHasNoErrors();
        self::assertNull($company->fresh()->logo_path);
        Storage::disk('local')->assertMissing($previous);
        $this->get('/companies/'.$company->id.'/logo')->assertNotFound();
        $this->get('/admin/settings')->assertOk()->assertInertia(fn ($page) => $page->where('company.logo_url', null));
        self::assertSame(1, AuditEvent::where('event', 'company.logo.removed')->where('company_id', $company->id)->count());
    }

    public function test_active_member_can_see_current_company_logo_but_cannot_change_it_without_settings_permission(): void
    {
        [$owner, $company] = $this->fixture();
        $path = $this->upload($owner, $company);
        [$member] = $this->fixture();
        $company->users()->attach($member->id, ['status' => 'active']);
        $this->flushSession();
        $this->actingAs($member)->withSession(['company_id' => $company->id]);
        $this->get('/companies/'.$company->id.'/logo')->assertOk();
        $this->post('/admin/settings/company-logo', ['logo' => UploadedFile::fake()->image('logo.png')])->assertForbidden();
        $this->delete('/admin/settings/company-logo')->assertForbidden();
        self::assertSame($path, $company->fresh()->logo_path);
        Storage::disk('local')->assertExists($path);
    }

    public function test_logo_is_not_available_after_logout_or_from_another_selected_company(): void
    {
        [$owner, $company] = $this->fixture();
        $this->upload($owner, $company);
        [$otherOwner, $otherCompany] = $this->fixture();
        $this->flushSession();
        $this->actingAs($otherOwner)->withSession(['company_id' => $otherCompany->id])
            ->get('/companies/'.$company->id.'/logo')->assertNotFound();
        $otherCompany->users()->attach($owner->id, ['status' => 'active']);
        $this->flushSession();
        $this->actingAs($owner)->withSession(['company_id' => $otherCompany->id])
            ->get('/companies/'.$company->id.'/logo')->assertNotFound();
        Auth::logout();
        $this->flushSession();
        $this->get('/companies/'.$company->id.'/logo')->assertRedirect('/login');
    }

    public function test_svg_gif_remote_urls_spoofed_content_oversize_and_excessive_dimensions_are_rejected(): void
    {
        [$owner, $company] = $this->fixture();
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);
        $invalid = [
            UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            UploadedFile::fake()->image('logo.gif', 32, 32),
            'https://untrusted.example/logo.png',
            UploadedFile::fake()->createWithContent('logo.png', '<?php echo "untrusted";'),
            UploadedFile::fake()->image('logo.png', 32, 32)->size(2049),
            UploadedFile::fake()->image('logo.png', 2049, 1),
        ];
        foreach ($invalid as $logo) {
            $this->post('/admin/settings/company-logo', ['logo' => $logo])->assertSessionHasErrors('logo');
            self::assertNull($company->fresh()->logo_path);
        }
        self::assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_legacy_arbitrary_or_missing_paths_do_not_become_image_urls_or_get_deleted(): void
    {
        [$owner, $company] = $this->fixture();
        Storage::disk('local')->put('private-evidence.png', 'synthetic private evidence');
        foreach (['private-evidence.png', '../private-evidence.png', 'https://untrusted.example/logo.png',
            'companies/'.$company->id.'/branding/'.Str::uuid().'.png'] as $path) {
            $company->update(['logo_path' => $path]);
            self::assertNull($company->logoUrl());
            $this->actingAs($owner)->withSession(['company_id' => $company->id])
                ->get('/companies/'.$company->id.'/logo')->assertNotFound();
        }
        $company->update(['logo_path' => 'private-evidence.png']);
        $this->delete('/admin/settings/company-logo')->assertRedirect();
        Storage::disk('local')->assertExists('private-evidence.png');
        self::assertSame('synthetic private evidence', Storage::disk('local')->get('private-evidence.png'));
    }

    public function test_tampered_managed_file_cannot_be_served_as_an_image(): void
    {
        [$owner, $company] = $this->fixture();
        $path = $this->upload($owner, $company);
        Storage::disk('local')->put($path, '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $this->get('/companies/'.$company->id.'/logo')->assertNotFound();
    }
}
