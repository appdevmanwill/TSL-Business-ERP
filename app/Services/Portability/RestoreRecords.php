<?php

namespace App\Services\Portability;

use App\Models\Account;
use App\Models\AssetPolicy;
use App\Models\BankAccount;
use App\Models\Branch;
use App\Models\BusinessDocument;
use App\Models\BusinessDocumentLine;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CostCentre;
use App\Models\Department;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\MigrationJob;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PortabilityArtifact;
use App\Models\Product;
use App\Models\Project;
use App\Models\QuickTransaction;
use App\Models\TaxCode;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AttachmentService;
use App\Services\DocumentService;
use App\Services\JournalService;
use App\Services\MigrationStudioService;
use App\Services\Money;
use App\Services\ProjectService;
use App\Services\SequenceService;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/** Finite restore adapters. Security/server configuration and permission grants have no adapter. */
final class RestoreRecords
{
    private const MODELS = ['accounts' => Account::class, 'contacts' => Contact::class,
        'projects' => Project::class, 'asset_policies' => AssetPolicy::class, 'tax_codes' => TaxCode::class, 'bank_accounts' => BankAccount::class,
        'products' => Product::class, 'warehouses' => Warehouse::class, 'branches' => Branch::class,
        'departments' => Department::class, 'cost_centres' => CostCentre::class,
        'business_documents' => BusinessDocument::class, 'business_document_lines' => BusinessDocumentLine::class,
        'payments' => Payment::class, 'payment_allocations' => PaymentAllocation::class,
        'quick_transactions' => QuickTransaction::class, 'fixed_assets' => FixedAsset::class];

