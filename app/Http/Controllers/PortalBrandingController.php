<?php

namespace App\Http\Controllers;

use App\Services\AuditService;
use App\Services\CompanyContext;
use App\Services\PortalBranding;
use App\Services\SettingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PortalBrandingController extends Controller
{
    private const TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public function logo(PortalBranding $branding)
    {
        $path = $branding->managedLogoPath();
        if (! $path || ! Storage::disk('local')->exists($path)) {
            $fallback = public_path('brand/tsl-logo.png');
            abort_unless(is_file($fallback), 404);

            return response()->file($fallback, [
                'Content-Type' => 'image/png',
                'Cache-Control' => 'public, max-age=3600',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        $absolute = Storage::disk('local')->path($path);
        $image = @getimagesize($absolute);
        $mime = $image['mime'] ?? '';
        abort_unless(
            isset(self::TYPES[$mime]) && filesize($absolute) <= 2048 * 1024
            && $image[0] <= 2048 && $image[1] <= 2048,
            404
        );

        return response()->file($absolute, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="site-logo.'.self::TYPES[$mime].'"',
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function storeLogo(Request $request, CompanyContext $context, PortalBranding $branding, SettingService $settings, AuditService $audit)
    {
        $company = $context->current($request);
        abort_unless($branding->canManage($company, $request->user()), 403);
        $request->validate([
            'logo' => ['required', 'file', 'image', 'mimetypes:image/png,image/jpeg,image/webp', 'max:2048', 'dimensions:max_width=2048,max_height=2048'],
        ]);
        $file = $request->file('logo');
        $image = @getimagesize($file->getRealPath());
        $mime = $image['mime'] ?? '';
        if (! isset(self::TYPES[$mime]) || $file->getMimeType() !== $mime) {
            throw ValidationException::withMessages(['logo' => 'Upload a valid PNG, JPEG or WebP image.']);
        }
        $path = $file->storeAs('portal/branding', Str::uuid().'.'.self::TYPES[$mime], 'local');
        if (! is_string($path) || $path === '') {
            throw new \RuntimeException('The site logo could not be stored.');
        }

        try {
            $previous = DB::transaction(function () use ($branding, $settings, $path, $file, $mime, $company, $request, $audit) {
                $previous = $branding->managedLogoPath();
                $settings->set(null, PortalBranding::GROUP, 'portal_logo_path', $path);
                $audit->record(
                    'portal.logo.updated',
                    $company,
                    ['custom_logo' => $previous !== null],
                    ['custom_logo' => true],
                    ['mime' => $mime, 'size' => $file->getSize()],
                    $company->id,
                    $request->user()->id,
                    $request
                );

                return $previous;
            });
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }
        if ($previous) {
            Storage::disk('local')->delete($previous);
        }

        return back()->with('success', 'Site & login logo updated.');
    }

    public function destroyLogo(Request $request, CompanyContext $context, PortalBranding $branding, SettingService $settings, AuditService $audit)
    {
        $company = $context->current($request);
        abort_unless($branding->canManage($company, $request->user()), 403);
        $previous = DB::transaction(function () use ($branding, $settings, $company, $request, $audit) {
            $previous = $branding->managedLogoPath();
            $settings->set(null, PortalBranding::GROUP, 'portal_logo_path', null);
            $audit->record(
                'portal.logo.reset',
                $company,
                ['custom_logo' => $previous !== null],
                ['custom_logo' => false],
                [],
                $company->id,
                $request->user()->id,
                $request
            );

            return $previous;
        });
        if ($previous) {
            Storage::disk('local')->delete($previous);
        }

        return back()->with('success', 'Site & login logo reset to the default brand logo.');
    }

    public function update(Request $request, CompanyContext $context, PortalBranding $branding, SettingService $settings, AuditService $audit)
    {
        $company = $context->current($request);
        abort_unless($branding->canManage($company, $request->user()), 403);
        $data = $request->validate([
            'brand_name' => 'required|string|max:100',
            'login_layout' => 'required|in:centered,split',
            'login_theme' => 'required|in:slate,navy,ocean',
            'login_heading' => 'required|string|max:120',
            'login_subtitle' => 'required|string|max:240',
            'hero_badge' => 'sometimes|nullable|string|max:60',
            'hero_eyebrow' => 'sometimes|nullable|string|max:80',
            'hero_headline' => 'required|string|max:140',
            'hero_description' => 'required|string|max:320',
            'show_hero_cards' => 'sometimes|boolean',
            'hero_cards' => 'sometimes|array|max:3',
            'hero_cards.*.title' => 'nullable|string|max:80',
            'hero_cards.*.subtitle' => 'nullable|string|max:160',
            'footer_note' => 'nullable|string|max:140',
            'show_forgot_password' => 'required|boolean',
        ]);
        if (array_key_exists('hero_cards', $data)) {
            $data['hero_cards'] = array_values(array_map(fn ($card) => [
                'title' => trim((string) ($card['title'] ?? '')),
                'subtitle' => trim((string) ($card['subtitle'] ?? '')),
            ], $data['hero_cards']));
        }
        DB::transaction(function () use ($settings, $data, $company, $request, $audit) {
            foreach ($data as $key => $value) {
                $settings->set(null, PortalBranding::GROUP, $key, $value ?? '');
            }
            $audit->record(
                'portal.login_settings.updated',
                $company,
                meta: ['fields' => array_keys($data), 'login_layout' => $data['login_layout'], 'login_theme' => $data['login_theme']],
                companyId: $company->id,
                userId: $request->user()->id,
                r: $request
            );
        });

        return back()->with('success', 'Login screen & portal branding saved.');
    }
}
