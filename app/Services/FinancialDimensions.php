<?php

namespace App\Services;

use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\CostCentre;
use App\Models\CostCode;
use App\Models\Department;
use App\Models\PurchaseOrder;
use App\Models\Setting;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class FinancialDimensions
{
    private const REQUIRED = 'require_project_cost_codes';

    public const FIELDS = ['department_id', 'cost_centre_id', 'cost_code_id'];

    private const CATALOG = [
        'department' => Department::class, 'cost_centre' => CostCentre::class, 'cost_code' => CostCode::class,
    ];

    public function attributes(int $companyId, array $input, bool $active = true): array
    {
        $values = [];
        foreach (self::CATALOG as $kind => $model) {
            $field = $kind.'_id';
            $id = $input[$field] ?? null;
            if ($id === null || $id === '') {
                $values[$field] = null;

                continue;
            }
            $entity = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                ? $model::where('company_id', $companyId)->when($active, fn ($q) => $q->where('active', true))->find($id) : null;
            if (! $entity) {
                throw new DomainException('Choose a valid '.str_replace('_', ' ', $kind).' from the active company.');
            }
            $values[$field] = (int) $entity->id;
        }

        return $values;
    }

    public function options(int $companyId, ?Model $existing = null, bool $includeArchived = false): array
    {
        $options = [];
        foreach (self::CATALOG as $kind => $model) {
            $id = $existing?->getAttribute($kind.'_id');
            $options[$kind] = $model::where('company_id', $companyId)
                ->when(! $includeArchived, fn ($query) => $query->where(fn ($q) => $q->where('active', true)->when($id, fn ($q) => $q->orWhere('id', $id))))
                ->orderBy('code')->orderBy('name')->get(['id', 'code', 'name', 'active']);
        }

        return $options;
    }

    public function saveCatalog(Company $company, User $actor, string $kind, ?int $id, array $data): Model
    {
        abort_unless(app(FinanceReviewSettings::class)->canManage($company, $actor), 403);
        $class = self::CATALOG[$kind] ?? throw new DomainException('Choose a supported cost classification.');

        return DB::transaction(function () use ($company, $actor, $class, $id, $data, $kind) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $entry = $id ? $class::where('company_id', $company->id)->lockForUpdate()->findOrFail($id) : new $class(['company_id' => $company->id]);
            $code = strtoupper(trim($data['code']));
            if ($entry->exists && $entry->code && strtoupper($entry->code) !== $code) {
                throw new DomainException('Keep the original classification code. Create a new entry for a different code.');
            }
            if ($class::where('company_id', $company->id)->whereRaw('UPPER(code) = ?', [$code])->when($id, fn ($query) => $query->whereKeyNot($id))->exists()) {
                throw new DomainException('That classification code already exists for this company.');
            }
            $before = $entry->only(['code', 'name', 'active']);
            $entry->fill(['code' => $entry->code ?: $code, 'name' => $data['name'], 'active' => $data['active']])->save();
            app(AuditService::class)->record('financial_dimensions.'.$kind.'_saved', $entry, $before, $entry->only(array_keys($before)),
                companyId: $company->id, userId: $actor->id);

            return $entry;
        }, 3);
    }

    public function policy(int $companyId, bool $lock = false): ?Setting
    {
        return Setting::where('company_id', $companyId)->where('key', self::REQUIRED)->where('value', '1')
            ->when($lock, fn ($query) => $query->sharedLock())->first();
    }

    public function requireCodes(Company $company, User $actor, bool $required): void
    {
        abort_unless(app(FinanceReviewSettings::class)->canManage($company, $actor), 403);
        DB::transaction(function () use ($company, $actor, $required) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $before = $this->policy($company->id, lock: true) !== null;
            if ($before !== $required) {
                app(SettingService::class)->set($company->id, 'accounting', self::REQUIRED, $required ? '1' : '0');
                app(AuditService::class)->record('financial_dimensions.project_code_policy', $company, ['required' => $before],
                    ['required' => $required], companyId: $company->id, userId: $actor->id);
            }
        }, 3);
    }

    public function assertRequired(int $companyId, ?int $projectId, ?int $code, bool $costOfSales, ?\DateTimeInterface $approvedAt = null): void
    {
        $policy = $this->policy($companyId, lock: true);
        if (! $policy || ($approvedAt && $approvedAt < $policy->updated_at)) {
            return;
        }
        if (($costOfSales && ! $projectId) || (($costOfSales || $projectId) && ! $code)) {
            throw new DomainException('Select a project and a cost code before posting project or cost-of-sales work.');
        }
    }

    public function approvedPurchase(BusinessDocument $bill): ?\DateTimeInterface
    {
        return PurchaseOrder::where('purchase_orders.company_id', $bill->company_id)
            ->join('purchase_receipts as receipts', 'receipts.purchase_order_id', '=', 'purchase_orders.id')
            ->join('purchase_receipt_lines as delivered', 'delivered.purchase_receipt_id', '=', 'receipts.id')
            ->join('purchase_bill_match_lines as claim', 'claim.purchase_receipt_line_id', '=', 'delivered.id')
            ->join('purchase_bill_matches as matched', 'matched.id', '=', 'claim.purchase_bill_match_id')
            ->where('matched.company_id', $bill->company_id)->where('matched.business_document_id', $bill->id)
            ->where('receipts.company_id', $bill->company_id)->whereNotNull('matched.active_invoice_key')
            ->orderByDesc('purchase_orders.created_at')->first(['purchase_orders.created_at'])?->created_at;
    }

    public static function recorded(Model $model): array
    {
        return array_filter($model->only(self::FIELDS), fn ($value) => $value !== null);
    }

    public function labels(Model $source): array
    {
        $labels = [];
        foreach (self::CATALOG as $kind => $model) {
            if (($id = $source->getAttribute($kind.'_id')) !== null) {
                $entry = $model::where('company_id', $source->company_id)->find($id, ['code', 'name']);
                if ($entry) {
                    $labels[$kind] = $entry->code ? $entry->code.' · '.$entry->name : $entry->name;
                }
            }
        }

        return $labels;
    }

    public function forDraft(int $companyId, array $input, ?Model $previous = null): array
    {
        $selected = [];
        foreach (self::FIELDS as $field) {
            $id = array_key_exists($field, $input) ? $input[$field] : $previous?->getAttribute($field);
            $old = $previous?->getAttribute($field);
            $values = $this->attributes($companyId, [$field => $id], active: (string) $id !== (string) $old);
            $selected[$field] = $values[$field];
        }

        return $selected;
    }
}