    public function units(Company $company, User $actor, string $mode, array $manifest, array $rows, array $choices): array
    {
        $new = [];
        $bankLedgers = [];
        $children = $this->children($rows);
        $sourceJournals = [];
        foreach ($rows as $ref => $item) {
            if ($item['entity'] === 'journal_entries' && isset($item['record']['source_id'])) {
                $sourceJournals[$item['record']['source_id']][] = $ref;
            }
        }
        foreach ($choices as $ref => $choice) {
            $item = $rows[$ref] ?? throw new DomainException('A selected source is absent from the package.');
            $entity = $item['entity'];
            if ($choice === 'skip') {
                continue;
            }
            if ($choice !== 'new') {
                $this->target($company, $entity, $choice, $item['record']);

                continue;
            }
            $allowed = in_array($entity, RestoreMapping::MASTER_ENTITIES, true)
                || ($mode === 'historical' && in_array($entity, RestoreMapping::HISTORY_ENTITIES, true))
                || ($mode === 'drafts' && in_array($entity, ['business_documents', 'business_document_lines', 'attachments'], true));
            if (! $allowed) {
                throw new DomainException('This record is not supported in the selected import mode: '.$entity.'. Map it to existing data or skip it.');
            }
            if ($entity === 'products' && ! empty($item['record']['specific_costing'])) {
                throw new DomainException('Use a managed backup to recover this SKU with its individually costed stock history.');
            }
            if ($entity === 'journal_lines' && isset($item['record']['native_currency'])) {
                throw new DomainException('Use a managed backup to recover foreign-bank ledger history. Business ZIP restore cannot preserve these movements.');
            }
            if ($entity === 'journal_lines' && in_array($rows[$item['record']['account_id']]['record']['subtype'] ?? null,
                [...array_column(\App\Services\SoftwareIntangibles::ACCOUNT_ROLES, 0), ...\App\Services\SoftwareAssetLifecycle::IMPAIRMENT_SUBTYPES,
                    ...array_column(\App\Services\LeaseAccounting::ACCOUNT_ROLES, 0)], true)) {
                throw new DomainException('Use a managed backup to recover software or lease ledgers with their recognition history.');
            }
            if ($entity === 'projects' && (! empty($item['record']['has_project_changes']) || isset($children['project_change_orders'][$ref]))) {
                throw new DomainException('Use a managed backup to restore this project with its original terms and change order history.');
            }
            if ($entity === 'projects' && ! empty($item['record']['has_service_contract'])) {
                throw new DomainException('Use a managed backup to recover this project with its service contract.');
            }
            if ($entity === 'fixed_assets' && (! empty($item['record']['has_custody_history']) || isset($children['asset_custody_events'][$ref]))) {
                throw new DomainException('Use a managed backup to recover this asset with its equipment custody history.');
            }
            if (($entity === 'accounts' && ($item['record']['subtype'] ?? null) === 'staff_advance')
                || ($entity === 'journal_entries' && ($item['record']['source_type'] ?? null) === 'staff_expense')
                || ($entity === 'attachments' && ($item['record']['attachable_type'] ?? null) === 'App\\Models\\StaffExpense')) {
                throw new DomainException('Use a managed backup to recover staff expense records with their approval and advance history.');
            }
            if ($entity === 'attachments' && ($item['record']['attachable_type'] ?? null) === 'App\\Models\\ProcurementQuote') {
                throw new DomainException('Use a managed backup to recover supplier quotes with their selection and evidence.');
            }
            if (in_array($entity, ['business_documents', 'quick_transactions', 'journal_lines'], true)
                && (isset($item['record']['cost_code_id']) || isset($item['record']['department_id']) || isset($item['record']['cost_centre_id']))) {
                throw new DomainException('Use a managed backup to recover these classified records. Business ZIP restore cannot preserve their cost dimensions.');
            }
            if (($entity === 'payment_allocations' && isset($item['record']['withholding_minor']))
                || in_array($entity, ['withholding_remittance_items', 'withholding_remittance_returns', 'withholding_remittance_return_items'], true)
                || ($entity === 'journal_entries' && in_array($item['record']['source_type'] ?? null,
                    ['withholding_remittance', \App\Services\WithholdingRemittanceReturns::SOURCE], true))) {
                throw new DomainException('Use a managed backup to recover withholding history. Business ZIP restore cannot preserve its tax evidence.');
            }
            if (in_array($entity, ['current_tax_postings', 'current_tax_settlements'], true)
                || ($entity === 'journal_entries' && in_array($item['record']['source_type'] ?? null,
                    ['current_tax_provision', 'current_tax_reversal', 'current_tax_settlement', 'current_tax_settlement_reversal'], true))) {
                throw new DomainException('Use a managed backup to recover current tax reviews with their journal and calculation history.');
            }
            if (in_array($entity, ['deferred_tax_reviews', 'deferred_tax_items'], true)
                || ($entity === 'journal_entries' && ($item['record']['source_type'] ?? null) === 'deferred_tax_adjustment')) {
                throw new DomainException('Use a managed backup to recover deferred tax workpapers, approvals and journals together.');
            }
            if ($entity === 'business_documents' && isset($item['record']['inventory_supplier_return_id'])) {
                throw new DomainException('Use a managed backup to recover linked supplier credits with their stock and bill histories.');
            }
            if (($entity === 'business_document_lines' && isset($item['record']['source_line_id']))
                || ($mode === 'historical' && $entity === 'business_documents'
                    && ($item['record']['metadata']['document_adjustments']['input']['tax_mode'] ?? null) === 'line')) {
                throw new DomainException('Use a managed backup to recover posted line VAT and linked credit provenance.');
            }
            if ($entity === 'business_documents' && isset($item['record']['metadata']['procurement_reference'])) {
                throw new DomainException('Use a managed backup to recover purchase matching history. Business ZIP restore cannot preserve its delivery claims.');
            }
            if ($entity === 'journal_lines' && isset($item['record']['purchase_bill_match_order_id'])) {
                throw new DomainException('Use a managed backup to recover journal line allocations with their supplier invoice and order history.');
            }
            if (($entity === 'business_documents' && (! empty($item['record']['metadata']['contract_billing']) || isset($item['record']['service_contract_id'])))
                || in_array($entity, ['contract_fulfilment_reviews', 'contract_advance_reviews'], true)
                || ($entity === 'contract_accounting_policies' && isset($item['record']['fulfilment_account_id']))
                || ($entity === 'journal_entries' && in_array($item['record']['source_type'] ?? null, ['contract_recognition', 'contract_fulfilment', 'contract_advance'], true))) {
                throw new DomainException('Use a managed backup to recover service contract billing and recognition history.');
            }
            if (($entity === 'bank_accounts' && isset($item['record']['ledger_opened_on']))
                || in_array($entity, ['bank_ledger_cutovers', 'bank_cutover_allocations'], true)
                || ($entity === 'journal_entries' && ($item['record']['source_type'] ?? null) === \App\Services\BankLedgerCutovers::SOURCE)) {
                throw new DomainException('Use a managed backup to recover the reviewed bank opening and its ledger history.');
            }
            if ($entity === 'bank_statement_match_lines' || ($entity === 'bank_transactions'
                && ($item['record']['matched_type'] ?? null) === \App\Services\BankStatementMatching::GROUP)) {
                throw new DomainException('Use a managed backup to recover grouped statement matches and their posted journal links.');
            }
            if ($entity === 'business_documents' && ! empty($item['record']['metadata']['recurring_invoice'])) {
                throw new DomainException('Use a managed backup to recover a recurring invoice with its schedule and occurrence history.');
            }
            if ($entity === 'journal_entries') {
                if (! empty($item['record']['has_vat_remittance'])) {
                    throw new DomainException('Use a managed backup to recover VAT payments and their monthly review history together.');
                }
                if (in_array($item['record']['source_type'] ?? null, ['lease_recognition', 'lease_accrual', 'lease_payment'], true)) {
                    throw new DomainException('Use a managed backup to recover lease schedules and their linked journals.');
                }
                if (in_array($item['record']['source_type'] ?? null, ['software_recognition', 'software_amortisation', 'software_impairment',
                    'software_impairment_reversal', 'software_disposal'], true)) {
                    throw new DomainException('Use a managed backup to recover software asset histories and their journals.');
                }
                if (! empty($item['record']['has_labour_allocation']) || in_array($item['record']['source_type'] ?? null, ['labour_allocation', 'labour_allocation_reversal', 'payroll_run', 'payroll_reversal', 'payroll_settlement', 'payroll_settlement_return'], true)) {
                    throw new DomainException('Use a managed backup to restore payroll journals with their linked project labour history.');
                }
                if (($item['record']['source_type'] ?? null) === 'supplier_recovery_settlement') {
                    throw new DomainException('Use a managed backup to recover supplier refund and credit-on-account journals with their settlement histories.');
                }
                if (in_array($item['record']['source_type'] ?? null, ['inventory_operation', 'inventory_dispatch_release', 'inventory_nrv_review'], true)) {
                    throw new DomainException('Use a managed backup to recover inventory valuation journals with their stock and cost records.');
                }
                if (($item['record']['status'] ?? null) !== 'posted') {
                    throw new DomainException('Only recorded posted journals use historical migration; an unposted journal cannot be activated by restore.');
                }
                $source = $rows[$item['record']['source_id'] ?? ''] ?? null;
                if ($source && ! empty($source['record']['metadata']['contract_billing'])) {
                    throw new DomainException('Use a managed backup to recover service contract billing journals with their contract history.');
                }
                if ($source && ! empty($source['record']['metadata']['recurring_invoice'])) {
                    throw new DomainException('Use a managed backup to recover recurring invoice journals with their occurrence history.');
                }
                if ($source && isset($source['record']['inventory_supplier_return_id'])) {
                    throw new DomainException('Use a managed backup to recover supplier credit journals with their stock histories.');
                }
                if ($source && in_array($source['entity'], ['business_documents', 'payments', 'quick_transactions'], true)) {
                    if (($choices[$source['record']['ref']] ?? 'skip') !== 'new' || ! in_array($source['record']['status'] ?? '', ['posted', 'paid'], true)
                        || in_array($source['record']['type'] ?? '', ['quote', 'proforma'], true)) {
                        throw new DomainException('A recorded source journal must accompany its complete new posted source, never an existing draft or prospective document.');
                    }
                }
            }
            if ($entity === 'accounts' && ($item['record']['subtype'] ?? null) === 'payroll_control') {
                throw new DomainException('Use a managed backup to recover protected payroll control accounts.');
            }
            $owner = PortableSchema::entities()[$entity]['owner'] ?? null;
            if ($entity === 'payment_allocations') {
                $documentRef = $item['record']['business_document_id'];
                if (($choices[$documentRef] ?? 'skip') !== 'new') {
                    throw new DomainException('Historical allocations require their complete new source document; existing document balances cannot be overwritten.');
                }
                $paymentDate = $rows[$item['record']['payment_id']]['record']['payment_date'];
                if ($paymentDate < $rows[$documentRef]['record']['issue_date']) {
                    throw new DomainException('Recorded payment allocation predates its source document.');
                }
            }
            if ($entity === 'business_documents' && in_array($item['record']['type'], ['sales_credit', 'purchase_credit'], true)) {
                $sourceRef = $item['record']['source_document_id'];
                if (($choices[$sourceRef] ?? 'skip') !== 'new' || $item['record']['issue_date'] < $rows[$sourceRef]['record']['issue_date']) {
                    throw new DomainException('Historical credits require their complete new source and cannot predate it.');
                }
            }
            if (is_array($owner) && in_array($entity, ['business_document_lines', 'payment_allocations', 'journal_lines'], true)
                && ($choices[$item['record'][$owner[0]]] ?? 'skip') !== 'new') {
                throw new DomainException('Child history cannot be appended to an existing financial record. Restore its complete new source unit instead.');
            }
            $child = match ($entity) {
                'business_documents' => ['business_document_lines', 'business_document_id'],
                'journal_entries' => ['journal_lines', 'journal_entry_id'], 'payments' => ['payment_allocations', 'payment_id'], default => null,
            };
            if ($child) {
                foreach ($children[$child[0]][$ref] ?? [] as $childItem) {
                    if (($choices[$childItem['record']['ref']] ?? 'skip') !== 'new') {
                        throw new DomainException('Restore all source lines/allocations with their new financial parent; a skipped child would change history.');
                    }
                }
            }
            foreach ($this->dependencies($entity, $item['record']) as $dependency) {
                if (($rows[$dependency]['entity'] ?? null) === 'actors') {
                    continue; // A skipped descriptor records import actor/provenance; it never creates a user.
                }
                if (($choices[$dependency] ?? 'skip') === 'skip') {
                    throw new DomainException('A new '.$entity.' record needs its dependency mapped or selected: '.$dependency);
                }
            }
            $prior = DB::table('portability_import_records')->where('company_id', $company->id)->where('source_company_ref', $manifest['source_company']['ref'])->where('source_ref', $ref)->first();
            if ($prior && ! hash_equals($prior->source_sha256, RestoreInspection::fingerprint($item['record']))) {
                throw new DomainException('An already imported source identity has changed. Resolve this conflict explicitly; it will not be overwritten.');
            }
            if ($entity === 'bank_accounts' && ! $prior) {
                $ledgerRef = $item['record']['ledger_account_id'] ?? throw new DomainException('A bank profile needs a mapped ledger.');
                $choiceForLedger = $choices[$ledgerRef] ?? 'skip';
                $targetLedger = $choiceForLedger === 'new'
                    ? DB::table('portability_import_records')->where('company_id', $company->id)
                        ->where('source_company_ref', $manifest['source_company']['ref'])->where('source_ref', $ledgerRef)->where('entity', 'accounts')->value('target_id')
                    : $this->target($company, 'accounts', $choiceForLedger, $rows[$ledgerRef]['record'] ?? []);
                $ledgerClaim = $targetLedger ? 'target:'.$targetLedger : $ledgerRef;
                if (isset($bankLedgers[$ledgerClaim]) || ($targetLedger && BankAccount::forLedger($company->id, $targetLedger)->exists())) {
                    throw new DomainException('A new bank profile needs a dedicated ledger. Review the bank and ledger mappings before restoring.');
                }
                $bankLedgers[$ledgerClaim] = true;
            }
            $new[$ref] = $entity;
        }
        // Financial rows connected through documents, payments and original journal sources
        // form one coherent transaction, so no posted document appears without its ledger.
        $financial = array_filter($new, fn ($entity) => in_array($entity, RestoreMapping::HISTORY_ENTITIES, true) && $entity !== 'attachments');
        $parents = array_combine(array_keys($financial), array_keys($financial));
        $find = function (string $ref) use (&$find, &$parents): string {
            return $parents[$ref] === $ref ? $ref : ($parents[$ref] = $find($parents[$ref]));
        };
        foreach ($financial as $ref => $entity) {
            foreach ($this->dependencies($entity, $rows[$ref]['record']) as $dependency) {
                if (isset($financial[$dependency])) {
                    $parents[$find($ref)] = $find($dependency);
                }
            }
        }
        $components = [];
        foreach ($financial as $ref => $entity) {
            $components[$find($ref)][] = $ref;
        }
        foreach ($components as $component) {
            if (count($component) > 2000) {
                throw new DomainException('One connected financial history unit exceeds 2,000 records. Export a narrower, coherent scope; no unit has been executed.');
            }
        }
        if ($mode === 'historical') {
            foreach ($financial as $ref => $entity) {
                $record = $rows[$ref]['record'];
                if (in_array($entity, ['payments', 'quick_transactions', 'business_documents'], true)
                    && in_array($record['status'] ?? '', ['posted', 'paid'], true)
                    && ! in_array($record['type'] ?? '', ['quote', 'proforma'], true)
                    && ($record['metadata']['ledger_effect'] ?? '') !== 'zero_functional_value') {
                    $journal = $sourceJournals[$ref] ?? [];
                    if ($journal === [] || array_filter($journal, fn ($journalRef) => ($choices[$journalRef] ?? 'skip') !== 'skip') === []) {
                        throw new DomainException('Posted source history requires its original journal mapped or included: '.$ref);
                    }
                }
            }
        }
        $masters = array_keys(array_filter($new, fn ($entity) => in_array($entity, RestoreMapping::MASTER_ENTITIES, true)));
        $evidence = array_keys(array_filter($new, fn ($entity) => $entity === 'attachments'));

        $coherent = $buffer = [];
        foreach ($components as $component) {
            if ($buffer !== [] && count($buffer) + count($component) > 100) {
                $coherent[] = $buffer;
                $buffer = [];
            }
            if (count($component) > 100) {
                $coherent[] = $component;
            } else {
                $buffer = [...$buffer, ...$component];
            }
        }
        if ($buffer !== []) {
            $coherent[] = $buffer;
        }

        return [...array_chunk($masters, 100), ...$coherent, ...array_chunk($evidence, 50)];
    }

