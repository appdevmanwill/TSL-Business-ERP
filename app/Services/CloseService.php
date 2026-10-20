<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\CloseChecklistItem;
use App\Models\FiscalYear;
use DomainException;
use Illuminate\Support\Facades\DB;

class CloseService
{
    public const ITEMS = [
        'bank_reconciled' => 'Bank accounts reconciled',
        'receivables_reviewed' => 'Receivables reviewed',
        'payables_reviewed' => 'Payables reviewed',
        'accruals_reviewed' => 'Accruals and prepayments reviewed',
        'depreciation_posted' => 'Depreciation posted',
        'tax_reviewed' => 'Tax reviewed',
        'trial_balance_reviewed' => 'Trial balance reviewed',
        'management_review' => 'Management review complete',
        'reporting_complete' => 'Reporting complete',
    ];

    public function __construct(private AuditService $audit) {}

    public function initialise(AccountingPeriod $period): void
    {
        foreach (self::ITEMS as $key => $label) {
            CloseChecklistItem::firstOrCreate(['accounting_period_id' => $period->id, 'key' => $key], ['label' => $label]);
        }
    }

    public function checklist(AccountingPeriod $period, string $key, bool $completed, int $userId, ?string $evidence = null): void
    {
        DB::transaction(function () use ($period, $key, $completed, $userId, $evidence) {
            $period = AccountingPeriod::lockForUpdate()->findOrFail($period->id);
            if ($period->status !== 'open' || ! array_key_exists($key, self::ITEMS)) {
                throw new DomainException('Only an open period and a recognized checklist item can be updated.');
            }
            if ($completed && trim($evidence ?? '') === '') {
                throw new DomainException('Record review evidence before completing a checklist item.');
            }
            $this->initialise($period);
            $item = $period->checklist()->where('key', $key)->firstOrFail();
            $before = $item->only(['completed', 'completed_by', 'completed_at', 'evidence']);
            $item->update([
                'completed' => $completed, 'completed_by' => $completed ? $userId : null,
                'completed_at' => $completed ? now() : null, 'evidence' => $evidence,
            ]);
            $this->audit->record('period.checklist.updated', $item, $before, $item->only(['completed', 'completed_by', 'evidence']), [], $period->company_id, $userId);
        });
    }

    public function lock(AccountingPeriod $period, int $userId): void
    {
        DB::transaction(function () use ($period, $userId) {
            // Match the posting lock order: fiscal year, then accounting period.
            FiscalYear::whereKey($period->fiscal_year_id)->lockForUpdate()->firstOrFail();
            $period = AccountingPeriod::lockForUpdate()->findOrFail($period->id);
            if ($period->status !== 'open') {
                throw new DomainException('Only open periods can be locked.');
            }
            $this->initialise($period);
            if ($period->checklist()->where('completed', false)->exists()) {
                throw new DomainException('Complete the close checklist first.');
            }
            $period->update(['status' => 'locked', 'locked_at' => now(), 'locked_by' => $userId]);
            $this->audit->record('period.locked', $period, ['status' => 'open'], ['status' => 'locked'], [], $period->company_id, $userId);
        });
    }

    public function reopen(AccountingPeriod $period, ?int $userId = null): void
    {
        DB::transaction(function () use ($period, $userId) {
            $year = FiscalYear::whereKey($period->fiscal_year_id)->lockForUpdate()->firstOrFail();
            $period = AccountingPeriod::lockForUpdate()->findOrFail($period->id);
            if ($period->status !== 'locked' || $year->status !== 'open') {
                throw new DomainException('Only locked periods in an open fiscal year can be reopened.');
            }
            $period->update(['status' => 'open', 'locked_at' => null, 'locked_by' => null]);
            // Reopening invalidates the old attestation; retain it in audit metadata.
            $previous = $period->checklist()->get()->map->only(['key', 'completed', 'completed_by', 'evidence'])->all();
            $period->checklist()->update(['completed' => false, 'completed_by' => null, 'completed_at' => null]);
            $this->audit->record('period.reopened', $period, ['status' => 'locked'], ['status' => 'open'], ['previous_checklist' => $previous], $period->company_id, $userId);
        });
    }
}
