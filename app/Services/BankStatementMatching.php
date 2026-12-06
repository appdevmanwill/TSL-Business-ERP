<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\JournalLine;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class BankStatementMatching
{
    public const GROUP = 'journal_lines';

    public const MAX_LINES = 100;

    private const SINGLE = 'journal_line';

    public function __construct(private AuditService $audit) {}

    public function search(Company $company, BankAccount $bank, BankTransaction $row, string $from, string $through, bool $grouped): array
    {
        $query = $this->eligibleLines($company, $bank, $row)->whereBetween('journal_entries.entry_date', [$from, $through])
            ->whereNotExists(fn ($match) => $match->from('bank_statement_match_lines')->whereColumn('journal_line_id', 'journal_lines.id'))
            ->whereNotExists(fn ($match) => $match->from('bank_transactions')->where('bank_account_id', $bank->id)
                ->where('matched_type', self::SINGLE)->whereColumn('matched_id', 'journal_lines.id'));
        if (! $grouped) {
            $query->whereRaw($this->signedAmount($company, $bank).' = ?', [$row->amount_minor]);
        }
        $lines = $this->readLines($query->limit(self::MAX_LINES + 1), $company, $bank);

        return ['lines' => $lines->take(self::MAX_LINES)->values()->all(), 'more' => $lines->count() > self::MAX_LINES];
    }

    public function linkedLines(Company $company, BankAccount $bank, BankTransaction $row): array
    {
        return $this->readLines($this->eligibleLines($company, $bank, $row)->whereIn('journal_lines.id', $this->matchedIds($row)), $company, $bank)->all();
    }

    public function match(Company $company, BankAccount $bank, BankTransaction $row, int|array $lineIds, int $actor): void
    {
        $ids = array_values(array_unique(array_map('intval', (array) $lineIds)));
        if ($ids === [] || count($ids) > self::MAX_LINES || count($ids) !== count((array) $lineIds) || min($ids) < 1) {
            throw new DomainException('Choose distinct posted bank lines from the match list.');
        }
        DB::transaction(function () use ($company, $bank, $row, $ids, $actor) {
            $bank = BankAccount::lockDedicated($company->id, [$bank->id])[$bank->id];
            $row = BankTransaction::where('bank_account_id', $bank->id)->lockForUpdate()->findOrFail($row->id);
            if ($row->status !== 'unmatched' || $row->matched_id !== null || $row->matched_type !== null) {
                throw new DomainException('This statement row already has a match.');
            }
            $lines = $this->readLines($this->eligibleLines($company, $bank, $row)->whereIn('journal_lines.id', $ids)->lockForUpdate(), $company, $bank);
            // Locking reads see current claims even after a transaction opened an earlier MySQL snapshot.
            $legacyClaim = BankTransaction::where('bank_account_id', $bank->id)->where('matched_type', self::SINGLE)
                ->whereIn('matched_id', $ids)->lockForUpdate()->first(['id']);
            $groupClaim = DB::table('bank_statement_match_lines')->whereIn('journal_line_id', $ids)->lockForUpdate()->first(['id']);
            if ($lines->count() !== count($ids) || $legacyClaim || $groupClaim) {
                throw new DomainException('Choose unused posted lines from the selected bank ledger and currency.');
            }
            // Up to 100 supported minor-unit operands fit in a signed PHP integer, even before opposing lines cancel.
            $total = array_sum($lines->pluck('amount_minor')->all());
            if ($total !== (int) $row->amount_minor) {
                throw new DomainException('The signed total of the selected bank lines must equal the statement amount exactly.');
            }
            $grouped = count($ids) > 1;
            if ($grouped) {
                DB::table('bank_statement_match_lines')->insert(array_map(fn (int $id) => [
                    'bank_transaction_id' => $row->id, 'journal_line_id' => $id,
                ], $ids));
            }
            $row->update(['status' => 'matched', 'matched_type' => $grouped ? self::GROUP : self::SINGLE, 'matched_id' => $grouped ? null : $ids[0]]);
            $details = $grouped ? ['journal_lines' => $lines->map(fn (array $line) => [
                'id' => $line['id'], 'journal_no' => $line['entry_no'], 'amount_minor' => $line['amount_minor'],
            ])->all(), 'amount_minor' => $total, 'currency' => $row->currency]
                : ['journal_line_id' => $ids[0], 'journal_no' => $lines->first()['entry_no']];
            $this->audit->record('bank.statement.matched', $row, ['status' => 'unmatched'],
                ['status' => 'matched'] + $details, companyId: $company->id, userId: $actor);
        }, 3);
    }

    public function unmatch(Company $company, BankAccount $bank, BankTransaction $row, string $reason, int $actor): void
    {
        DB::transaction(function () use ($company, $bank, $row, $reason, $actor) {
            BankAccount::lockDedicated($company->id, [$bank->id]);
            $row = BankTransaction::where('bank_account_id', $bank->id)->lockForUpdate()->findOrFail($row->id);
            if ($row->status !== 'matched' || ! in_array($row->matched_type, [self::SINGLE, self::GROUP], true)) {
                throw new DomainException('This row has no journal match to remove.');
            }
            $before = ['status' => 'matched', 'journal_line_id' => $row->matched_id];
            if ($row->matched_type === self::GROUP) {
                $before = ['status' => 'matched', 'journal_line_ids' => $this->matchedIds($row, lock: true)];
                DB::table('bank_statement_match_lines')->where('bank_transaction_id', $row->id)->delete();
            }
            $row->update(['status' => 'unmatched', 'matched_type' => null, 'matched_id' => null]);
            $this->audit->record('bank.statement.unmatched', $row, $before, ['status' => 'unmatched'], ['reason' => $reason], $company->id, $actor);
        }, 3);
    }

    private function matchedIds(BankTransaction $row, bool $lock = false): array
    {
        return $row->matched_type === self::GROUP ? DB::table('bank_statement_match_lines')->where('bank_transaction_id', $row->id)
            ->orderBy('journal_line_id')->when($lock, fn ($query) => $query->lockForUpdate())->pluck('journal_line_id')->all() : array_filter([$row->matched_id]);
    }

    private function readLines(Builder $query, Company $company, BankAccount $bank): Collection
    {
        return $query->orderBy('journal_entries.entry_date')->orderBy('journal_entries.entry_no')->orderBy('journal_lines.id')
            ->select(['journal_lines.id', 'journal_entries.entry_no', 'journal_entries.entry_date', 'journal_entries.description'])
            ->selectRaw($this->signedAmount($company, $bank).' AS amount_minor')
            ->get()->map(fn (JournalLine $line) => $line->only(['id', 'entry_no', 'entry_date', 'description'])
                + ['amount_minor' => SupportedMinor::amount($line->amount_minor)]);
    }

    private function signedAmount(Company $company, BankAccount $bank): string
    {
        return $bank->currency === $company->base_currency ? '(journal_lines.debit_minor - journal_lines.credit_minor)' : 'journal_lines.native_amount_minor';
    }

    private function eligibleLines(Company $company, BankAccount $bank, BankTransaction $row): Builder
    {
        $query = JournalLine::join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.company_id', $company->id)->where('journal_entries.status', 'posted')
            ->where(fn ($journals) => $journals->whereNull('journal_entries.source_type')->orWhere('journal_entries.source_type', '<>', BankLedgerCutovers::SOURCE))
            ->where('journal_lines.account_id', $bank->ledger_account_id)
            ->whereRaw($this->signedAmount($company, $bank).' <> 0');
        if ($row->currency !== $bank->currency || (int) $row->amount_minor === 0) {
            throw new DomainException('The statement row must have a nonzero amount in the bank currency.');
        }
        if ($bank->ledger_opened_on) {
            if ($row->transaction_date->lt($bank->ledger_opened_on)) {
                return $query->whereRaw('1 = 0');
            }
            $query->where('journal_entries.entry_date', '>=', $bank->ledger_opened_on->toDateString());
        }
        if ($bank->currency !== $company->base_currency) {
            $query->where('journal_lines.native_currency', $bank->currency);
        }

        return $query;
    }
}
