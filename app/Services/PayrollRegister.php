<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\Company;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\PayrollSettlement;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

final class PayrollRegister
{
    public const POSTING = 'payroll_run';

    public const REVERSAL = 'payroll_reversal';

    private const ACCOUNTS = [
        'wages' => ['WAGES', 'Gross wages', 'expense', 'payroll'],
        'employer' => ['BURDEN', 'Employer payroll contributions', 'expense', 'statutory_payroll_employer'],
        'salaries' => ['NET', 'Net salaries payable', 'liability', 'payroll_control'],
        'paye' => ['PAYE', 'PAYE payable', 'liability', 'payroll_control'],
        'pension' => ['PENSION', 'Pension contributions payable', 'liability', 'payroll_control'],
        'nhf' => ['NHF', 'National Housing Fund payable', 'liability', 'payroll_control'],
        'nsitf' => ['NSITF', 'NSITF contributions payable', 'liability', 'payroll_control'],
        'itf' => ['ITF', 'Industrial Training Fund payable', 'liability', 'payroll_control'],
    ];

    private const BOOKED = ['posted', 'reversal_pending'];

    public function __construct(private PayrollCalculation $calculation, private JournalService $journals, private AuditService $audit) {}

    public function controls(int $company): ?object
    {
        return DB::table('payroll_controls')->where('company_id', $company)->first();
    }

