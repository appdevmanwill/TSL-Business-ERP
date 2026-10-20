<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\FiscalYear;
use DomainException;

class PeriodLockService
{
    public function assertOpen(int $companyId, string $date): void
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (! $parsed || $parsed->format('Y-m-d') !== $date) {
            throw new DomainException('Posting date must be a valid calendar date.');
        }
        $years = FiscalYear::where('company_id', $companyId)->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)->lockForUpdate()->get();
        if ($years->count() !== 1 || $years->first()->status !== 'open') {
            throw new DomainException('Posting requires one open fiscal year for the selected date.');
        }
        $periods = AccountingPeriod::where('company_id', $companyId)->whereDate('starts_on', '<=', $date)
            ->whereDate('ends_on', '>=', $date)->lockForUpdate()->get();
        if ($periods->count() !== 1 || $periods->first()->fiscal_year_id !== $years->first()->id) {
            throw new DomainException('Create one accounting period covering the selected posting date.');
        }
        if ($periods->first()->status !== 'open') {
            throw new DomainException("Accounting period {$periods->first()->name} is {$periods->first()->status}.");
        }
    }
}
