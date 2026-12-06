<?php

namespace App\Services;

use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;

class CompanyContext
{
    public function landingPath(User $user, ?Company $company): string
    {
        if (! $company) {
            return '/dashboard';
        }
        foreach ([
            'dashboard.view' => '/dashboard',
            'procurement.view' => '/procurement',
            'inventory.view' => '/inventory',
            'payments.view' => '/payments',
            'documents.view' => '/documents/invoice',
            'billing.view' => '/recurring-invoices',
            'transactions.view' => '/transactions',
            'staff_expenses.view' => '/staff-expenses',
            'timesheets.view' => '/timesheets',
            'payroll.view' => '/payroll',
            'contracts.view' => '/service-contracts',
            'intake.view' => '/intake',
            'banking.view' => '/banking',
            'accounting.view' => '/accounting',
            'reports.view' => '/reports',
            'tax.view' => '/tax',
        ] as $grant => $path) {
            if ($user->hasPermission($company->id, $grant)) {
                return $path;
            }
        }

        return '/profile';
    }

    public function defaultCompany(User $user): ?Company
    {
        return $user->companies()->wherePivot('status', 'active')->where('companies.active', true)->orderByDesc('company_user.is_default')->first();
    }

    public function current(Request $request): Company
    {
        $user = $request->user();
        abort_unless($user && $user->status === 'active', 403);
        $id = (int) $request->session()->get('company_id');
        if (! $id) {
            $company = $this->defaultCompany($user);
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
