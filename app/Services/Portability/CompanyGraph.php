<?php

namespace App\Services\Portability;

use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Read-only dependency closure. Source identities are never local import instructions. */
final class CompanyGraph
{
    public const VAT_ACCOUNT_PATHS = ['tax' => ['account_id'], 'vat_posting' => ['account_id', 'detail_account_id']];

    private const CHILDREN = [
        'business_documents' => ['business_document_lines' => 'business_document_id', 'payment_allocations' => 'business_document_id'],
        'staff_expenses' => ['staff_expense_lines' => 'staff_expense_id'],
        'timesheets' => ['timesheet_lines' => 'timesheet_id'],
        'labour_allocations' => ['labour_project_costs' => 'labour_allocation_id'],
        'service_contracts' => ['contract_obligations' => 'service_contract_id'],
        'contract_amendments' => ['contract_amendment_lines' => 'contract_amendment_id'],
        'invoice_schedules' => ['invoice_occurrences' => 'invoice_schedule_id'],
        'supplier_recoveries' => ['supplier_recovery_settlements' => 'supplier_recovery_id'],
        'procurement_rfqs' => ['procurement_rfq_lines' => 'procurement_rfq_id', 'procurement_quotes' => 'procurement_rfq_id'],
        'procurement_quotes' => ['procurement_quote_lines' => 'procurement_quote_id'],
        'oem_licenses' => ['oem_license_terms' => 'oem_license_id'],
        'purchase_receipt_lines' => ['purchase_receipt_corrections' => 'purchase_receipt_line_id'],
        'purchase_bill_matches' => ['purchase_bill_match_orders' => 'purchase_bill_match_id', 'purchase_bill_match_lines' => 'purchase_bill_match_id'],
        'journal_entries' => ['journal_lines' => 'journal_entry_id'],
        'payments' => ['payment_allocations' => 'payment_id'],
        'bank_accounts' => ['bank_transactions' => 'bank_account_id', 'bank_reconciliations' => 'bank_account_id'],
        'bank_ledger_cutovers' => ['bank_cutover_allocations' => 'bank_ledger_cutover_id'],
        'accounting_periods' => ['close_checklist_items' => 'accounting_period_id'],
        'migration_jobs' => ['migration_items' => 'migration_job_id', 'migration_imports' => 'migration_job_id'],
        'payroll_runs' => ['payroll_lines' => 'payroll_run_id'],
        'deferred_tax_reviews' => ['deferred_tax_items' => 'deferred_tax_review_id'],
    ];

    public static function companyRef(Company $company): string
    {
        return 'companies:'.substr(hash('sha256', $company->id.'|'.$company->slug.'|'.$company->getRawOriginal('created_at')), 0, 32);
    }

    public function query(string $entity, int $company): Builder
    {
        if ($entity === 'actors') {
            return DB::table('users as actors')->whereIn('actors.id', DB::table('company_user')->where('company_id', $company)->select('user_id'))->select('actors.*');
        }
        if (! isset(PortableSchema::entities()[$entity])) {
            throw new DomainException('An unsupported record section was requested.');
        }
        $query = DB::table($entity)->select($entity.'.*');
        if ($entity === 'projects') {
            $query->selectRaw('EXISTS (SELECT 1 FROM project_change_orders AS changes WHERE changes.project_id = projects.id) AS has_project_changes');
            $query->selectRaw('EXISTS (SELECT 1 FROM service_contracts AS agreement WHERE agreement.project_id = projects.id) AS has_service_contract');
        }
        if ($entity === 'journal_entries') {
            $query->selectRaw('EXISTS (SELECT 1 FROM labour_allocations AS allocation JOIN journal_lines AS payroll ON payroll.id = allocation.source_line_id WHERE payroll.journal_entry_id = journal_entries.id) AS has_labour_allocation');
            $query->selectRaw("EXISTS (SELECT 1 FROM vat_remittance_reviews AS evidence WHERE evidence.company_id = journal_entries.company_id
                AND evidence.status = 'confirmed' AND (evidence.journal_entry_id = journal_entries.id OR evidence.journal_entry_id = journal_entries.reverses_entry_id)) AS has_vat_remittance");
        }
        if ($entity === 'fixed_assets') {
            $query->selectRaw('EXISTS (SELECT 1 FROM asset_custody_events AS custody WHERE custody.fixed_asset_id = fixed_assets.id) AS has_custody_history');
        }
        if ($entity === 'settings') {
            $query->where('encrypted', false)->whereIn('key', ['default_theme', 'pwa_name', 'menu_configuration', 'locale', 'timezone', 'document_defaults', 'document_enabled_currencies']);
        }
        if ($entity === 'companies') {
            return $query->where($entity.'.id', $company);
        }
        if ($entity === 'tax_regimes') {
            return $query->whereIn($entity.'.id', DB::table('tax_returns')->where('company_id', $company)->whereNotNull('tax_regime_id')->select('tax_regime_id'));
        }
        $owner = PortableSchema::entities()[$entity]['owner'] ?? null;
        if (is_array($owner)) {
            [$foreign, $parent] = $owner;

            return $query->whereIn($entity.'.'.$foreign, $this->query($parent, $company)->select($parent.'.id'));
        }

        return $query->where($entity.'.company_id', $company);
    }

