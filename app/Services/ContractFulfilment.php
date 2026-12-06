<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\Company;
use App\Models\ContractFulfilmentReview;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Project;
use App\Models\ServiceContract;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ContractFulfilment
{
    public const SOURCE = 'contract_fulfilment';

    public const ACCOUNT = 'contract_fulfilment';

    public const KINDS = ['capitalise' => 'Capitalise eligible cost', 'amortise' => 'Record service transfer',
        'recoverability' => 'Review recoverability', 'write_off' => 'Close a cost asset'];

    private const PLAN = ['transferred_bps', 'before_minor', 'carrying_minor', 'unimpaired_minor'];

    public function __construct(private ContractAccounting $contracts, private PeriodLockService $periods, private AuditService $audit) {}

    public function configure(Company $company, User $actor, string $code, string $reference): void
    {
        abort_unless(app(FinanceReviewSettings::class)->canManage($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $code, $reference) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $policy = DB::table('contract_accounting_policies')->where('company_id', $company->id)->lockForUpdate()->first();
            if (! $policy || $policy->fulfilment_account_id || Account::where('company_id', $company->id)->where('code', $code)->exists()) {
                throw new DomainException('Configure contract accounting first, then choose a new code for the dedicated fulfilment cost account.');
            }
            $account = Account::create(['company_id' => $company->id, 'code' => $code, 'name' => 'Contract fulfilment costs',
                'type' => 'asset', 'subtype' => self::ACCOUNT, 'active' => true, 'system' => true, 'normal_balance' => 'debit']);
            DB::table('contract_accounting_policies')->where('id', $policy->id)->update(['fulfilment_account_id' => $account->id]);
            $this->audit->record('contract.fulfilment_account_configured', $account, after: ['reference' => $reference], companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function prepare(Company $company, User $actor, ServiceContract $contract, array $input): void
    {
        abort_unless($this->contracts->canPrepare($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $contract, $input) {
            $date = $input['posting_on'];
            $this->periods->assertOpen($company->id, $date);
            $contract = $this->activeContract($company, $contract, $date);
            $kind = $input['kind'];
            $capital = $kind === 'capitalise' ? null : $this->reviews($contract)->where('status', 'posted')->where('kind', 'capitalise')
                ->lockForUpdate()->findOrFail($input['capitalisation_id']);
            $obligation = $contract->obligations()->lockForUpdate()->findOrFail($capital?->contract_obligation_id ?? $input['obligation_id']);
            $source = $capital?->source_line_id ?? (int) $input['source_line_id'];
            $amount = in_array($kind, ['capitalise', 'recoverability'], true) ? Money::fromDecimal($input['amount']) : null;
            $target = $kind === 'amortise' ? Money::fromDecimal($input['transfer_percent']) : null;
            if ($kind === 'capitalise' && ($obligation->closed_on || $obligation->earned_bps >= 10000)) {
                throw new DomainException('Choose a contract obligation with services still to be transferred.');
            }
            $plan = $this->plan($company, $contract, $kind, $source, $capital, $date, $amount, $target);
            $review = ContractFulfilmentReview::create(['company_id' => $company->id, 'service_contract_id' => $contract->id,
                'contract_obligation_id' => $obligation->id, 'capitalisation_id' => $capital?->id, 'source_line_id' => $source,
                'status' => 'pending', 'kind' => $kind, 'posting_on' => $date, 'input_minor' => $amount, 'reference' => $input['reference'],
                'basis' => $input['basis'], 'prepared_by' => $actor->id] + $plan);
            $this->record($company, $actor, $review);
        }, 3);
    }

    public function review(Company $company, User $actor, ServiceContract $contract, int $id, bool $approve, ?string $note): void
    {
        abort_unless($this->contracts->canReview($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $contract, $id, $approve, $note) {
            $review = $this->reviews($contract)->findOrFail($id);
            $date = $review->posting_on->toDateString();
            if ($approve) {
                $this->periods->assertOpen($company->id, $date);
                $contract = $this->activeContract($company, $contract, $date);
            }
            $review = $this->reviews($contract)->lockForUpdate()->findOrFail($id);
            abort_if($review->company_id !== $company->id || ! $review->prepared_by || $review->prepared_by === $actor->id, 403);
            if ($review->status !== 'pending') {
                throw new DomainException('This contract cost already has a review decision.');
            }
            $entry = $approve ? $this->approve($company, $actor, $contract, $review) : null;
            $review->update(['status' => $approve ? 'posted' : 'declined', 'journal_entry_id' => $entry,
                'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note]);
            $this->record($company, $actor, $review);
        }, 3);
    }

    private function approve(Company $company, User $actor, ServiceContract $contract, ContractFulfilmentReview $review): ?int
    {
        $date = $review->posting_on->toDateString();
        $obligation = $contract->obligations()->lockForUpdate()->findOrFail($review->contract_obligation_id);
        if ($review->kind === 'capitalise' && ($obligation->closed_on || $obligation->earned_bps >= 10000)) {
            throw new DomainException('The obligation has since been closed or delivered. Decline this capitalisation request.');
        }
        $parent = $review->capitalisation_id ? $this->reviews($contract)->lockForUpdate()->findOrFail($review->capitalisation_id) : null;
        $plan = $this->plan($company, $contract, $review->kind, $review->source_line_id, $parent, $date, $review->input_minor, $review->transferred_bps, $review->id);
        if ($plan !== $review->only(self::PLAN)) {
            throw new DomainException('The cost position changed. Decline this review and prepare it again.');
        }
        $lines = $this->journalLines($review, (int) $this->contracts->policy($company->id, lock: true)->fulfilment_account_id);

        return $lines === [] ? null : app(JournalService::class)->post($company->id, $date, self::KINDS[$review->kind].' · '.$review->reference,
            $lines, self::SOURCE, $review->id, $actor->id)->id;
    }

    private function activeContract(Company $company, ServiceContract $contract, string $date): ServiceContract
    {
        $contract = ServiceContract::where('company_id', $company->id)->where('status', 'active')->lockForUpdate()->findOrFail($contract->id);
        if (! $this->contracts->policy($company->id, lock: true)?->fulfilment_account_id || $date < $contract->agreed_on->toDateString()
            || $date > $company->localNow()->toDateString()) {
            throw new DomainException('Configure the fulfilment account and use a posting date from the agreement date through today.');
        }

        return $contract;
    }

    private function plan(Company $company, ServiceContract $contract, string $kind, int $sourceId, ?ContractFulfilmentReview $asset, string $date,
        ?int $amount, ?int $target, ?int $exclude = null): array
    {
        $source = $this->eligibleLines($company, $contract, $date)->where('line.id', $sourceId)->lockForUpdate()->first();
        if ((! $source || $this->hasCorrection($company->id, $source, lock: true)) && $kind !== 'write_off') {
            throw new DomainException('Choose an uncorrected posted project cost from the contract project.');
        }
        if (! $asset) {
            $claimed = ContractFulfilmentReview::where('company_id', $company->id)->where('source_line_id', $sourceId)->where('kind', 'capitalise')
                ->whereIn('status', ['pending', 'posted'])->when($exclude, fn ($query) => $query->whereKeyNot($exclude))->lockForUpdate()->pluck('input_minor');
            if ($amount <= 0 || $amount > SupportedMinor::difference($source->debit_minor, SupportedMinor::sum($claimed))) {
                throw new DomainException('The capitalisation must fit the unclaimed amount on the posted cost line.');
            }

            return ['transferred_bps' => 0, 'before_minor' => 0, 'carrying_minor' => $amount, 'unimpaired_minor' => $amount];
        }
        $followup = $this->reviews($contract)->where('capitalisation_id', $asset->id);
        if ((clone $followup)->where('status', 'pending')->when($exclude, fn ($query) => $query->whereKeyNot($exclude))->lockForUpdate()->first(['id'])) {
            throw new DomainException('Decide the pending cost review before recording another action for this asset.');
        }
        $posted = $followup->where('status', 'posted')->latest('id')->lockForUpdate();
        $latest = (clone $posted)->first() ?? $asset;
        if ($date < $latest->posting_on->toDateString() || $latest->transferred_bps === 10000 || $latest->kind === 'write_off') {
            throw new DomainException('Choose an open cost asset and a date no earlier than its last approved movement.');
        }

        $anchor = $kind === 'amortise' ? $posted->where('kind', 'recoverability')->first() ?? $asset : $asset;

        return self::transition($kind, $latest->only(self::PLAN), $asset->input_minor, $anchor->only(self::PLAN), $amount, $target);
    }

    public static function transition(string $kind, array $prior, int $original, array $anchor, ?int $amount, ?int $target): array
    {
        $before = $carrying = $prior['carrying_minor'];
        $unimpaired = $prior['unimpaired_minor'];
        $transferred = $prior['transferred_bps'];
        if ($kind === 'amortise') {
            if ($target <= $transferred || $target > 10000) {
                throw new DomainException('Enter cumulative service transfer above the last approved percentage and through 100%.');
            }
            $remaining = 10000 - $target;
            $carrying = Money::proportion($anchor['carrying_minor'], $remaining, 10000 - $anchor['transferred_bps']);
            $unimpaired = Money::proportion($original, $remaining, 10000);
            $transferred = $target;
        } elseif ($kind === 'recoverability') {
            $carrying = min(SupportedMinor::amount($amount), $unimpaired);
            if ($carrying < 0 || $carrying === $before) {
                throw new DomainException('Enter a reviewed recoverable amount that changes the current carrying balance.');
            }
        } elseif ($kind === 'write_off') {
            $carrying = $unimpaired = 0;
        } else {
            throw new DomainException('Choose a supported contract cost action.');
        }

        return ['transferred_bps' => $transferred, 'before_minor' => $before, 'carrying_minor' => $carrying, 'unimpaired_minor' => $unimpaired];
    }

    public function reviews(ServiceContract $contract): EloquentBuilder
    {
        return ContractFulfilmentReview::where('contract_fulfilment_reviews.company_id', $contract->company_id)
            ->where('contract_fulfilment_reviews.service_contract_id', $contract->id);
    }

    public function candidates(Company $company, ServiceContract $contract, string $today, string $term): array
    {
        return $this->eligibleLines($company, $contract, $today)->when($term !== '', fn ($query) => $query->where(fn ($match) => $match
            ->where('j.entry_no', 'like', '%'.$term.'%')->orWhere('j.description', 'like', '%'.$term.'%')))
            ->orderByDesc('j.entry_date')->orderByDesc('line.id')->limit(40)->get()
            ->reject(fn ($row) => $this->hasCorrection($company->id, $row))->values()->all();
    }

    private function eligibleLines(Company $company, ServiceContract $contract, string $asOf): Builder
    {
        $project = Project::where('company_id', $company->id)->findOrFail($contract->project_id);
        $query = DB::table('journal_lines as line')->join('journal_entries as j', 'j.id', '=', 'line.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'line.account_id')->where('a.company_id', $company->id)->where('j.company_id', $company->id)
            ->where('j.status', 'posted')->where('j.entry_date', '<=', $asOf)->whereNull('j.reverses_entry_id')
            ->whereIn('a.type', AnnualFinancialBudget::EXPENSES)->where('line.debit_minor', '>', 0)->where('line.credit_minor', 0)
            ->where(fn ($source) => $source->whereIn('j.source_type', ['quick_transaction', 'staff_expense', LabourAllocations::SOURCE])
                ->orWhere(fn ($bill) => $bill->where('j.source_type', 'business_document')->whereExists(fn ($row) => $row->from('business_documents as original')
                    ->whereColumn('original.id', 'j.source_id')->where('original.company_id', $company->id)->where('original.type', 'bill')->selectRaw('1'))))
            ->select('line.id', 'line.debit_minor', 'line.account_id', 'j.entry_no', 'j.entry_date', 'j.description', 'line.journal_entry_id', 'j.source_type', 'j.source_id');

        return app(ProjectService::class)->ledgerLines($query, $project, $asOf, 'line');
    }

    private function hasCorrection(int $company, object $source, bool $lock = false): bool
    {
        return JournalEntry::where('company_id', $company)->where('status', 'posted')->where(fn ($q) => $q->where('reverses_entry_id', $source->journal_entry_id)
            ->when($source->source_type === 'quick_transaction', fn ($q) => $q->orWhere(fn ($reverse) => $reverse->where('source_type', 'quick_transaction_reversal')->where('source_id', $source->source_id))))
            ->when($lock, fn ($query) => $query->sharedLock())->first(['id']) !== null
            || ($source->source_type === 'business_document' && DB::table('business_documents as credit')
                ->join('journal_entries as j', 'j.source_id', '=', 'credit.id')->join('journal_lines as l', 'l.journal_entry_id', '=', 'j.id')
                ->where('credit.company_id', $company)->where('credit.source_document_id', $source->source_id)->where('credit.type', 'purchase_credit')
                ->where('j.company_id', $company)->where('j.source_type', 'business_document')->where('j.status', 'posted')
                ->where('l.account_id', $source->account_id)->where('l.credit_minor', '>', 0)
                ->when($lock, fn ($query) => $query->sharedLock())->first(['credit.id']) !== null);
    }

    public function assertSourceCorrection(int $company, ?string $type, ?int $source, array $meta, string $date): void
    {
        $originals = JournalEntry::where('company_id', $company)->where('status', 'posted');
        if ($type === 'quick_transaction_reversal') {
            $originals->where('source_type', 'quick_transaction')->where('source_id', $source);
        } elseif ($type === 'journal_reversal') {
            $originals->whereKey($source);
        } elseif (isset($meta['corrects_journal_id'])) {
            $originals->whereKey($meta['corrects_journal_id']);
        } else {
            return;
        }
        $this->assertCostsClosed($company, $originals->lockForUpdate()->pluck('id')->all(), $date);
    }

    public function assertSourceBillCredit(int $company, int $bill, string $date, array $creditLines): void
    {
        $entries = JournalEntry::where('company_id', $company)->where('source_type', 'business_document')->where('source_id', $bill)
            ->where('status', 'posted')->lockForUpdate()->pluck('id')->all();
        $accounts = collect($creditLines)->filter(fn ($line) => ($line['credit_minor'] ?? 0) > 0)->pluck('account_id')->all();
        $this->assertCostsClosed($company, $entries, $date, $accounts);
    }

    private function assertCostsClosed(int $company, array $entries, string $date, ?array $accounts = null): void
    {
        if ($entries === []) {
            return;
        }
        $source = JournalLine::whereIn('journal_entry_id', $entries)->when($accounts !== null, fn ($query) => $query->whereIn('account_id', $accounts));
        $reviews = ContractFulfilmentReview::where('company_id', $company)->whereIn('source_line_id', $source->select('id'))
            ->whereIn('status', ['pending', 'posted'])->orderBy('id')->lockForUpdate()->get();
        if ($reviews->contains('status', 'pending') || $reviews->groupBy(fn ($review) => $review->capitalisation_id ?? $review->id)
            ->contains(fn ($history) => $history->last()->carrying_minor > 0 || $history->last()->posting_on->toDateString() > $date)) {
            throw new DomainException('Resolve the linked contract cost reviews and carrying balance before correcting this source cost.');
        }
    }

    public function assertJournal(int $company, array $lines, Collection $accounts, ?string $type, ?int $source, string $date): void
    {
        $usesAccount = collect($lines)->contains(fn ($line) => $accounts->get($line['account_id'])?->subtype === self::ACCOUNT);
        if ($type !== self::SOURCE && ! $usesAccount) {
            return;
        }
        $review = ContractFulfilmentReview::where('company_id', $company)->where('status', 'pending')->whereDate('posting_on', $date)
            ->sharedLock()->find($type === self::SOURCE ? $source : null);
        $policy = $this->contracts->policy($company, lock: true);
        $keys = array_flip(['account_id', 'debit_minor', 'credit_minor', ...FinancialDimensions::FIELDS]);
        if (! $review || ! $policy?->fulfilment_account_id || $this->journalLines($review, (int) $policy->fulfilment_account_id) !==
            array_map(fn ($line) => array_intersect_key($line, $keys), $lines)) {
            throw new DomainException('Post to the contract fulfilment cost account through an independent cost review.');
        }
    }

    private function journalLines(ContractFulfilmentReview $review, int $account): array
    {
        $delta = SupportedMinor::difference($review->carrying_minor, $review->before_minor);
        if ($delta === 0) {
            return [];
        }
        $source = $review->sourceLine()->firstOrFail();
        $dimensions = $source->only(FinancialDimensions::FIELDS);

        return [
            ['account_id' => $account, 'debit_minor' => max(0, $delta), 'credit_minor' => max(0, -$delta)] + $dimensions,
            ['account_id' => $source->account_id, 'debit_minor' => max(0, -$delta), 'credit_minor' => max(0, $delta)] + $dimensions,
        ];
    }

    private function record(Company $company, User $actor, ContractFulfilmentReview $review): void
    {
        $this->audit->record('contract.fulfilment_'.$review->status, $review, after: $review->only(['status', 'kind', 'source_line_id', 'capitalisation_id',
            'journal_entry_id', 'reference', ...self::PLAN]), companyId: $company->id, userId: $actor->id);
    }
}