    private function children(array $rows): array
    {
        $children = [];
        foreach ($rows as $item) {
            $owner = PortableSchema::entities()[$item['entity']]['owner'] ?? null;
            if (is_array($owner)) {
                $children[$item['entity']][$item['record'][$owner[0]]][] = $item;
            }
        }

        return $children;
    }

    private function dependencies(string $entity, array $row): array
    {
        $references = [];
        foreach (PortableSchema::entities()[$entity]['refs'] ?? [] as $field => $target) {
            if (isset($row[$field])) {
                $references[] = $row[$field];
            }
        }
        foreach (['source_id', 'attachable_id'] as $field) {
            if (isset($row[$field]) && ! str_starts_with($row[$field], 'source:')) {
                $references[] = $row[$field];
            }
        }
        if ($entity === 'business_documents') {
            foreach (['account_id', 'tax_code_id'] as $field) {
                if (isset($row['metadata']['document_adjustments']['input'][$field])) {
                    $references[] = $row['metadata']['document_adjustments']['input'][$field];
                }
            }
            if (isset($row['metadata']['approval']['user_id'])) {
                $references[] = $row['metadata']['approval']['user_id'];
            }
        }

        return array_unique($references);
    }

    private function target(Company $company, string $entity, string $choice, array $source = []): int
    {
        if (! preg_match('/\A'.preg_quote($entity, '/').':([1-9][0-9]*)\z/D', $choice, $match)) {
            throw new DomainException('The selected target has an invalid entity identity.');
        }
        if ($entity === 'actors') {
            if (! User::find($match[1])?->isCompanyMember($company->id)) {
                throw new DomainException('The selected historical actor is not an active target-company participant.');
            }
        } elseif (! app(CompanyGraph::class)->query($entity, $company->id)->where($entity.'.id', $match[1])->exists()) {
            throw new DomainException('A mapped record is unavailable in the target company.');
        }
        if ($source !== [] && in_array($entity, ['accounts', 'projects', 'bank_accounts', 'contacts'], true)) {
            $target = app(CompanyGraph::class)->query($entity, $company->id)->where($entity.'.id', $match[1])->first();
            foreach ($entity === 'accounts' ? ['type', 'subtype', 'normal_balance'] : ($entity === 'contacts' ? ['type', 'currency'] : ['currency']) as $field) {
                if ((string) ($source[$field] ?? '') !== (string) ($target->$field ?? '')) {
                    throw new DomainException('The mapped '.$entity.' record has incompatible accounting classification or currency.');
                }
            }
        }
        if ($entity === 'products' && ! empty($source['specific_costing'])
            && ! Product::where('company_id', $company->id)->whereKey($match[1])->where('specific_costing', true)->exists()) {
            throw new DomainException('Map this SKU to an individually costed product in the target company.');
        }

        return (int) $match[1];
    }