    public function selection(Company $company, User $actor, string $scope, int $subject): array
    {
        $selected = $pending = [];
        $total = 0;
        $add = function (string $entity, array $ids) use (&$add, &$selected, &$pending, &$total, $company): void {
            $ids = array_values(array_unique(array_map('intval', array_filter($ids, fn ($id) => $id !== null && $id !== ''))));
            $new = array_values(array_filter($ids, fn ($id) => ! isset($selected[$entity][$id])));
            if ($new === []) {
                return;
            }
            if ($entity !== 'actors') {
                $owned = $this->query($entity, $company->id)->whereIn($entity.'.id', $new)->pluck($entity.'.id')->all();
                if (count($owned) !== count($new)) {
                    throw new DomainException('A referenced business record is missing or belongs to another company. Export was stopped.');
                }
            }
            foreach ($new as $id) {
                if (++$total > config('portability.max_records')) {
                    throw new DomainException('This selection is too large for a synchronous export. Choose a user scope or ask your operator for a managed archive.');
                }
                $selected[$entity][$id] = true;
                $pending[$entity][$id] = true;
            }
        };
        $add('companies', [$company->id]);
        if ($scope === 'company') {
            $payrollAllowed = $actor->hasPermission($company->id, 'payroll.view');
            $assetHistoryAllowed = $actor->hasPermission($company->id, 'assets.view');
            foreach (PortableSchema::entities() as $entity => $definition) {
                if (in_array($entity, ['companies', 'actors', 'tax_regimes'], true)) {
                    continue;
                }
                if (! $payrollAllowed && in_array($entity, ['employees', 'payroll_runs', 'payroll_lines'], true)) {
                    continue;
                }
                if (! $assetHistoryAllowed && $entity === 'asset_custody_events') {
                    continue;
                }
                if (in_array($entity, ['vat_remittance_reviews', 'current_tax_postings', 'current_tax_settlements', 'deferred_tax_reviews', 'deferred_tax_items'], true)
                    && ! $actor->hasPermission($company->id, 'tax.view')) {
                    continue;
                }
                $this->query($entity, $company->id)->select($entity.'.id')->orderBy($entity.'.id')->chunkById(250, function ($rows) use ($add, $entity) {
                    $add($entity, $rows->pluck('id')->all());
                }, $entity.'.id', 'id');
            }
        } else {
            $seeds = ['business_documents' => 'documents.view', 'quick_transactions' => 'transactions.view', 'payments' => 'payments.view',
                'journal_entries' => 'accounting.view', 'migration_jobs' => 'migration.view', 'currency_rates' => 'settings.manage'];
            foreach ($seeds as $entity => $permission) {
                if (! isset(PortableSchema::entities()[$entity]) || ($scope === 'own' && ! $actor->hasPermission($company->id, $permission))) {
                    continue;
                }
                $this->query($entity, $company->id)->select($entity.'.id')->where('created_by', $subject)->orderBy($entity.'.id')->chunkById(250, function ($rows) use ($add, $entity) {
                    $add($entity, $rows->pluck('id')->all());
                }, $entity.'.id', 'id');
            }
            $add('actors', [$subject]);
        }
        $started = microtime(true);
        while ($pending !== []) {
            $batch = $pending;
            $pending = [];
            foreach ($batch as $entity => $ids) {
                foreach (array_chunk(array_keys($ids), 250) as $chunk) {
                    $rows = $this->rawRows($entity, $company->id, $chunk, true);
                    $dependencies = [];
                    foreach ($rows as $raw) {
                        if ($scope !== 'company' && $entity === 'business_documents') {
                            unset($raw['service_contract_id']);
                        }
                        $data = PortableSchema::sanitize($entity, $raw);
                        if ($data === []) {
                            unset($selected[$entity][$raw['id']]);

                            continue;
                        }
                        foreach ($this->dependencies($entity, $data) as $table => $values) {
                            $dependencies[$table] = [...($dependencies[$table] ?? []), ...$values];
                        }
                    }
                    foreach ($dependencies as $table => $values) {
                        $add($table, $values);
                    }
                    foreach (self::CHILDREN[$entity] ?? [] as $child => $foreign) {
                        // Bank master data is a document dependency; a creator-scoped document
                        // must not cause an unrelated complete bank register to be exported.
                        if ($scope !== 'company' && $entity === 'bank_accounts') {
                            continue;
                        }
                        if (isset(PortableSchema::entities()[$child])) {
                            $add($child, $this->query($child, $company->id)->whereIn($foreign, $chunk)->pluck('id')->all());
                        }
                    }
                    if (in_array($entity, ['business_documents', 'quick_transactions'], true)) {
                        $model = $entity === 'business_documents' ? 'App\\Models\\BusinessDocument' : 'App\\Models\\QuickTransaction';
                        $add('attachments', $this->query('attachments', $company->id)->where('attachable_type', $model)->whereIn('attachable_id', $chunk)->pluck('id')->all());
                        $source = $entity === 'business_documents' ? ['business_document'] : ['quick_transaction', 'quick_transaction_reversal'];
                        $add('journal_entries', $this->query('journal_entries', $company->id)->whereIn('source_type', $source)->whereIn('source_id', $chunk)->pluck('id')->all());
                    }
                    if ($entity === 'business_documents') {
                        $add('business_documents', $this->query('business_documents', $company->id)
                            ->where(fn ($q) => $q->whereIn('source_document_id', $chunk)->orWhereIn('converted_from_document_id', $chunk))->pluck('id')->all());
                        $add('supplier_recoveries', $this->query('supplier_recoveries', $company->id)->whereIn('business_document_id', $chunk)->pluck('id')->all());
                        $add('supplier_recovery_settlements', $this->query('supplier_recovery_settlements', $company->id)
                            ->whereIn('target_bill_id', $chunk)->where('status', 'posted')->pluck('id')->all());
                        $consolidated = $this->query('purchase_bill_matches', $company->id)->whereIn('business_document_id', $chunk)
                            ->whereExists(fn ($query) => $query->selectRaw('1')->from('purchase_bill_match_orders as allocation')
                                ->whereColumn('allocation.company_id', 'purchase_bill_matches.company_id')
                                ->whereColumn('allocation.purchase_bill_match_id', 'purchase_bill_matches.id'));
                        $add('purchase_bill_matches', (clone $consolidated)->pluck('id')->all());
                        $add('inventory_bill_allocations', $this->query('inventory_bill_allocations', $company->id)
                            ->whereIn('inventory_bill_allocations.business_document_id', $consolidated->select('business_document_id'))->pluck('inventory_bill_allocations.id')->all());
                    }
                    if ($entity === 'fixed_assets') {
                        $add('journal_entries', $this->query('journal_entries', $company->id)->where(fn ($q) => $q->whereIn('source_type', ['fixed_asset_acquisition', 'fixed_asset_disposal'])->whereIn('source_id', $chunk)->orWhere(fn ($depr) => $depr->where('source_type', 'fixed_asset_depreciation')->where(function ($ids) use ($chunk) {
                            foreach ($chunk as $id) {
                                $ids->orWhereBetween('source_id', [$id * 1000000, ($id + 1) * 1000000 - 1]);
                            }
                        })))->pluck('id')->all());
                    }
                    if ($entity === 'payments') {
                        $add('journal_entries', $this->query('journal_entries', $company->id)->where('source_type', 'payment')->whereIn('source_id', $chunk)->pluck('id')->all());
                    }
                    if (microtime(true) - $started > config('portability.max_seconds')) {
                        throw new DomainException('Export planning reached its work limit. Choose a narrower scope.');
                    }
                }
            }
        }
        ksort($selected);
        foreach ($selected as &$ids) {
            ksort($ids);
        }

        return $selected;
    }

