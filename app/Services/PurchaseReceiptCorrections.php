<?php

namespace App\Services;

use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceiptCorrection;
use App\Models\PurchaseReceiptLine;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class PurchaseReceiptCorrections
{
    public function __construct(
        private ProcurementService $procurement,
        private ProcurementBillMatcher $matcher,
        private AuditService $audit,
    ) {}

    public function correctableUnits(PurchaseOrder $order, Collection $lines, array $matched, bool $lock = false): array
    {
        $stock = app(InventoryStockService::class)->receiptClaims($order->company_id)
            ->whereIn('purchase_receipt_line_id', $lines->modelKeys())->groupBy('purchase_receipt_line_id')
            ->selectRaw('purchase_receipt_line_id, '.InventoryStockService::NET_RECEIPT_UNITS.' AS units')
            ->when($lock, fn ($query) => $query->lockForUpdate())->pluck('units', 'purchase_receipt_line_id');

        return $lines->mapWithKeys(fn (PurchaseReceiptLine $line) => [
            $line->id => max(0, $line->confirmedUnits() - max($matched[$line->id] ?? 0, $stock[$line->id] ?? 0)),
        ])->all();
    }

    public function prepare(Company $company, User $actor, PurchaseOrder $order, array $data): void
    {
        abort_unless($actor->hasPermission($company->id, 'procurement.receive'), 403);
        $units = $this->procurement->quantity($data['quantity']);
        DB::transaction(function () use ($company, $actor, $order, $data, $units) {
            $order = $this->lockOrder($company, $order);
            abort_if(! $order->issued_by || $order->issued_by === $actor->id, 403, 'A different user must prepare the receipt correction.');
            $line = $this->lockLine($order, $data['line_id']);
            if (PurchaseReceiptCorrection::where('company_id', $company->id)->where('purchase_receipt_line_id', $line->id)
                ->where('status', 'pending')->lockForUpdate()->first(['id'])) {
                throw new DomainException('A correction for this receipt line is already awaiting review.');
            }
            $this->assertAvailable($order, $line, $units);
            $correction = PurchaseReceiptCorrection::create([
                'company_id' => $company->id, 'purchase_receipt_line_id' => $line->id, 'status' => 'pending', 'prepared_by' => $actor->id,
                'quantity_units' => $units, 'reference' => $data['reference'], 'reason' => $data['reason'],
            ]);
            $this->audit->record('procurement.receipt_correction_prepared', $correction, after: [
                'receipt' => $line->number, 'quantity_units' => $units, 'reference' => $correction->reference, 'reason' => $correction->reason,
            ], companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function review(Company $company, User $actor, PurchaseOrder $order, PurchaseReceiptCorrection $correction, bool $approve, ?string $note): void
    {
        abort_unless($actor->hasPermission($company->id, 'procurement.approve'), 403);
        DB::transaction(function () use ($company, $actor, $order, $correction, $approve, $note) {
            $order = $this->lockOrder($company, $order);
            $correction = PurchaseReceiptCorrection::where('company_id', $company->id)->lockForUpdate()->findOrFail($correction->id);
            $line = $this->lockLine($order, $correction->purchase_receipt_line_id);
            if ($correction->status !== 'pending') {
                throw new DomainException('This correction has already been reviewed.');
            }
            abort_unless($correction->canReview($actor, $line), 403, 'A reviewer independent of the delivery and correction must act.');
            $before = $line->confirmedUnits();
            if ($approve) {
                $this->assertAvailable($order, $line, $correction->quantity_units);
                $line->corrected_units += $correction->quantity_units;
                $line->save();
            }
            $status = $approve ? 'approved' : 'declined';
            $correction->update(['status' => $status, 'reviewed_at' => now(), 'reviewed_by' => $actor->id, 'review_note' => $note]);
            $this->audit->record('procurement.receipt_correction_'.$status, $correction, ['confirmed_units' => $before], [
                'receipt' => $line->number, 'confirmed_units' => $line->confirmedUnits(), 'review_note' => $note,
            ], companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    private function lockOrder(Company $company, PurchaseOrder $order): PurchaseOrder
    {
        Company::whereKey($company->id)->lockForUpdate()->firstOrFail();

        return PurchaseOrder::where('company_id', $company->id)->lockForUpdate()->findOrFail($order->id);
    }

    private function lockLine(PurchaseOrder $order, int $lineId): PurchaseReceiptLine
    {
        return $this->matcher->receivedRows($order)->where('purchase_receipt_lines.id', $lineId)->lockForUpdate()->firstOrFail();
    }

    private function assertAvailable(PurchaseOrder $order, PurchaseReceiptLine $line, int $units): void
    {
        $available = $this->correctableUnits($order, new Collection([$line]), $this->matcher->matchedQuantities($order, lock: true), lock: true);
        if ($units > $available[$line->id]) {
            throw new DomainException('The correction exceeds the receipt quantity available after bill matches and posted warehouse movements.');
        }
    }
}
