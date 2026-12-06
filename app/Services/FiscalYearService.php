<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

class FiscalYearService
{
    public function close(FiscalYear $year, int $userId): array
    {
        return DB::transaction(function () use ($year, $userId) {
            $year = FiscalYear::lockForUpdate()->findOrFail($year->id);
            $periods = AccountingPeriod::where('company_id', $year->company_id)->where('fiscal_year_id', $year->id)->orderBy('starts_on')->lockForUpdate()->get();
            if ($year->status !== 'open' || $periods->isEmpty() || $periods->contains(fn ($period) => $period->status !== 'locked')) {
                throw new DomainException('Close and lock every accounting period before closing an open fiscal year.');
            }
            $expected = CarbonImmutable::parse($year->starts_on);
            foreach ($periods as $period) {
                if ($period->starts_on->toDateString() !== $expected->toDateString() || $period->ends_on->lt($period->starts_on)) {
                    throw new DomainException('Accounting periods must cover the fiscal year continuously without overlaps or gaps.');
                }
                $expected = CarbonImmutable::parse($period->ends_on)->addDay();
            }
            if ($expected->toDateString() !== CarbonImmutable::parse($year->ends_on)->addDay()->toDateString()) {
                throw new DomainException('Accounting period coverage does not end with the fiscal year.');
            }
            $statements = app(FinancialStatementService::class);
            $trial = $statements->trialBalance($year->company_id, $year->ends_on->toDateString());
            if (array_sum(array_column($trial, 'debit_minor')) !== array_sum(array_column($trial, 'credit_minor'))) {
                throw new DomainException('The trial balance must balance before fiscal close.');
            }
            $snapshot = ['company_id' => $year->company_id, 'fiscal_year_id' => $year->id,
                'starts_on' => $year->starts_on->toDateString(), 'ends_on' => $year->ends_on->toDateString(),
                'period_count' => $periods->count(), 'journal_count' => JournalEntry::where('company_id', $year->company_id)->where('status', 'posted')->whereBetween('entry_date', [$year->starts_on, $year->ends_on])->count(),
                'trial_balance' => $trial, 'trial_balance_sha256' => hash('sha256', json_encode($trial, JSON_THROW_ON_ERROR)),
                'closed_by' => $userId, 'closed_at' => now()->toIso8601String(),
                'notice' => 'Reproducible local close evidence. This is not a signed professional certification. Earnings remain ledger derived.'];
            $year->update(['status' => 'closed']);
            app(AuditService::class)->record('fiscal_year.closed', $year, ['status' => 'open'], ['status' => 'closed'], ['close_report' => $snapshot], $year->company_id, $userId);

            return $snapshot;
        });
    }

    public function create(int $companyId, string $name, string $start, string $end, ?int $userId = null): FiscalYear
    {
        return DB::transaction(function () use ($companyId, $name, $start, $end, $userId) {
            Company::lockForUpdate()->findOrFail($companyId);
            $from = CarbonImmutable::parse($start)->startOfDay();
            $to = CarbonImmutable::parse($end)->startOfDay();
            if ($to->lt($from) || $from->diffInDays($to) > 370) {
                throw new DomainException('A fiscal year must span between one and 371 days.');
            }
            if (FiscalYear::where('company_id', $companyId)->whereDate('starts_on', '<=', $end)->whereDate('ends_on', '>=', $start)->exists()) {
                throw new DomainException('Fiscal years must not overlap.');
            }
            $year = FiscalYear::create(['company_id' => $companyId, 'name' => $name, 'starts_on' => $start, 'ends_on' => $end, 'status' => 'open']);
            for ($cursor = $from; $cursor->lte($to); $cursor = $periodEnd->addDay()) {
                $periodEnd = $cursor->endOfMonth()->startOfDay()->min($to);
                AccountingPeriod::create(['company_id' => $companyId, 'fiscal_year_id' => $year->id, 'name' => $cursor->format('M Y'), 'starts_on' => $cursor->toDateString(), 'ends_on' => $periodEnd->toDateString(), 'status' => 'open']);
            }
            app(AuditService::class)->record('fiscal_year.created', $year, after: $year->only(['name', 'starts_on', 'ends_on', 'status']),
                companyId: $companyId, userId: $userId);

            return $year;
        });
    }
}