    public function rawRows(string $entity, int $company, array $ids, bool $dependencyOnly = false): array
    {
        $query = $this->query($entity, $company)->whereIn($entity.'.id', $ids)->orderBy($entity.'.id');
        if ($dependencyOnly && $entity === 'business_documents') {
            $query->select(array_map(fn ($field) => $entity.'.'.$field, ['id', ...PortableSchema::entities()[$entity]['fields'], 'metadata', 'presentation', 'signature_confirmation']));
        }
        $rows = $query->get()->map(fn ($row) => (array) $row)->all();
        if ($entity === 'actors') {
            $found = array_column($rows, 'id');
            foreach (array_diff($ids, $found) as $id) {
                $rows[] = ['id' => $id, 'name' => 'Former company participant', 'display_name' => null];
            }
        }

        return $rows;
    }

    private function dependencies(string $entity, array $row): array
    {
        $result = [];
        if ($entity === 'journal_entries' && ($row['source_type'] ?? '') === 'fixed_asset_depreciation') {
            $row['source_id'] = intdiv((int) $row['source_id'], 1000000);
        }
        foreach (PortableSchema::entities()[$entity]['refs'] ?? [] as $field => $target) {
            if (isset($row[$field])) {
                $result[$target][] = $row[$field];
            }
        }
        foreach ($this->nestedReferences($entity, $row) as [$table, $id]) {
            if ($id !== null && $id !== '') {
                $result[$table][] = $id;
            }
        }
        foreach (['source', 'attachable', 'matched', 'auditable'] as $kind) {
            $target = $this->morph($row[$kind.'_type'] ?? null);
            if ($target && ! empty($row[$kind.'_id'])) {
                $result[$target][] = $row[$kind.'_id'];
            }
        }

        return $result;
    }

