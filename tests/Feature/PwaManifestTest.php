<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class PwaManifestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function owner(): User
    {
        return User::create([
            'name' => 'Synthetic PWA Owner',
            'username' => Str::lower(Str::random(12)),
            'email' => Str::lower(Str::random(12)).'@example.test',
            'password' => 'Synthetic!Password123',
            'status' => 'active',
        ]);
    }

    private function company(User $owner, string $installName): Company
    {
        $company = Company::create([
            'name' => 'Synthetic Private Company '.Str::random(6),
            'slug' => Str::lower(Str::random(12)),
            'base_currency' => 'NGN',
        ]);
        app(CompanyBootstrapService::class)->bootstrap($company, $owner);
        app(SettingService::class)->set($company->id, 'pwa', 'pwa_name', $installName);

        return $company;
    }

    private function assertPrivateManifest(TestResponse $response): void
    {
        $response->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $cacheControl = $response->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('max-age=0', $cacheControl);
        self::assertContains('Cookie', $response->baseResponse->getVary());
    }

    public function test_guest_manifest_is_generic_even_with_a_tenant_query_or_stale_company_session(): void
    {
        $owner = $this->owner();
        $company = $this->company($owner, 'Synthetic Confidential Install Label');

        $response = $this->withSession(['company_id' => $company->id])
            ->get('/pwa/manifest.json?company_id='.$company->id);

        $this->assertPrivateManifest($response);
        $response->assertJsonPath('name', 'TSL Business')
            ->assertJsonPath('short_name', 'TSL Business')
            ->assertJsonPath('id', '/')
            ->assertJsonPath('scope', '/')
            ->assertJsonPath('start_url', '/dashboard');
        self::assertStringNotContainsString($company->name, $response->getContent());
        self::assertStringNotContainsString('Synthetic Confidential Install Label', $response->getContent());
    }

    public function test_authenticated_manifest_uses_the_current_company_persisted_name_and_refreshes_after_change(): void
    {
        $owner = $this->owner();
        $company = $this->company($owner, 'Synthetic First Install Label');
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);

        $response = $this->get('/pwa/manifest.json');
        $this->assertPrivateManifest($response);
        $response->assertJsonPath('name', 'Synthetic First Install Label');
        app(SettingService::class)->set($company->id, 'pwa', 'pwa_name', 'Synthetic Updated Install Label');
        $this->get('/pwa/manifest.json')->assertOk()->assertJsonPath('name', 'Synthetic Updated Install Label');
    }

    public function test_company_switch_changes_manifest_context_without_leaking_another_company_name(): void
    {
        $owner = $this->owner();
        $first = $this->company($owner, 'Synthetic First Company App');
        $second = $this->company($owner, 'Synthetic Second Company App');
        $this->actingAs($owner)->withSession(['company_id' => $first->id]);

        $this->get('/pwa/manifest.json')->assertOk()->assertJsonPath('name', 'Synthetic First Company App');
        $this->post('/companies/'.$second->id.'/switch')->assertRedirect('/dashboard');
        $response = $this->get('/pwa/manifest.json');
        $this->assertPrivateManifest($response);
        $response->assertJsonPath('name', 'Synthetic Second Company App');
        self::assertStringNotContainsString('Synthetic First Company App', $response->getContent());
    }

    public function test_authenticated_user_without_active_membership_cannot_read_a_company_manifest(): void
    {
        $owner = $this->owner();
        $company = $this->company($owner, 'Synthetic Restricted Install Label');
        $outsider = $this->owner();
        $this->actingAs($outsider)->withSession(['company_id' => $company->id])
            ->get('/pwa/manifest.json')->assertForbidden();
        $this->flushSession();
        $this->get('/pwa/manifest.json')->assertForbidden();
        $company->users()->attach($outsider->id, ['status' => 'inactive']);
        $this->withSession(['company_id' => $company->id])
            ->get('/pwa/manifest.json')->assertForbidden();
    }

    public function test_query_parameters_cannot_impersonate_another_tenant_or_supply_manifest_values(): void
    {
        $owner = $this->owner();
        $company = $this->company($owner, 'Synthetic Authorized App');
        $other = $this->company($this->owner(), 'Synthetic Unrelated Private App');
        $response = $this->actingAs($owner)->withSession(['company_id' => $company->id])
            ->get('/pwa/manifest.json?company_id='.$other->id.'&name=Injected&start_url=https://example.test');

        $this->assertPrivateManifest($response);
        $response->assertJsonPath('name', 'Synthetic Authorized App')->assertJsonPath('start_url', '/dashboard');
        self::assertStringNotContainsString('Synthetic Unrelated Private App', $response->getContent());
        self::assertStringNotContainsString('Injected', $response->getContent());
    }

    public function test_inactive_user_and_inactive_company_cannot_receive_private_install_metadata(): void
    {
        $owner = $this->owner();
        $company = $this->company($owner, 'Synthetic Disabled Company App');
        $owner->update(['status' => 'inactive']);
        $this->actingAs($owner)->withSession(['company_id' => $company->id])
            ->get('/pwa/manifest.json')->assertForbidden();

        $owner->update(['status' => 'active']);
        $company->update(['active' => false]);
        $this->actingAs($owner)->get('/pwa/manifest.json')->assertNotFound();
    }

    public function test_active_member_can_read_install_metadata_without_settings_permission(): void
    {
        $owner = $this->owner();
        $company = $this->company($owner, 'Synthetic Member App');
        $member = $this->owner();
        $company->users()->attach($member->id, ['status' => 'active']);

        $this->actingAs($member)->withSession(['company_id' => $company->id])
            ->get('/pwa/manifest.json')->assertOk()->assertJsonPath('name', 'Synthetic Member App');
        $this->get('/admin/settings')->assertForbidden();
    }

    public function test_logout_restores_generic_manifest_instead_of_reusing_private_install_metadata(): void
    {
        $owner = $this->owner();
        $company = $this->company($owner, 'Synthetic Former Session App');
        $this->actingAs($owner)->withSession(['company_id' => $company->id]);
        $this->get('/pwa/manifest.json')->assertOk()->assertJsonPath('name', 'Synthetic Former Session App');
        Auth::logout();
        $this->flushSession();

        $response = $this->get('/pwa/manifest.json');
        $this->assertPrivateManifest($response);
        $response->assertJsonPath('name', 'TSL Business');
        self::assertStringNotContainsString('Synthetic Former Session App', $response->getContent());
    }

    public function test_manifest_references_real_public_png_icons_at_both_sizes_with_maskable_variants(): void
    {
        $response = $this->get('/pwa/manifest.json')->assertOk();
        $icons = collect($response->json('icons'));
        foreach ([192, 512] as $size) {
            foreach (['any' => '', 'maskable' => '-maskable'] as $purpose => $suffix) {
                $source = '/icon-'.$size.$suffix.'.png';
                $icon = $icons->firstWhere('src', $source);
                self::assertNotNull($icon, 'The manifest must reference '.$source.'.');
                self::assertSame($size.'x'.$size, $icon['sizes']);
                self::assertSame('image/png', $icon['type']);
                self::assertSame($purpose, $icon['purpose']);
                $path = public_path(ltrim($source, '/'));
                self::assertFileExists($path);
                $image = getimagesize($path);
                self::assertIsArray($image);
                self::assertSame($size, $image[0]);
                self::assertSame($size, $image[1]);
                self::assertSame(IMAGETYPE_PNG, $image[2]);
            }
        }
        self::assertTrue($icons->every(fn (array $icon) => str_starts_with($icon['src'], '/')
            && ! str_starts_with($icon['src'], '//') && ! str_contains($icon['src'], '/companies/')));
    }
}
