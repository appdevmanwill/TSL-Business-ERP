<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\DeferredTaxReview;
use App\Models\FiscalYear;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class DeferredTaxReviews
{
    public const SOURCE = 'deferred_tax_adjustment';

    public const ACCOUNTS = [
        'asset' => 'deferred_tax_asset', 'liability' => 'deferred_tax_liability', 'expense' => 'deferred_tax_expense',
        'oci' => 'deferred_tax_oci', 'equity' => 'deferred_tax_equity',
    ];

    public function __construct(
        private AuditService $audit,
        private JournalService $journals,
        private PeriodLockService $periods,
        private FinancialStatementService $statements,
    ) {}

    public function query(int $company): Builder
    {
        return DeferredTaxReview::where('company_id', $company);
    }

    public function latest(int $company): ?DeferredTaxReview
    {
        return $this->query($company)->where('status', 'posted')->orderByDesc('reported_on')->orderByDesc('id')->first();
    }

    public function prepare(Company $company, User $actor, array $data): DeferredTaxReview
    {
        abort_unless($actor->hasPermission($company->id, 'tax.manage'), 403);

        return DB::transaction(function () use ($company, $actor, $data) {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $date = $data['reported_on'];
            $this->lockBook($company, $date);
            if ($this->query($company->id)->where('status', 'pending')->exists()) {
                throw new DomainException('Resolve the existing deferred tax review before preparing another schedule.');
            }
            $prior = $this->latest($company->id);
            $accounts = $this->mapping($company, $data, $prior);
            $ledger = $this->ledger($company, $date);
            $items = $this->items($company, $data['items'], $ledger, $prior);
            $basis = $this->basis($ledger, $items, $accounts, $prior);
            $review = DeferredTaxReview::create($accounts + [
                'company_id' => $company->id, 'prior_review_id' => $prior?->id, 'reported_on' => $date, 'currency' => $company->base_currency,
                'reference' => $data['reference'], 'status' => 'pending', 'prepared_by' => $actor->id, 'review_basis' => $basis,
            ]);
            $review->items()->createMany($items);
            $this->audit->record('tax.deferred_review_prepared', $review, after: ['reported_on' => $date, 'item_count' => count($items)],
                companyId: $company->id, userId: $actor->id);

            return $review;
        }, 3);
    }

    public function review(Company $company, User $actor, DeferredTaxReview $review, array $data): void
    {
        abort_unless($review->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, 'tax.manage') && $actor->hasPermission($company->id, 'journals.post'), 403);
        DB::transaction(function () use ($company, $actor, $review, $data) {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $review = $this->query($company->id)->lockForUpdate()->findOrFail($review->id);
            if ($review->status !== 'pending' || $review->prepared_by === $actor->id) {
                throw new DomainException('A different authorised reviewer must decide the pending deferred tax schedule.');
            }
            $approve = $data['decision'] === 'approve';
            $journal = null;
            if ($approve) {
                $date = $review->reported_on->toDateString();
                $this->lockBook($company, $date);
                $prior = $this->latest($company->id);
                if (! $review->prepared_by || $prior?->id !== $review->prior_review_id || $company->base_currency !== $review->currency) {
                    throw new DomainException('The period, preparer or opening deferred tax position changed. Prepare a fresh review.');
                }
                $accounts = $this->mapping($company, $review->getAttributes(), $prior);
                $ledger = $this->ledger($company, $date);
                $items = $review->items()->orderBy('id')->get();
                $sources = $this->sourceAccounts($company, $items);
                foreach ($items as $item) {
                    $carrying = $this->carrying($item->kind, $item->source_account_id, $item->source_offset_account_id, $sources, $ledger, $item->book_minor);
                    if ($item->book_minor !== $carrying) {
                        throw new DomainException('A recorded carrying amount changed. Decline this request and prepare a fresh schedule.');
                    }
                }
                $basis = $this->basis($ledger, $items, $accounts, $prior);
                if ($basis['lines'] !== self::orderedLines($review->review_basis['lines'])) {
                    throw new DomainException('The reviewed deferred tax movement changed. Prepare a fresh schedule.');
                }
                if ($basis['lines'] !== []) {
                    $journal = $this->journals->post($company->id, $date, 'Deferred tax movement · '.$date,
                        $basis['lines'], self::SOURCE, $review->id, $actor->id);
                }
            }
            $review->update(['status' => $approve ? 'posted' : 'declined', 'journal_entry_id' => $journal?->id,
                'reviewed_at' => now(), 'reviewed_by' => $actor->id, 'review_reference' => $data['review_reference']]);
            $this->audit->record('tax.deferred_review_decided', $review, after: ['status' => $review->status, 'journal_entry_id' => $journal?->id],
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public static function assertJournal(int $company, string $date, array $lines, Collection $accounts, ?string $source, ?int $id): void
    {
        if ($source !== self::SOURCE) {
            if ($accounts->contains(fn (Account $account) => in_array($account->subtype, self::ACCOUNTS, true))) {
                throw new DomainException('Use the reviewed deferred tax workflow for the dedicated controls.');
            }

            return;
        }
        $review = DeferredTaxReview::where('company_id', $company)->where('status', 'pending')->find($id);
        $actual = array_map(fn ($line) => [
            'account_id' => $line['account_id'], 'debit_minor' => $line['debit_minor'], 'credit_minor' => $line['credit_minor'],
        ], $lines);
        if (! $review || $review->reported_on->toDateString() !== $date || $actual !== self::orderedLines($review->review_basis['lines'])) {
            throw new DomainException('The deferred tax journal must match its reviewed date and movement.');
        }
    }

    private static function orderedLines(array $lines): array
    {
        return array_map(fn ($line) => [
            'account_id' => $line['account_id'], 'debit_minor' => $line['debit_minor'], 'credit_minor' => $line['credit_minor'],
        ], $lines);
    }

    private function lockBook(Company $company, string $date): void
    {
        if ($date > $company->localNow()->toDateString()) {
            throw new DomainException('Use a reporting date through today.');
        }
        // Earlier postings can change closing asset and liability balances.
        foreach ([FiscalYear::class, AccountingPeriod::class] as $calendar) {
            $calendar::where('company_id', $company->id)->whereDate('starts_on', '<=', $date)->orderBy('id')->lockForUpdate()->get(['id']);
        }
        $this->periods->assertOpen($company->id, $date);
        if ($this->query($company->id)->where('status', 'posted')->whereDate('reported_on', '>', $date)->exists()) {
            throw new DomainException('Use a reporting date through today and on or after the latest posted deferred tax schedule.');
        }
    }

    private function mapping(Company $company, array $data, ?DeferredTaxReview $prior): array
    {
        $result = [];
        foreach (self::ACCOUNTS as $kind => $subtype) {
            $key = $kind.'_account_id';
            $id = isset($data[$key]) ? (int) $data[$key] : null;
            $type = in_array($kind, ['oci', 'equity'], true) ? 'equity' : $kind;
            if ($prior?->{$key} && $prior->{$key} !== $id) {
                throw new DomainException('Retain the control and presentation accounts from the previous deferred tax schedule.');
            }
            if ($id && ! Account::where('company_id', $company->id)->where('active', true)->where('subtype', $subtype)->where('type', $type)
                ->where('normal_balance', in_array($kind, ['asset', 'expense'], true) ? 'debit' : 'credit')->sharedLock()->find($id)) {
                throw new DomainException('Choose active company accounts with the required deferred tax classifications.');
            }
            $result[$key] = $id;
        }

        return $result;
    }

    private function sourceAccounts(Company $company, iterable $items): Collection
    {
        $ids = [];
        foreach ($items as $item) {
            foreach (['source_account_id', 'source_offset_account_id'] as $field) {
                if (isset($item[$field])) {
                    $ids[] = (int) $item[$field];
                }
            }
        }
        if (count($ids) !== count(array_unique($ids))) {
            throw new DomainException('A ledger account can source only one item in the schedule. Use separately evidenced amounts for split tax bases.');
        }

        return Account::where('company_id', $company->id)->whereKey($ids)->sharedLock()->get()->keyBy('id');
    }

    private function carrying(string $kind, ?int $id, ?int $offset, Collection $sources, Collection $ledger, int $manual): int
    {
        if (! $id) {
            if ($offset) {
                throw new DomainException('Choose a primary source account before adding a contra account.');
            }

            return $manual;
        }
        $carrying = 0;
        foreach (array_filter([$id, $offset]) as $accountId) {
            $account = $sources->get($accountId);
            if (! $account || $account->type !== $kind || in_array($account->subtype, self::ACCOUNTS, true)) {
                throw new DomainException('Choose company asset or liability source accounts that match the item type.');
            }
            $row = $ledger->get($accountId);
            $absolute = SupportedMinor::difference($row['debit_minor'] ?? 0, $row['credit_minor'] ?? 0);
            $carrying = SupportedMinor::sum([$carrying, $kind === 'asset' ? $absolute : -$absolute]);
        }

        return $carrying;
    }

    private function items(Company $company, array $rows, Collection $ledger, ?DeferredTaxReview $prior): array
    {
        $sources = $this->sourceAccounts($company, $rows);
        $priorItems = $prior ? $prior->items()->get()->keyBy('code') : collect();
        $items = [];
        foreach ($rows as $row) {
            $code = strtoupper($row['code']);
            $former = $priorItems->get($code);
            if (isset($items[$code]) || ($former && ($former->attribution !== $row['attribution'] || $former->authority !== $row['authority'] || $former->kind !== $row['kind']))) {
                throw new DomainException('Use unique item codes and retain the prior item’s authority, type and presentation when updating it.');
            }
            $book = $this->carrying($row['kind'], $row['source_account_id'] ?? null, $row['source_offset_account_id'] ?? null,
                $sources, $ledger, Money::fromDecimal($row['carrying_amount'] ?? '0'));
            if (! isset($row['source_account_id']) && ! isset($row['carrying_amount']) && in_array($row['kind'], ['asset', 'liability'], true)) {
                throw new DomainException('Enter the reviewed carrying amount for a manual asset or liability item.');
            }
            $item = [
                'code' => $code, 'description' => $row['description'], 'kind' => $row['kind'], 'authority' => $row['authority'],
                'attribution' => $row['attribution'], 'source_account_id' => $row['source_account_id'] ?? null,
                'source_offset_account_id' => $row['source_offset_account_id'] ?? null, 'book_minor' => $book,
                'tax_basis_minor' => Money::fromDecimal($row['tax_basis']), 'rate_percent' => $row['kind'] === 'credit' ? '100' : ($row['rate_percent'] ?? '-1'),
                'basis_reference' => $row['basis_reference'], 'recognition_reference' => $row['recognition_reference'] ?? null,
                'exception' => (bool) ($row['exception'] ?? false),
            ];
            $measureInput = $item + ['recognized_basis_minor' => isset($row['recognized_amount']) ? Money::fromDecimal($row['recognized_amount']) : null];
            $items[$code] = $item + DeferredTaxSchedule::measure($measureInput);
        }
        if ($priorItems->keys()->diff(array_keys($items))->isNotEmpty()) {
            throw new DomainException('Carry forward each item from the previous schedule. Record a supported zero amount when an item has reversed.');
        }

        return array_values($items);
    }

    private function basis(Collection $ledger, iterable $items, array $accounts, ?DeferredTaxReview $prior): array
    {
        $previous = DeferredTaxSchedule::totals($prior?->items ?? []);
        $target = DeferredTaxSchedule::totals($items);
        foreach (['asset', 'liability'] as $side) {
            $expected = SupportedMinor::sum(array_column($previous, $side));
            $closed = SupportedMinor::sum(array_column($target, $side));
            $id = $accounts[$side.'_account_id'];
            $row = $ledger->get($id);
            $balance = SupportedMinor::difference($row['debit_minor'] ?? 0, $row['credit_minor'] ?? 0) * ($side === 'asset' ? 1 : -1);
            if ($balance !== $expected || (! $id && $closed > 0)) {
                throw new DomainException('Reconcile the deferred tax control accounts to the last posted schedule before reviewing the movement.');
            }
        }

        return ['previous' => $previous, 'target' => $target, 'lines' => DeferredTaxSchedule::journal($previous, $target, $accounts)];
    }

    private function ledger(Company $company, string $date): Collection
    {
        return collect($this->statements->trialBalance($company->id, $date))->keyBy('account_id');
    }
}
