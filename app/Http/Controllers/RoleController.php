<?php

namespace App\Http\Controllers;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\CompanyContext;
use App\Services\RoleManagementService;
use App\Support\PermissionCatalog;
use Illuminate\Http\Request;
use Inertia\Inertia;

class RoleController extends Controller
{
    public function index(Request $request, CompanyContext $context)
    {
        $company = $context->current($request);

        return Inertia::render('Admin/Roles', ['roles' => Role::where('company_id', $company->id)->where('slug', '!=', 'super_admin')->with('permissions')->get(),
            'members' => $company->users()->where('users.status', 'active')->wherePivot('status', 'active')->with(['roles' => fn ($q) => $q->where('role_user.company_id', $company->id)])->paginate(25, ['users.id', 'users.name']),
            'canAssignOwner' => $request->user()->roles()->wherePivot('company_id', $company->id)->where('slug', 'owner')->exists(),
            'permissions' => Permission::whereIn('slug', PermissionCatalog::SLUGS)->orderBy('module')->get(['slug', 'name', 'module'])->map(fn ($permission) => $permission->toArray() + ['delegatable' => $request->user()->hasPermission($company->id, $permission->slug)])]);
    }

    public function save(Request $request, CompanyContext $context, RoleManagementService $service, ?Role $role = null)
    {
        $service->save($context->current($request), $request->user(), $request->all(), $role);

        return back()->with('success', 'Delegated role saved. Permission changes apply to every member assigned this role.');
    }

    public function assign(Request $request, CompanyContext $context, User $member, RoleManagementService $service)
    {
        $data = $request->validate(['role_ids' => 'required|array|min:1|max:20', 'role_ids.*' => 'required|integer|distinct', 'confirmed' => 'required|accepted']);
        $service->assign($context->current($request), $request->user(), $member, $data['role_ids']);

        return back()->with('success', 'Company member roles updated. Other company memberships and platform authority are unchanged.');
    }
}
