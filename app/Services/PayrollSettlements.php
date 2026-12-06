<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Company;
use App\Models\PayrollRun;
use App\Models\PayrollSettlement;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class PayrollSettlements
{
    public const PAYMENT = 'payroll_settlement';

    public const RETURN = 'payroll_settlement_return';

    public const SOURCES = [self::PAYMENT, self::RETURN];

    public const LIABILITIES = ['salaries' => 'Net salaries', 'paye' => 'PAYE', 'pension' => 'Pension', 'nhf' => 'NHF', 'nsitf' => 'NSITF', 'itf' => 'ITF'];

    public function __construct(private PayrollRegister $payroll, private JournalService $journals, private AuditService $audit) {}

    public function canPrepare(Company $company, User $actor): bool
    {
        return $this->payroll->canPrepare($company, $actor)
            && ($actor->hasPermission($company->id, 'payments.prepare') || $actor->hasPermission($company->id, 'payments.post'));
    }

    public function canReview(Company $company, User $actor): bool
    {
        return $this->payroll->canPost($company, $actor) && $actor->hasPermission($company->id, 'payments.post');
    }

    public function postedRuns(int $company): Builder
    {
        return PayrollRun::where('company_id', $company)->whereNotNull('journal_entry_id')->whereIn('status', ['posted', 'reversal_pending']);
    }

    public function balances(int $company, iterable $runs): array
    {
        $runs = collect($runs);
        $movements = DB::table('payroll_settlement_lines as line')->join('payroll_settlements as item', 'item.id', '=', 'line.payroll_settlement_id')
            ->where('item.company_id', $company)->where('item.status', 'posted')->whereIn('line.payroll_run_id', $runs->pluck('id'))
            ->selectRaw("line.payroll_run_id, item.liability, SUM(CASE WHEN item.kind = 'return' THEN -line.amount_minor ELSE line.amount_minor END) AS paid,
                MAX(item.settled_on) AS latest")->groupBy('line.payroll_run_id', 'item.liability')->get()
            ->groupBy('payroll_run_id')->map(fn ($items) => $items->keyBy('liability'));
        $balances = [];
        foreach ($runs as $run) {
            foreach (self::LIABILITIES as $key => $label) {
                $activity = $movements[$run->id][$key] ?? null;
                $booked = $run->summary[$key] ?? 0;
                $paid = SupportedMinor::amount($activity->paid ?? 0);
                $balances[$run->id][$key] = ['booked' => $booked, 'paid' => $paid, 'due' => SupportedMinor::difference($booked, $paid),
                    'latest' => $activity?->latest];
            }
        }

        return $balances;
    }

    public function reconciliation(int $company): array
    {
        return DB::transaction(fn () => $this->reconciliationSnapshot($company));
    }

    private function reconciliationSnapshot(int $company): array
    {
        $control = $this->payroll->controls($company);
        if (! $control) {
            return [];
        }
        $accountIds = array_map(fn ($key) => (int) $control->{$key.'_account_id'}, array_keys(self::LIABILITIES));
        $ledger = DB::table('journal_lines as line')->join('journal_entries as entry', 'entry.id', '=', 'line.journal_entry_id')
            ->where('entry.company_id', $company)->where('entry.status', 'posted')->whereIn('line.account_id', $accountIds)
            ->selectRaw('line.account_id, SUM(line.credit_minor - line.debit_minor) AS credit')->groupBy('line.account_id')->pluck('credit', 'line.account_id');
        $totals = array_fill_keys(array_keys(self::LIABILITIES), 0);
        $this->postedRuns($company)->select(['id', 'summary'])->chunkById(200, function ($runs) use (&$totals, $company) {
            foreach ($this->balances($company, $runs) as $run) {
                foreach ($run as $key => $amounts) {
                    $totals[$key] = SupportedMinor::sum([$totals[$key], $amounts['due']]);
                }
            }
        });
        $result = [];
        foreach ($totals as $key => $amount) {
            $posted = SupportedMinor::amount($ledger[$control->{$key.'_account_id'}] ?? 0);
            $result[$key] = ['due' => $amount, 'ledger' => $posted, 'difference' => SupportedMinor::difference($posted, $amount)];
        }

        return $result;
    }

    public function returnBalances(PayrollSettlement $payment): array
    {
        $returned = $payment->returns()->where('payroll_settlements.company_id', $payment->company_id)->where('payroll_settlements.status', 'posted')
            ->join('payroll_settlement_lines as line', 'line.payroll_settlement_id', '=', 'payroll_settlements.id')
            ->groupBy('line.payroll_run_id')->selectRaw('line.payroll_run_id, SUM(line.amount_minor) AS returned')->pluck('returned', 'line.payroll_run_id');

        return $payment->lines()->orderBy('payroll_run_id')->pluck('amount_minor', 'payroll_run_id')->map(function ($amount, $run) use ($returned) {
            $remaining = SupportedMinor::difference(SupportedMinor::amount($amount), SupportedMinor::amount($returned[$run] ?? 0));
            if ($remaining < 0) {
                throw new DomainException('Recorded bank returns exceed the original transfer allocation.');
            }

            return $remaining;
        })->all();
    }

    public function prepare(Company $company, User $actor, array $data, ?PayrollSettlement $returnOf = null): PayrollSettlement
    {
        abort_unless($this->canPrepare($company, $actor), 403);

        return DB::transaction(function () use ($company, $actor, $data, $returnOf) {
            $date = $data['settled_on'];
            $this->lockPosting($company, $date);
            $original = $returnOf ? $this->original($company, $returnOf->id) : null;
            if ($original && ($date < $original->settled_on->toDateString() || $original->returns()->where('company_id', $company->id)
                ->where('status', 'pending')->lockForUpdate()->first(['id']))) {
                throw new DomainException('Use a date on or after the transfer and resolve its pending return before recording another.');
            }
            $bank = $this->bank($company, $original?->bank_account_id ?? (int) $data['bank_account_id']);
            if ($original && (int) $bank->ledger_account_id !== $original->ledger_account_id) {
                throw new DomainException('The original transfer uses a different bank ledger. Reconcile the bank mapping before recording its return.');
            }
            $key = hash('sha256', mb_strtolower(preg_replace('/\s+/u', ' ', trim($data['bank_reference']))));
            if (PayrollSettlement::where('bank_account_id', $bank->id)->where('reference_key', $key)->lockForUpdate()->first(['id'])) {
                throw new DomainException('This transfer reference is already recorded for the bank.');
            }
            $liability = $original?->liability ?? $data['liability'];
            [$amounts, $beneficiaries] = $original ? $this->returnPlan($company, $original, $data)
                : [$this->submittedAmounts($data['allocations'], 'payroll_run_id'), []];
            $total = SupportedMinor::sum($amounts);
            if ($original) {
                $this->assertBankReturnAccess($company, $actor, $original, $total);
            }
            $direction = $original ? 'return' : 'payment';
            $lines = $this->reviewAmounts($company, $liability, $date, $amounts, $direction);
            $fileId = isset($data['bank_file_id']) ? (int) $data['bank_file_id'] : null;
            if ($fileId && $liability !== 'salaries') {
                throw new DomainException('An approved payroll bank file applies to the salary transfer only.');
            }
            $file = ! $original && $liability === 'salaries' ? app(PayrollBankFiles::class)->matchPayment($company, $bank, $amounts, $fileId) : null;
            if ($file && PayrollSettlement::where('claimed_bank_file_id', $file->id)->lockForUpdate()->first(['id'])) {
                throw new DomainException('This payroll bank file already has a settlement awaiting review.');
            }
            $statementId = isset($data['statement_id']) ? (int) $data['statement_id'] : null;
            if ($statementId) {
                abort_unless($actor->hasPermission($company->id, 'banking.view'), 403);
                $statement = $this->statement($bank, $statementId, $date, $direction === 'return' ? $total : -$total);
                if (PayrollSettlement::where('claimed_statement_id', $statement->id)->lockForUpdate()->first(['id'])) {
                    throw new DomainException('This statement movement is already claimed by a payroll settlement.');
                }
            }
            $settlement = PayrollSettlement::create(['company_id' => $company->id, 'bank_account_id' => $bank->id,
                'ledger_account_id' => $bank->ledger_account_id, 'recipient' => $original?->recipient ?? $data['recipient'],
                'bank_reference' => $data['bank_reference'], 'reference_key' => $key, 'evidence_reference' => $data['evidence_reference'],
                'settled_on' => $date, 'liability' => $liability, 'kind' => $direction, 'status' => 'pending', 'amount_minor' => $total,
                'prepared_by' => $actor->id, 'statement_id' => $statementId, 'claimed_statement_id' => $statementId,
                'returned_settlement_id' => $original?->id, 'claimed_return_id' => $original?->id,
                'bank_file_id' => $file?->id ?? $original?->bank_file_id, 'claimed_bank_file_id' => $file?->id]);
            $settlement->lines()->createMany($lines);
            $this->saveBeneficiaries($settlement, $beneficiaries);
            $this->event($settlement, 'submitted', $actor->id);

            return $settlement;
        }, 3);
    }

    public function decide(Company $company, User $actor, PayrollSettlement $settlement, bool $approve, ?string $note): void
    {
        abort_unless($this->canReview($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $settlement, $approve, $note) {
            $date = $settlement->settled_on->toDateString();
            if ($approve) {
                $this->lockPosting($company, $date);
            } else {
                Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            }
            $settlement = PayrollSettlement::where('company_id', $company->id)->lockForUpdate()->findOrFail($settlement->id);
            abort_if(! $settlement->prepared_by || $settlement->prepared_by === $actor->id, 403, 'An independent Finance user must review the settlement.');
            if ($settlement->status !== 'pending') {
                throw new DomainException('This settlement is no longer awaiting review.');
            }
            $changes = ['reviewed_by' => $actor->id, 'review_note' => $note, 'reviewed_at' => now()];
            if ($approve) {
                $journal = $this->postReviewed($company, $actor, $settlement);
                $changes += ['status' => 'posted', 'journal_entry_id' => $journal, 'claimed_return_id' => null];
            } else {
                $changes += ['status' => 'declined', 'reference_key' => null, 'claimed_statement_id' => null, 'claimed_return_id' => null, 'claimed_bank_file_id' => null];
            }
            $settlement->update($changes);
            $this->event($settlement, $settlement->status, $actor->id);
        }, 3);
    }

    private function postReviewed(Company $company, User $actor, PayrollSettlement $settlement): int
    {
        $preparer = User::find($settlement->prepared_by);
        if (! $preparer || ! $this->canPrepare($company, $preparer)) {
            throw new DomainException('The preparer no longer has settlement access. Decline this item and prepare it again.');
        }
        $date = $settlement->settled_on->toDateString();
        $bank = $this->bank($company, $settlement->bank_account_id);
        $return = $settlement->kind === 'return';
        $original = $return ? $this->original($company, $settlement->returned_settlement_id) : null;
        $saved = $settlement->lines()->orderBy('payroll_run_id')->get(['payroll_run_id', 'amount_minor', 'balance_before_minor']);
        $amounts = $saved->pluck('amount_minor', 'payroll_run_id')->all();
        if ($original) {
            $this->assertBankReturnAccess($company, $actor, $original, $settlement->amount_minor);
            $this->assertBankReturnAccess($company, $preparer, $original, $settlement->amount_minor);
            $this->assertReturnWithin($amounts, $this->returnBalances($original));
            if ($original->bank_file_id) {
                $this->verifyBeneficiaryReturn($company, $original, $settlement);
            }
        }
        $plan = $this->reviewAmounts($company, $settlement->liability, $date, $amounts, $settlement->kind);
        if ((int) $bank->ledger_account_id !== $settlement->ledger_account_id || $saved->toArray() !== $plan || SupportedMinor::sum($amounts) !== $settlement->amount_minor
            || ($original && ($date < $original->settled_on->toDateString() || $original->bank_account_id !== $bank->id || $original->ledger_account_id !== $settlement->ledger_account_id
                || $original->bank_file_id !== $settlement->bank_file_id || $original->liability !== $settlement->liability))) {
            throw new DomainException('The reviewed liability, allocation or bank destination changed. Prepare a fresh settlement.');
        }
        if (! $return && $settlement->liability === 'salaries') {
            $file = app(PayrollBankFiles::class)->matchPayment($company, $bank, $amounts, $settlement->bank_file_id);
            if ($file?->id !== $settlement->bank_file_id) {
                throw new DomainException('The approved salary bank file changed. Prepare a fresh settlement.');
            }
        }
        $statement = null;
        if ($settlement->statement_id) {
            abort_unless($actor->hasPermission($company->id, 'banking.reconcile'), 403);
            $statement = $this->statement($bank, $settlement->statement_id, $date, $return ? $settlement->amount_minor : -$settlement->amount_minor);
        }
        $controls = $this->payroll->controls($company->id);
        $journal = $this->journals->post($company->id, $date, 'Payroll '.($return ? 'bank return' : 'settlement').' · '.self::LIABILITIES[$settlement->liability],
            $this->journalLines($controls, $settlement), $return ? self::RETURN : self::PAYMENT, $settlement->id, $actor->id,
            $original ? ['corrects_journal_id' => $original->journal_entry_id] : []);
        if ($statement) {
            $line = $journal->lines->sole(fn ($line) => $line->account_id === $settlement->ledger_account_id);
            app(BankStatementMatching::class)->match($company, $bank, $statement, $line->id, $actor->id);
        }
        app(PayrollBankFiles::class)->recordBankResult($company, $settlement, $actor->id);

        return $journal->id;
    }

    private function returnPlan(Company $company, PayrollSettlement $original, array $input): array
    {
        $remaining = $this->returnBalances($original);
        $partial = ($input['return_mode'] ?? 'remaining') === 'partial';
        if (! $original->bank_file_id) {
            if (! empty($input['beneficiary_allocations'])) {
                throw new DomainException('Choose allocations from the months included in the original transfer.');
            }
            $amounts = $partial ? $this->submittedAmounts($input['allocations'] ?? [], 'payroll_run_id') : array_filter($remaining);
            $this->assertReturnWithin($amounts, $remaining);

            return [$amounts, []];
        }
        if (! empty($input['allocations'])) {
            throw new DomainException('Choose the returned beneficiaries from the original salary bank file.');
        }
        $available = $this->bankReturnBalances($company, $original);
        $beneficiaries = $partial ? $this->submittedAmounts($input['beneficiary_allocations'] ?? [], 'payroll_line_id') : array_filter($available);
        $this->assertReturnWithin($beneficiaries, $available);
        $run = array_key_first($remaining);
        $amounts = [$run => SupportedMinor::sum($beneficiaries)];
        $this->assertReturnWithin($amounts, $remaining);

        return [$amounts, $beneficiaries];
    }

    private function submittedAmounts(array $rows, string $key): array
    {
        $amounts = [];
        foreach ($rows as $row) {
            $id = (int) $row[$key];
            if (isset($amounts[$id])) {
                throw new DomainException('Enter one amount per original allocation.');
            }
            $amounts[$id] = Money::fromDecimal($row['amount']);
        }

        return $amounts;
    }

    private function assertReturnWithin(array $amounts, array $available): void
    {
        if (! $amounts) {
            throw new DomainException('Enter a positive amount from the remaining original transfer.');
        }
        foreach ($amounts as $id => $amount) {
            if ($amount <= 0 || $amount > ($available[$id] ?? 0)) {
                throw new DomainException('Each returned amount must fit the remaining allocation of the original transfer.');
            }
        }
    }

    private function bankReturnBalances(Company $company, PayrollSettlement $original): array
    {
        $rows = app(PayrollBankFiles::class)->returnableBeneficiaries($company, $original);

        return array_column($rows, 'remaining_minor', 'id');
    }

    private function verifyBeneficiaryReturn(Company $company, PayrollSettlement $original, PayrollSettlement $return): void
    {
        $available = $this->bankReturnBalances($company, $original);
        $beneficiaries = $return->beneficiaryReturns()->pluck('amount_minor', 'payroll_line_id')->all();
        if (! $beneficiaries && $return->amount_minor === $original->amount_minor) {
            // Existing pending full returns had no beneficiary rows. The full original file defines the allocation.
            $beneficiaries = array_filter($available);
            $this->saveBeneficiaries($return, $beneficiaries);
        }
        $this->assertReturnWithin($beneficiaries, $available);
        if (SupportedMinor::sum($beneficiaries) !== $return->amount_minor) {
            throw new DomainException('The beneficiary allocations do not match the bank return amount.');
        }
    }

    private function saveBeneficiaries(PayrollSettlement $return, array $beneficiaries): void
    {
        if ($beneficiaries) {
            $rows = [];
            foreach ($beneficiaries as $id => $amount) {
                $rows[] = ['payroll_line_id' => $id, 'amount_minor' => $amount];
            }
            $return->beneficiaryReturns()->createMany($rows);
        }
    }

    private function assertBankReturnAccess(Company $company, User $actor, PayrollSettlement $original, int $amount): void
    {
        abort_if($original->bank_file_id && $amount < $original->amount_minor && ! $actor->hasPermission($company->id, 'payroll.bank'), 403,
            'Partial salary-file returns require payroll bank file access.');
    }

    public function journalLines(object $controls, PayrollSettlement $settlement): array
    {
        $amount = $settlement->amount_minor;
        $return = $settlement->kind === 'return';

        return [
            ['account_id' => (int) $controls->{$settlement->liability.'_account_id'}, 'debit_minor' => $return ? 0 : $amount, 'credit_minor' => $return ? $amount : 0],
            ['account_id' => (int) $settlement->ledger_account_id, 'debit_minor' => $return ? $amount : 0, 'credit_minor' => $return ? 0 : $amount],
        ];
    }

    public function assertAccrualReversible(PayrollRun $run, string $date): void
    {
        $movements = DB::table('payroll_settlement_lines as allocation')->join('payroll_settlements as item', 'item.id', '=', 'allocation.payroll_settlement_id')
            ->where('allocation.payroll_run_id', $run->id)->where('item.company_id', $run->company_id);
        if ((clone $movements)->where('item.status', 'pending')->lockForUpdate()->first(['item.id'])) {
            throw new DomainException('Resolve the pending bank settlement before reversing this payroll accrual.');
        }
        $position = $this->balances($run->company_id, [$run])[$run->id];
        foreach ($position as $balance) {
            if ($balance['paid'] !== 0 || ($balance['latest'] && $balance['latest'] > $date)) {
                throw new DomainException('Reverse this accrual only after all applied transfers are returned and on or after the last linked bank date.');
            }
        }
    }

    private function reviewAmounts(Company $company, string $liability, string $date, array $amounts, string $kind): array
    {
        $runs = $this->postedRuns($company->id)->where('status', 'posted')->whereKey(array_keys($amounts))->orderBy('id')->lockForUpdate()->get();
        if ($amounts === [] || $runs->count() !== count($amounts) || ! isset(self::LIABILITIES[$liability])) {
            throw new DomainException('Choose posted payroll months of this company and an eligible liability.');
        }
        $balances = $this->balances($company->id, $runs);
        $lines = [];
        foreach ($runs as $run) {
            $balance = $balances[$run->id][$liability];
            $amount = $amounts[$run->id];
            $ceiling = $kind === 'return' ? $balance['paid'] : $balance['due'];
            if ($run->posting_on > $date || ($balance['latest'] && $balance['latest'] > $date) || $amount <= 0 || $amount > $ceiling) {
                throw new DomainException('Use an amount within the current balance and a date on or after the accrual and last settlement.');
            }
            $lines[] = ['payroll_run_id' => $run->id, 'amount_minor' => $amount, 'balance_before_minor' => $balance['due']];
        }

        return $lines;
    }

    private function lockPosting(Company $company, string $date): void
    {
        if ($company->base_currency !== 'NGN' || $date > $company->localNow()->toDateString()) {
            throw new DomainException('Use NGN payroll and a confirmed bank date through today.');
        }
        app(PeriodLockService::class)->assertOpen($company->id, $date);
        Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
    }

    private function bank(Company $company, int $id): BankAccount
    {
        $bank = BankAccount::lockDedicated($company->id, [$id])->sole();
        if ($bank->currency !== $company->base_currency) {
            throw new DomainException('Choose an active dedicated NGN bank account.');
        }

        return $bank;
    }

    private function statement(BankAccount $bank, int $id, string $date, int $amount): BankTransaction
    {
        $row = BankTransaction::where('bank_account_id', $bank->id)->lockForUpdate()->findOrFail($id);
        if ($row->status !== 'unmatched' || $row->matched_id !== null || $row->currency !== $bank->currency
            || $row->transaction_date->toDateString() !== $date || (int) $row->amount_minor !== $amount) {
            throw new DomainException('The unused statement movement must have the same bank, date, amount and direction.');
        }

        return $row;
    }

    private function original(Company $company, int $id): PayrollSettlement
    {
        return PayrollSettlement::where('company_id', $company->id)->where('kind', 'payment')->where('status', 'posted')
            ->whereNotNull('journal_entry_id')->lockForUpdate()->findOrFail($id);
    }

    private function event(PayrollSettlement $settlement, string $event, int $actor): void
    {
        $this->audit->record('payroll.settlement_'.$event, $settlement, after: ['status' => $settlement->status, 'journal_entry_id' => $settlement->journal_entry_id],
            companyId: $settlement->company_id, userId: $actor);
    }
}
