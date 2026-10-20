<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = ['name', 'display_name', 'username', 'email', 'phone', 'job_title', 'avatar_path', 'status', 'preferences', 'password', 'last_login_at'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['email_verified_at' => 'datetime', 'last_login_at' => 'datetime', 'preferences' => 'array', 'password' => 'hashed'];
    }

    public function companies()
    {
        return $this->belongsToMany(Company::class)->withPivot('is_default', 'status')->withTimestamps();
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class, 'role_user')->withPivot('company_id');
    }

    public function isCompanyMember(int $id): bool
    {
        return $this->status === 'active' && $this->companies()->whereKey($id)->wherePivot('status', 'active')->exists();
    }

    public function hasPermission(int $companyId, string $permission): bool
    {
        return $this->isCompanyMember($companyId) && $this->roles()->wherePivot('company_id', $companyId)
            ->whereHas('permissions', fn ($query) => $query->where('slug', $permission))->exists();
    }

    /** Platform access is explicitly provisioned outside tenant-controlled roles. */
    public function isPlatformAdministrator(): bool
    {
        return $this->status === 'active' && (
            in_array((string) $this->id, array_map('strval', config('services.platform.admin_ids', [])), true)
            || ($this->email_verified_at !== null && in_array(strtolower($this->email), array_map('strtolower', config('services.platform.admin_emails', [])), true))
        );
    }
}