    private function nestedReferences(string $entity, array $row): array
    {
        $refs = [];
        if ($entity === 'business_document_lines') {
            foreach (self::VAT_ACCOUNT_PATHS as $key => $fields) {
                foreach ($fields as $field) {
                    if (isset($row['metadata'][$key][$field])) {
                        $refs[] = ['accounts', $row['metadata'][$key][$field]];
                    }
                }
            }
        }
        if ($entity === 'business_documents') {
            $config = $row['presentation'] ?? [];
            foreach ($config['bank_account_ids'] ?? [] as $id) {
                $refs[] = ['bank_accounts', $id];
            }
            foreach ($config['signatory_ids'] ?? [] as $id) {
                $refs[] = ['signatories', $id];
            }
            if (! empty($config['template_id'])) {
                $refs[] = ['document_templates', $config['template_id']];
            }
            foreach (['base_details', 'detail_subtotals'] as $key) {
                foreach (array_keys($row['metadata'][$key] ?? []) as $id) {
                    $refs[] = ['accounts', $id];
                }
            }
            foreach (['account_id' => 'accounts', 'tax_code_id' => 'tax_codes'] as $field => $table) {
                if (! empty($row['metadata']['document_adjustments']['input'][$field])) {
                    $refs[] = [$table, $row['metadata']['document_adjustments']['input'][$field]];
                }
            }
            if (! empty($row['metadata']['approval']['user_id'])) {
                $refs[] = ['actors', $row['metadata']['approval']['user_id']];
            }
            if (! empty($row['metadata']['duplicated_from_document_id'])) {
                $refs[] = ['business_documents', $row['metadata']['duplicated_from_document_id']];
            }
            if (! empty($row['signature_confirmation']['user_id'])) {
                $refs[] = ['actors', $row['signature_confirmation']['user_id']];
            }
            // Frozen presentation records can legitimately outlive deleted/inactive masters.
            // Their nested IDs are provenance, not active references required for reproduction.
        }
        if ($entity === 'settings' && ($row['key'] ?? '') === 'document_defaults') {
            $config = $row['value'] ?? [];
            if (is_array($config)) {
                foreach ($config['bank_account_ids'] ?? [] as $id) {
                    $refs[] = ['bank_accounts', $id];
                }
                foreach ($config['signatory_ids'] ?? [] as $id) {
                    $refs[] = ['signatories', $id];
                }
                if (! empty($config['template_id'])) {
                    $refs[] = ['document_templates', $config['template_id']];
                }
                if (! empty($config['default_tax_code_id'])) {
                    $refs[] = ['tax_codes', $config['default_tax_code_id']];
                }
            }
        }

        return $refs;
    }

