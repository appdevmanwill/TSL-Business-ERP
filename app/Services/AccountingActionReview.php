<?php

namespace App\Services;

use App\Models\AccountingActionRequest;
use App\Models\AccountingPeriod;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\QuickTransaction;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class AccountingActionReview
{
    public const APPROVE = 'accounting.actions.approve';

    public const GRANTS = [
        AccountingActionRequest::JOURNAL_REVERSAL => ['accounting.view', 'journals.post'],
        AccountingActionRequest::TRANSACTION_REVERSAL => ['transactions.view', 'transactions.reverse'],
        AccountingActionRequest::PERIOD_REOPEN => ['periods.manage', 'periods.lock'],
    ];

    public function __construct(private FinanceReviewSettings $settings, private AuditService $audit, private PeriodLockService $periods) {}

    public function required(int $companyId, bool $lock = false): bool
    {
        return $this->settings->enabled($companyId, FinanceReviewSettings::ACCOUNTING_ACTIONS, $lock);
    }

    public function canRequest(User $actor, int $companyId, string $action): bool
    {
        return collect(self::GRANTS[$action])->every(fn ($permission) => $actor->hasPermission($companyId, $permission));
    }

    public function canApprove(AccountingActionRequest $review, User $actor): bool
    {
        return $review->status === 'pending' && (int) $review->requested_by !== $actor->id
            && $actor->hasPermission($review->company_id, self::APPROVE)
            && $this->canRequest($actor, $review->company_id, $review->action);
    }

    public function target(AccountingActionRequest $review): Model
    {
        $model = match ($review->action) {
            AccountingActionRequest::JOURNAL_REVERSAL => JournalEntry::class,
            AccountingActionRequest::TRANSACTION_REVERSAL => QuickTransaction::class,
            AccountingActionRequest::PERIOD_REOPEN => AccountingPeriod::class,
        };

        return $model::where('company_id', $review->company_id)->findOrFail($review->target_id);
    }

    public function submit(Model $target, string $action, User $actor, ?string $date, string $reason): AccountingActionRequest
    {
        $companyId = (int) $target->company_id;
        abort_unless($this->canRequest($actor, $companyId, $action), 403);
        $reason = trim($reason);
        if (mb_strlen($reason) < 8 || mb_strlen($reason) > 500) {
            throw new DomainException('Give a reason between 8 and 500 characters.');
        }

        return DB::transaction(function () use ($target, $action, $actor, $date, $reason, $companyId) {
            $target = $target->newQuery()->where('company_id', $companyId)->lockForUpdate()->findOrFail($target->id);
            if (! $this->required($companyId, lock: true)) {
                throw new DomainException('The review policy changed. Reload and review the available actions.');
            }
            $snapshot = $this->snapshot($target, $action);
            if ($date !== null) {
                $this->periods->assertOpen($companyId, $date);
                if ($target instanceof QuickTransaction
                    && ($date < $target->transaction_date->toDateString() || $date > Company::findOrFail($companyId)->localNow()->toDateString())) {
                    throw new DomainException('Choose a correction date from the transaction date through today.');
                }
            }

            $attributes = ['company_id' => $companyId, 'action' => $action, 'target_id' => $target->id, 'pending' => true];
            $existing = AccountingActionRequest::where($attributes)->lockForUpdate()->first();
            if ($existing) {
                if ((int) $existing->requested_by === $actor->id && $existing->effective_date?->toDateString() === $date
                    && $existing->reason === $reason && hash_equals($existing->state_sha256, $this->stateHash($snapshot))) {
                    return $existing;
                }
                throw new DomainException('This record already has a pending request. Review it in Accounting Action Review.');
            }
            $review = AccountingActionRequest::create($attributes + [
                'effective_date' => $date, 'reason' => $reason, 'snapshot' => $snapshot, 'status' => 'pending',
                'state_sha256' => $this->stateHash($snapshot), 'requested_by' => $actor->id,
            ]);
            $this->audit->record('accounting.action_requested', $review, [], [
                'action' => $action, 'target_id' => $target->id, 'date' => $date, 'reason' => $reason, 'revision' => $review->revision(),
            ], [], $companyId, $actor->id);

            return $review;
        });
    }

    public function authorize(Model $target, string $action, ?int $actorId, ?string $date, ?string $reason, ?int $reviewId, ?string $revision): ?AccountingActionRequest
    {
        $companyId = (int) $target->company_id;
        $matching = AccountingActionRequest::where('company_id', $companyId)->where('action', $action)->where('target_id', $target->id);
        if ($reviewId === null) {
            if ($this->required($companyId, lock: true) || $matching->where('pending', true)->lockForUpdate()->first(['id'])) {
                throw new DomainException('Request independent approval in Accounting Action Review before applying this action.');
            }

            return null;
        }

        $review = $matching->lockForUpdate()->findOrFail($reviewId);
        if ($review->status !== 'pending') {
            throw new DomainException('This request was already resolved.');
        }
        $actor = User::find($actorId);
        abort_unless($actor && $this->canApprove($review, $actor), 403);
        $requester = User::find($review->requested_by);
        if (! $requester || ! $this->canRequest($requester, $companyId, $action)) {
            throw new DomainException('The requester no longer has access. Decline this request and ask an authorised colleague to submit a new one.');
        }
        if (! hash_equals($review->revision(), $revision ?? '') || $review->effective_date?->toDateString() !== $date
            || ($reason !== null && $review->reason !== $reason)) {
            throw new DomainException('The reviewed request changed. Reload and confirm the current request.');
        }
        if (! hash_equals($review->state_sha256, $this->stateHash($this->snapshot($target, $action, lockEvidence: true)))) {
            throw new DomainException('The underlying record changed. Decline this request and submit a fresh one.');
        }

        return $review;
    }

    public function complete(?AccountingActionRequest $review, ?int $actorId, int $resultId): void
    {
        if ($review) {
            $this->resolve($review, 'approved', $actorId, resultId: $resultId);
        }
    }

    public function decline(AccountingActionRequest $review, User $actor, string $revision, string $note): void
    {
        DB::transaction(function () use ($review, $actor, $revision, $note) {
            $review = AccountingActionRequest::where('company_id', $review->company_id)->lockForUpdate()->findOrFail($review->id);
            if ($review->status !== 'pending' || ! hash_equals($review->revision(), $revision)) {
                throw new DomainException('The request changed or was already resolved.');
            }
            $ownRequest = (int) $review->requested_by === $actor->id && $actor->isCompanyMember($review->company_id);
            abort_unless($ownRequest || $this->canApprove($review, $actor), 403);
            $this->resolve($review, $ownRequest ? 'withdrawn' : 'declined', $actor->id, $note);
        });
    }

    private function resolve(AccountingActionRequest $review, string $status, int $actorId, ?string $note = null, ?int $resultId = null): void
    {
        $review->update(['status' => $status, 'pending' => null, 'resolved_by' => $actorId, 'resolved_at' => now(),
            'resolution_note' => $note, 'result_id' => $resultId]);
        $this->audit->record('accounting.action_'.$status, $review, ['status' => 'pending'], [
            'status' => $status, 'action' => $review->action, 'target_id' => $review->target_id, 'result_id' => $resultId,
            'requested_by' => $review->requested_by, 'revision' => $review->revision(), 'note' => $note,
        ], [], $review->company_id, $actorId);
    }

    private function snapshot(Model $target, string $action, bool $lockEvidence = false): array
    {
        if ($action === AccountingActionRequest::PERIOD_REOPEN) {
            if ($target->status !== 'locked' || FiscalYear::findOrFail($target->fiscal_year_id)->status !== 'open') {
                throw new DomainException('Only locked periods in an open fiscal year can be reopened.');
            }
            $lockHistory = AuditEvent::where('company_id', $target->company_id)->where('event', 'period.locked')
                ->where('auditable_type', AccountingPeriod::class)->where('auditable_id', $target->id)->latest('id');
            $lockEvent = ($lockEvidence ? $lockHistory->sharedLock() : $lockHistory)->value('id');

            return ['label' => $target->name, 'start' => $target->starts_on->toDateString(), 'end' => $target->ends_on->toDateString(),
                'locked_at' => $target->locked_at?->toIso8601String(), 'locked_by' => $target->locked_by,
                'lock_event' => $lockEvent, 'fiscal_year_id' => $target->fiscal_year_id];
        }

        if ($action === AccountingActionRequest::TRANSACTION_REVERSAL) {
            $journals = JournalEntry::where('company_id', $target->company_id)->where('source_id', $target->id);
            if ($target->status !== 'posted' || (clone $journals)->where('source_type', 'quick_transaction_reversal')->exists()) {
                throw new DomainException('Only a posted transaction without a correction can be reversed.');
            }
            $journal = $journals->where('source_type', 'quick_transaction')->where('status', 'posted')->sole();
            $label = $target->transaction_no;
        } else {
            $journal = $target;
            if ($journal->status !== 'posted' || $journal->reversal()->exists() || ! in_array($journal->source_type, JournalEntry::REVERSIBLE_SOURCES, true)) {
                throw new DomainException('Only an unreversed manual journal or bank transfer can be corrected here.');
            }
            $label = $journal->entry_no;
        }

        $lines = $journal->lines()->with('account:id,code,name')->orderBy('id')->get(['id', 'account_id', 'debit_minor', 'credit_minor', 'memo'])
            ->map(fn ($line) => ['id' => $line->id, 'account_id' => $line->account_id,
                'account' => $line->account?->code.' '.$line->account?->name,
                'debit_minor' => (int) $line->debit_minor, 'credit_minor' => (int) $line->credit_minor, 'memo' => $line->memo])->all();
        if (in_array($journal->source_type, ['bank_transfer', 'quick_transaction'], true)) {
            foreach (app(BankCarryingReplay::class)->adjustmentsFor($journal, $lockEvidence) as $adjustment) {
                foreach ($adjustment->lines->loadMissing('account:id,code,name') as $line) {
                    $lines[] = ['id' => $line->id, 'account_id' => $line->account_id, 'account' => $line->account?->code.' '.$line->account?->name,
                        'debit_minor' => (int) $line->debit_minor, 'credit_minor' => (int) $line->credit_minor, 'memo' => $adjustment->entry_no.' · '.$line->memo];
                }
            }
        }

        return ['label' => $label, 'journal' => $journal->entry_no, 'description' => $journal->description,
            'source_date' => $journal->entry_date->toDateString(), 'debit_minor' => array_sum(array_column($lines, 'debit_minor')),
            'lines' => $lines, 'journal_id' => $journal->id];
    }

    private function stateHash(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }
}
