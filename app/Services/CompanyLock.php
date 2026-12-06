<?php

namespace App\Services;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * Serializes company-scoped operations without taking an exclusive lock on `companies.id`,
 * avoiding InnoDB S-to-X lock-upgrade deadlocks against foreign-key checks from
 * `posting_request_receipts` inside the IdempotentPosting middleware.
 */
final class CompanyLock
{
    public static function acquire(int $companyId): Company
    {
        DB::table('annual_budget_locks')->upsert([['company_id' => $companyId]], ['company_id'], ['company_id']);

        return Company::findOrFail($companyId);
    }
}