    public function morph(?string $type): ?string
    {
        return match ($type) {
            'business_document', 'App\\Models\\BusinessDocument' => 'business_documents',
            'quick_transaction', 'quick_transaction_reversal', 'App\\Models\\QuickTransaction' => 'quick_transactions',
            'staff_expense', 'App\\Models\\StaffExpense' => 'staff_expenses',
            'App\\Models\\Timesheet' => 'timesheets',
            'labour_allocation', 'labour_allocation_reversal', 'App\\Models\\LabourAllocation' => 'labour_allocations',
            'App\\Models\\ServiceContract' => 'service_contracts',
            'App\\Models\\ContractAmendment' => 'contract_amendments',
            'App\\Models\\InvoiceSchedule' => 'invoice_schedules',
            'contract_recognition' => 'contract_movements',
            'App\\Models\\SupplierRecovery' => 'supplier_recoveries',
            'supplier_recovery_settlement', 'App\\Models\\SupplierRecoverySettlement' => 'supplier_recovery_settlements',
            'App\\Models\\ProcurementRfq' => 'procurement_rfqs',
            'App\\Models\\ProcurementQuote' => 'procurement_quotes',
            'App\\Models\\OemLicense' => 'oem_licenses',
            'App\\Models\\OemLicenseTerm' => 'oem_license_terms',
            'App\\Models\\ProjectChangeOrder' => 'project_change_orders',
            'App\\Models\\PurchaseReceiptCorrection' => 'purchase_receipt_corrections',
            'payment', 'App\\Models\\Payment' => 'payments', 'migration_job', 'App\\Models\\MigrationJob' => 'migration_jobs',
            'journal_reversal', 'bank_transfer_reversal', 'App\\Models\\JournalEntry' => 'journal_entries',
            'journal_line' => 'journal_lines', 'App\\Models\\BankTransaction' => 'bank_transactions',
            'withholding_remittance', 'App\\Models\\WithholdingRemittance' => 'withholding_remittances',
            'App\\Models\\WithholdingRule' => 'withholding_rules', 'App\\Models\\WithholdingEntry' => 'withholding_entries',
            'inventory_operation', 'App\\Models\\InventoryOperation' => 'inventory_operations',
            'App\\Models\\InventoryDispatch' => 'inventory_dispatches',
            'inventory_dispatch_release' => 'inventory_dispatch_releases',
            'inventory_nrv_review', 'App\\Models\\InventoryNrvReview' => 'inventory_nrv_reviews',
            'App\\Models\\InventoryAccountingPolicy' => 'inventory_accounting_policies',
            'App\\Models\\CostCode' => 'cost_codes', 'App\\Models\\FinancialBudgetVersion' => 'financial_budget_versions',
            'App\\Models\\Contact' => 'contacts', 'App\\Models\\Project' => 'projects', 'fixed_asset_acquisition','fixed_asset_disposal','fixed_asset_depreciation','App\\Models\\FixedAsset' => 'fixed_assets',
            'software_recognition', 'App\\Models\\SoftwareIntangible' => 'software_intangibles',
            'software_amortisation' => 'software_amortisations',
            'software_impairment', 'software_impairment_reversal', 'software_disposal' => 'software_asset_actions',
            'lease_recognition', 'App\\Models\\CompanyLease' => 'company_leases',
            'lease_accrual' => 'lease_accruals',
            'lease_payment' => 'lease_payments',
            default => null,
        };
    }