    public function execute(Company $company, User $actor, PortabilityArtifact $artifact, string $mode, array $manifest, array $rows, array $choices, array $unit, array &$report, array &$written): void
    {
        $visiting = [];
        $children = $this->children($rows);
        $restore = function (string $ref) use (&$restore, &$visiting, $children, $company, $actor, $artifact, $mode, $manifest, $rows, $choices, &$report, &$written): int {
            if (isset($report['maps'][$ref])) {
                return $report['maps'][$ref];
            }
            $item = $rows[$ref] ?? throw new DomainException('A required source record is absent.');
            $entity = $item['entity'];
            $row = $item['record'];
            $choice = $choices[$ref] ?? 'skip';
            if ($choice === 'skip') {
                if ($entity === 'actors') {
                    return $actor->id;
                }
                throw new DomainException('A required dependency was skipped: '.$ref);
            }
            if ($choice !== 'new') {
                return $report['maps'][$ref] = $this->target($company, $entity, $choice, $row);
            }
            $identity = ['company_id' => $company->id, 'source_company_ref' => $manifest['source_company']['ref'], 'source_ref' => $ref];
            $prior = DB::table('portability_import_records')->where($identity)->first();
            if ($prior) {
                if (! hash_equals($prior->source_sha256, RestoreInspection::fingerprint($row))) {
                    throw new DomainException('An imported source identity changed; existing history cannot be overwritten.');
                }
                $this->target($company, $entity, $entity.':'.$prior->target_id, $row);
                $report['reused']++;

                return $report['maps'][$ref] = (int) $prior->target_id;
            }
            if (isset($visiting[$ref]) || count($visiting) > 50) {
                throw new DomainException('A restore dependency cycle or excessive depth needs correction.');
            }
            $visiting[$ref] = true;
            $owner = PortableSchema::entities()[$entity]['owner'] ?? null;
            if (is_array($owner) && in_array($entity, ['business_document_lines', 'payment_allocations', 'journal_lines'], true)) {
                $parent = DB::table('portability_import_records')->where('company_id', $company->id)->where('source_company_ref', $manifest['source_company']['ref'])
                    ->where('source_ref', $row[$owner[0]])->first();
                if ($parent && $parent->run_id !== $report['id']) {
                    throw new DomainException('Previously imported financial history cannot receive an unknown new child.');
                }
            }
            $attrs = array_intersect_key($row, array_flip([...PortableSchema::entities()[$entity]['fields'], ...PortableSchema::entities()[$entity]['json']]));
            foreach (PortableSchema::entities()[$entity]['refs'] ?? [] as $field => $target) {
                if ($entity === 'fixed_assets' && $field === 'acquisition_line_id') {
                    unset($attrs[$field]);

                    continue;
                }
                if (isset($attrs[$field])) {
                    $attrs[$field] = $restore($attrs[$field]);
                }
            }
            unset($attrs['source_id'], $attrs['source_type'], $attrs['attachable_id'], $attrs['attachable_type']);
            $attrs['company_id'] = $company->id;
            if ($entity === 'attachments') {
                $target = $this->attachment($company, $actor, $artifact, $row, $manifest, $rows, $restore, $written);
                $report['files']++;
            } elseif ($entity === 'journal_entries') {
                $target = $this->journal($company, $actor, $artifact, $row, $children['journal_lines'][$ref] ?? [], $restore, $written);
                $report['journals']++;
            } elseif ($entity === 'journal_lines') {
                $journal = $restore($row['journal_entry_id']);
                $sourceLines = $children['journal_lines'][$row['journal_entry_id']] ?? [];
                $position = array_search($ref, array_column(array_column($sourceLines, 'record'), 'ref'), true);
                $target = JournalEntry::where('company_id', $company->id)->findOrFail($journal)->lines()->orderBy('id')->skip($position)->firstOrFail()->id;
            } else {
                $model = self::MODELS[$entity] ?? throw new DomainException('This source entity has no controlled restore adapter.');
                if (in_array($entity, RestoreMapping::MASTER_ENTITIES, true)) {
                    foreach (['code', 'sku'] as $key) {
                        if (isset($attrs[$key]) && $model::where('company_id', $company->id)->where($key, $attrs[$key])->exists()) {
                            throw new DomainException('A master identifier already exists. Map it explicitly instead of creating a duplicate: '.$entity);
                        }
                    }
                    if ($entity === 'accounts') {
                        $attrs['system'] = false;
                    }
                }
                if ($entity === 'business_documents') {
                    if ($mode === 'drafts') {
                        $target = $this->draft($company, $actor, $row, $children['business_document_lines'][$ref] ?? [], $restore);
                    } else {
                        $attrs['number'] = app(SequenceService::class)->next($company->id, 'document:'.$row['type'], 'IMP-');
                        $attrs['signature_confirmation'] = null;
                        foreach (['base_details', 'detail_subtotals'] as $bucket) {
                            foreach (array_keys($row['metadata'][$bucket] ?? []) as $accountRef) {
                                $restore($accountRef);
                            }
                        }
                        foreach (['account_id', 'tax_code_id'] as $field) {
                            if (isset($row['metadata']['document_adjustments']['input'][$field])) {
                                $sourceRef = $row['metadata']['document_adjustments']['input'][$field];
                                $report['maps'][$sourceRef] = $restore($sourceRef);
                            }
                        }
                        if (isset($row['metadata']['approval']['user_id'])) {
                            $sourceRef = $row['metadata']['approval']['user_id'];
                            $report['maps'][$sourceRef] = $restore($sourceRef);
                        }
                        $attrs['metadata'] = $this->documentMetadata($row['metadata'] ?? [], $report['maps']) + ['import_provenance' => ['source_company' => $manifest['source_company']['ref'], 'source_number' => $row['number'], 'imported_by' => $actor->id]];
                        $attrs['presentation'] = array_replace($row['presentation'] ?? [], ['bank_account_ids' => [], 'signatory_ids' => [], 'template_id' => null]);
                        $target = $model::create($attrs)->id;
                    }
                } elseif ($entity === 'business_document_lines' && $mode === 'drafts') {
                    $parent = BusinessDocument::where('company_id', $company->id)->findOrFail($attrs['business_document_id']);
                    $sourceLines = $children['business_document_lines'][$row['business_document_id']] ?? [];
                    $position = array_search($ref, array_column(array_column($sourceLines, 'record'), 'ref'), true);
                    $target = $parent->lines()->skip($position)->firstOrFail()->id;
                } else {
                    if ($entity === 'payments') {
                        $attrs['payment_no'] = app(SequenceService::class)->next($company->id, 'payment:'.$row['direction'], 'IMP-');
                    }
                    if ($entity === 'quick_transactions') {
                        $attrs['transaction_no'] = app(SequenceService::class)->next($company->id, 'quick:'.$row['type'], 'IMP-');
                    }
                    if ($entity === 'projects') {
                        $values = $attrs;
                        unset($values['company_id']);
                        $values['budget'] = Money::toDecimal($attrs['budget_minor'] ?? 0);
                        $values['contract_value'] = Money::toDecimal($attrs['contract_value_minor'] ?? 0);
                        $target = app(ProjectService::class)->save($company, $actor, $values, null, true)->id;
                    } else {
                        $target = $model::create($attrs)->id;
                    }
                }
            }
            DB::table('portability_import_records')->insert($identity + ['source_sha256' => RestoreInspection::fingerprint($row), 'entity' => $entity,
                'target_id' => $target, 'run_id' => $report['id'], 'created_at' => now(), 'updated_at' => now()]);
            unset($visiting[$ref]);
            $report['created']++;

            return $report['maps'][$ref] = (int) $target;
        };
        // Create source objects before binding their recorded journals, within this transaction.
        foreach ($unit as $ref) {
            if (! in_array($rows[$ref]['entity'], ['journal_entries', 'journal_lines'], true)) {
                $restore($ref);
            }
        }
        foreach ($unit as $ref) {
            $restore($ref);
        }
        foreach ($unit as $ref) {
            $source = $rows[$ref];
            if ($source['entity'] === 'fixed_assets' && ! empty($source['record']['acquisition_line_id'])) {
                FixedAsset::where('company_id', $company->id)->whereKey($report['maps'][$ref])->update(['acquisition_line_id' => $restore($source['record']['acquisition_line_id'])]);
            }
        }
    }

