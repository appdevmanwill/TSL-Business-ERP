<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class FinanceReviewSettings
{
    public const DOCUMENTS = 'independent_document_approval';

    public const QUICK_TRANSACTIONS = 'independent_transaction_posting';

    public const ACCOUNTING_ACTIONS = 'independent_accounting_actions';

    public const PAYMENTS = 'independent_payment_posting';

    public function enabled(int $companyId, string $key, bool $lock = false): bool
    {
        $query = Setting::where('company_id', $companyId)->where('key', $key);
        if ($lock) {
            $query->sharedLock();
        }

        return $query->value('value') === '1';
    }

    public function canManage(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'settings.manage')
            && $actor->hasPermission($company->id, 'accounting.manage')
            && $actor->roles()->wherePivot('company_id', $company->id)->where('roles.slug', 'owner')->exists();
    }

    public function configure(Company $company, User $actor, string $key, bool $enabled): void
    {
        $event = match ($key) {
            self::DOCUMENTS => 'document.approval_policy_changed',
            self::QUICK_TRANSACTIONS => 'transaction.review_policy_changed',
            self::ACCOUNTING_ACTIONS => 'accounting.action_review_policy_changed',
            self::PAYMENTS => 'payment.review_policy_changed',
        };

        DB::transaction(function () use ($company, $actor, $key, $enabled, $event) {
            abort_unless($this->canManage($company, $actor), 403);
            $before = Setting::where('company_id', $company->id)->where('key', $key)->lockForUpdate()->value('value') === '1';
            if ($before === $enabled) {
                return;
            }
            app(SettingService::class)->set($company->id, 'accounting', $key, $enabled ? '1' : '0');
            app(AuditService::class)->record($event, $company,
                ['enabled' => $before], ['enabled' => $enabled], [], $company->id, $actor->id);
        }, 3);
    }
}
