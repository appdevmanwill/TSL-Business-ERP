<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\ProcurementQuote;
use App\Models\Product;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptLine;
use App\Models\PurchaseRequest;
use App\Models\Role;
use App\Models\Setting;
use App\Models\TaxCode;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class ProcurementService
{
    private const REQUIRE_MATCH = 'procurement_requires_bill_match';

    public function __construct(private SequenceService $numbers, private AuditService $audit) {}

    public function matchingRequired(int $companyId, bool $lock = false): bool
    {
        return Setting::where('company_id', $companyId)->where('key', self::REQUIRE_MATCH)
            ->when($lock, fn ($query) => $query->sharedLock())->value('value') === '1';
    }

    public function requireMatching(Company $company, User $actor, bool $required): void
    {
        abort_unless(app(FinanceReviewSettings::class)->canManage($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $required) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $before = $this->matchingRequired($company->id);
            if ($before === $required) {
                return;
            }
            app(SettingService::class)->set($company->id, 'procurement', self::REQUIRE_MATCH, $required ? '1' : '0');
            $this->audit->record('procurement.match_policy_changed', $company, ['required' => $before], ['required' => $required],
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function setLimit(Company $company, User $actor, Role $role, int $limit): void
    {
        abort_unless(app(FinanceReviewSettings::class)->canManage($company, $actor) && $role->company_id === $company->id, 403);
        SupportedMinor::amount($limit);
        if ($limit < 0) {
            throw new DomainException('Approval limits cannot be negative.');
        }
        DB::transaction(function () use ($company, $actor, $role, $limit) {
            $role = Role::where('company_id', $company->id)->lockForUpdate()->findOrFail($role->id);
            if (! $role->permissions()->where('slug', 'procurement.approve')->exists()) {
                throw new DomainException('Assign the procurement approval grant before setting its limit.');
            }
            $key = ['company_id' => $company->id, 'role_id' => $role->id];
            $before = DB::table('purchase_limits')->where($key)->lockForUpdate()->value('limit_minor');
            DB::table('purchase_limits')->upsert([$key + ['limit_minor' => $limit, 'created_at' => now(), 'updated_at' => now()]],
                ['company_id', 'role_id'], ['limit_minor', 'updated_at']);
            $this->audit->record('procurement.limit_set', $role, ['limit_minor' => $before], ['limit_minor' => $limit],
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function submit(Company $company, User $actor, array $data, ?ProcurementQuote $quote = null, ?PurchaseOrder $amending = null): PurchaseRequest
    {
        abort_unless($actor->hasPermission($company->id, 'procurement.request'), 403);
        $date = $company->localNow()->toDateString();
        return DB::transaction(function () use ($company, $actor, $data, $date, $quote, $amending) {
            $amendment = [];
            if ($amending) {
                AnnualFinancialBudget::lockCompany($company->id);
                $original = PurchaseOrder::where('company_id', $company->id)->lockForUpdate()->findOrFail($amending->id);
                if ($original->amendments()->where('company_id', $company->id)->whereNotNull('claimed_order_id')->exists()) {
                    throw new DomainException('Resolve the existing amendment before preparing another for this order.');
                }
                $basis = $this->amendmentBasis($original);
                if (! hash_equals($basis['sha256'], $data['amendment_basis'] ?? '')) {
                    throw new DomainException('The order or its deliveries changed. Reopen the amendment and check the remaining quantities.');
                }
                $terms = $original->requisition;
                $data = ['supplier_id' => $terms->supplier_id, 'project_id' => $terms->project_id] + FinancialDimensions::recorded($terms) + $data;
                $amendment = ['replaces_order_id' => $original->id, 'claimed_order_id' => $original->id,
                    'amendment_reference' => $data['amendment_reference'], 'amendment_basis' => $basis['sha256']];
                // A replacement carries the approved order's accounting scope, including historical classifications.
                $dimensions = FinancialDimensions::recorded($terms);
            } else {
                $dimensions = app(FinancialDimensions::class)->attributes($company->id, $data);
            }
            $supplier = Contact::where('company_id', $company->id)->whereIn('type', ['supplier', 'both'])->find($data['supplier_id']);
            if (! $supplier) {
                throw new DomainException('Choose a supplier in the active company.');
            }
            $project = isset($data['project_id']) ? Project::where('company_id', $company->id)
                ->whereNotIn('status', ['archived', 'cancelled'])->findOrFail($data['project_id']) : null;
            [$lines, $total, $base] = $this->pricedLines($company, $data, $date);
            if ($quote && ($quote->company_id !== $company->id || $quote->supplier_id !== $supplier->id
                || $quote->total_minor !== $total || $quote->base_total_minor !== $base
                || $quote->lines->pluck('tax_rate')->all() !== array_column($lines, 'tax_rate'))) {
                throw new DomainException('The recorded quote no longer matches the requisition pricing or tax. Reopen the RFQ and record an updated quote.');
            }
            $request = PurchaseRequest::create([
                'company_id' => $company->id, 'supplier_id' => $supplier->id, 'project_id' => $project?->id, 'procurement_quote_id' => $quote?->id,
                'number' => $this->numbers->next($company->id, 'purchase_requisition', 'PR-'), 'requested_on' => $date,
                'purpose' => $data['purpose'], 'currency' => $data['currency'], 'exchange_rate' => $data['exchange_rate'],
                'total_minor' => $total, 'base_total_minor' => $base, 'status' => 'submitted', 'requested_by' => $actor->id,
            ] + $dimensions + $amendment);
            $request->lines()->createMany($lines);
            $this->audit->record('procurement.request_submitted', $request, after: ['number' => $request->number, 'base_total_minor' => $base]
                + $request->only(['replaces_order_id', 'amendment_reference']),
                companyId: $company->id, userId: $actor->id);

            return $request;
        }, 3);
    }

    public function scopeLine(Company $company, array $input): array
    {
        $product = isset($input['product_id']) ? Product::where('company_id', $company->id)->where('active', true)->findOrFail($input['product_id']) : null;
        $account = $this->detailAccounts($company->id)->find($input['account_id']);
        if (! $account) {
            throw new DomainException('Choose an eligible purchase detail account for every line.');
        }

        return ['product_id' => $product?->id, 'account_id' => $account->id, 'description' => $input['description'],
            'uom' => $input['uom'] ?? null, 'quantity_units' => $this->quantity($input['quantity'])];
    }

    public function pricedLines(Company $company, array $data, string $date): array
    {
        if (! in_array($data['currency'], app(DocumentSettingsService::class)->enabledCurrencies($company->id), true)) {
            throw new DomainException('Choose an enabled transaction currency.');
        }
        Money::assertCurrencyRate($company->base_currency, $data['currency'], $data['exchange_rate']);

        $total = 0;
        $lines = [];
        foreach ($data['lines'] as $input) {
            $scope = $this->scopeLine($company, $input);
            $price = Money::fromDecimal($input['unit_price']);
            $subtotal = Money::multiply($price, Money::toDecimal($scope['quantity_units'], 4));
            if ($subtotal <= 0) {
                throw new DomainException('Each requested line must have a positive price and extended amount.');
            }
            $tax = isset($input['tax_code_id']) ? TaxCode::where('company_id', $company->id)->findOrFail($input['tax_code_id']) : null;
            if ($tax) {
                app(TaxCodeService::class)->assertUsable($tax, $date, 'bill');
            }
            $rate = $tax?->rate ?? '0.000000';
            $total = SupportedMinor::sum([$total, $subtotal, Money::multiply($subtotal, $rate)]);
            $lines[] = $scope + ['tax_code_id' => $tax?->id, 'unit_price_minor' => $price, 'tax_rate' => $rate];
        }
        $base = Money::baseAmount($total, $data['exchange_rate']);
        if ($base <= 0) {
            throw new DomainException('The requested total must be positive in the functional currency.');
        }

        return [$lines, $total, $base];
    }

    public function review(Company $company, User $actor, PurchaseRequest $request, bool $approve, ?string $note, bool $budgetAcknowledged = false, ?string $budgetReason = null, ?string $annualBudgetRevision = null): void
    {
        abort_unless($actor->hasPermission($company->id, 'procurement.approve'), 403);
        DB::transaction(function () use ($company, $actor, $request, $approve, $note, $budgetAcknowledged, $budgetReason, $annualBudgetRevision) {
            $annual = app(AnnualBudgetControl::class);
            if ($approve) {
                AnnualFinancialBudget::lockCompany($company->id);
            }
            $budget = app(ProjectPurchaseBudget::class);
            $project = $budget->lockProject($company->id, $request->project_id);
            $request = PurchaseRequest::where('company_id', $company->id)->lockForUpdate()->findOrFail($request->id);
            abort_if(! $request->requested_by || $request->requested_by === $actor->id, 403, 'A different user must review this requisition.');
            if ($request->status !== 'submitted') {
                throw new DomainException('This requisition has already been reviewed.');
            }
            $eligible = $actor->roles()->wherePivot('company_id', $company->id)
                ->whereHas('permissions', fn ($q) => $q->where('slug', 'procurement.approve'))->pluck('roles.id');
            $limit = DB::table('purchase_limits')->where('company_id', $company->id)->whereIn('role_id', $eligible)
                ->orderByDesc('limit_minor')->sharedLock()->value('limit_minor');
            if ($approve && ($limit === null || $request->base_total_minor > $limit)) {
                throw new DomainException('An independent approver with a sufficient configured approval limit is required.');
            }
            if ($approve) {
                $this->checkAmendment($request);
                $this->assertCostCode($company, $request);
            }
            if (! $approve && mb_strlen(trim($note ?? '')) < 8) {
                throw new DomainException('Explain the reason for declining this requisition.');
            }
            $exception = $approve ? $budget->authorize($company, $actor, $project, $request, 'review', $budgetAcknowledged, $budgetReason) : [];
            if ($approve) {
                $exception += $annual->authorizeRequest($company, $actor, $request, 'review', $budgetAcknowledged, $budgetReason, $annualBudgetRevision);
            }
            $status = $approve ? 'approved' : 'declined';
            $request->update(['status' => $status, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note,
                'review_limit_minor' => $approve ? $limit : null] + ($approve ? [] : ['claimed_order_id' => null]) + $exception);
            $this->audit->record('procurement.request_'.$status, $request, ['status' => 'submitted'],
                ['status' => $status, 'base_total_minor' => $request->base_total_minor, 'limit_minor' => $approve ? $limit : null],
                ['note' => $note], $company->id, $actor->id);
        }, 3);
    }

    public function issue(Company $company, User $actor, PurchaseRequest $request, bool $budgetAcknowledged = false, ?string $budgetReason = null, ?string $annualBudgetRevision = null): PurchaseOrder
    {
        abort_unless($actor->hasPermission($company->id, 'procurement.order'), 403);

        return DB::transaction(function () use ($company, $actor, $request, $budgetAcknowledged, $budgetReason, $annualBudgetRevision) {
            $annual = app(AnnualBudgetControl::class);
            AnnualFinancialBudget::lockCompany($company->id);
            $budget = app(ProjectPurchaseBudget::class);
            $project = $budget->lockProject($company->id, $request->project_id);
            $request = PurchaseRequest::where('company_id', $company->id)->lockForUpdate()->findOrFail($request->id);
            if ($request->status !== 'approved' || $request->order()->exists()) {
                throw new DomainException('Issue one purchase order from an independently approved requisition.');
            }
            if ($request->quote?->hasExpired($company->localNow()->toDateString())) {
                throw new DomainException('The selected quote has expired. Withdraw the requisition and obtain updated supplier terms before issuing a purchase order.');
            }
            $original = $this->checkAmendment($request);
            $this->assertCostCode($company, $request, $request->reviewed_at);
            $exception = $budget->authorize($company, $actor, $project, $request, 'issue', $budgetAcknowledged, $budgetReason);
            $exception += $annual->authorizeRequest($company, $actor, $request, 'issue', $budgetAcknowledged, $budgetReason, $annualBudgetRevision);
            if ($exception) {
                $request->update($exception);
            }
            $order = PurchaseOrder::create(['company_id' => $company->id, 'purchase_request_id' => $request->id,
                'number' => $this->numbers->next($company->id, 'purchase_order', 'PO-'),
                'issued_on' => $company->localNow()->toDateString(), 'issued_by' => $actor->id]);
            if ($original) {
                $original->update(['closed_at' => now(), 'closed_by' => $actor->id,
                    'close_reason' => 'Undelivered scope superseded by '.$order->number.'.']);
                $this->audit->record('procurement.order_amended', $original,
                    after: ['replacement_order_id' => $order->id, 'replacement_requisition_id' => $request->id,
                        'supplier_reference' => $request->amendment_reference], companyId: $company->id, userId: $actor->id);
            }
            $this->audit->record('procurement.order_issued', $order, after: ['number' => $order->number, 'requisition' => $request->number],
                companyId: $company->id, userId: $actor->id);

            return $order;
        }, 3);
    }

    public function withdraw(Company $company, User $actor, PurchaseRequest $request, string $reason): void
    {
        abort_unless($actor->hasPermission($company->id, 'procurement.order') && $request->company_id === $company->id, 403);
        $reason = trim($reason);
        if (mb_strlen($reason) < 8 || mb_strlen($reason) > 500) {
            throw new DomainException('Record a reason for withdrawing the requisition.');
        }
        DB::transaction(function () use ($company, $actor, $request, $reason) {
            AnnualFinancialBudget::lockCompany($company->id);
            app(ProjectPurchaseBudget::class)->lockProject($company->id, $request->project_id);
            $request = PurchaseRequest::where('company_id', $company->id)->lockForUpdate()->findOrFail($request->id);
            if (! in_array($request->status, ['submitted', 'approved'], true) || $request->order()->exists()) {
                throw new DomainException('Withdraw only requisitions without an issued order.');
            }
            $before = $request->status;
            $request->update(['status' => 'withdrawn', 'withdrawn_at' => now(), 'withdrawn_by' => $actor->id, 'withdrawal_reason' => $reason, 'claimed_order_id' => null]);
            $this->audit->record('procurement.request_withdrawn', $request, ['status' => $before], ['status' => 'withdrawn'],
                ['reason' => $reason], $company->id, $actor->id);
        }, 3);
    }

    public function close(Company $company, User $actor, PurchaseOrder $order, string $reason): void
    {
        abort_unless($actor->hasPermission($company->id, 'procurement.order'), 403);
        DB::transaction(function () use ($company, $actor, $order, $reason) {
            AnnualFinancialBudget::lockCompany($company->id);
            app(ProjectPurchaseBudget::class)->lockProject($company->id, $order->requisition->project_id);
            $order = PurchaseOrder::where('company_id', $company->id)->lockForUpdate()->findOrFail($order->id);
            if ($order->closed_at) {
                throw new DomainException('The purchase order is already closed for further receipts.');
            }
            if ($order->amendments()->where('company_id', $company->id)->whereNotNull('claimed_order_id')->exists()) {
                throw new DomainException('Withdraw the active amendment before closing the original order.');
            }
            $order->update(['closed_at' => now(), 'closed_by' => $actor->id, 'close_reason' => $reason]);
            $this->audit->record('procurement.order_closed', $order, after: ['closed' => true], meta: ['reason' => $reason],
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function amendmentBasis(PurchaseOrder $order): array
    {
        if ($order->closed_at) {
            throw new DomainException('Choose an open purchase order for an amendment.');
        }
        $terms = $order->requisition;
        $receipts = PurchaseReceiptLine::join('purchase_receipts as receipt', 'receipt.id', '=', 'purchase_receipt_lines.purchase_receipt_id')
            ->where('receipt.company_id', $order->company_id)->where('receipt.purchase_order_id', $order->id)->orderBy('purchase_receipt_lines.id')
            ->get(['purchase_receipt_lines.id', 'purchase_request_line_id', 'quantity_units', 'corrected_units', 'returned_units']);
        $confirmed = $receipts->groupBy('purchase_request_line_id')->map(fn ($rows) => SupportedMinor::sum($rows->map(fn ($row) => $row->confirmedUnits())));
        $lines = $terms->lines;
        $scope = $lines->map(fn ($line) => $line->only(['id', 'description', 'uom', 'quantity_units', 'unit_price_minor', 'tax_rate', 'tax_code_id', 'product_id', 'account_id']))->all();
        $basis = [$order->id, $terms->id, $terms->supplier_id, $terms->project_id, $terms->currency, $terms->exchange_rate,
            FinancialDimensions::recorded($terms), $scope, $receipts->toArray()];

        return ['sha256' => hash('sha256', json_encode($basis, JSON_THROW_ON_ERROR)), 'outstanding' => $lines->map(fn ($line) => [
            'id' => $line->id, 'description' => $line->description, 'uom' => $line->uom, 'unit_price' => Money::toDecimal($line->unit_price_minor),
            'units' => max(0, SupportedMinor::difference($line->quantity_units, $confirmed[$line->id] ?? 0)),
            'tax_code_id' => $line->tax_code_id, 'product_id' => $line->product_id, 'account_id' => $line->account_id,
        ])->filter(fn ($line) => $line['units'] > 0)->values()->all()];
    }

    private function checkAmendment(PurchaseRequest $request): ?PurchaseOrder
    {
        if (! $request->replaces_order_id) {
            return null;
        }
        $order = PurchaseOrder::where('company_id', $request->company_id)->lockForUpdate()->findOrFail($request->replaces_order_id);
        if ($request->claimed_order_id !== $order->id || ! hash_equals($request->amendment_basis, $this->amendmentBasis($order)['sha256'])) {
            throw new DomainException('The original order or its deliveries changed. Withdraw this amendment and prepare it against the current order.');
        }
        $company = Company::findOrFail($request->company_id);
        foreach ($request->lines()->whereNotNull('tax_code_id')->get(['tax_code_id', 'tax_rate']) as $line) {
            $tax = TaxCode::where('company_id', $company->id)->findOrFail($line->tax_code_id);
            app(TaxCodeService::class)->assertUsable($tax, $company->localNow()->toDateString(), 'bill');
            if ($tax->rate !== $line->tax_rate) {
                throw new DomainException('The purchase tax rate changed. Withdraw this amendment and prepare it with the current terms.');
            }
        }

        return $order;
    }

    public function receive(Company $company, User $actor, PurchaseOrder $order, array $data): PurchaseReceipt
    {
        abort_unless($actor->hasPermission($company->id, 'procurement.receive'), 403);

        return DB::transaction(function () use ($company, $actor, $order, $data) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $order = PurchaseOrder::where('company_id', $company->id)->lockForUpdate()->findOrFail($order->id);
            abort_if(! $order->issued_by || $order->issued_by === $actor->id, 403, 'A different user must confirm receipt.');
            if ($order->closed_at || $data['received_on'] < $order->issued_on->toDateString() || $data['received_on'] > $company->localNow()->toDateString()) {
                throw new DomainException('Choose an open order and a delivery date from order issue through today.');
            }
            $reference = trim($data['reference']);
            $referenceKey = self::referenceKey($reference);
            if ($order->receipts()->where('reference_key', $referenceKey)->lockForUpdate()->first(['id'])) {
                throw new DomainException('This delivery reference is already recorded on the order.');
            }
            $ordered = $order->requisition->lines()->get()->keyBy('id');
            $received = $this->receivedQuantities($order, lock: true);
            $lines = [];
            foreach ($data['lines'] as $input) {
                $line = $ordered->get($input['line_id']);
                $units = $this->quantity($input['quantity']);
                if (! $line || $units > $line->quantity_units - ($received[$line->id] ?? 0)) {
                    throw new DomainException('Delivery quantity exceeds the remaining amount on this order line.');
                }
                $lines[] = ['purchase_request_line_id' => $line->id, 'quantity_units' => $units];
            }
            $receipt = PurchaseReceipt::create(['company_id' => $company->id, 'purchase_order_id' => $order->id,
                'number' => $this->numbers->next($company->id, 'purchase_receipt', 'GRN-'), 'received_on' => $data['received_on'],
                'reference' => $reference, 'reference_key' => $referenceKey, 'received_by' => $actor->id]);
            $receipt->lines()->createMany($lines);
            $this->audit->record('procurement.receipt_recorded', $receipt, after: ['number' => $receipt->number, 'order' => $order->number,
                'lines' => $lines], companyId: $company->id, userId: $actor->id);

            return $receipt;
        }, 3);
    }

    public function receivedQuantities(PurchaseOrder $order, bool $lock = false): array
    {
        return PurchaseReceiptLine::join('purchase_receipts', 'purchase_receipts.id', '=', 'purchase_receipt_lines.purchase_receipt_id')
            ->where('purchase_receipts.purchase_order_id', $order->id)->where('purchase_receipts.company_id', $order->company_id)
            ->selectRaw('purchase_request_line_id, SUM('.PurchaseReceiptLine::confirmedQuantityExpression('purchase_receipt_lines').') AS received')
            ->groupBy('purchase_request_line_id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->pluck('received', 'purchase_request_line_id')->all();
    }

    public function quantity(string $input): int
    {
        if (! preg_match('/^\d{1,12}(?:\.\d{1,4})?$/D', $input) || ($units = Money::fromDecimal($input, 4)) <= 0) {
            throw new DomainException('Quantity must be positive with up to four decimal places.');
        }

        return $units;
    }

    public function detailAccounts(int $companyId): Builder
    {
        return Account::where('company_id', $companyId)->where('active', true)->whereIn('type', ['asset', 'expense', 'cost_of_sales'])
            ->where(fn ($query) => $query->whereNull('subtype')->orWhereNotIn('subtype', ['cash', 'bank', 'receivable', 'payable', 'tax']));
    }

    private function assertCostCode(Company $company, PurchaseRequest $requisition, ?\DateTimeInterface $approvedAt = null): void
    {
        $costOfSales = $requisition->lines()->whereHas('account', fn ($query) => $query->where('company_id', $company->id)
            ->where('type', 'cost_of_sales'))->exists();
        app(FinancialDimensions::class)->assertRequired($company->id, $requisition->project_id, $requisition->cost_code_id, $costOfSales, $approvedAt);
    }

    public static function referenceKey(string $reference): string
    {
        return hash('sha256', mb_strtolower(trim($reference)));
    }
}
