<?php

namespace App\Http\Controllers;

use App\Services\CompanyContext;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PwaController extends Controller
{
    /** Installation metadata is request-scoped; tenant names never enter public caches. */
    public function manifest(Request $request, CompanyContext $context, SettingService $settings): JsonResponse
    {
        $manifest = json_decode(file_get_contents(public_path('manifest.json')), true, flags: JSON_THROW_ON_ERROR);
        if ($request->user()) {
            $company = $context->current($request);
            $manifest['name'] = $settings->get($company->id, 'pwa_name', 'TSL Business');
        }

        return response()->json($manifest, 200, [
            'Content-Type' => 'application/manifest+json',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Vary' => 'Cookie',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