    private function documentMetadata(array $metadata, array $maps): array
    {
        foreach (['account_id', 'tax_code_id'] as $field) {
            if (isset($metadata['document_adjustments']['input'][$field])) {
                $ref = $metadata['document_adjustments']['input'][$field];
                $metadata['document_adjustments']['input'][$field] = $maps[$ref] ?? throw new DomainException('Document accounting configuration requires explicit target-company mapping.');
            }
        }
        if (isset($metadata['approval']['user_id'])) {
            $metadata['approval']['user_id'] = $maps[$metadata['approval']['user_id']] ?? throw new DomainException('Historical approval actor mapping is unavailable.');
        }
        foreach (['base_details', 'detail_subtotals'] as $field) {
            if (isset($metadata[$field])) {
                $values = [];
                foreach ($metadata[$field] as $ref => $value) {
                    if (! isset($maps[$ref])) {
                        throw new DomainException('Historical account buckets require explicit account mapping.');
                    }
                    $values[$maps[$ref]] = $value;
                }
                $metadata[$field] = $values;
            }
        }
        unset($metadata['duplicated_from_document_id']);

        return $metadata;
    }

    private function draft(Company $company, User $actor, array $row, array $rows, callable $resolve): int
    {
        $lines = [];
        foreach ($rows as $item) {
            if ($item['entity'] !== 'business_document_lines' || $item['record']['business_document_id'] !== $row['ref']) {
                continue;
            }
            $line = $item['record'];
            $product = isset($line['product_id']) ? Product::where('company_id', $company->id)->where('active', true)
                ->whereKey($resolve($line['product_id']))->firstOrFail() : null;
            if ($product && $product->sku !== $line['sku_snapshot']) {
                throw new DomainException('Map the catalog item to an active product with the recorded SKU before restoring this draft.');
            }
            $lines[] = array_intersect_key($line, array_flip(['description', 'uom', 'brand', 'quantity', 'unit_price_minor', 'discount_rate']))
                + ['account_id' => isset($line['account_id']) ? $resolve($line['account_id']) : null, 'tax_code_id' => isset($line['tax_code_id']) ? $resolve($line['tax_code_id']) : null,
                    'product_id' => $product?->id, 'custom_values' => $line['metadata']['custom_values'] ?? []];
        }
        $configuration = [];
        if (is_array($row['metadata']['document_adjustments']['input'] ?? null)) {
            $configuration['accounting'] = $row['metadata']['document_adjustments']['input'];
            foreach (['account_id', 'tax_code_id'] as $field) {
                if (isset($configuration['accounting'][$field])) {
                    $configuration['accounting'][$field] = $resolve($configuration['accounting'][$field]);
                }
            }
        }
        $draft = app(DocumentService::class)->create($company->id, $configuration + array_intersect_key($row, array_flip(['type', 'issue_date', 'due_date', 'currency', 'exchange_rate', 'reference', 'notes', 'terms']))
            + ['contact_mode' => ! empty($row['customer_snapshot']['name']) ? 'manual' : 'existing', 'contact_id' => isset($row['contact_id']) ? $resolve($row['contact_id']) : null, 'customer' => $row['customer_snapshot'] ?? [], 'project_id' => isset($row['project_id']) ? $resolve($row['project_id']) : null,
                'lines' => $lines, 'presentation' => $row['presentation']['layout'] ?? [], 'payment_terms' => $row['presentation']['payment_terms'] ?? ['mode' => 'text', 'stages' => []]], $actor->id);
        if ($draft->total_minor !== $row['total_minor'] || $draft->tax_minor !== $row['tax_minor']) {
            throw new DomainException('Current tax configuration changes this draft. Resolve the tax-code mapping before executing; the unit has been rolled back.');
        }

        if (isset($row['contact_id'])) {
            $draft->update(['contact_id' => $resolve($row['contact_id'])]);
        }

        return $draft->id;
    }