    public function portable(string $entity, array $raw, Company $company): array
    {
        $row = PortableSchema::sanitize($entity, $raw);
        if ($row === []) {
            return [];
        }
        $id = $row['id'] ?? $raw['id'];
        unset($row['id'], $row['company_id']);
        foreach (PortableSchema::entities()[$entity]['refs'] ?? [] as $field => $target) {
            if (isset($row[$field])) {
                $row[$field] = $target.':'.$row[$field];
            }
        }
        if ($entity === 'journal_entries' && ($row['source_type'] ?? '') === 'fixed_asset_depreciation') {
            $row['source_id'] = intdiv((int) $row['source_id'], 1000000);
            $row['metadata']['depreciation_period'] = substr((string) $raw['entry_date'], 0, 7);
        }
        foreach (['source', 'attachable', 'matched', 'auditable'] as $kind) {
            if (isset($row[$kind.'_id'])) {
                $target = $this->morph($row[$kind.'_type'] ?? null);
                $row[$kind.'_id'] = $target ? $target.':'.$row[$kind.'_id'] : 'source:'.hash('sha256', ($row[$kind.'_type'] ?? '').'|'.$row[$kind.'_id']);
            }
        }
        $this->mapNested($entity, $row);

        return ['ref' => $entity === 'companies' ? self::companyRef($company) : $entity.':'.$id, 'company_ref' => self::companyRef($company)] + $row;
    }

    private function mapNested(string $entity, array &$row): void
    {
        if ($entity === 'business_document_lines') {
            foreach (self::VAT_ACCOUNT_PATHS as $key => $fields) {
                foreach ($fields as $field) {
                    if (isset($row['metadata'][$key][$field])) {
                        $row['metadata'][$key][$field] = 'accounts:'.$row['metadata'][$key][$field];
                    }
                }
            }
        }
        $mapConfig = function (array &$config): void {
            foreach (['bank_account_ids' => 'bank_accounts', 'signatory_ids' => 'signatories'] as $field => $target) {
                if (isset($config[$field])) {
                    $config[$field] = array_map(fn ($id) => $target.':'.$id, $config[$field]);
                }
            }
            foreach (['template_id' => 'document_templates', 'default_tax_code_id' => 'tax_codes'] as $field => $target) {
                if (isset($config[$field])) {
                    $config[$field] = $target.':'.$config[$field];
                }
            }
        };
        if ($entity === 'settings' && ($row['key'] ?? '') === 'document_defaults' && is_array($row['value'] ?? null)) {
            $mapConfig($row['value']);
        }
        if ($entity !== 'business_documents') {
            return;
        }
        if (is_array($row['presentation'] ?? null)) {
            $mapConfig($row['presentation']);
        }
        foreach (['account_id' => 'accounts', 'tax_code_id' => 'tax_codes'] as $field => $table) {
            if (isset($row['metadata']['document_adjustments']['input'][$field])) {
                $row['metadata']['document_adjustments']['input'][$field] = $table.':'.$row['metadata']['document_adjustments']['input'][$field];
            }
        }
        if (isset($row['metadata']['approval']['user_id'])) {
            $row['metadata']['approval']['user_id'] = 'actors:'.$row['metadata']['approval']['user_id'];
        }
        foreach (['base_details', 'detail_subtotals'] as $key) {
            if (is_array($row['metadata'][$key] ?? null)) {
                $mapped = [];
                foreach ($row['metadata'][$key] as $id => $minor) {
                    $mapped['accounts:'.$id] = $minor;
                }
                $row['metadata'][$key] = $mapped;
            }
        }
        if (isset($row['metadata']['duplicated_from_document_id'])) {
            $row['metadata']['duplicated_from_document_id'] = 'business_documents:'.$row['metadata']['duplicated_from_document_id'];
        }
        if (isset($row['signature_confirmation']['user_id'])) {
            $row['signature_confirmation']['user_id'] = 'actors:'.$row['signature_confirmation']['user_id'];
        }
        if (isset($row['signature_confirmation']['signatory']['id'])) {
            $row['signature_confirmation']['signatory']['id'] = 'signatories:'.$row['signature_confirmation']['signatory']['id'];
        }
        if (isset($row['presentation_snapshot']['template']['id'])) {
            $row['presentation_snapshot']['template']['id'] = 'document_templates:'.$row['presentation_snapshot']['template']['id'];
        }
        foreach (['banks' => 'bank_accounts', 'signatories' => 'signatories'] as $key => $table) {
            foreach ($row['presentation_snapshot'][$key] ?? [] as $i => $record) {
                if (isset($record['id'])) {
                    $row['presentation_snapshot'][$key][$i]['id'] = $table.':'.$record['id'];
                }
            }
        }
    }
}
