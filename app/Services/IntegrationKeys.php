<?php

namespace App\Services;

use App\Models\ApiKey;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class IntegrationKeys
{
    public const SCOPES = [
        'catalog.read' => 'Read active products and services',
        'invoices.read' => 'Read posted customer invoices and remaining balances',
    ];

    public static function canManage(Company $company, User $user): bool
    {
        return $user->hasPermission($company->id, 'settings.manage')
            && $user->roles()->wherePivot('company_id', $company->id)->where('roles.slug', 'owner')->exists();
    }

    public function __construct(private AuditService $audit) {}

    public function issue(Company $company, User $user, string $name, array $scopes, int $days): string
    {
        abort_unless(self::canManage($company, $user), 403);

        return DB::transaction(function () use ($company, $user, $name, $scopes, $days) {
            $token = 'tsl_'.bin2hex(random_bytes(32));
            $key = ApiKey::create([
                'company_id' => $company->id,
                'name' => $name,
                'prefix' => substr($token, 0, 12),
                'token_hash' => hash('sha256', $token),
                'abilities' => array_values($scopes),
                'expires_at' => now()->addDays($days),
            ]);
            $this->audit->record('integration.key_issued', $key, after: $key->only(['name', 'prefix', 'abilities', 'expires_at']),
                companyId: $company->id, userId: $user->id);

            return $token;
        });
    }

    public function revoke(Company $company, User $user, int $id): void
    {
        abort_unless(self::canManage($company, $user), 403);

        DB::transaction(function () use ($company, $user, $id) {
            $key = ApiKey::where('company_id', $company->id)->lockForUpdate()->findOrFail($id);
            if ($key->active) {
                $key->update(['active' => false]);
                $this->audit->record('integration.key_revoked', $key, after: $key->only(['name', 'prefix', 'active']),
                    companyId: $company->id, userId: $user->id);
            }
        });
    }
}
