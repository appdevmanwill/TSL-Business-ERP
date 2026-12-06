<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Company;
use App\Models\InventoryAccountingPolicy;
use App\Models\InventoryNrvReview;
use App\Models\Product;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class InventoryNrvReviews
{
    public const SOURCE = 'inventory_nrv_review';

    public function __construct(private InventoryCostLedger $costs, private PeriodLockService $periods, private AuditService $audit,
        private InventoryIdentifiedCosts $identified) {}

    public function canPrepare(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'inventory.prepare') && $actor->hasPermission($company->id, 'accounting.view');
    }

    public function canReview(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'inventory.review') && $actor->hasPermission($company->id, 'journals.post')
            && $actor->hasPermission($company->id, 'accounting.view');
    }

    public function prepare(Company $company, User $actor, Product $product, array $input): InventoryNrvReview
    {
        abort_unless($product->company_id === $company->id, 404);
        abort_unless($this->canPrepare($company, $actor), 403);

        return DB::transaction(function () use ($company, $actor, $product, $input) {
            $company = $this->lockCompany($company->id);
            $date = $input['assessed_on'];
            $policy = $this->lockBasis($company, $product->id, $date);
            $claim = hash('sha256', $company->id.'|'.$product->id);
            if (InventoryNrvReview::where('company_id', $company->id)->where('claim', $claim)->exists()) {
                throw new DomainException('Resolve the pending valuation review for this SKU before submitting another.');
            }
            $inputs = array_map(Money::fromDecimal(...), [
                'selling_price_minor' => $input['selling_price'], 'completion_cost_minor' => $input['completion_cost'], 'selling_cost_minor' => $input['selling_cost'],
            ]);
            $plan = $this->measure($policy, $product->id, $date, $inputs, $input['serial_number'] ?? null);
            $review = InventoryNrvReview::create($plan['figures'] + $inputs + ['basis_sha256' => $plan['sha256'], 'company_id' => $company->id,
                'product_id' => $product->id, 'prepared_by' => $actor->id, 'assessed_on' => $date, 'claim' => $claim, 'status' => 'pending',
                'reference' => $input['reference'], 'serial_number' => $plan['serial_number']]);
            $this->record('prepared', $review, $actor);

            return $review;
        }, 3);
    }

    public function review(Company $company, User $actor, InventoryNrvReview $review, array $input): void
    {
        abort_unless($review->company_id === $company->id, 404);
        abort_unless($this->canReview($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $review, $input) {
            $company = $this->lockCompany($company->id);
            $review = InventoryNrvReview::where('company_id', $company->id)->lockForUpdate()->findOrFail($review->id);
            abort_if($review->prepared_by === $actor->id, 403, 'A different user must review this valuation.');
            if ($review->status !== 'pending') {
                throw new DomainException('This valuation is no longer awaiting review.');
            }
            $approve = $input['decision'] === 'approve';
            $valuation = $approve ? $this->post($company, $actor, $review) : null;
            $review->update(['inventory_valuation_id' => $valuation, 'status' => $approve ? 'posted' : 'declined', 'claim' => null,
                'reviewed_by' => $actor->id, 'review_reference' => $input['review_reference'], 'reviewed_at' => now()]);
            $this->record($review->status, $review, $actor);
        }, 3);
    }

    private function post(Company $company, User $actor, InventoryNrvReview $review): int
    {
        $preparer = User::find($review->prepared_by);
        if (! $preparer || ! $this->canPrepare($company, $preparer)) {
            throw new DomainException('The preparer no longer has inventory valuation access. Submit the assessment again.');
        }
        $date = $review->assessed_on->toDateString();
        $policy = $this->lockBasis($company, $review->product_id, $date);
        $plan = $this->measure($policy, $review->product_id, $date,
            $review->only(['selling_price_minor', 'completion_cost_minor', 'selling_cost_minor']), $review->serial_number);
        if (! hash_equals($review->basis_sha256, $plan['sha256']) || $review->only(array_keys($plan['figures'])) !== $plan['figures']) {
            throw new DomainException('The stock quantity or valuation changed. Decline this assessment and prepare it again.');
        }
        foreach ($plan['lots'] as $id => $allowance) {
            DB::table('inventory_cost_lots')->where('id', $id)->update(['remaining_allowance_minor' => $allowance]);
        }
        $delta = SupportedMinor::difference($review->allowance_minor, $review->prior_allowance_minor);
        $id = $this->costs->adjustAllowance($policy, $review->product_id, $date, $delta, $plan['identified_unit']);
        if ($delta !== 0) {
            $journal = app(JournalService::class)->post($company->id, $date, 'Inventory NRV review #'.$review->id,
                $this->journalLines($policy, $delta), self::SOURCE, $review->id, $actor->id);
            $this->costs->entries($company->id)->where('id', $id)->update(['journal_entry_id' => $journal->id, 'offset_account_id' => $policy->variance_account_id]);
        }

        return $id;
    }

    private function lockBasis(Company $company, int $productId, string $date): InventoryAccountingPolicy
    {
        Product::where('company_id', $company->id)->where('track_stock', true)->lockForUpdate()->findOrFail($productId);
        $policy = InventoryAccountingPolicy::forCompany($company->id, lock: true);
        if (! $policy || $date < $policy->effective_on || $date > $company->localNow()->toDateString()) {
            throw new DomainException('Use an assessment date from the stock accounting cutover through today.');
        }
        $this->periods->assertOpen($company->id, $date);

        return $policy;
    }

    private function lockCompany(int $companyId): Company
    {
        if (DB::getDriverName() === 'sqlite') {
            // SQLite ignores row locks. Reserve the writer before reading the reviewed basis.
            DB::table('inventory_nrv_reviews')->whereRaw('1 = 0')->update(['claim' => null]);
        }

        return Company::whereKey($companyId)->lockForUpdate()->firstOrFail();
    }

    private function measure(InventoryAccountingPolicy $policy, int $product, string $date, array $amounts, ?string $serial): array
    {
        $last = $this->costs->entries($policy->company_id)->where('product_id', $product)->latest('id')->lockForUpdate()->first(['id', 'entry_date']);
        if (! $last || $last->entry_date > $date) {
            throw new DomainException('Assess stock on or after the latest booked valuation for this SKU.');
        }
        $method = $policy->methodFor($product);
        $unit = null;
        if ($method === InventoryAccountingPolicy::SPECIFIC) {
            $unit = $this->identified->units($policy->company_id, $product)->where('remaining_units', InventoryIdentifiedCosts::ONE)
                ->where('serial_key', InventoryIdentifiedCosts::serialKey($serial ?? ''))->lockForUpdate()->first();
            if (! $unit) {
                throw new DomainException('Choose a specific serial with an individual carrying cost in stock.');
            }
            $stock = ['units' => InventoryIdentifiedCosts::ONE, 'value' => SupportedMinor::amount($unit->remaining_minor),
                'allowance' => SupportedMinor::amount($unit->remaining_allowance_minor)];
        } else {
            if ($serial !== null && trim($serial) !== '') {
                throw new DomainException('Serial-level assessments require an individually costed SKU.');
            }
            $stock = $this->costs->valuationTotals($policy->company_id, $product, lock: true);
        }
        if ($stock['units'] <= 0) {
            throw new DomainException('Choose a SKU with valued stock on hand.');
        }
        $unitNrv = max(0, SupportedMinor::sum([$amounts['selling_price_minor'], -$amounts['completion_cost_minor'], -$amounts['selling_cost_minor']]));
        $source = $unit ? ['serial' => $unit->serial_number, 'unit_id' => $unit->id] : [];
        $targets = [];
        if ($method === 'fifo') {
            $source = $this->costs->lots($policy->company_id, $product)->lockForUpdate()->get(['lots.id', 'lots.remaining_units', 'lots.remaining_minor', 'lots.remaining_allowance_minor'])
                ->keyBy('id')->map(fn ($row) => array_map(SupportedMinor::amount(...), (array) $row))->all();
            if (SupportedMinor::sum(array_column($source, 'remaining_units')) !== $stock['units'] || SupportedMinor::sum(array_column($source, 'remaining_minor')) !== $stock['value']
                || SupportedMinor::sum(array_column($source, 'remaining_allowance_minor')) !== $stock['allowance']) {
                throw new DomainException('FIFO lots do not reconcile to the valuation ledger.');
            }
            $writeDown = $reversal = 0;
            foreach ($source as $id => $lot) {
                $targets[$id] = $this->target($lot['remaining_minor'], $lot['remaining_units'], $unitNrv);
                $delta = SupportedMinor::difference($targets[$id], $lot['remaining_allowance_minor']);
                $writeDown = SupportedMinor::sum([$writeDown, max(0, $delta)]);
                $reversal = SupportedMinor::sum([$reversal, max(0, -$delta)]);
            }
            $allowance = SupportedMinor::sum($targets);
        } else {
            $allowance = $this->target($stock['value'], $stock['units'], $unitNrv);
            $delta = SupportedMinor::difference($allowance, $stock['allowance']);
            $writeDown = max(0, $delta);
            $reversal = max(0, -$delta);
        }

        return ['figures' => ['quantity_units' => $stock['units'], 'gross_minor' => $stock['value'], 'prior_allowance_minor' => $stock['allowance'],
            'allowance_minor' => $allowance, 'write_down_minor' => $writeDown, 'reversal_minor' => $reversal], 'lots' => $targets,
            'identified_unit' => $unit?->id, 'serial_number' => $unit?->serial_number,
            'sha256' => hash('sha256', json_encode([$policy->id, $method, $product, $date, $last->id, $stock, $source], JSON_THROW_ON_ERROR))];
    }

    private function target(int $gross, int $units, int $unitNrv): int
    {
        return max(0, SupportedMinor::difference($gross, Money::multiply($unitNrv, Money::toDecimal($units, 4))));
    }

    public function matchesJournal(InventoryAccountingPolicy $policy, string $date, array $lines, ?int $sourceId): bool
    {
        $review = InventoryNrvReview::where('company_id', $policy->company_id)->where('status', 'pending')->where('assessed_on', $date)->find($sourceId);
        if (! $review) {
            return false;
        }
        $delta = SupportedMinor::difference($review->allowance_minor, $review->prior_allowance_minor);
        $posted = array_map(fn ($line) => array_intersect_key($line, array_flip(['account_id', 'debit_minor', 'credit_minor'])), $lines);

        return $delta !== 0 && $posted === $this->journalLines($policy, $delta)
            && $this->costs->entries($policy->company_id)->where('kind', 'nrv_review')->where('product_id', $review->product_id)
                ->where('entry_date', $date)->where('allowance_minor', $delta)->whereNull('journal_entry_id')->exists();
    }

    private function journalLines(InventoryAccountingPolicy $policy, int $delta): array
    {
        return [
            ['account_id' => $policy->variance_account_id, 'debit_minor' => max(0, $delta), 'credit_minor' => max(0, -$delta)],
            ['account_id' => $policy->inventory_account_id, 'debit_minor' => max(0, -$delta), 'credit_minor' => max(0, $delta)],
        ];
    }

    private function record(string $event, InventoryNrvReview $row, User $actor): void
    {
        $this->audit->record('inventory.nrv_'.$event, $row, after: $row->only(['status', 'assessed_on', 'product_id', 'gross_minor', 'prior_allowance_minor',
            'allowance_minor', 'write_down_minor', 'reversal_minor', 'inventory_valuation_id']), companyId: $row->company_id, userId: $actor->id);
    }
}