    public function canManageEmployees(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'payroll.view') && $actor->hasPermission($company->id, 'payroll.manage');
    }

    public function canPrepare(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'payroll.view') && $actor->hasPermission($company->id, 'payroll.prepare');
    }

    public function canPost(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'payroll.view') && $actor->hasPermission($company->id, 'payroll.post')
            && $actor->hasPermission($company->id, 'journals.post');
    }

    public function configure(Company $company, User $actor, string $prefix, string $reference): void
    {
        abort_unless($actor->hasPermission($company->id, 'payroll.view') && app(FinanceReviewSettings::class)->canManage($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $prefix, $reference) {
            $this->lockCompany($company->id);
            if ($company->base_currency !== 'NGN' || $this->controls($company->id)) {
                throw new DomainException('Payroll controls require company currency NGN and can be activated once.');
            }
            $accounts = [];
            foreach (self::ACCOUNTS as $key => [$suffix, $name, $type, $subtype]) {
                $code = $prefix.'-'.$suffix;
                if (Account::where('company_id', $company->id)->where('code', $code)->lockForUpdate()->first(['id'])) {
                    throw new DomainException('Choose a payroll prefix that is unused in the chart of accounts.');
                }
                $accounts[$key.'_account_id'] = Account::create(['company_id' => $company->id, 'code' => $code, 'name' => $name,
                    'type' => $type, 'subtype' => $subtype, 'normal_balance' => $type === 'liability' ? 'credit' : 'debit',
                    'system' => true, 'active' => true])->id;
            }
            DB::table('payroll_controls')->insert($accounts + ['company_id' => $company->id, 'configured_by' => $actor->id,
                'reference' => $reference, 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->record('payroll.controls_configured', $company, companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function saveEmployee(Company $company, User $actor, array $input, ?Employee $employee): void
    {
        abort_unless($this->canManageEmployees($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $input, $employee) {
            $this->lockCompany($company->id);
            $staff = Employee::where('company_id', $company->id);
            $employee = $employee ? (clone $staff)->lockForUpdate()->findOrFail($employee->id) : new Employee(['company_id' => $company->id]);
            $link = isset($input['user_id']) ? User::findOrFail($input['user_id']) : null;
            if ($link && ! $link->isCompanyMember($company->id)) {
                throw new DomainException('Choose an active member of this company for the payslip link.');
            }
            if ($link && (clone $staff)->where('user_id', $link->id)->where('id', '<>', $employee->id ?? 0)->exists()) {
                throw new DomainException('That member is already linked to an employee record.');
            }
            if ((clone $staff)->whereRaw('UPPER(employee_no) = ?', [strtoupper($input['employee_no'])])
                ->where('id', '<>', $employee->id ?? 0)->exists()) {
                throw new DomainException('The employee number is already in use.');
            }
            $employee->fill(['employee_no' => strtoupper($input['employee_no']), 'name' => $input['name'],
                'email' => $input['email'] ?? null, 'active' => $input['active'], 'user_id' => $link?->id]);
            foreach (PayrollCalculation::STRUCTURE as $field) {
                $employee->{$field} = Money::fromDecimal($input[$field]);
            }
            $employee->save();
            $this->audit->record('payroll.employee_saved', $employee, after: ['active' => $employee->active],
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function prepare(Company $company, User $actor, array $data): PayrollRun
    {
        abort_unless($this->canPrepare($company, $actor), 403);

        return DB::transaction(function () use ($company, $actor, $data) {
            $this->lockCompany($company->id);
            $controls = $this->controls($company->id);
            $start = CarbonImmutable::createFromFormat('!Y-m', $data['month']);
            $month = $start->toDateString();
            if (! $controls || $company->base_currency !== 'NGN' || $data['posting_on'] < $month
                || $data['posting_on'] > $company->localNow()->toDateString()) {
                throw new DomainException('Activate payroll controls and use a posting date from the first day of the payroll month through today.');
            }
            $runs = PayrollRun::where('company_id', $company->id);
            if ((clone $runs)->whereIn('status', ['pending', 'reversal_pending'])->whereNotNull('payroll_control_id')->lockForUpdate()->first(['id'])) {
                throw new DomainException('Resolve the existing payroll review before submitting another.');
            }
            if ((clone $runs)->whereIn('status', self::BOOKED)->whereDate('period_start', '<=', $start->endOfMonth()->toDateString())
                ->whereDate('period_end', '>=', $month)->lockForUpdate()->first(['id'])
                || (clone $runs)->whereIn('status', self::BOOKED)->whereNotNull('payroll_control_id')->whereBetween('period_start', [$month, $start->endOfYear()->toDateString()])
                    ->lockForUpdate()->first(['id'])) {
                throw new DomainException('An overlapping payroll or a later run in this tax year is already booked.');
            }
            if ((clone $runs)->where('period_start', $month)->where('status', 'reversed')->where('reversal_on', '>', $data['posting_on'])->exists()) {
                throw new DomainException('Date the replacement payroll on or after the correction that reopened the month.');
            }
            $ids = array_map('intval', array_column($data['lines'], 'employee_id'));
            $employees = Employee::where('company_id', $company->id)->where('active', true)->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($employees->count() !== count($ids)) {
                throw new DomainException('Choose each active employee of this company once.');
            }
            $paye = $this->previousPaye($company->id, $start, $ids);
            $rates = array_map('intval', $data['rates'] ?? []);
            $lines = array_map(fn ($line) => $this->calculation->line($employees[$line['employee_id']], $line, $month,
                $paye[$line['employee_id']] ?? 0, $rates), $data['lines']);
            $summary = $this->aggregate($lines);
            $run = PayrollRun::create(['company_id' => $company->id, 'payroll_control_id' => $controls->id, 'prepared_by' => $actor->id,
                'period_start' => $month, 'period_end' => $start->endOfMonth()->toDateString(), 'claimed_month' => $month,
                'posting_on' => $data['posting_on'], 'reference' => $data['reference'], 'status' => 'pending',
                'summary' => $summary + ['rates' => $rates], 'gross_minor' => $summary['wages'], 'net_minor' => $summary['salaries'],
                'deductions_minor' => $summary['wages'] - $summary['salaries']]);
            $run->lines()->createMany($lines);
            $this->event($run, 'submitted', $actor->id);

            return $run;
        }, 3);
    }

    public function decide(Company $company, PayrollRun $run, User $actor, bool $approve, ?string $note): void
    {
        abort_unless($this->canPost($company, $actor), 403);
        DB::transaction(function () use ($company, $run, $actor, $approve, $note) {
            if ($approve && $run->posting_on) {
                app(PeriodLockService::class)->assertOpen($company->id, $run->posting_on);
            }
            $run = $this->run($company, $run->id);
            abort_if(! $run->prepared_by || $run->prepared_by === $actor->id, 403, 'Another payroll user must review this run.');
            if ($run->status !== 'pending') {
                throw new DomainException('This payroll has already been reviewed.');
            }
            $changes = ['reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note];
            if ($approve) {
                $this->assertRecordedAmounts($run);
                $journal = $this->journals->post($company->id, $run->posting_on, 'Payroll accrual · '.substr($run->period_start, 0, 7),
                    $this->entries($run, $this->controls($company->id)), self::POSTING, $run->id, $actor->id);
                $changes += ['status' => 'posted', 'journal_entry_id' => $journal->id];
            } else {
                $changes += ['status' => 'declined', 'claimed_month' => null];
            }
            $run->update($changes);
            $this->event($run, $run->status, $actor->id);
        }, 3);
    }

    public function requestReversal(Company $company, PayrollRun $run, User $actor, string $date, string $reason): void
    {
        abort_unless($this->canPrepare($company, $actor), 403);
        DB::transaction(function () use ($company, $run, $actor, $date, $reason) {
            $this->lockCompany($company->id);
            $run = $this->run($company, $run->id);
            if ($run->status !== 'posted' || $date < $run->posting_on || $date > $company->localNow()->toDateString()) {
                throw new DomainException('Choose a posted payroll and a valid correction date on or after its posting.');
            }
            app(PayrollSettlements::class)->assertAccrualReversible($run, $date);
            app(PayrollBankFiles::class)->assertAccrualReversible($run);
            $sameYear = PayrollRun::where('company_id', $company->id)->whereNotNull('payroll_control_id')->where('id', '<>', $run->id)
                ->whereIn('status', ['posted', 'pending', 'reversal_pending'])->where('period_start', '>', $run->period_start)
                ->where('period_start', '<=', substr($run->period_start, 0, 4).'-12-31');
            if ($sameYear->lockForUpdate()->first(['id'])) {
                throw new DomainException('Resolve later payroll for this assessment year before reversing this run.');
            }
            $run->update(['status' => 'reversal_pending', 'reversal_requested_by' => $actor->id, 'reversal_on' => $date, 'reversal_reason' => $reason]);
            $this->event($run, 'reversal_requested', $actor->id);
        }, 3);
    }

    public function decideReversal(Company $company, PayrollRun $run, User $actor, bool $approve, ?string $note): void
    {
        abort_unless($this->canPost($company, $actor), 403);
        DB::transaction(function () use ($company, $run, $actor, $approve, $note) {
            if (! $run->reversal_on || ! $run->journal_entry_id) {
                throw new DomainException('This reversal request is no longer pending.');
            }
            if ($approve) {
                app(PeriodLockService::class)->assertOpen($company->id, $run->reversal_on);
                $original = JournalEntry::where('company_id', $company->id)->lockForUpdate()->findOrFail($run->journal_entry_id);
            }
            $run = $this->run($company, $run->id);
            abort_if(! $run->reversal_requested_by || $run->reversal_requested_by === $actor->id, 403);
            if ($run->status !== 'reversal_pending') {
                throw new DomainException('This reversal request is no longer pending.');
            }
            $history = [...($run->reversal_history ?? []), ['date' => $run->reversal_on, 'reason' => $run->reversal_reason,
                'requested_by' => $run->reversal_requested_by, 'reviewed_by' => $actor->id, 'reviewed_at' => now()->toIso8601String(),
                'decision' => $approve ? 'approved' : 'declined', 'note' => $note]];
            if ($approve) {
                app(PayrollSettlements::class)->assertAccrualReversible($run, $run->reversal_on);
                app(PayrollBankFiles::class)->assertAccrualReversible($run);
                LabourAllocations::assertSourceReversible($original, $run->reversal_on);
                $correction = $this->journals->post($company->id, $run->reversal_on, 'Payroll reversal · '.$original->entry_no,
                    $this->entries($run, $this->controls($company->id), reverse: true), self::REVERSAL, $run->id, $actor->id,
                    ['corrects_journal_id' => $original->id]);
                $run->update(['status' => 'reversed', 'reversal_journal_id' => $correction->id, 'reversed_by' => $actor->id,
                    'claimed_month' => null, 'reversal_history' => $history]);
            } else {
                $run->update(['status' => 'posted', 'reversal_requested_by' => null, 'reversal_on' => null, 'reversal_reason' => null, 'reversal_history' => $history]);
            }
            $this->event($run, $approve ? 'reversed' : 'reversal_declined', $actor->id);
        }, 3);
    }

    public function assertJournal(int $company, array $lines, ?string $kind, ?int $source): void
    {
        $controls = $this->controls($company);
        if (! $controls) {
            if (in_array($kind, PayrollSettlements::SOURCES, true)) {
                throw new DomainException('Configure the company payroll controls before posting a payroll settlement.');
            }

            return;
        }
        $protected = array_map(fn ($key) => (int) $controls->{$key.'_account_id'}, array_keys(PayrollSettlements::LIABILITIES));
        $amounts = array_map(fn ($line) => array_intersect_key($line, array_flip(['account_id', 'debit_minor', 'credit_minor'])), $lines);
        if (in_array($kind, PayrollSettlements::SOURCES, true)) {
            $settlement = PayrollSettlement::where('company_id', $company)->whereKey($source)
                ->where('status', 'pending')->where('kind', $kind === PayrollSettlements::RETURN ? 'return' : 'payment')->sharedLock()->first();
            if (! $settlement || $amounts !== app(PayrollSettlements::class)->journalLines($controls, $settlement)) {
                throw new DomainException('The journal must match the reviewed payroll settlement and dedicated bank.');
            }

            return;
        }
        if (! in_array($kind, [self::POSTING, self::REVERSAL], true) && ! array_intersect($protected, array_column($lines, 'account_id'))) {
            return;
        }
        $reverse = $kind === self::REVERSAL;
        $run = in_array($kind, [self::POSTING, self::REVERSAL], true)
            ? PayrollRun::where('company_id', $company)->where('payroll_control_id', $controls->id)->whereKey($source)
                ->where('status', $reverse ? 'reversal_pending' : 'pending')->sharedLock()->first() : null;
        if (! $run || $amounts !== $this->entries($run, $controls, $reverse)) {
            throw new DomainException('Post to the protected payroll liabilities through the reviewed payroll workflow.');
        }
    }

    private function previousPaye(int $company, CarbonImmutable $start, array $ids): array
    {
        $rows = DB::table('payroll_lines as line')->join('payroll_runs as run', 'run.id', '=', 'line.payroll_run_id')
            ->where('run.company_id', $company)->whereNotNull('run.payroll_control_id')->whereIn('run.status', self::BOOKED)
            ->whereIn('line.employee_id', $ids)->where('run.period_start', '>=', $start->startOfYear()->toDateString())
            ->where('run.period_start', '<', $start->toDateString())->get(['line.employee_id', 'line.breakdown']);
        $paid = [];
        foreach ($rows as $row) {
            $tax = json_decode($row->breakdown, true, 12, JSON_THROW_ON_ERROR)['amounts']['paye'];
            $paid[$row->employee_id] = SupportedMinor::sum([$paid[$row->employee_id] ?? 0, $tax]);
        }

        return $paid;
    }

    private function aggregate(array $lines): array
    {
        $amounts = ['wages' => SupportedMinor::sum(array_column($lines, 'gross_minor')),
            'salaries' => SupportedMinor::sum(array_column($lines, 'net_minor'))];
        foreach ([...PayrollCalculation::DEDUCTIONS, ...PayrollCalculation::CONTRIBUTIONS] as $key) {
            $amounts[$key] = SupportedMinor::sum(array_map(fn ($line) => $line['breakdown']['amounts'][$key], $lines));
        }
        $amounts['employer'] = SupportedMinor::sum(array_intersect_key($amounts, array_flip(PayrollCalculation::CONTRIBUTIONS)));
        $amounts['pension'] = SupportedMinor::sum([$amounts['pension_employee'], $amounts['pension_employer']]);

        return $amounts;
    }

    private function assertRecordedAmounts(PayrollRun $run): void
    {
        $amounts = $this->aggregate($run->lines()->get()->toArray());
        $snapshot = array_diff_key($run->summary, ['rates' => true]);
        ksort($amounts);
        ksort($snapshot);
        if ($amounts !== $snapshot
            || $run->gross_minor !== $amounts['wages'] || $run->net_minor !== $amounts['salaries']
            || $run->deductions_minor !== $run->gross_minor - $run->net_minor) {
            throw new DomainException('The reviewed employee amounts do not reconcile to the payroll summary.');
        }
    }

    private function entries(PayrollRun $run, object $controls, bool $reverse = false): array
    {
        $rows = [];
        foreach (array_keys(self::ACCOUNTS) as $key) {
            $value = $run->summary[$key];
            if ($value > 0) {
                $debit = in_array($key, ['wages', 'employer'], true) !== $reverse;
                $rows[] = ['account_id' => (int) $controls->{$key.'_account_id'}, 'debit_minor' => $debit ? $value : 0, 'credit_minor' => $debit ? 0 : $value];
            }
        }

        return $rows;
    }

    private function lockCompany(int $company): void
    {
        Company::whereKey($company)->lockForUpdate()->firstOrFail();
    }

    private function run(Company $company, int $id): PayrollRun
    {
        return PayrollRun::where('company_id', $company->id)->whereNotNull('payroll_control_id')->lockForUpdate()->findOrFail($id);
    }

    private function event(PayrollRun $run, string $event, int $actor): void
    {
        $this->audit->record('payroll.'.$event, $run, after: ['status' => $run->status, 'period_start' => $run->period_start],
            companyId: $run->company_id, userId: $actor);
    }
}
