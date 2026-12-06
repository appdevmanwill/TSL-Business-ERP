<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PayrollBankFile;
use App\Models\PayrollBankLayout;
use App\Models\PayrollRun;
use App\Models\PayrollSettlement;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class PayrollBankFiles
{
    public const COLUMNS = ['name' => 'Beneficiary account name', 'number' => 'Beneficiary account number', 'bank' => 'Beneficiary bank',
        'code' => 'Bank code', 'amount' => 'Amount', 'narration' => 'Narration'];

    private const REQUIRED = ['name', 'number', 'code', 'amount'];

    public function __construct(private PayrollRegister $payroll, private PayrollSettlements $settlements, private AuditService $audit) {}

    public function canConfigure(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'payroll.bank') && app(FinanceReviewSettings::class)->canManage($company, $actor);
    }

    public function canManageBeneficiaries(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'payroll.bank') && $this->payroll->canManageEmployees($company, $actor);
    }

    public function canPrepare(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'payroll.bank') && $this->settlements->canPrepare($company, $actor);
    }

    public function canReview(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'payroll.bank') && $this->settlements->canReview($company, $actor);
    }

    public function configure(Company $company, User $actor, array $input): void
    {
        abort_unless($this->canConfigure($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $input) {
            $this->lockCompany($company);
            $bank = $this->bank($company, (int) $input['bank_account_id']);
            $keys = array_column($input['columns'], 'key');
            if (array_diff(self::REQUIRED, $keys) || array_diff($keys, array_keys(self::COLUMNS)) || count($keys) !== count(array_unique($keys))) {
                throw new DomainException('Use each required beneficiary and amount column exactly once.');
            }
            $columns = [];
            foreach ($input['columns'] as $column) {
                $columns[] = ['key' => $column['key'], 'label' => $input['with_header'] ? $this->csvText($column['label'] ?? '') : ''];
            }
            if ($input['with_header'] && count($columns) !== count(array_unique(array_map('mb_strtolower', array_column($columns, 'label'))))) {
                throw new DomainException('Enter a different approved header for each column.');
            }
            PayrollBankLayout::where('company_id', $company->id)->where('active_bank_id', $bank->id)->update(['active_bank_id' => null]);
            $layout = PayrollBankLayout::create(['company_id' => $company->id, 'bank_account_id' => $bank->id, 'active_bank_id' => $bank->id,
                'columns' => $columns, 'with_header' => $input['with_header'], 'configured_by' => $actor->id, 'reference' => $input['reference']]);
            $this->audit->record('payroll.bank_layout_configured', $layout, companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function saveBeneficiary(Company $company, User $actor, Employee $employee, array $input): void
    {
        abort_unless($this->canManageBeneficiaries($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $employee, $input) {
            $this->lockCompany($company);
            $employee = Employee::where('company_id', $company->id)->lockForUpdate()->findOrFail($employee->id);
            $beneficiary = ['name' => $this->csvText($input['name']), 'number' => $input['number'],
                'bank' => $this->csvText($input['bank']), 'code' => $input['code'], 'reference' => $input['reference']];
            $employee->update(['payroll_beneficiary' => $beneficiary]);
            $this->audit->record('payroll.bank_beneficiary_saved', $employee, companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function prepare(Company $company, User $actor, PayrollRun $run, int $layoutId, string $reference): PayrollBankFile
    {
        abort_unless($this->canPrepare($company, $actor), 403);

        return DB::transaction(function () use ($company, $actor, $run, $layoutId, $reference) {
            $this->lockCompany($company);
            $run = $this->payableRun($company, $run->id);
            if (PayrollBankFile::where('company_id', $company->id)->where('claimed_run_id', $run->id)->lockForUpdate()->first(['id'])) {
                throw new DomainException('This payroll already has a bank file. Resolve that file before preparing another.');
            }
            $layout = PayrollBankLayout::where('company_id', $company->id)->whereNotNull('active_bank_id')->lockForUpdate()->findOrFail($layoutId);
            $bank = $this->bank($company, $layout->bank_account_id);
            $snapshot = $this->snapshot($company, $run, $layout, $bank, $this->beneficiaryBalances($company, $run));
            $file = PayrollBankFile::create(['company_id' => $company->id, 'payroll_run_id' => $run->id, 'claimed_run_id' => $run->id,
                'payroll_bank_layout_id' => $layout->id, 'reference' => $reference, 'prepared_by' => $actor->id, 'status' => 'pending',
                'amount_minor' => SupportedMinor::sum(array_column($snapshot['rows'], 'net_minor')), 'snapshot' => $snapshot]);
            $this->event($file, 'submitted', $actor->id);

            return $file;
        }, 3);
    }

    public function decide(Company $company, User $actor, PayrollBankFile $file, bool $approve, ?string $note): void
    {
        abort_unless($this->canReview($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $file, $approve, $note) {
            $this->lockCompany($company);
            $file = $this->file($company, $file->id);
            if ($file->status !== 'pending') {
                throw new DomainException('This file is no longer awaiting review.');
            }
            abort_if(! $file->prepared_by || $file->prepared_by === $actor->id, 403, 'A different Finance user must review this file.');
            if ($approve) {
                $preparer = User::find($file->prepared_by);
                if (! $preparer || ! $this->canPrepare($company, $preparer)) {
                    throw new DomainException('The preparer lost bank file access. Decline and prepare the file again.');
                }
                $this->validateSnapshot($company, $file);
                $file->update(['status' => 'approved', 'sha256' => hash('sha256', $this->csv($file)),
                    'reviewed_by' => $actor->id, 'review_note' => $note]);
            } else {
                $file->update(['status' => 'declined', 'claimed_run_id' => null, 'reviewed_by' => $actor->id, 'review_note' => $note]);
            }
            $this->event($file, $file->status, $actor->id);
        }, 3);
    }

    public function download(Company $company, User $actor, PayrollBankFile $file): string
    {
        abort_unless($this->canPrepare($company, $actor) || $this->canReview($company, $actor), 403);

        return DB::transaction(function () use ($company, $actor, $file) {
            $this->lockCompany($company);
            $file = $this->file($company, $file->id);
            if ($file->status !== 'approved') {
                throw new DomainException('Download requires an independently approved file with outstanding payroll.');
            }
            $this->validateSnapshot($company, $file);
            $bytes = $this->csv($file);
            if (! $file->sha256 || ! hash_equals($file->sha256, hash('sha256', $bytes))) {
                throw new DomainException('The file fingerprint changed. Request a reviewed replacement.');
            }
            if (! $file->downloaded_at) {
                $file->update(['downloaded_at' => now()]);
            }
            $this->event($file, 'downloaded', $actor->id);

            return $bytes;
        }, 3);
    }

    public function requestVoid(Company $company, User $actor, PayrollBankFile $file, string $evidence): void
    {
        abort_unless($this->canPrepare($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $file, $evidence) {
            $this->lockCompany($company);
            $file = $this->file($company, $file->id);
            if ($file->status !== 'approved') {
                throw new DomainException('Only an approved file can be voided.');
            }
            $this->payableRun($company, $file->payroll_run_id);
            $file->update(['status' => 'void_pending', 'void_requested_by' => $actor->id, 'void_evidence' => $evidence]);
            $this->event($file, 'void_requested', $actor->id);
        }, 3);
    }

    public function decideVoid(Company $company, User $actor, PayrollBankFile $file, bool $approve, ?string $note): void
    {
        abort_unless($this->canReview($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $file, $approve, $note) {
            $this->lockCompany($company);
            $file = $this->file($company, $file->id);
            if ($file->status !== 'void_pending') {
                throw new DomainException('This file has no pending void request.');
            }
            abort_if(! $file->void_requested_by || $file->void_requested_by === $actor->id, 403);
            $this->payableRun($company, $file->payroll_run_id);
            $changes = $approve ? ['status' => 'voided', 'claimed_run_id' => null, 'voided_by' => $actor->id] : ['status' => 'approved'];
            $file->update($changes + ['review_note' => $note]);
            $this->event($file, $approve ? 'voided' : 'void_declined', $actor->id);
        }, 3);
    }

    public function matchPayment(Company $company, BankAccount $bank, array $amounts, ?int $selected): ?PayrollBankFile
    {
        $claims = PayrollBankFile::where('company_id', $company->id)->whereIn('claimed_run_id', array_keys($amounts))->orderBy('id')->lockForUpdate()->get();
        if ($claims->isEmpty() && ! $selected) {
            if (PayrollBankFile::where('company_id', $company->id)->whereIn('payroll_run_id', array_keys($amounts))
                ->where('status', 'partial_return')->exists()) {
                throw new DomainException('Pay the outstanding beneficiaries through a separately reviewed replacement bank file.');
            }

            return null;
        }
        $file = $claims->first();
        if (! $file || $claims->count() !== 1 || count($amounts) !== 1 || ($selected && $file->id !== $selected)
            || $file->status !== 'approved' || ! $file->downloaded_at || $file->layout->bank_account_id !== $bank->id
            || (int) $bank->ledger_account_id !== $file->snapshot['ledger_account_id'] || ($amounts[$file->payroll_run_id] ?? null) !== $file->amount_minor) {
            throw new DomainException('The confirmed transfer must match the downloaded salary file and its funding bank.');
        }
        $run = $this->settlements->postedRuns($company->id)->where('status', 'posted')->lockForUpdate()->findOrFail($file->payroll_run_id);
        $this->assertBeneficiaryBalances($file, $this->beneficiaryBalances($company, $run));
        if (! $file->sha256 || ! hash_equals($file->sha256, hash('sha256', $this->csv($file)))) {
            throw new DomainException('The downloaded salary file no longer matches its approved fingerprint.');
        }

        return $file;
    }

    public function recordBankResult(Company $company, PayrollSettlement $settlement, int $actor): void
    {
        if (! $settlement->bank_file_id) {
            return;
        }
        $file = $this->file($company, $settlement->bank_file_id);
        if ($settlement->kind === 'return') {
            $original = PayrollSettlement::where('company_id', $company->id)->where('bank_file_id', $file->id)
                ->where('kind', 'payment')->where('status', 'posted')->findOrFail($settlement->returned_settlement_id);
            $remaining = SupportedMinor::sum(array_column($this->returnableBeneficiaries($company, $original), 'remaining_minor'));
            if (! in_array($file->status, ['settled', 'partial_return'], true) || $settlement->amount_minor > $remaining) {
                throw new DomainException('The return must match the outstanding balance of the settled bank file.');
            }
            $file->update(['status' => $remaining === $settlement->amount_minor ? 'returned' : 'partial_return', 'claimed_run_id' => null]);
        } else {
            $file->update(['status' => 'settled', 'claimed_run_id' => null]);
        }
        $this->event($file, $file->status, $actor);
    }

    public function assertAccrualReversible(PayrollRun $run): void
    {
        if (PayrollBankFile::where('company_id', $run->company_id)->where('claimed_run_id', $run->id)->lockForUpdate()->first(['id'])) {
            throw new DomainException('Resolve the active payroll bank file before reversing its accrual.');
        }
    }

    private function validateSnapshot(Company $company, PayrollBankFile $file): void
    {
        $run = $this->payableRun($company, $file->payroll_run_id);
        $this->assertBeneficiaryBalances($file, $this->beneficiaryBalances($company, $run));
        $layout = PayrollBankLayout::where('company_id', $company->id)->whereNotNull('active_bank_id')->find($file->payroll_bank_layout_id);
        $frozen = array_column($file->snapshot['rows'], 'net_minor', 'id');
        if (! $layout || $this->snapshot($company, $run, $layout, $this->bank($company, $layout->bank_account_id), $frozen) !== $file->snapshot) {
            throw new DomainException('The bank layout or verified beneficiary changed. Prepare a reviewed replacement file.');
        }
    }

    private function payableRun(Company $company, int $id): PayrollRun
    {
        $run = $this->settlements->postedRuns($company->id)->where('status', 'posted')->lockForUpdate()->findOrFail($id);
        $hasPending = DB::table('payroll_settlement_lines as line')->join('payroll_settlements as item', 'item.id', '=', 'line.payroll_settlement_id')
            ->where('line.payroll_run_id', $id)->where('item.company_id', $company->id)->where('item.liability', 'salaries')->where('item.status', 'pending')->exists();
        if ($hasPending || $this->settlements->balances($company->id, [$run])[$id]['salaries']['due'] <= 0) {
            throw new DomainException('A bank file requires an outstanding salary balance and no pending salary settlement.');
        }

        return $run;
    }

    private function snapshot(Company $company, PayrollRun $run, PayrollBankLayout $layout, BankAccount $bank, array $amounts): array
    {
        $lines = $run->lines()->whereKey(array_keys($amounts))->orderBy('id')->get();
        $staff = Employee::where('company_id', $company->id)->whereKey($lines->pluck('employee_id')->all())->get()->keyBy('id');
        $rows = [];
        foreach ($lines as $line) {
            $beneficiary = $staff->get($line->employee_id)?->payroll_beneficiary;
            if (! $beneficiary) {
                throw new DomainException('Record verified bank details for each beneficiary included in this file.');
            }
            $rows[] = ['id' => $line->id, 'employee_no' => $line->breakdown['employee']['employee_no'], 'beneficiary' => $beneficiary,
                'net_minor' => $amounts[$line->id]];
        }
        if (! $rows || count($rows) !== count($amounts)) {
            throw new DomainException('The beneficiary amounts do not reconcile to the approved payroll.');
        }

        return ['ledger_account_id' => (int) $bank->ledger_account_id, 'with_header' => $layout->with_header, 'columns' => $layout->columns, 'rows' => $rows];
    }

    public function returnableBeneficiaries(Company $company, PayrollSettlement $payment): array
    {
        $file = PayrollBankFile::where('company_id', $company->id)->findOrFail($payment->bank_file_id);
        $rows = collect($file->snapshot['rows'])->keyBy('id')->map(fn ($row) => [
            'id' => $row['id'], 'employee_no' => $row['employee_no'], 'ending' => substr($row['beneficiary']['number'], -4),
            'sent_minor' => $row['net_minor'], 'remaining_minor' => $row['net_minor'],
        ])->all();
        $allocation = [$file->payroll_run_id => $file->amount_minor];
        if (SupportedMinor::sum(array_column($rows, 'sent_minor')) !== $payment->amount_minor
            || $payment->lines()->orderBy('payroll_run_id')->pluck('amount_minor', 'payroll_run_id')->all() !== $allocation) {
            throw new DomainException('The original bank file does not reconcile to this salary payment.');
        }
        $returns = $payment->returns()->where('company_id', $company->id)->where('status', 'posted')->with('beneficiaryReturns')->oldest('id')->get();
        foreach ($returns as $return) {
            if ($return->beneficiaryReturns->isEmpty() && $return->amount_minor === $payment->amount_minor && $returns->count() === 1) {
                // Before itemised returns existed, the original full transfer was the only allowed return.
                return array_map(fn ($row) => array_replace($row, ['remaining_minor' => 0]), $rows);
            }
            if ($return->bank_file_id !== $file->id || $return->beneficiaryReturns->sum('amount_minor') !== $return->amount_minor) {
                throw new DomainException('Recorded beneficiary returns do not reconcile to the original bank file.');
            }
            foreach ($return->beneficiaryReturns as $line) {
                $remaining = $rows[$line->payroll_line_id]['remaining_minor'] ?? 0;
                if ($line->amount_minor <= 0 || $line->amount_minor > $remaining) {
                    throw new DomainException('Recorded amounts exceed an original beneficiary transfer.');
                }
                $rows[$line->payroll_line_id]['remaining_minor'] -= $line->amount_minor;
            }
        }

        return $rows;
    }

    private function beneficiaryBalances(Company $company, PayrollRun $run): array
    {
        $available = $run->lines()->where('net_minor', '>', 0)->orderBy('id')->pluck('net_minor', 'id')->all();
        $payments = PayrollSettlement::where('company_id', $company->id)->where('kind', 'payment')->where('status', 'posted')->whereNotNull('bank_file_id')
            ->whereIn('id', DB::table('payroll_settlement_lines')->where('payroll_run_id', $run->id)->select('payroll_settlement_id'))->orderBy('id')->get();
        foreach ($payments as $payment) {
            foreach ($this->returnableBeneficiaries($company, $payment) as $id => $row) {
                if (! isset($available[$id]) || $row['remaining_minor'] > $available[$id]) {
                    throw new DomainException('Posted salary transfers exceed a beneficiary’s net pay. Reconcile the bank evidence before retrying.');
                }
                $available[$id] -= $row['remaining_minor'];
            }
        }
        $due = $this->settlements->balances($company->id, [$run])[$run->id]['salaries']['due'];
        if (SupportedMinor::sum($available) !== $due) {
            throw new DomainException('The outstanding salaries include unallocated bank payments. Reconcile the beneficiary balances before generating a file.');
        }

        return array_filter($available, fn ($amount) => $amount > 0);
    }

    private function assertBeneficiaryBalances(PayrollBankFile $file, array $available): void
    {
        $rows = $file->snapshot['rows'];
        if (! $rows || SupportedMinor::sum(array_column($rows, 'net_minor')) !== $file->amount_minor) {
            throw new DomainException('The file total does not match its approved beneficiary rows.');
        }
        foreach ($rows as $row) {
            if ($row['net_minor'] <= 0 || $row['net_minor'] > ($available[$row['id']] ?? 0)) {
                throw new DomainException('A beneficiary balance changed. Verify bank non-execution before replacing this file.');
            }
        }
    }

    private function csv(PayrollBankFile $file): string
    {
        $snapshot = $file->snapshot;
        $stream = fopen('php://memory', 'w+');
        if ($snapshot['with_header']) {
            fputcsv($stream, array_column($snapshot['columns'], 'label'), ',', '"', '', "\r\n");
        }
        $columns = array_column($snapshot['columns'], 'key');
        foreach ($snapshot['rows'] as $row) {
            $data = $row['beneficiary'] + ['amount' => Money::toDecimal($row['net_minor']), 'narration' => 'PAY-'.$file->id.'-'.$row['id']];
            fputcsv($stream, array_map(fn ($column) => $data[$column], $columns), ',', '"', '', "\r\n");
        }
        rewind($stream);
        $bytes = stream_get_contents($stream);
        fclose($stream);

        return $bytes;
    }

    private function csvText(string $text): string
    {
        $text = trim($text);
        if ($text === '' || preg_match('/\p{C}|^\s*[=+@-]/u', $text)) {
            throw new DomainException('Use ordinary text without control characters or a formula prefix in bank file fields.');
        }

        return $text;
    }

    private function bank(Company $company, int $id): BankAccount
    {
        $bank = BankAccount::lockDedicated($company->id, [$id])->sole();
        if ($bank->currency !== 'NGN' || $company->base_currency !== 'NGN') {
            throw new DomainException('Choose a dedicated NGN funding account.');
        }

        return $bank;
    }

    private function file(Company $company, int $id): PayrollBankFile
    {
        return PayrollBankFile::where('company_id', $company->id)->lockForUpdate()->findOrFail($id);
    }

    private function lockCompany(Company $company): void
    {
        Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
    }

    private function event(PayrollBankFile $file, string $event, int $actor): void
    {
        $this->audit->record('payroll.bank_file_'.$event, $file, after: ['status' => $file->status],
            companyId: $file->company_id, userId: $actor);
    }
}
