<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\LabourAllocation;
use App\Models\PayrollRun;
use App\Models\Project;
use App\Models\User;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class LabourAllocations
{
    public const SOURCE = 'labour_allocation';

    public const REVERSAL = 'labour_allocation_reversal';

    private const PAYROLL_SUBTYPES = ['staff', 'payroll', 'salaries', 'wages', 'employee_benefits'];

    public function __construct(private JournalService $journals, private AuditService $audit) {}

    public function canPrepare(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'timesheets.allocate');
    }

    public function canPost(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'timesheets.post') && $actor->hasPermission($company->id, 'journals.post');
    }

    public function sources(Company $company, bool $withPayroll = true): Builder
    {
        return DB::table('journal_lines as line')->join('journal_entries as journal', 'journal.id', '=', 'line.journal_entry_id')
            ->join('accounts as account', 'account.id', '=', 'line.account_id')
            ->where('journal.company_id', $company->id)->where('account.company_id', $company->id)->where('account.active', true)
            ->whereIn('account.type', AnnualFinancialBudget::EXPENSES)->whereIn('account.subtype', self::PAYROLL_SUBTYPES)
            ->where('journal.status', 'posted')->where(function ($query) use ($withPayroll) {
                $query->whereNull('journal.source_type')->orWhere('journal.source_type', 'manual_journal');
                if ($withPayroll) {
                    $query->orWhere(fn ($native) => $native->where('journal.source_type', PayrollRegister::POSTING)
                        ->whereExists(fn ($run) => $run->selectRaw('1')->from('payroll_runs as run')->join('payroll_controls as control', 'control.id', '=', 'run.payroll_control_id')
                            ->whereColumn('run.journal_entry_id', 'journal.id')->whereColumn('control.wages_account_id', 'line.account_id')->where('run.status', 'posted')));
                }
            })
            ->where('line.debit_minor', '>', 0)->where('line.credit_minor', 0)->whereNull('line.branch_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as correction')->whereColumn('correction.reverses_entry_id', 'journal.id'));
    }

    public function workers(Company $company, string $start, string $end): Builder
    {
        return DB::table('timesheets as sheet')->join('timesheet_lines as time', 'time.timesheet_id', '=', 'sheet.id')
            ->where('sheet.company_id', $company->id)->where('sheet.status', 'approved')->whereBetween('sheet.worked_on', [$start, $end]);
    }

    public function prepare(Company $company, User $actor, array $data): LabourAllocation
    {
        abort_unless($this->canPrepare($company, $actor), 403);

        return DB::transaction(function () use ($company, $actor, $data) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $source = $this->source($company, $data['source_line_id'], $data['ends_on'], $data['posting_on']);
            if (LabourAllocation::where('claimed_line_id', $source->id)->lockForUpdate()->first(['id'])) {
                throw new DomainException('This payroll debit is already linked to another allocation.');
            }
            $this->expenseAccount($company, $data['expense_account_id']);
            $workerCosts = [];
            foreach ($data['workers'] as $worker) {
                $workerCosts[(int) $worker['user_id']] = Money::fromDecimal($worker['cost']);
            }
            $this->assertNativeCosts($company, $actor, $source, $data['starts_on'], $data['ends_on'], $workerCosts);
            $plan = $this->plan($company, $data['starts_on'], $data['ends_on'], $data['posting_on'], $workerCosts, (int) $source->debit_minor);
            $batch = LabourAllocation::create(['company_id' => $company->id, 'source_line_id' => $source->id, 'claimed_line_id' => $source->id,
                'expense_account_id' => $data['expense_account_id'], 'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'],
                'posting_on' => $data['posting_on'], 'reference' => trim($data['reference']), 'prepared_by' => $actor->id, 'status' => 'pending',
                'source_minor' => $source->debit_minor, 'worker_plan' => $plan, 'allocated_minor' => SupportedMinor::sum(array_column($plan['projects'], 'amount_minor'))]);
            $this->event($company, $actor, $batch, 'prepared');

            return $batch;
        }, 3);
    }

    public function review(Company $company, User $actor, LabourAllocation $batch, bool $approve, ?string $note): void
    {
        abort_unless($this->canPost($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $batch, $approve, $note) {
            $batch = $this->lock($company, $batch, lockSource: true);
            $this->authorizeNativeAllocation($company, $actor, $batch->source_line_id);
            abort_if($batch->prepared_by === $actor->id, 403, 'A different Finance user must review this allocation.');
            if ($batch->status !== 'pending') {
                throw new DomainException('This allocation already has a review decision.');
            }
            if (! $approve) {
                $batch->update(['status' => 'declined', 'claimed_line_id' => null, 'reviewed_by' => $actor->id, 'review_note' => $note]);
                $this->event($company, $actor, $batch, 'declined');

                return;
            }
            $source = $this->source($company, $batch->source_line_id, $batch->ends_on->toDateString(), $batch->posting_on->toDateString());
            $costs = array_column($batch->worker_plan['workers'], 'cost_minor', 'user_id');
            $this->assertNativeCosts($company, $actor, $source, $batch->starts_on->toDateString(), $batch->ends_on->toDateString(), $costs);
            $account = $this->expenseAccount($company, $batch->expense_account_id);
            $plan = $this->plan($company, $batch->starts_on->toDateString(), $batch->ends_on->toDateString(), $batch->posting_on->toDateString(),
                $costs, (int) $source->debit_minor);
            if ($plan != $batch->worker_plan || (int) $source->debit_minor !== (int) $batch->source_minor) {
                throw new DomainException('The payroll source or reviewed time changed. Decline this allocation and prepare it again.');
            }
            $sourceDimensions = FinancialDimensions::recorded($source);
            $lines = array_map(fn ($part) => ['account_id' => $account->id, 'debit_minor' => $part['amount_minor'],
                'cost_code_id' => $part['cost_code_id']] + $sourceDimensions, $plan['projects']);
            $lines[] = ['account_id' => $source->account_id, 'credit_minor' => $batch->allocated_minor] + $sourceDimensions;
            $journal = $this->journals->post($company->id, $batch->posting_on->toDateString(), 'Project labour allocation', $lines, self::SOURCE, $batch->id, $actor->id);
            $this->linkProjectLines($batch, $journal, array_column($plan['projects'], 'project_id'));
            DB::table('timesheet_lines')->whereIn('id', array_column($plan['time'], 'id'))->update(['labour_allocation_id' => $batch->id]);
            $batch->update(['status' => 'posted', 'journal_entry_id' => $journal->id, 'reviewed_by' => $actor->id, 'review_note' => $note]);
            $this->event($company, $actor, $batch, 'posted');
        }, 3);
    }

    public function requestReversal(Company $company, User $actor, LabourAllocation $batch, string $date, string $reason): void
    {
        abort_unless($this->canPrepare($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $batch, $date, $reason) {
            $batch = $this->lock($company, $batch);
            $this->authorizeNativeAllocation($company, $actor, $batch->source_line_id);
            if ($batch->status !== 'posted' || $batch->reversal_requested_by || $date < $batch->posting_on->toDateString() || $date > $company->localNow()->toDateString()) {
                throw new DomainException('Choose a date from the allocation date through today. One pending reversal is allowed.');
            }
            $batch->update(['reversal_requested_by' => $actor->id, 'reversal_on' => $date, 'reversal_reason' => $reason]);
            $this->event($company, $actor, $batch, 'reversal_requested');
        }, 3);
    }

    public function reviewReversal(Company $company, User $actor, LabourAllocation $batch, bool $approve, ?string $note): void
    {
        abort_unless($this->canPost($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $batch, $approve, $note) {
            $batch = $this->lock($company, $batch);
            $this->authorizeNativeAllocation($company, $actor, $batch->source_line_id);
            if ($batch->status !== 'posted' || ! $batch->reversal_requested_by) {
                throw new DomainException('There is no pending reversal for this allocation.');
            }
            abort_if($batch->reversal_requested_by === $actor->id, 403, 'A different Finance user must review the reversal.');
            if (! $approve) {
                $this->event($company, $actor, $batch, 'reversal_declined', $note);
                $batch->update(['reversal_requested_by' => null, 'reversal_on' => null, 'reversal_reason' => null]);

                return;
            }
            $original = JournalEntry::where('company_id', $company->id)->findOrFail($batch->journal_entry_id);
            $lines = $original->lines()->orderBy('id')->get()->map(fn ($line) => ['account_id' => $line->account_id, 'debit_minor' => $line->credit_minor,
                'credit_minor' => $line->debit_minor] + FinancialDimensions::recorded($line))->all();
            $projectIds = DB::table('labour_project_costs')->where('labour_allocation_id', $batch->id)->orderBy('journal_line_id')->pluck('project_id')->all();
            $journal = $this->journals->post($company->id, $batch->reversal_on->toDateString(), 'Reversal of project labour allocation', $lines,
                self::REVERSAL, $batch->id, $actor->id, ['corrects_journal_id' => $original->id]);
            $this->linkProjectLines($batch, $journal, $projectIds);
            DB::table('timesheet_lines')->where('labour_allocation_id', $batch->id)->update([
                'labour_allocation_id' => null, 'reallocate_from' => $batch->reversal_on->toDateString(),
            ]);
            $batch->update(['status' => 'reversed', 'claimed_line_id' => null, 'reversed_by' => $actor->id, 'reversal_journal_id' => $journal->id]);
            $this->event($company, $actor, $batch, 'reversed', $note);
        }, 3);
    }

    public static function projectLines(Project $project, string $date, bool $lock = false): Builder
    {
        return self::projectCostLinks($project->company_id)->where('cost.project_id', $project->id)
            ->where('entry.entry_date', '<=', $date)->select('cost.journal_line_id')->when($lock, fn ($q) => $q->sharedLock());
    }

    public static function projectCostLinks(int $company): Builder
    {
        return DB::table('labour_project_costs as cost')->join('labour_allocations as allocation', 'allocation.id', '=', 'cost.labour_allocation_id')
            ->join('journal_lines as item', 'item.id', '=', 'cost.journal_line_id')->join('journal_entries as entry', 'entry.id', '=', 'item.journal_entry_id')
            ->where('allocation.company_id', $company)->where('entry.company_id', $company)->where('entry.status', 'posted');
    }

    public static function assertSourceReversible(JournalEntry $entry, string $date): void
    {
        if (DB::table('labour_allocations as batch')->join('journal_lines as source', 'source.id', '=', 'batch.source_line_id')
            ->where('batch.company_id', $entry->company_id)->where('source.journal_entry_id', $entry->id)
            ->where(fn ($q) => $q->where('batch.status', 'posted')->orWhere(fn ($q) => $q->where('batch.status', 'reversed')->where('batch.reversal_on', '>', $date)))
            ->lockForUpdate()->first(['batch.id'])) {
            throw new DomainException('Reverse the linked labour allocation before reversing its payroll journal. Date the source reversal on or after the allocation reversal.');
        }
    }

    private function source(Company $company, int $line, string $end, string $date): JournalLine
    {
        $journalId = JournalLine::findOrFail($line)->journal_entry_id;
        $journal = JournalEntry::where('company_id', $company->id)->lockForUpdate()->findOrFail($journalId);
        $entered = $journal->entry_date->toDateString();
        if (($journal->source_type !== PayrollRegister::POSTING && $entered < $end)
            || $date < $end || $date < $entered || $date > $company->localNow()->toDateString()
            || ! $this->sources($company)->where('line.id', $line)->sharedLock()->first(['line.id'])) {
            throw new DomainException('Select an unreversed posted payroll debit dated from the end of the work period through the allocation date.');
        }
        if (LabourAllocation::where('company_id', $company->id)->where('source_line_id', $line)
            ->where('status', 'reversed')->where('reversal_on', '>', $date)->lockForUpdate()->first(['id'])) {
            throw new DomainException('A replacement allocation cannot precede the reversal of this payroll debit’s earlier allocation.');
        }

        return JournalLine::findOrFail($line);
    }

    private function expenseAccount(Company $company, int $id): Account
    {
        return Account::where('company_id', $company->id)->where('active', true)->whereIn('type', AnnualFinancialBudget::EXPENSES)->sharedLock()->findOrFail($id);
    }

    public static function nativeSourceLines(int $company): Builder
    {
        return DB::table('journal_lines as source_line')->join('journal_entries as source_journal', 'source_journal.id', '=', 'source_line.journal_entry_id')
            ->where('source_journal.company_id', $company)->where('source_journal.source_type', PayrollRegister::POSTING)->select('source_line.id');
    }

    private function authorizeNativeAllocation(Company $company, User $actor, int $line): void
    {
        if (! $actor->hasPermission($company->id, 'payroll.view')) {
            abort_if(self::nativeSourceLines($company->id)->where('source_line.id', $line)->exists(), 403);
        }
    }

    private function assertNativeCosts(Company $company, User $actor, JournalLine $source, string $start, string $end, array $costs): void
    {
        $journal = JournalEntry::where('company_id', $company->id)->findOrFail($source->journal_entry_id);
        if ($journal->source_type !== PayrollRegister::POSTING) {
            return;
        }
        abort_unless($actor->hasPermission($company->id, 'payroll.view'), 403);
        $run = PayrollRun::where('company_id', $company->id)->where('journal_entry_id', $journal->id)->where('status', 'posted')->firstOrFail();
        if ($run->period_start !== $start || $run->period_end !== $end) {
            throw new DomainException('Use the complete work month recorded on the posted payroll.');
        }
        $gross = $run->lines()->whereIn('employee_user_id', array_keys($costs))->pluck('gross_minor', 'employee_user_id');
        foreach ($costs as $user => $cost) {
            if ((int) ($gross[$user] ?? 0) !== (int) $cost) {
                throw new DomainException('Use the employee’s exact gross amount from the selected posted payroll.');
            }
        }
    }

    private function plan(Company $company, string $start, string $end, string $posting, array $workers, int $sourceMinor): array
    {
        if (min($workers) <= 0 || SupportedMinor::sum($workers) > $sourceMinor) {
            throw new DomainException('The entered payroll amounts must be positive and fit the posted debit.');
        }
        if (DB::table('timesheets')->where('company_id', $company->id)->whereBetween('worked_on', [$start, $end])->whereIn('user_id', array_keys($workers))
            ->where('status', 'pending')->lockForUpdate()->first(['id'])) {
            throw new DomainException('Review pending timesheets for the selected staff before allocating payroll.');
        }
        $rows = $this->workers($company, $start, $end)->whereIn('sheet.user_id', array_keys($workers))->orderBy('time.id')->lockForUpdate()
            ->get(['time.id', 'sheet.user_id', 'time.project_id', 'time.cost_code_id', 'time.minutes', 'time.labour_allocation_id', 'time.reallocate_from'])->groupBy('user_id');
        $time = $projects = $costs = [];
        ksort($workers);
        foreach ($workers as $user => $cost) {
            $entries = $rows->get($user);
            if (! $entries || $entries->contains(fn ($line) => $line->labour_allocation_id !== null)) {
                throw new DomainException('Each selected staff member needs reviewed, unallocated timesheets for the selected period.');
            }
            if ($entries->contains(fn ($line) => $line->reallocate_from !== null && $line->reallocate_from > $posting)) {
                throw new DomainException('Reallocate this time on or after the date of its prior reversal.');
            }
            $minutes = (int) $entries->sum('minutes');
            $cumulative = $rounded = 0;
            $costs[] = ['user_id' => $user, 'cost_minor' => $cost];
            foreach ($entries as $entry) {
                $cumulative += $entry->minutes;
                $next = Money::proportion($cost, $cumulative, $minutes);
                $portion = $next - $rounded;
                $rounded = $next;
                $time[] = ['id' => $entry->id, 'amount_minor' => $portion];
                if ($entry->project_id && $portion > 0) {
                    $key = $entry->project_id.':'.$entry->cost_code_id;
                    $projects[$key] ??= ['project_id' => $entry->project_id, 'cost_code_id' => $entry->cost_code_id, 'amount_minor' => 0];
                    $projects[$key]['amount_minor'] = SupportedMinor::sum([$projects[$key]['amount_minor'], $portion]);
                }
            }
        }
        if ($projects === []) {
            throw new DomainException('Choose payroll with reviewed chargeable project time.');
        }

        return ['workers' => $costs, 'time' => $time, 'projects' => array_values($projects)];
    }

    private function lock(Company $company, LabourAllocation $batch, bool $lockSource = false): LabourAllocation
    {
        Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
        if ($lockSource) {
            $journalId = JournalLine::findOrFail($batch->source_line_id)->journal_entry_id;
            JournalEntry::where('company_id', $company->id)->lockForUpdate()->findOrFail($journalId);
        }

        return LabourAllocation::where('company_id', $company->id)->lockForUpdate()->findOrFail($batch->id);
    }

    private function linkProjectLines(LabourAllocation $batch, JournalEntry $journal, array $projectIds): void
    {
        $rows = $journal->lines()->orderBy('id')->limit(count($projectIds))->pluck('id')->all();
        DB::table('labour_project_costs')->insert(array_map(fn ($project, $line) => ['labour_allocation_id' => $batch->id,
            'project_id' => $project, 'journal_line_id' => $line, 'created_at' => now(), 'updated_at' => now()], $projectIds, $rows));
    }

    private function event(Company $company, User $actor, LabourAllocation $batch, string $action, ?string $note = null): void
    {
        $this->audit->record('labour_allocation.'.$action, $batch, after: ['status' => $batch->status, 'allocated_minor' => $batch->allocated_minor],
            meta: ['reversal_on' => $batch->reversal_on?->toDateString(), 'reversal_reason' => $batch->reversal_reason, 'review_note' => $note],
            companyId: $company->id, userId: $actor->id);
    }
}
