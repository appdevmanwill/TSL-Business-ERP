<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\BankAccount;
use App\Models\BankLedgerCutover;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class BankLedgerCutovers
{
    public const SOURCE = 'bank_ledger_cutover';

    public function __construct(private PeriodLockService $periods, private JournalService $journals, private AuditService $audit) {}

    public function canPrepare(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'banking.manage');
    }

    public function canReview(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'banking.reconcile') && $actor->hasPermission($company->id, 'journals.post');
    }

    public function prepare(Company $company, User $actor, Account $source, array $data): BankLedgerCutover
    {
        abort_unless($this->canPrepare($company, $actor), 403);
        abort_unless($source->company_id === $company->id, 404);
        $date = $data['effective_on'];
        $allocations = collect($data['allocations'])->map(fn (array $line) => [
            'bank_account_id' => (int) $line['bank_account_id'],
            'target_account_id' => (int) $line['target_account_id'],
            'opening_balance_minor' => Money::fromDecimal($line['opening_balance']),
            'statement_reference' => $line['statement_reference'],
        ])->sortBy('bank_account_id')->values()->all();
        $retained = Money::fromDecimal($data['retained_balance']);
        $retainedEvidence = $data['retained_evidence'] ?? null;
        if ($retained !== 0 && ! $retainedEvidence) {
            throw new DomainException('Give the reconciliation reference for the amount remaining in the original ledger.');
        }

        return DB::transaction(function () use ($company, $actor, $source, $date, $data, $allocations, $retained, $retainedEvidence) {
            $this->assertOpenDate($company, $date);
            [$balance, $digest] = $this->lockPlan($company, $source->id, $date, $allocations, $retained);
            if (BankLedgerCutover::where('pending_account_id', $source->id)->lockForUpdate()->first(['id'])) {
                throw new DomainException('Decide the existing cutover before preparing another for the same ledger.');
            }
            $cutover = BankLedgerCutover::create(['company_id' => $company->id, 'source_account_id' => $source->id,
                'pending_account_id' => $source->id, 'prepared_by' => $actor->id, 'effective_on' => $date, 'currency' => $company->base_currency,
                'status' => 'pending', 'reference' => $data['reference'], 'pool_balance_minor' => $balance, 'retained_balance_minor' => $retained,
                'retained_evidence' => $retainedEvidence, 'review_digest' => $digest]);
            $cutover->allocations()->createMany($allocations);
            $this->record($cutover, $actor);

            return $cutover;
        }, 3);
    }

    public function review(Company $company, User $actor, BankLedgerCutover $cutover, bool $approve, ?string $note): void
    {
        abort_unless($this->canReview($company, $actor), 403);
        abort_unless($cutover->company_id === $company->id, 404);
        abort_if(! $cutover->prepared_by || $cutover->prepared_by === $actor->id, 403, 'Another Finance user must review the cutover.');
        DB::transaction(function () use ($company, $actor, $cutover, $approve, $note) {
            $date = $cutover->effective_on->toDateString();
            $digest = null;
            $allocations = $cutover->allocations()->get()->map(fn ($line) => $line->only([
                'bank_account_id', 'target_account_id', 'opening_balance_minor', 'statement_reference',
            ]))->all();
            if ($approve && $cutover->status === 'pending') {
                $this->assertOpenDate($company, $date);
                [, $digest] = $this->lockPlan($company, $cutover->source_account_id, $date, $allocations, $cutover->retained_balance_minor);
            }
            $cutover = BankLedgerCutover::where('company_id', $company->id)->lockForUpdate()->findOrFail($cutover->id);
            if ($cutover->status !== 'pending') {
                throw new DomainException('This cutover already has a decision.');
            }
            $journalId = null;
            if ($approve) {
                if (! $digest || $cutover->currency !== $company->base_currency || ! hash_equals($cutover->review_digest, $digest)) {
                    throw new DomainException('The reviewed balance or bank mapping changed. Decline this cutover and prepare a new one.');
                }
                $journalId = $this->apply($company, $actor, $cutover, $date, $allocations);
            }
            $cutover->update(['status' => $approve ? 'approved' : 'declined', 'pending_account_id' => null,
                'journal_entry_id' => $journalId, 'reviewed_by' => $actor->id, 'review_note' => $note, 'reviewed_at' => now()]);
            $this->record($cutover, $actor);
        }, 3);
    }

    private function lockPlan(Company $company, int $source, string $date, array $allocations, int $retained): array
    {
        $targets = array_column($allocations, 'target_account_id');
        $accountIds = [$source, ...$targets];
        $accounts = Account::where('company_id', $company->id)->whereIn('id', $accountIds)->where('active', true)
            ->where('type', 'asset')->whereIn('subtype', ['cash', 'bank'])->orderBy('id')->lockForUpdate()->get();
        if ($accounts->count() !== count($accountIds)) {
            throw new DomainException('Choose a distinct, active cash or bank ledger for each profile.');
        }
        $banks = BankAccount::where('company_id', $company->id)->whereIn('ledger_account_id', $accountIds)
            ->orderBy('ledger_account_id')->orderBy('id')->lockForUpdate()->get();
        $profileIds = $banks->pluck('id')->all();
        if (count($profileIds) < 2 || $profileIds !== array_column($allocations, 'bank_account_id')
            || $banks->contains(fn (BankAccount $bank) => $bank->ledger_account_id !== $source
                || $bank->ledger_opened_on || $bank->currency !== $company->base_currency)) {
            throw new DomainException('Include every profile in the shared company-currency ledger and use unassigned targets.');
        }
        if (JournalLine::whereIn('account_id', $targets)->lockForUpdate()->first(['id'])
            || BankLedgerCutover::where('company_id', $company->id)->where('status', 'approved')
                ->whereIn('source_account_id', $targets)->lockForUpdate()->first(['id'])) {
            throw new DomainException('Use new destination ledgers with no journal history.');
        }
        if (BankReconciliation::whereIn('bank_account_id', $profileIds)->where('period_end', '>=', $date)->lockForUpdate()->first(['id'])) {
            throw new DomainException('The cutover must follow the existing reconciliation dates.');
        }
        $history = JournalLine::join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.company_id', $company->id)->where('journal_entries.status', 'posted')
            ->where('journal_lines.account_id', $source)->lockForUpdate()->toBase()
            ->selectRaw('COALESCE(SUM(debit_minor - credit_minor), 0) AS balance, MAX(journal_entries.entry_date) AS latest_date, MAX(journal_lines.id) AS latest_line, COUNT(*) AS line_count')
            ->first();
        if ($history->latest_date && $history->latest_date > $date) {
            throw new DomainException('The cutover cannot precede a posting in the shared ledger.');
        }
        $balance = SupportedMinor::amount($history->balance);
        if ($balance !== SupportedMinor::sum([$retained, ...array_column($allocations, 'opening_balance_minor')])) {
            throw new DomainException('The statement openings and any retained cash must equal the posted shared ledger balance.');
        }
        $digest = hash('sha256', json_encode([$date, $company->base_currency, $balance, (string) $history->latest_line,
            (int) $history->line_count, $retained, $banks->pluck('active')->all(), $allocations], JSON_THROW_ON_ERROR));

        return [$balance, $digest];
    }

    private function assertOpenDate(Company $company, string $date): void
    {
        if ($date > $company->localNow()->toDateString()) {
            throw new DomainException('Use a statement date through today.');
        }
        $this->periods->assertOpen($company->id, $date);
    }

    private function apply(Company $company, User $actor, BankLedgerCutover $cutover, string $date, array $allocations): ?int
    {
        $lines = [];
        $remaining = SupportedMinor::difference($cutover->retained_balance_minor, $cutover->pool_balance_minor);
        if ($remaining !== 0) {
            $lines[] = $this->journalLine($cutover->source_account_id, $remaining);
        }
        foreach ($allocations as $line) {
            if ($line['opening_balance_minor'] !== 0) {
                $lines[] = $this->journalLine($line['target_account_id'], $line['opening_balance_minor']);
            }
        }
        $journal = $lines === [] ? null : $this->journals->post($company->id, $date, 'Bank ledger cutover · '.$cutover->reference,
            $lines, self::SOURCE, $cutover->id, $actor->id);
        foreach ($allocations as $line) {
            DB::table('bank_accounts')->where('company_id', $company->id)->where('id', $line['bank_account_id'])
                ->where('ledger_account_id', $cutover->source_account_id)->update(['ledger_account_id' => $line['target_account_id'],
                    'ledger_opened_on' => $date, 'updated_at' => now()]);
        }

        return $journal?->id;
    }

    private function journalLine(int $accountId, int $amount): array
    {
        return ['account_id' => $accountId, 'debit_minor' => max($amount, 0), 'credit_minor' => max(-$amount, 0)];
    }

    private function record(BankLedgerCutover $cutover, User $actor): void
    {
        $this->audit->record('bank.ledger_cutover.'.$cutover->status, $cutover, after: $cutover->only([
            'status', 'source_account_id', 'effective_on', 'reference', 'pool_balance_minor', 'retained_balance_minor', 'journal_entry_id',
        ]), companyId: $cutover->company_id, userId: $actor->id);
    }
}
