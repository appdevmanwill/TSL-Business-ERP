<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Services\AuditService;
use App\Services\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CompanyLogoController extends Controller
{
    private const TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public function store(Request $request, CompanyContext $context, AuditService $audit)
    {
        $company = $context->current($request);
        $request->validate([
            'logo' => ['required', 'file', 'image', 'mimetypes:image/png,image/jpeg,image/webp', 'max:2048', 'dimensions:max_width=2048,max_height=2048'],
        ]);
        $file = $request->file('logo');
        $image = @getimagesize($file->getRealPath());
        $mime = $image['mime'] ?? '';
        if (! isset(self::TYPES[$mime]) || $file->getMimeType() !== $mime) {
            throw ValidationException::withMessages(['logo' => 'Upload a valid PNG, JPEG or WebP image.']);
        }
        $path = $file->storeAs("companies/{$company->id}/branding", Str::uuid().'.'.self::TYPES[$mime], 'local');
        if (! is_string($path) || $path === '') {
            throw new \RuntimeException('The company logo could not be stored.');
        }

        try {
            $previous = DB::transaction(function () use ($company, $path, $file, $mime, $request, $audit) {
                $locked = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
                $previous = $locked->managedLogoPath();
                $locked->update(['logo_path' => $path]);
                $audit->record('company.logo.updated', $locked, ['logo_configured' => $previous !== null], ['logo_configured' => true],
                    ['mime' => $mime, 'size' => $file->getSize()], $company->id, $request->user()->id, $request);

                return $previous;
            });
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }
        if ($previous) {
            Storage::disk('local')->delete($previous);
        }

        return back()->with('success', 'Company logo updated.');
    }

    public function destroy(Request $request, CompanyContext $context, AuditService $audit)
    {
        $company = $context->current($request);
        $previous = DB::transaction(function () use ($company, $request, $audit) {
            $locked = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $previous = $locked->managedLogoPath();
            $locked->update(['logo_path' => null]);
            $audit->record('company.logo.removed', $locked, ['logo_configured' => $previous !== null], ['logo_configured' => false],
                [], $company->id, $request->user()->id, $request);

            return $previous;
        });
        if ($previous) {
            Storage::disk('local')->delete($previous);
        }

        return back()->with('success', 'Company logo removed.');
    }

    public function show(Request $request, CompanyContext $context, int $company)
    {
        $current = $context->current($request);
        // The selected-company boundary also prevents a previously loaded logo
        // URL from exposing another company's image after switching accounts.
        abort_unless($current->id === $company, 404);
        $path = $current->managedLogoPath();
        abort_unless($path && Storage::disk('local')->exists($path), 404);
        $absolute = Storage::disk('local')->path($path);
        $image = @getimagesize($absolute);
        $mime = $image['mime'] ?? '';
        abort_unless(isset(self::TYPES[$mime]) && filesize($absolute) <= 2048 * 1024
            && $image[0] <= 2048 && $image[1] <= 2048, 404);

        return response()->file($absolute, [
            'Content-Type' => $mime, 'Content-Disposition' => 'inline; filename="company-logo.'.self::TYPES[$mime].'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
