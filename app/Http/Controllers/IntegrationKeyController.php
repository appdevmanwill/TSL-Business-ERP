<?php

namespace App\Http\Controllers;

use App\Models\ApiKey;
use App\Services\CompanyContext;
use App\Services\IntegrationKeys;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

final class IntegrationKeyController extends Controller
{
    public function index(Request $request, CompanyContext $context)
    {
        $company = $context->current($request);
        abort_unless(IntegrationKeys::canManage($company, $request->user()), 403);

        return Inertia::render('Admin/IntegrationKeys', [
            'keys' => ApiKey::where('company_id', $company->id)->latest('id')
                ->paginate(20, ['id', 'name', 'prefix', 'abilities', 'last_used_at', 'expires_at', 'active'])
                ->through(fn (ApiKey $key) => $key->toArray() + ['expired' => $key->expires_at?->isPast() ?? false]),
            'scopes' => IntegrationKeys::SCOPES,
        ]);
    }

    public function store(Request $request, CompanyContext $context, IntegrationKeys $keys)
    {
        $company = $context->current($request);
        abort_unless(IntegrationKeys::canManage($company, $request->user()), 403);
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'scopes' => 'required|array|min:1|max:'.count(IntegrationKeys::SCOPES),
            'scopes.*' => ['required', 'string', 'distinct', Rule::in(array_keys(IntegrationKeys::SCOPES))],
            'days' => 'required|integer|min:1|max:365',
            'confirmed' => 'accepted',
        ]);
        $token = $keys->issue($company, $request->user(), $data['name'], $data['scopes'], (int) $data['days']);

        return response()->json(['token' => $token], 201, ['Cache-Control' => 'private, no-store', 'Pragma' => 'no-cache']);
    }

    public function destroy(Request $request, CompanyContext $context, int $key, IntegrationKeys $keys)
    {
        $company = $context->current($request);
        abort_unless(IntegrationKeys::canManage($company, $request->user()), 403);
        $request->validate(['confirmed' => 'accepted']);
        $keys->revoke($company, $request->user(), $key);

        return back()->with('success', 'Integration key revoked.');
    }
}
