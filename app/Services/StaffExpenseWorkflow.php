<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\StaffExpense;
use App\Models\StaffExpensePolicy;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class StaffExpenseWorkflow
{
    public const KINDS = ['claim' => 'Expense claim', 'advance' => 'Advance request', 'retirement' => 'Advance retirement', 'return' => 'Return unused cash'];

    public const LABELS = self::KINDS + ['correction' => 'Staff expense correction'];

    public const RECEIPT_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    public function __construct(private SequenceService $sequence, private JournalService $journals,
        private FinancialDimensions $dimensions, private AuditService $audit) {}

    public function configure(Company $company, User $actor, string $code, string $reference): void
    {
        abort_unless(app(FinanceReviewSettings::class)->canManage($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $code, $reference) {
            AnnualFinancialBudget::lockCompany($company->id);
            $policy = StaffExpensePolicy::where('company_id', $company->id)->lockForUpdate()->first();
            if ($policy && $policy->advanceAccount->code !== $code) {
                throw new DomainException('This company already has a dedicated staff advance account.');
            }
            $account = $policy?->advanceAccount;
            if (! $account) {
                if (Account::where('company_id', $company->id)->where('code', $code)->exists()) {
                    throw new DomainException('Choose an unused account code for the dedicated staff advance ledger.');
                }
                $account = Account::create(['company_id' => $company->id, 'code' => $code, 'name' => 'Staff advances',
                    'type' => 'asset', 'subtype' => 'staff_advance', 'normal_balance' => 'debit', 'active' => true, 'system' => true]);
            }
            $before = $policy?->only(['advance_account_id', 'reference']) ?? [];
            $policy = StaffExpensePolicy::updateOrCreate(['company_id' => $company->id],
                ['advance_account_id' => $account->id, 'reference' => $reference, 'approved_by' => $actor->id]);
            $this->audit->record('staff_expense.account_configured', $policy, $before, $policy->only(['advance_account_id', 'reference']),
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function prepare(Company $company, User $actor, array $data): StaffExpense
    {
        abort_unless($actor->hasPermission($company->id, 'staff_expenses.submit'), 403);

        return DB::transaction(function () use ($company, $actor, $data) {
            $kind = $data['kind'];
            if (! isset(self::KINDS[$kind])) {
                throw new DomainException('Choose a supported staff expense request.');
            }
            $date = $data['occurred_on'];
            if ($date > $company->localNow()->toDateString()) {
                throw new DomainException('Choose a date through today.');
            }
            $advance = null;
            if (in_array($kind, ['retirement', 'return'], true)) {
                $advance = StaffExpense::where('company_id', $company->id)->where('kind', 'advance')->where('created_by', $actor->id)
                    ->where('status', 'posted')->lockForUpdate()->findOrFail($data['advance_id'] ?? 0);
                $this->assertAdvance($advance, $date);
                if ($this->outstanding($advance, lock: true) <= 0) {
                    throw new DomainException('This advance has already been fully cleared.');
                }
            }
            $projectId = $data['project_id'] ?? $advance?->project_id;
            if ($advance?->project_id && (int) $projectId !== (int) $advance->project_id) {
                throw new DomainException('Use the project recorded on the original advance.');
            }
            if ($projectId !== null) {
                Project::where('company_id', $company->id)->where('status', 'active')->findOrFail($projectId);
            }
            $detail = [];
            if (in_array($kind, ['claim', 'retirement'], true)) {
                $accounts = Account::where('company_id', $company->id)->where('active', true)
                    ->whereIn('type', AnnualFinancialBudget::EXPENSES)->whereKey(array_column($data['lines'] ?? [], 'account_id'))
                    ->get()->keyBy('id');
                foreach ($data['lines'] ?? [] as $line) {
                    if (! $accounts->has($line['account_id'])) {
                        throw new DomainException('Choose an active expense account from the company for every receipt line.');
                    }
                    $detail[] = ['account_id' => $line['account_id'], 'description' => $line['description'],
                        'amount_minor' => $this->positive($line['amount'])];
                }
                $amount = SupportedMinor::sum(array_column($detail, 'amount_minor'));
                if ($amount === 0) {
                    throw new DomainException('Enter at least one receipt expense.');
                }
            } else {
                $amount = $this->positive($data['amount'] ?? '');
                if ($kind === 'advance' && ! StaffExpensePolicy::where('company_id', $company->id)->exists()) {
                    throw new DomainException('Ask Finance to appoint the staff advance ledger before requesting cash.');
                }
            }
            $fields = $this->dimensions->attributes($company->id, $data);
            $expense = StaffExpense::create($fields + ['company_id' => $company->id, 'advance_id' => $advance?->id, 'project_id' => $projectId,
                'created_by' => $actor->id, 'number' => $this->sequence->next($company->id, 'staff_expense', 'STAFF-'), 'kind' => $kind,
                'status' => 'draft', 'currency' => $company->base_currency, 'occurred_on' => $date, 'amount_minor' => $amount, 'purpose' => $data['purpose']]);
            $expense->lines()->createMany($detail);
            $this->event('prepared', $expense, $actor);

            return $expense;
        }, 3);
    }

    public function submit(Company $company, User $actor, StaffExpense $expense): void
    {
        DB::transaction(function () use ($company, $actor, $expense) {
            $expense = $this->locked($company, $expense);
            abort_unless($expense->canAttachEvidence($actor), 403);
            $this->assertEvidence($expense);
            $expense->update(['status' => 'submitted', 'submitted_at' => now()]);
            $this->event('submitted', $expense, $actor);
        }, 3);
    }

    public function prepareCorrection(Company $company, User $actor, StaffExpense $source, string $date, string $reason): StaffExpense
    {
        abort_unless($actor->hasPermission($company->id, 'staff_expenses.submit'), 403);

        return DB::transaction(function () use ($company, $actor, $source, $date, $reason) {
            $source = $this->locked($company, $source);
            abort_unless($source->canView($actor), 403);
            $this->assertCorrectable($source, $date);
            if ($date > $company->localNow()->toDateString()) {
                throw new DomainException('Choose a correction date through today.');
            }
            $correction = StaffExpense::create(FinancialDimensions::recorded($source) + ['company_id' => $company->id,
                'advance_id' => $source->advance_id, 'correction_of_id' => $source->id, 'project_id' => $source->project_id,
                'created_by' => $actor->id, 'number' => $this->sequence->next($company->id, 'staff_expense', 'STAFF-'),
                'kind' => 'correction', 'status' => 'draft', 'currency' => $source->currency, 'occurred_on' => $date,
                'amount_minor' => $source->amount_minor, 'purpose' => $reason]);
            $this->event('correction_prepared', $correction, $actor);

            return $correction;
        }, 3);
    }

    public function withdraw(Company $company, User $actor, StaffExpense $expense): void
    {
        DB::transaction(function () use ($company, $actor, $expense) {
            $expense = $this->locked($company, $expense);
            abort_unless($expense->created_by === $actor->id && $actor->hasPermission($company->id, 'staff_expenses.submit'), 403);
            if (! in_array($expense->status, ['draft', 'submitted', 'approved'], true)) {
                throw new DomainException('Only an unposted request can be withdrawn.');
            }
            $expense->update(['status' => 'withdrawn']);
            $this->event('withdrawn', $expense, $actor);
        }, 3);
    }

    public function review(Company $company, User $actor, StaffExpense $expense, bool $approve, ?string $note): void
    {
        abort_unless($actor->hasPermission($company->id, 'staff_expenses.review'), 403);
        DB::transaction(function () use ($company, $actor, $expense, $approve, $note) {
            $expense = $this->locked($company, $expense);
            abort_if(! $expense->created_by || $expense->created_by === $actor->id, 403, 'A different user must review this request.');
            $this->assertCorrectionIndependence($expense, $actor);
            if ($expense->status !== 'submitted') {
                throw new DomainException('Only a submitted request can be reviewed.');
            }
            if (! $approve && mb_strlen(trim($note ?? '')) < 8) {
                throw new DomainException('Explain the reason for declining this request.');
            }
            $terms = [];
            if ($approve) {
                $this->assertEvidence($expense);
                $terms = $this->settlement($expense);
            }
            $status = $approve ? 'approved' : 'declined';
            $expense->update(['status' => $status, 'reviewed_at' => now(), 'reviewed_by' => $actor->id, 'review_note' => $note] + $terms);
            $this->event($status, $expense, $actor);
        }, 3);
    }

    public function post(Company $company, User $actor, StaffExpense $expense, array $data): void
    {
        abort_unless($actor->hasPermission($company->id, 'staff_expenses.post') && $actor->hasPermission($company->id, 'journals.post'), 403);
        DB::transaction(function () use ($company, $actor, $expense, $data) {
            AnnualFinancialBudget::lockCompany($company->id);
            $expense = $this->locked($company, $expense);
            abort_if(! $expense->created_by || $expense->created_by === $actor->id, 403, 'A Finance colleague must post this request.');
            $this->assertCorrectionIndependence($expense, $actor);
            if ($expense->status !== 'approved' || ! $expense->reviewed_at) {
                throw new DomainException('Only an independently approved request can be posted.');
            }
            $date = $data['posting_date'];
            if ($date < $expense->occurred_on->toDateString() || $date > $company->localNow()->toDateString()) {
                throw new DomainException('Choose a posting date from the request date through today.');
            }
            $this->assertEvidence($expense);
            $terms = $this->settlement($expense);
            if ($terms !== $expense->only(array_keys($terms))) {
                throw new DomainException('The advance balance changed the approved cash split. Withdraw this request and submit an updated settlement.');
            }
            if ($expense->kind === 'correction') {
                $this->postCorrection($company, $actor, $expense, $date, $data);

                return;
            }
            $lines = [];
            $dimensions = FinancialDimensions::recorded($expense);
            foreach ($expense->lines as $line) {
                $lines[] = ['account_id' => $line->account_id, 'debit_minor' => $line->amount_minor, 'memo' => $line->description] + $dimensions;
            }
            if ($lines) {
                $costOfSales = Account::where('company_id', $company->id)->where('type', 'cost_of_sales')->whereKey(array_column($lines, 'account_id'))->exists();
                $this->dimensions->assertRequired($company->id, $expense->project_id, $expense->cost_code_id, $costOfSales);
                app(AnnualBudgetControl::class)->authorizePosting($company, $expense, $date, $lines, $actor->id,
                    (bool) ($data['budget_acknowledged'] ?? false), $data['budget_reason'] ?? null);
            }
            if ($expense->kind === 'advance') {
                $lines[] = ['account_id' => $expense->advance_account_id, 'debit_minor' => $expense->amount_minor];
            } elseif ($expense->applied_minor > 0) {
                $lines[] = ['account_id' => $expense->advance_account_id, 'credit_minor' => $expense->applied_minor];
            }
            $cash = null;
            $reference = null;
            $movement = [];
            if ($expense->cash_change_minor !== 0) {
                $reference = trim($data['cash_reference'] ?? '');
                if (mb_strlen($reference) < 4 || empty($data['cash_account_id'])) {
                    throw new DomainException('Select the cash or bank account and record the completed payment or return reference.');
                }
                $cash = Account::where('company_id', $company->id)->where('active', true)->where('type', 'asset')
                    ->whereIn('subtype', ['cash', 'bank'])->findOrFail($data['cash_account_id']);
                $change = $expense->cash_change_minor;
                $lines[] = ['account_id' => $cash->id, 'debit_minor' => max(0, $change), 'credit_minor' => max(0, -$change)];
                $movement = [$cash->id => ['currency' => $company->base_currency, 'amount_minor' => $change]];
            }
            $journal = $this->journals->post($company->id, $date, self::KINDS[$expense->kind].' '.$expense->number, $lines,
                'staff_expense', $expense->id, $actor->id, bankMovements: $movement);
            $expense->update(['status' => 'posted', 'posted_on' => $date, 'posted_at' => now(), 'posted_by' => $actor->id,
                'journal_entry_id' => $journal->id, 'cash_account_id' => $cash?->id, 'cash_reference' => $reference]);
            $this->event('posted', $expense, $actor);
        }, 3);
    }

    public function outstanding(StaffExpense $advance, bool $lock = false): int
    {
        if ($this->hasPostedCorrection($advance, $lock)) {
            return 0;
        }
        $applied = StaffExpense::where('company_id', $advance->company_id)->where('advance_id', $advance->id)->where('status', 'posted')
            ->when($lock, fn ($query) => $query->sharedLock())->selectRaw('COALESCE(SUM(applied_minor), 0) AS amount')->value('amount');

        return SupportedMinor::difference($advance->amount_minor, $applied);
    }

    private function settlement(StaffExpense $expense): array
    {
        if ($expense->kind === 'correction') {
            $source = $this->correctionSource($expense);
            $this->assertCorrectable($source, $expense->occurred_on->toDateString());

            return ['advance_account_id' => $source->advance_account_id, 'applied_minor' => -$source->applied_minor,
                'cash_change_minor' => -$source->cash_change_minor];
        }
        $account = null;
        $applied = 0;
        $cash = -$expense->amount_minor;
        if ($expense->kind === 'advance') {
            $account = StaffExpensePolicy::where('company_id', $expense->company_id)->sharedLock()->value('advance_account_id');
            if (! $account) {
                throw new DomainException('Configure a dedicated staff advance ledger first.');
            }
        }
        if ($expense->advance_id) {
            $advance = StaffExpense::where('company_id', $expense->company_id)->where('created_by', $expense->created_by)
                ->where('kind', 'advance')->where('status', 'posted')->lockForUpdate()->findOrFail($expense->advance_id);
            $this->assertAdvance($advance, $expense->occurred_on->toDateString());
            $available = $this->outstanding($advance, lock: true);
            if ($available <= 0 || ($expense->kind === 'return' && $expense->amount_minor > $available)) {
                throw new DomainException('The linked advance has insufficient outstanding funds for this settlement.');
            }
            $account = $advance->advance_account_id;
            $applied = min($available, $expense->amount_minor);
            $cash = $expense->kind === 'return' ? $applied : $applied - $expense->amount_minor;
        }

        return ['advance_account_id' => $account === null ? null : (int) $account, 'applied_minor' => $applied, 'cash_change_minor' => $cash];
    }

    private function assertAdvance(StaffExpense $advance, string $date): void
    {
        if (! $advance->posted_on || ! $advance->advance_account_id || $date < $advance->posted_on->toDateString()) {
            throw new DomainException('The settlement must follow the recorded advance issue.');
        }
    }

    private function postCorrection(Company $company, User $actor, StaffExpense $expense, string $date, array $data): void
    {
        $source = $this->correctionSource($expense);
        $original = JournalEntry::where('company_id', $company->id)->where('source_type', 'staff_expense')
            ->where('source_id', $source->id)->where('status', 'posted')->findOrFail($source->journal_entry_id);
        $lines = $original->lines()->get()->map(fn ($line) => FinancialDimensions::recorded($line)
            + ['account_id' => $line->account_id, 'debit_minor' => $line->credit_minor, 'credit_minor' => $line->debit_minor,
                'memo' => 'Reverse '.$source->number])->all();
        $reference = $expense->cash_change_minor !== 0 ? trim($data['cash_reference'] ?? '') : null;
        if ($expense->cash_change_minor !== 0 && mb_strlen($reference) < 4) {
            throw new DomainException('Record the bank or cash evidence reference for this correcting entry.');
        }
        $movement = $expense->cash_change_minor !== 0 ? [
            $source->cash_account_id => ['currency' => $expense->currency, 'amount_minor' => $expense->cash_change_minor],
        ] : [];
        $journal = $this->journals->post($company->id, $date, 'Correct '.$source->number, $lines, 'staff_expense', $expense->id, $actor->id,
            ['corrects_journal_id' => $original->id, 'reason' => $expense->purpose], bankMovements: $movement);
        $expense->update(['status' => 'posted', 'posted_on' => $date, 'posted_at' => now(), 'posted_by' => $actor->id,
            'journal_entry_id' => $journal->id, 'cash_account_id' => $source->cash_account_id, 'cash_reference' => $reference]);
        $this->event('corrected', $expense, $actor);
    }

    private function assertCorrectable(StaffExpense $source, string $date): void
    {
        if ($source->status !== 'posted' || $source->kind === 'correction' || ! $source->posted_on || $date < $source->posted_on->toDateString()
            || $this->hasPostedCorrection($source, lock: true)) {
            throw new DomainException('Choose an uncorrected posted staff expense and a date on or after its posting date.');
        }
        if ($source->kind === 'advance' && $this->outstanding($source, lock: true) !== $source->amount_minor) {
            throw new DomainException('Correct the linked retirement and return entries before correcting the original advance.');
        }
    }

    private function hasPostedCorrection(StaffExpense $source, bool $lock = false): bool
    {
        return $source->corrections()->where('company_id', $source->company_id)->where('status', 'posted')
            ->when($lock, fn ($query) => $query->sharedLock())->first(['id']) !== null;
    }

    private function correctionSource(StaffExpense $record): StaffExpense
    {
        return StaffExpense::where('company_id', $record->company_id)->lockForUpdate()->findOrFail($record->correction_of_id);
    }

    private function assertCorrectionIndependence(StaffExpense $record, User $actor): void
    {
        if ($record->kind === 'correction') {
            abort_if($this->correctionSource($record)->created_by === $actor->id, 403, 'A Finance colleague must handle the original claim and its correction.');
        }
    }

    private function assertEvidence(StaffExpense $expense): void
    {
        if ($expense->kind !== 'advance' && ! $expense->attachments()->where('company_id', $expense->company_id)
            ->whereIn('mime_type', self::RECEIPT_TYPES)->get(['disk', 'path'])->contains(fn ($file) => $file->disk === 'local'
                && str_starts_with($file->path, "companies/{$expense->company_id}/attachments/")
                && ! str_contains($file->path, '..') && Storage::disk('local')->exists($file->path))) {
            throw new DomainException('Attach a receipt or returned-cash record before proceeding.');
        }
    }

    private function locked(Company $company, StaffExpense $expense): StaffExpense
    {
        return StaffExpense::where('company_id', $company->id)->lockForUpdate()->findOrFail($expense->id);
    }

    private function positive(string $value): int
    {
        $amount = Money::fromDecimal($value, 2);
        if ($amount <= 0) {
            throw new DomainException('Enter a positive amount.');
        }

        return $amount;
    }

    private function event(string $action, StaffExpense $expense, User $actor): void
    {
        $this->audit->record('staff_expense.'.$action, $expense, after: $expense->only(['kind', 'status', 'amount_minor', 'applied_minor', 'cash_change_minor',
            'journal_entry_id', 'review_note', 'cash_reference']), companyId: $expense->company_id, userId: $actor->id);
    }
}
