<?php

namespace App\Services;

use App\Models\Company;
use Illuminate\Http\Request;

class CompanyContext
{
    public function current(Request $request): Company
    {
        $user = $request->user();
        abort_unless($user && $user->status === 'active', 403);
        $id = (int) $request->session()->get('company_id');
        if (! $id) {
            $company = $user->companies()->wherePivot('status', 'active')->where('companies.active', true)->orderByDesc('company_user.is_default')->first();
            abort_unless($company, 403, 'No active company membership.');
            $id = $company->id;
            $request->session()->put('company_id', $id);
        }
        abort_unless($user->isCompanyMember($id), 403, 'Company membership unavailable.');

        return Company::where('active', true)->findOrFail($id);
    }

    public function switch($user, int $id, Request $request): Company
    {
        abort_unless($user->isCompanyMember($id), 403);
        $company = Company::where('active', true)->findOrFail($id);
        $request->session()->put('company_id', $id);

        return $company;
    }
}