    private function journal(Company $company, User $actor, PortabilityArtifact $artifact, array $row, array $rows, callable $resolve, array &$written): int
    {
        $data = [];
        foreach ($rows as $item) {
            if ($item['entity'] === 'journal_lines' && $item['record']['journal_entry_id'] === $row['ref']) {
                $line = $item['record'];
                $data[] = ['account_id' => $resolve($line['account_id']), 'debit_minor' => $line['debit_minor'], 'credit_minor' => $line['credit_minor'], 'memo' => $line['memo'] ?? 'Recorded source history'];
            }
        }
        $bytes = json_encode(['policy' => 'verified_recorded_history', 'artifact_sha256' => $artifact->sha256, 'source' => $row, 'mapped_lines' => $data], JSON_THROW_ON_ERROR);
        $relative = 'companies/'.$company->id.'/migration/'.Str::uuid().'.json';
        if (! Storage::disk('local')->put($relative, $bytes)) {
            throw new DomainException('Could not retain the reviewed historical journal source.');
        }
        $written[] = Storage::disk('local')->path($relative);
        $job = MigrationJob::create(['uuid' => (string) Str::uuid(), 'company_id' => $company->id, 'name' => mb_substr('Portable '.$row['entry_no'], 0, 180), 'status' => 'review',
            'source_type' => 'portability_history', 'source_filename' => 'recorded-history.json', 'source_path' => $relative, 'source_sha256' => hash('sha256', $bytes),
            'summary' => ['policy' => 'verified_recorded_history', 'warnings' => [], 'broken_references' => []], 'created_by' => $actor->id]);
        foreach ($data as $index => $line) {
            $job->items()->create(['source_section' => 'recorded_history', 'source_location' => (string) $index, 'source_label' => mb_substr($line['memo'], 0, 255),
                'detected_type' => 'trial_balance', 'debit_minor' => $line['debit_minor'], 'credit_minor' => $line['credit_minor'],
                'mapped_account_id' => $line['account_id'], 'confidence' => '1.0000', 'validation_status' => 'mapped']);
        }
        $context = null;
        if (isset($row['source_id']) && ! str_starts_with($row['source_id'], 'source:') && in_array($row['source_type'] ?? '', ['business_document', 'payment', 'quick_transaction', 'quick_transaction_reversal', 'journal_reversal', 'fixed_asset_acquisition', 'fixed_asset_disposal', 'fixed_asset_depreciation'], true)) {
            $context = ['type' => $row['source_type'], 'id' => $resolve($row['source_id'])];
            if ($row['source_type'] === 'fixed_asset_depreciation') {
                $context['period'] = $row['metadata']['depreciation_period'] ?? substr($row['entry_date'], 0, 7);
            }
        }
        app(MigrationStudioService::class)->import($job, $row['entry_date'], $actor->id, app(JournalService::class), $context);
        $query = JournalEntry::where('company_id', $company->id);

        if (($context['type'] ?? '') === 'fixed_asset_depreciation') {
            $context['id'] = $context['id'] * 1000000 + (int) str_replace('-', '', $context['period']);
        }

        return $context ? $query->where('source_type', $context['type'])->where('source_id', $context['id'])->firstOrFail()->id
            : $query->where('source_type', 'migration_job')->where('source_id', $job->id)->firstOrFail()->id;
    }

