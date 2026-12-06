<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\PermissionCatalog;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class RoleManagementService
{
    private function ceiling(User $actor, int $company, array $slugs): void
    {
        foreach ($slugs as $slug) {
            abort_unless($actor->hasPermission($company, $slug), 403, 'You may delegate only company permissions you currently hold.');
        }
    }

    public function save(Company $company, User $actor, array $input, ?Role $role = null): Role
    {
        abort_unless($actor->hasPermission($company->id, 'roles.manage'), 403);
        if ($role) {
            abort_unless($role->company_id === $company->id, 404);
        }
        $data = validator($input, ['name' => 'required|string|max:100', 'slug' => ['required', 'regex:/\A[a-z][a-z0-9_-]{1,49}\z/D', Rule::notIn(['owner', 'super_admin', 'admin']), Rule::unique('roles')->where('company_id', $company->id)->ignore($role?->id)],
            'permissions' => 'present|array|max:100', 'permissions.*' => ['required', 'distinct', Rule::in(PermissionCatalog::SLUGS)], 'company_id' => 'prohibited', 'system' => 'prohibited', 'confirmed' => 'required|accepted'])->validate();

        return DB::transaction(function () use ($company, $actor, $role, $data) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            if ($role) {
                $role = Role::where('company_id', $company->id)->lockForUpdate()->findOrFail($role->id);
                if ($role->system || in_array($role->slug, ['owner', 'super_admin'], true)) {
                    throw new DomainException('Protected system roles cannot be edited. Create a delegated role instead.');
                }
                $this->ceiling($actor, $company->id, $role->permissions()->pluck('slug')->all());
            }
            $this->ceiling($actor, $company->id, $data['permissions']);
            $before = $role ? ['name' => $role->name, 'slug' => $role->slug, 'permissions' => $role->permissions()->pluck('slug')->all()] : [];
            if ($role) {
                $role->update(['name' => $data['name'], 'slug' => $data['slug']]);
            } else {
                $role = Role::create(['company_id' => $company->id, 'name' => $data['name'], 'slug' => $data['slug'], 'system' => false]);
            }
            $role->permissions()->sync(Permission::whereIn('slug', $data['permissions'])->pluck('id')->all());
            app(AuditService::class)->record('role.'.($before === [] ? 'created' : 'updated'), $role, $before, $data, [], $company->id, $actor->id);

            return $role;
        });
    }

    public function assign(Company $company, User $actor, User $member, array $roleIds): void
    {
        abort_unless($actor->hasPermission($company->id, 'roles.manage') && $actor->hasPermission($company->id, 'users.manage'), 403);
        DB::transaction(function () use ($company, $actor, $member, $roleIds) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            abort_unless($member->isCompanyMember($company->id), 404);
            $roles = Role::where('company_id', $company->id)->where('slug', '!=', 'super_admin')->whereIn('id', array_unique($roleIds))->with('permissions')->get();
            if ($roles->count() !== count(array_unique($roleIds)) || $roles->isEmpty()) {
                throw new DomainException('Choose at least one valid role belonging to this company.');
            }
            $existing = $member->roles()->wherePivot('company_id', $company->id)->with('permissions')->get();
            $this->ceiling($actor, $company->id, $existing->flatMap(fn ($role) => $role->permissions->pluck('slug'))->unique()->all());
            $this->ceiling($actor, $company->id, $roles->flatMap(fn ($role) => $role->permissions->pluck('slug'))->unique()->all());
            $actorOwner = $actor->roles()->wherePivot('company_id', $company->id)->where('slug', 'owner')->exists();
            if (($existing->contains('slug', 'owner') || $roles->contains('slug', 'owner')) && ! $actorOwner) {
                abort(403, 'Only an existing company owner may change owner assignments.');
            }
            if ($existing->contains('slug', 'owner') && ! $roles->contains('slug', 'owner')) {
                $otherOwner = $company->users()->where('users.id', '!=', $member->id)->where('users.status', 'active')->wherePivot('status', 'active')
                    ->whereHas('roles', fn ($q) => $q->where('role_user.company_id', $company->id)->where('slug', 'owner'))->exists();
                if (! $otherOwner) {
                    throw new DomainException('The last active company owner cannot be removed. Assign and verify another active owner first.');
                }
            }
            $before = $existing->pluck('id')->all();
            $member->roles()->detach($before);
            foreach ($roles as $role) {
                $member->roles()->attach($role->id, ['company_id' => $company->id]);
            }
            app(AuditService::class)->record('member.roles_changed', $member, ['role_ids' => $before], ['role_ids' => $roles->pluck('id')->all()], [], $company->id, $actor->id);
        });
    }
}
