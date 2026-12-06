<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Contact;
use App\Models\OemLicense;
use App\Models\OemLicenseTerm;
use App\Models\Product;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OemLicenseRegister
{
    public function __construct(private AuditService $audit) {}

    public function canRecord(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'procurement.view') && $actor->hasPermission($company->id, 'procurement.request');
    }

    public function canReview(Company $company, User $actor, OemLicenseTerm $term): bool
    {
        return $term->status === 'pending' && $term->recorded_by && $term->recorded_by !== $actor->id
            && $actor->hasPermission($company->id, 'procurement.view') && $actor->hasPermission($company->id, 'procurement.approve');
    }

    public function register(Company $company, User $actor, array $data): OemLicense
    {
        abort_unless($this->canRecord($company, $actor), 403);

        return DB::transaction(function () use ($company, $actor, $data) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $supplier = Contact::where('company_id', $company->id)->whereIn('type', ['supplier', 'both'])->findOrFail($data['supplier_id']);
            $product = isset($data['product_id']) ? Product::where('company_id', $company->id)->where('active', true)->findOrFail($data['product_id']) : null;
            $project = isset($data['project_id']) ? Project::where('company_id', $company->id)->findOrFail($data['project_id']) : null;
            $reference = trim($data['entitlement_reference']);
            $key = ProcurementService::referenceKey($reference);
            if (OemLicense::where('company_id', $company->id)->where('supplier_id', $supplier->id)->where('reference_key', $key)->lockForUpdate()->first(['id'])) {
                throw new DomainException('This supplier entitlement is already in the register. Open it to record a renewal.');
            }
            $license = OemLicense::create([
                'company_id' => $company->id, 'supplier_id' => $supplier->id, 'product_id' => $product?->id, 'project_id' => $project?->id,
                'name' => trim($data['name']), 'entitlement_reference' => $reference, 'reference_key' => $key, 'created_by' => $actor->id,
            ]);
            $term = $license->terms()->create($this->termAttributes($license, $actor, $data) + ['kind' => 'initial', 'status' => 'approved']);
            $this->audit->record('procurement.license_registered', $license, after: ['term_id' => $term->id], companyId: $company->id, userId: $actor->id);

            return $license;
        }, 3);
    }

    public function submit(Company $company, User $actor, OemLicense $license, array $data): void
    {
        abort_unless($this->canRecord($company, $actor), 403);

        DB::transaction(function () use ($company, $actor, $license, $data) {
            $license = OemLicense::where('company_id', $company->id)->lockForUpdate()->findOrFail($license->id);
            if ($license->pendingTerm()->lockForUpdate()->first(['id'])) {
                throw new DomainException('Review the pending renewal before recording another one.');
            }
            $this->assertNextTerm($license, $data['starts_on']);
            $term = $license->terms()->create($this->termAttributes($license, $actor, $data) + ['kind' => 'renewal', 'status' => 'pending']);
            $this->audit->record('procurement.license_renewal_submitted', $term, after: ['license_id' => $license->id], companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function review(Company $company, User $actor, OemLicense $license, OemLicenseTerm $term, bool $approve, ?string $note): void
    {
        DB::transaction(function () use ($company, $actor, $license, $term, $approve, $note) {
            $license = OemLicense::where('company_id', $company->id)->lockForUpdate()->findOrFail($license->id);
            $term = $license->terms()->lockForUpdate()->findOrFail($term->id);
            abort_unless($this->canReview($company, $actor, $term), 403, 'A different procurement reviewer must review the pending renewal.');
            if ($approve) {
                $this->assertNextTerm($license, $term->starts_on->toDateString());
                if ($term->purchase_order_id) {
                    $this->linkedOrders($license)->findOrFail($term->purchase_order_id);
                }
            }
            $status = $approve ? 'approved' : 'declined';
            $term->update(['status' => $status, 'reviewed_by' => $actor->id, 'review_note' => $note, 'reviewed_at' => now()]);
            $this->audit->record('procurement.license_renewal_'.$status, $term, ['status' => 'pending'], ['status' => $status],
                companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    public function linkedOrders(OemLicense $license): Builder
    {
        return PurchaseOrder::where('company_id', $license->company_id)->whereHas('requisition', fn ($request) => $request
            ->where('status', 'approved')->where('supplier_id', $license->supplier_id)
            ->when($license->project_id, fn ($query, $project) => $query->where('project_id', $project))
            ->when($license->product_id, fn ($query, $product) => $query->whereHas('lines', fn ($line) => $line->where('product_id', $product))));
    }

    private function assertNextTerm(OemLicense $license, string $startsOn): void
    {
        $latestEnd = $license->terms()->where('status', 'approved')->orderByDesc('ends_on')->lockForUpdate()->first(['ends_on'])?->ends_on->toDateString();
        if (! $latestEnd || $startsOn <= $latestEnd) {
            throw new DomainException('A renewal must start after the last recorded term ends.');
        }
    }

    private function termAttributes(OemLicense $license, User $actor, array $data): array
    {
        $order = null;
        if (isset($data['purchase_order_number'])) {
            $order = $this->linkedOrders($license)->where('number', Str::upper(trim($data['purchase_order_number'])))->first(['id']);
            if (! $order) {
                throw new DomainException('Enter an issued purchase order that matches the licence supplier and any linked product or project.');
            }
        }
        $defaultNotice = CarbonImmutable::parse($data['ends_on'])->subDays(30)->toDateString();

        return ['purchase_order_id' => $order?->id, 'recorded_by' => $actor->id, 'evidence_reference' => trim($data['evidence_reference']),
            'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'], 'renew_by_on' => $data['renew_by_on'] ?? max($defaultNotice, $data['starts_on']),
            'seats' => $data['seats']];
    }
}