    private function attachment(Company $company, User $actor, PortabilityArtifact $artifact, array $row, array $manifest, array $rows, callable $resolve, array &$written): int
    {
        $parentEntity = $rows[$row['attachable_id']]['entity'] ?? null;
        $model = self::MODELS[$parentEntity] ?? throw new DomainException('Unsupported restored attachment parent.');
        $parent = $model::where('company_id', $company->id)->findOrFail($resolve($row['attachable_id']));
        $file = collect($manifest['files'])->first(fn ($file) => ($file['record_ref'] ?? null) === $row['ref'] && $file['kind'] === 'attachment');
        if (! $file || $file['bytes'] > 10 * 1024 * 1024) {
            throw new DomainException('Restored evidence must fit the application attachment size limit.');
        }
        $zip = new ZipArchive;
        $zip->open(app(PrivateArtifacts::class)->absolute($artifact));
        $temporary = Storage::disk('local')->path('companies/'.$company->id.'/portability/'.$artifact->id.'/'.Str::uuid().'.restore');
        $handle = fopen($temporary, 'xb');
        $written[] = $temporary;
        try {
            $stream = $zip->getStream($file['path']);
            if (! $stream || ! $handle || stream_copy_to_stream($stream, $handle, $file['bytes'] + 1) !== $file['bytes']) {
                throw new DomainException('Evidence could not be copied within its verified size.');
            }
            fclose($stream);
            fclose($handle);
            $handle = null;
            if (! hash_equals($file['sha256'], hash_file('sha256', $temporary))) {
                throw new DomainException('Evidence changed during restoration.');
            }
            $uploaded = new UploadedFile($temporary, basename($row['original_name']), $file['mime_type'], null, true);
            $attachment = app(AttachmentService::class)->store($company->id, $parent, $uploaded, $actor->id);
            $written[] = Storage::disk('local')->path($attachment->path);

            return $attachment->id;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            $zip->close();
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
