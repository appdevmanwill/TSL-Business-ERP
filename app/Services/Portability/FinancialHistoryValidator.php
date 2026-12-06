<?php

namespace App\Services\Portability;

use App\Services\BankLedgerCutovers;
use App\Services\BankStatementMatching;
use App\Services\ContractFulfilment;
use App\Services\ContractAdvances;
use App\Services\WithholdingRemittanceReturns;
use App\Services\Money;
use App\Services\CurrentTaxPostings;
use App\Services\CurrentTaxSettlements;
use App\Services\DeferredTaxReviews;
use App\Services\InventoryNrvReviews;
use App\Services\InventoryStockService;
use App\Services\SoftwareAssetSchedule;
use Carbon\CarbonImmutable;
use DomainException;

/** Checks recorded arithmetic and relationships without recalculating historic tax, rates or postings. */
final class FinancialHistoryValidator
{
    public function check(string $path, array $manifest): void
    {
        $documents = $journals = $payments = $lines = $journalLines = $allocated = $documentAllocated = $credited = $attachments = [];
        $recoveries = $recoveryByCredit = $settlements = $settlementJournals = $recovered = $recoveredBase = [];
        $hasLabour = ($manifest['counts']['labour_allocations'] ?? 0) > 0;
        $labour = $labourRows = $labourJournals = $attributions = [];
        $contracts = $obligations = $contractMovements = [];
        $contractAmendments = $amendmentLines = [];
        $companyScope = ($manifest['scope'] ?? null) === 'company';
        $hasContractAdvances = $companyScope && ($manifest['counts']['contract_advance_reviews'] ?? 0) > 0;
        $advanceHistory = $advanceJournals = [];
        $hasContractCosts = $companyScope && ($manifest['counts']['contract_fulfilment_reviews'] ?? 0) > 0;
        $contractCosts = $contractCostJournals = $contractCostLines = [];
        $hasBankCutovers = $companyScope && ($manifest['counts']['bank_ledger_cutovers'] ?? 0) > 0;
        $bankCutovers = $bankCutoverAllocations = $bankAccounts = $bankCutoverJournals = $bankCutoverLines = [];
        $hasStatementGroups = $companyScope && ($manifest['counts']['bank_statement_match_lines'] ?? 0) > 0;
        $statementRows = $statementGroups = $statementJournals = $statementLines = [];
        $hasWithholdingHistory = $companyScope && (($manifest['counts']['withholding_remittance_items'] ?? 0) > 0
            || ($manifest['counts']['withholding_remittance_returns'] ?? 0) > 0);
        $hasWithholdingReturns = $hasWithholdingHistory && ($manifest['counts']['withholding_remittance_returns'] ?? 0) > 0;
        $withholdingHistory = [];
        $schedules = $occurrences = [];
        $hasSoftware = ($manifest['scope'] ?? null) === 'company' && ($manifest['counts']['software_intangibles'] ?? 0) > 0;
        $software = $softwareCosts = $softwareAmortisations = $softwareActions = $softwareEntries = $softwareLines = $softwareJournalLines = [];
        $hasLeases = ($manifest['scope'] ?? null) === 'company' && ($manifest['counts']['company_leases'] ?? 0) > 0;
        $leaseHistory = [];
        $vatLines = [];
        $hasVatReviews = ($manifest['counts']['vat_remittance_reviews'] ?? 0) > 0;
        $vatReviews = $vatJournals = $vatJournalLines = $vatAccounts = [];
        $hasCurrentTax = in_array('current_tax_postings', $manifest['sections'] ?? [], true);
        $hasCurrentSettlements = in_array('current_tax_settlements', $manifest['sections'] ?? [], true);
        $hasDeferred = in_array('deferred_tax_reviews', $manifest['sections'] ?? [], true);
        $deferred = [];
        $currentTax = [];
        $purchaseRequests = $purchaseOrders = [];
        $hasPurchaseMatches = in_array('purchase_bill_matches', $manifest['sections'] ?? [], true)
            && (($manifest['scope'] ?? null) === 'company' || in_array('purchase_bill_match_lines', $manifest['sections'] ?? [], true));
        $purchaseMatches = [];
        $hasInventoryNrv = ($manifest['scope'] ?? null) === 'company' && in_array('inventory_valuations', $manifest['sections'] ?? [], true);
        $inventory = [];
        $hasDispatches = ($manifest['scope'] ?? null) === 'company' && ($manifest['counts']['inventory_dispatches'] ?? 0) > 0;
        $dispatches = $dispatchLines = [];
        $hasInventoryHistory = ($manifest['scope'] ?? null) === 'company' && in_array('inventory_operations', $manifest['sections'] ?? [], true);
        $repairs = $repairLocations = [];
        foreach (app(PackageInspector::class)->rows($path, $manifest) as $item) {
            $row = $item['record'];
            if ($hasContractAdvances && in_array($item['entity'], ['accounts', 'contract_accounting_policies', 'contract_advance_reviews',
                'payments', 'business_documents', 'journal_entries', 'journal_lines'], true)) {
                $advanceHistory[$item['entity']][$row['ref']] = $row;
            }
            if ($companyScope && $item['entity'] === 'journal_entries' && ($row['source_type'] ?? null) === ContractAdvances::SOURCE) {
                $advanceJournals[$row['ref']] = $row;
            }
            if ($hasContractCosts && in_array($item['entity'], ['accounts', 'contract_accounting_policies', 'contract_fulfilment_reviews', 'journal_entries',
                'journal_lines', 'quick_transactions', 'business_documents', 'staff_expenses', 'labour_project_costs', 'purchase_bill_match_orders'], true)) {
                $contractCosts[$item['entity']][$row['ref']] = $row;
                if ($item['entity'] === 'journal_lines') {
                    $contractCostLines[$row['journal_entry_id']][] = $row['ref'];
                }
            }
            if ($companyScope && $item['entity'] === 'journal_entries' && ($row['source_type'] ?? null) === ContractFulfilment::SOURCE) {
                $contractCostJournals[$row['ref']] = $row;
            }
            if ($companyScope && $item['entity'] === 'bank_transactions'
                && in_array($row['matched_type'] ?? null, ['journal_line', BankStatementMatching::GROUP], true)) {
                $statementRows[$row['ref']] = $row;
            }
            if ($hasStatementGroups) {
                if ($item['entity'] === 'bank_statement_match_lines') {
                    $statementGroups[$row['bank_transaction_id']][] = $row;
                }
                if ($item['entity'] === 'journal_entries') {
                    $statementJournals[$row['ref']] = array_intersect_key($row, array_flip(['entry_date', 'status', 'source_type']));
                }
                if ($item['entity'] === 'journal_lines') {
                    $statementLines[$row['ref']] = array_intersect_key($row,
                        array_flip(['account_id', 'journal_entry_id', 'native_currency', 'native_amount_minor', 'debit_minor', 'credit_minor']));
                }
            }
            if ($hasWithholdingHistory && in_array($item['entity'], ['withholding_remittances', 'withholding_entries', 'withholding_remittance_returns'], true)) {
                $withholdingHistory[$item['entity']][$row['ref']] = $row;
            }
            if ($hasWithholdingHistory && $item['entity'] === 'withholding_remittance_items') {
                $withholdingHistory['withholding_remittance_items'][$row['remittance_id']][] = $row;
            }
            if ($hasWithholdingHistory && $item['entity'] === 'withholding_remittance_return_items') {
                $withholdingHistory['return_items'][$row['return_id']][] = $row;
            }
            if ($hasWithholdingReturns && $item['entity'] === 'accounts' && $row['code'] === '6900') {
                $withholdingHistory['fx_account'] = $row['ref'];
            }
            if ($hasWithholdingReturns && $item['entity'] === 'journal_entries' && ($row['source_type'] ?? null) === 'withholding_remittance') {
                $withholdingHistory['receipt_journals'][$row['source_id']] = $row;
            }
            if ($companyScope && $item['entity'] === 'journal_entries' && ($row['source_type'] ?? null) === WithholdingRemittanceReturns::SOURCE) {
                $withholdingHistory['return_journals'][$row['ref']] = $row;
            }
            if ($hasWithholdingReturns && $item['entity'] === 'journal_lines') {
                $withholdingHistory['journal_lines'][$row['journal_entry_id']][] = array_intersect_key($row,
                    array_flip(['account_id', 'debit_minor', 'credit_minor', 'native_currency', 'native_amount_minor']));
            }
            if ($hasInventoryHistory && $item['entity'] === 'warehouses' && ! empty($row['repair_only'])) {
                $repairLocations[$row['ref']] = true;
            }
            if ($hasInventoryHistory && $item['entity'] === 'inventory_operations'
                && in_array($row['kind'] ?? null, InventoryStockService::REPAIR_MOVEMENTS, true)) {
                $repairs[$row['ref']] = $row;
            }
            if ($hasDispatches && $item['entity'] === 'inventory_dispatches') {
                $dispatches[$row['ref']] = $row['item_count'] ?? 0;
            }
            if ($hasDispatches && $item['entity'] === 'inventory_operations' && isset($row['inventory_dispatch_id'])) {
                $dispatchLines[$row['inventory_dispatch_id']][] = $row;
            }
            if ($hasPurchaseMatches && in_array($item['entity'], PurchaseMatchHistoryValidator::ENTITIES, true)
                && ($item['entity'] !== 'journal_entries' || ($row['source_type'] ?? null) === 'business_document')
                && ($item['entity'] !== 'journal_lines' || isset($row['purchase_bill_match_order_id']) || ($row['memo'] ?? null) === 'Input VAT')
                && ($item['entity'] !== 'inventory_operations' || in_array($row['kind'] ?? null, ['receipt', 'billed_supplier_return'], true))) {
                $purchaseMatches[$item['entity']][$row['ref']] = $row;
            }
            if ($hasInventoryNrv && (in_array($item['entity'], InventoryNrvHistoryValidator::ENTITIES, true)
                || ($item['entity'] === 'journal_entries' && ($row['source_type'] ?? null) === InventoryNrvReviews::SOURCE))) {
                $inventory[$item['entity']][$row['ref']] = $row;
            }
            if ($hasDeferred) {
                if (in_array($item['entity'], ['accounts', 'deferred_tax_reviews'], true)) {
                    $deferred[$item['entity']][$row['ref']] = $row;
                }
                if ($item['entity'] === 'deferred_tax_items') {
                    $deferred['deferred_tax_items'][$row['deferred_tax_review_id']][] = $row;
                }
                if ($item['entity'] === 'journal_entries' && ($row['source_type'] ?? null) === DeferredTaxReviews::SOURCE) {
                    $deferred['journal_entries'][$row['ref']] = $row;
                }
                if ($item['entity'] === 'journal_lines') {
                    $deferred['journal_lines'][$row['journal_entry_id']][] = array_intersect_key($row, array_flip(['account_id', 'debit_minor', 'credit_minor']));
                }
            }
            if ($hasCurrentTax || $hasCurrentSettlements) {
                if (in_array($item['entity'], ['current_tax_postings', 'accounts', 'tax_returns'], true)) {
                    $currentTax[$item['entity']][$row['ref']] = $row;
                }
                if ($item['entity'] === 'journal_entries' && in_array($row['source_type'] ?? null,
                    [CurrentTaxPostings::PROVISION, CurrentTaxPostings::REVERSAL], true)) {
                    $currentTax['journal_entries'][$row['ref']] = $row;
                }
                if ($hasCurrentSettlements && in_array($item['entity'], ['current_tax_settlements', 'withholding_entries'], true)) {
                    $currentTax[$item['entity']][$row['ref']] = $row;
                }
                if ($hasCurrentSettlements && $item['entity'] === 'journal_entries'
                    && in_array($row['source_type'] ?? null, CurrentTaxSettlements::SOURCES, true)) {
                    $currentTax['settlement_journals'][$row['ref']] = $row;
                }
                if ($item['entity'] === 'journal_lines') {
                    $currentTax['journal_lines'][$row['journal_entry_id']][] = array_intersect_key($row,
                        array_flip(['account_id', 'debit_minor', 'credit_minor', 'native_currency', 'native_amount_minor']));
                }
            }
            if ($hasLeases && in_array($item['entity'], LeaseHistoryValidator::ENTITIES, true)) {
                $leaseHistory[$item['entity']][$row['ref']] = $row;
            }
            switch ($item['entity']) {
                case 'bank_accounts':
                    if ($companyScope) {
                        $bankAccounts[$row['ref']] = $row;
                    }
                    break;
                case 'bank_ledger_cutovers':
                    $bankCutovers[$row['ref']] = $row;
                    break;
                case 'bank_cutover_allocations':
                    $bankCutoverAllocations[$row['bank_ledger_cutover_id']][] = $row;
                    break;
                case 'purchase_requests':
                    $purchaseRequests[$row['ref']] = array_intersect_key($row, array_flip(['supplier_id', 'project_id', 'department_id', 'cost_centre_id',
                        'cost_code_id', 'replaces_order_id', 'amendment_reference', 'status']));
                    break;
                case 'purchase_orders':
                    $purchaseOrders[$row['ref']] = array_intersect_key($row, array_flip(['purchase_request_id', 'issued_on', 'closed_at']));
                    break;
                case 'software_intangibles':
                    $software[$row['ref']] = $row;
                    break;
                case 'software_intangible_costs':
                    $softwareCosts[$row['software_intangible_id']][] = $row;
                    break;
                case 'software_amortisations':
                    $softwareAmortisations[$row['software_intangible_id']][] = $row;
                    break;
                case 'software_asset_actions':
                    $softwareActions[$row['software_intangible_id']][] = $row;
                    break;
                case 'service_contracts':
                    $contracts[$row['ref']] = $row;
                    break;
                case 'contract_obligations':
                    $obligations[$row['service_contract_id']][] = $row;
                    break;
                case 'contract_movements':
                    $contractMovements[$row['service_contract_id']][] = $row;
                    break;
                case 'contract_amendments':
                    $contractAmendments[$row['ref']] = $row;
                    break;
                case 'contract_amendment_lines':
                    $amendmentLines[$row['contract_amendment_id']][] = $row;
                    break;
                case 'invoice_schedules':
                    $schedules[$row['ref']] = $row;
                    break;
                case 'invoice_occurrences':
                    $occurrences[] = $row;
                    break;
                case 'fixed_assets':
                    if (($row['cost_minor'] ?? 0) <= 0 || ($row['residual_value_minor'] ?? -1) < 0 || $row['residual_value_minor'] > $row['cost_minor'] || ($row['accumulated_depreciation_minor'] ?? -1) < 0 || $row['accumulated_depreciation_minor'] > $row['cost_minor'] - $row['residual_value_minor']) {
                        $this->fail('Recorded asset cost, residue and depreciation are inconsistent.');
                    }
                    if (isset($row['native_cost_minor'],$row['exchange_rate']) && Money::baseAmount($row['native_cost_minor'], $row['exchange_rate']) !== $row['cost_minor']) {
                        $this->fail('Recorded native acquisition and functional cost do not reconcile.');
                    }
                    break;

                case 'business_documents':
                    if ($row['total_minor'] !== $row['subtotal_minor'] + $row['tax_minor'] || $row['balance_minor'] < 0 || $row['balance_minor'] > $row['total_minor']) {
                        $this->fail('A document total or outstanding balance is inconsistent.');
                    }
                    $documents[$row['ref']] = array_intersect_key($row, array_flip(['type', 'status', 'currency', 'exchange_rate', 'total_minor', 'subtotal_minor',
                        'tax_minor', 'balance_minor', 'source_document_id', 'contact_id', 'inventory_supplier_return_id', 'service_contract_id', 'project_id']));
                    $documents[$row['ref']]['recurring_invoice'] = ($row['metadata']['recurring_invoice'] ?? false) === true;
                    if (isset($row['metadata']['contract_advance_applied_minor'])) {
                        $documents[$row['ref']]['advance_applied'] = $row['metadata']['contract_advance_applied_minor'];
                    }
                    if (($row['metadata']['document_adjustments']['input']['tax_mode'] ?? null) === 'line') {
                        $documents[$row['ref']]['line_vat'] = true;
                        $documents[$row['ref']]['base_total_minor'] = $row['metadata']['base_total_minor'] ?? null;
                        $documents[$row['ref']]['base_tax_minor'] = $row['metadata']['base_tax_minor'] ?? null;
                    }
                    break;
                case 'business_document_lines':
                    if ($row['total_minor'] !== $row['subtotal_minor'] + $row['tax_minor']) {
                        $this->fail('A document item total is inconsistent.');
                    }
                    $ref = $row['business_document_id'];
                    $lines[$ref] ??= ['subtotal_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0];
                    foreach (array_keys($lines[$ref]) as $key) {
                        $lines[$ref][$key] = $this->add($lines[$ref][$key], $row[$key]);
                    }
                    $vatLines[$row['ref']] = array_intersect_key($row, array_flip(['business_document_id', 'source_line_id', 'subtotal_minor', 'tax_minor', 'metadata']));
                    break;
                case 'journal_entries':
                    $journals[$row['ref']] = $row['status'];
                    if ($companyScope && ($row['source_type'] ?? null) === BankLedgerCutovers::SOURCE) {
                        $bankCutoverJournals[$row['ref']] = $row;
                    }
                    if ($hasVatReviews && ($row['source_type'] ?? null) === 'manual_journal') {
                        $vatJournals[$row['ref']] = $row;
                    }
                    if ($hasSoftware) {
                        $softwareEntries[$row['ref']] = array_intersect_key($row, array_flip(['status', 'entry_date', 'source_type', 'source_id', 'reverses_entry_id']));
                    }
                    if ($hasLabour && in_array($row['source_type'] ?? null, ['labour_allocation', 'labour_allocation_reversal'], true)) {
                        $labourJournals[$row['ref']] = $row;
                    }
                    if (($row['source_type'] ?? null) === 'supplier_recovery_settlement') {
                        $settlementJournals[$row['ref']] = $row['source_id'] ?? null;
                    }
                    break;
                case 'journal_lines':
                    if ($row['debit_minor'] < 0 || $row['credit_minor'] < 0 || ($row['debit_minor'] > 0 && $row['credit_minor'] > 0)) {
                        $this->fail('A journal line has invalid debit/credit amounts.');
                    }
                    $ref = $row['journal_entry_id'];
                    if ($hasBankCutovers) {
                        $bankCutoverLines[$ref][] = array_intersect_key($row, array_flip(['account_id', 'debit_minor', 'credit_minor', 'native_amount_minor']));
                    }
                    if ($hasInventoryNrv && ($manifest['counts']['inventory_nrv_reviews'] ?? 0) > 0) {
                        $inventory['journal_lines'][$ref][] = array_intersect_key($row, array_flip(['account_id', 'debit_minor', 'credit_minor']));
                    }
                    $journalLines[$ref] ??= ['debit' => 0, 'credit' => 0, 'count' => 0];
                    $journalLines[$ref]['debit'] = $this->add($journalLines[$ref]['debit'], $row['debit_minor']);
                    $journalLines[$ref]['credit'] = $this->add($journalLines[$ref]['credit'], $row['credit_minor']);
                    $journalLines[$ref]['count']++;
                    if ($hasLabour) {
                        $labourRows[$row['ref']] = $row;
                    }
                    if ($hasSoftware) {
                        $softwareLines[$row['ref']] = array_intersect_key($row, array_flip(['journal_entry_id', 'account_id', 'debit_minor', 'credit_minor']));
                        $softwareJournalLines[$ref][] = $row['ref'];
                    }
                    if ($hasVatReviews) {
                        $vatJournalLines[$ref][] = $row;
                    }
                    break;
                case 'vat_remittance_reviews':
                    $vatReviews[] = $row;
                    break;
                case 'accounts':
                    if ($hasVatReviews) {
                        $vatAccounts[$row['ref']] = $row;
                    }
                    break;
                case 'labour_allocations':
                    $labour[$row['ref']] = $row;
                    break;
                case 'labour_project_costs':
                    if (isset($attributions[$row['journal_line_id']])) {
                        $this->fail('A payroll journal line has more than one project attribution.');
                    }
                    $attributions[$row['journal_line_id']] = $row['labour_allocation_id'];
                    break;
                case 'payments':
                    if ($row['amount_minor'] <= 0 || $row['unallocated_minor'] < 0 || $row['unallocated_minor'] > $row['amount_minor']) {
                        $this->fail('A payment has invalid recorded amounts.');
                    }
                    $payments[$row['ref']] = array_intersect_key($row, array_flip(['amount_minor', 'unallocated_minor', 'currency', 'direction', 'status']));
                    break;
                case 'payment_allocations':
                    if ($row['payment_amount_minor'] <= 0 || $row['document_amount_minor'] <= 0 || $row['base_allocated_minor'] < 0) {
                        $this->fail('A payment allocation has invalid recorded amounts.');
                    }
                    if (isset($row['withholding_minor']) && ($row['withholding_minor'] <= 0 || $row['withholding_minor'] >= $row['document_amount_minor'])) {
                        $this->fail('A payment allocation has inconsistent withholding.');
                    }
                    $allocated[$row['payment_id']] = $this->add($allocated[$row['payment_id']] ?? 0, $row['payment_amount_minor']);
                    $documentAllocated[$row['business_document_id']] = $this->add($documentAllocated[$row['business_document_id']] ?? 0, $row['document_amount_minor']);
                    break;
                case 'attachments':
                    $attachments[$row['ref']] = $row;
                    break;
                case 'supplier_recoveries':
                    if ($row['amount_minor'] <= 0 || $row['remaining_minor'] < 0 || $row['remaining_minor'] > $row['amount_minor']
                        || $row['base_remaining_minor'] < 0 || $row['base_remaining_minor'] > $row['base_amount_minor']
                        || isset($recoveryByCredit[$row['business_document_id']])) {
                        $this->fail('A supplier recovery has an invalid amount or a duplicate source credit.');
                    }
                    $recoveries[$row['ref']] = $row;
                    $recoveryByCredit[$row['business_document_id']] = $row['ref'];
                    break;
                case 'supplier_recovery_settlements':
                    if (! in_array($row['kind'], ['refund', 'offset'], true) || ! in_array($row['status'], ['pending', 'posted', 'declined'], true)) {
                        $this->fail('A supplier recovery settlement has an invalid method or status.');
                    }
                    if ($row['status'] === 'posted') {
                        $settlements[] = $row;
                    }
                    break;
            }
        }
        $this->checkPurchaseAmendments($purchaseRequests, $purchaseOrders);
        $purchaseCreditBasis = $hasPurchaseMatches ? app(PurchaseMatchHistoryValidator::class)->check($purchaseMatches) : [];
        if ($hasDispatches) {
            $this->checkInventoryDispatches($dispatches, $dispatchLines);
        }
        if ($repairs) {
            $this->checkInventoryRepairs($repairs, $repairLocations);
        }
        if ($hasInventoryNrv) {
            app(InventoryNrvHistoryValidator::class)->check($inventory);
        }
        $this->checkLabourHistory($labour, $labourRows, $labourJournals, $attributions);
        $invoiceAdvances = [];
        if ($companyScope) {
            app(BankStatementHistoryValidator::class)->check($statementRows, $statementGroups, $bankAccounts, $statementJournals,
                $statementLines, $manifest['source_company']['base_currency']);
            app(WithholdingRemittanceHistoryValidator::class)->check($withholdingHistory, $manifest['source_company']['base_currency']);
            app(BankCutoverHistoryValidator::class)->check($bankCutovers, $bankCutoverAllocations, $bankAccounts, $bankCutoverJournals,
                $bankCutoverLines, $manifest['source_company']['base_currency']);
            $amendmentMovements = app(ContractAmendmentHistoryValidator::class)->check($contractAmendments, $amendmentLines, $contracts, $obligations);
            $this->checkContractHistory($contracts, $obligations, $contractMovements, $journals, $documents, $amendmentMovements);
            $invoiceAdvances = app(ContractAdvanceHistoryValidator::class)->check($advanceHistory, $contracts, $contractMovements,
                $advanceJournals, $manifest['source_company']['base_currency']);
            app(ContractFulfilmentHistoryValidator::class)->check($contractCosts, $contracts, $obligations, $contractCostJournals, $contractCostLines);
            $this->checkInvoiceSchedules($schedules, $occurrences, $documents);
        }
        if ($hasSoftware) {
            $this->checkSoftwareHistory($software, $softwareCosts, $softwareAmortisations, $softwareActions, $softwareEntries, $softwareLines, $softwareJournalLines);
        }
        if ($hasLeases) {
            app(LeaseHistoryValidator::class)->check($leaseHistory);
        }
        app(LineVatHistoryValidator::class)->check($documents, $vatLines, $purchaseCreditBasis);
        $this->checkVatRemittances($vatReviews, $vatJournals, $vatJournalLines, $vatAccounts, $manifest['source_company']['base_currency']);
        if ($hasCurrentTax) {
            app(CurrentTaxHistoryValidator::class)->check($currentTax, $manifest['source_company']['base_currency']);
        }
        if ($hasCurrentSettlements) {
            app(CurrentTaxSettlementHistoryValidator::class)->check($currentTax, $manifest['source_company']['base_currency']);
        }
        if ($hasDeferred) {
            app(DeferredTaxHistoryValidator::class)->check($deferred, $manifest['source_company']['base_currency']);
        }
        foreach ($settlements as $settlement) {
            $claimRef = $settlement['supplier_recovery_id'];
            $claim = $recoveries[$claimRef] ?? null;
            $journalRef = $settlement['journal_entry_id'] ?? '';
            if (! $claim || ($journals[$journalRef] ?? '') !== 'posted' || ($settlementJournals[$journalRef] ?? '') !== $settlement['ref']
                || $settlement['amount_minor'] <= 0 || $settlement['target_minor'] <= 0 || $settlement['base_amount_minor'] < 0) {
                $this->fail('A supplier settlement lacks its recovery, amounts or posted journal.');
            }
            $recovered[$claimRef] = $this->add($recovered[$claimRef] ?? 0, $settlement['amount_minor']);
            $recoveredBase[$claimRef] = $this->add($recoveredBase[$claimRef] ?? 0, $settlement['base_amount_minor']);
            $targetRef = $settlement['target_bill_id'] ?? null;
            if ($settlement['kind'] === 'offset') {
                $target = $documents[$targetRef] ?? null;
                if (! $target || $target['type'] !== 'bill' || ($target['contact_id'] ?? null) !== $claim['contact_id']
                    || isset($settlement['bank_account_id'])) {
                    $this->fail('An application of supplier credit must reference an eligible bill for that supplier.');
                }
                $documentAllocated[$targetRef] = $this->add($documentAllocated[$targetRef] ?? 0, $settlement['target_minor']);
            } elseif ($targetRef || ! isset($settlement['bank_account_id'])) {
                $this->fail('A supplier refund must reference the receiving bank.');
            }
        }
        foreach ($recoveries as $ref => $claim) {
            $credit = $documents[$claim['business_document_id']] ?? null;
            if (! $credit || $credit['type'] !== 'purchase_credit' || $credit['status'] !== 'posted' || ! isset($credit['inventory_supplier_return_id'])
                || ($credit['contact_id'] ?? null) !== $claim['contact_id'] || $credit['currency'] !== $claim['currency']
                || $claim['amount_minor'] > $credit['total_minor']
                || $this->add($claim['remaining_minor'], $recovered[$ref] ?? 0) !== $claim['amount_minor']
                || $this->add($claim['base_remaining_minor'], $recoveredBase[$ref] ?? 0) !== $claim['base_amount_minor']) {
                $this->fail('Supplier recovery history does not reconcile to the source credit and remaining balance.');
            }
        }
        foreach ($documents as $ref => $document) {
            if (! isset($lines[$ref])) {
                $this->fail('A document has no item history in the package.');
            }
            foreach ($lines[$ref] as $field => $amount) {
                if ($amount !== $document[$field]) {
                    $this->fail('Document header and item totals do not agree.');
                }
            }
            if (in_array($document['type'], ['sales_credit', 'purchase_credit'], true) && $document['status'] === 'posted') {
                $source = $document['source_document_id'] ?? null;
                if (! $source || ! isset($documents[$source]) || $documents[$source]['currency'] !== $document['currency'] || $documents[$source]['exchange_rate'] !== $document['exchange_rate']) {
                    $this->fail('A source credit is missing its matching historical currency/rate context.');
                }
                $recovery = $recoveries[$recoveryByCredit[$ref] ?? ''] ?? null;
                $credited[$source] = $this->add($credited[$source] ?? 0, $document['total_minor'] - ($recovery['amount_minor'] ?? 0));
            }
            if (in_array($document['type'], ['quote', 'proforma'], true) && isset($documentAllocated[$ref])) {
                $this->fail('A prospective quotation/proforma cannot carry a payment allocation.');
            }
        }
        foreach ($journals as $ref => $status) {
            $line = $journalLines[$ref] ?? null;
            if ($status === 'posted' && (! $line || $line['count'] < 2 || $line['debit'] <= 0 || $line['debit'] !== $line['credit'])) {
                $this->fail('A posted journal is unbalanced or incomplete.');
            }
        }
        foreach ($payments as $ref => $payment) {
            if (($allocated[$ref] ?? 0) !== $payment['amount_minor'] - $payment['unallocated_minor']) {
                $this->fail('Payment allocations do not reconcile to the recorded amount and unallocated balance.');
            }
        }
        foreach ($documents as $ref => $document) {
            $advance = $document['advance_applied'] ?? 0;
            if (! is_int($advance) || $advance < 0 || $advance > $document['subtotal_minor'] || ($advance > 0 && $document['type'] !== 'invoice')
                || ($companyScope && $advance !== ($invoiceAdvances[$ref] ?? 0))) {
                $this->fail('The invoice advance total does not agree with its recorded applications.');
            }
            if (in_array($document['type'], ['invoice', 'bill'], true) && in_array($document['status'], ['posted', 'paid'], true)
                && $this->add($this->add($documentAllocated[$ref] ?? 0, $credited[$ref] ?? 0), $advance) !== $document['total_minor'] - $document['balance_minor']) {
                $this->fail('An invoice/bill settlement history does not reconcile to its outstanding balance.');
            }
        }
        $binaries = [];
        foreach ($manifest['files'] as $file) {
            if (($file['kind'] ?? '') === 'attachment' && isset($file['record_ref'])) {
                $binaries[$file['record_ref']][] = $file;
            }
        }
        foreach ($attachments as $ref => $attachment) {
            $files = $binaries[$ref] ?? [];
            if (count($files) !== 1 || $files[0]['bytes'] !== (int) $attachment['size'] || ! hash_equals($files[0]['sha256'], $attachment['sha256'])) {
                $this->fail('Attachment metadata does not match one inventoried evidence file.');
            }
        }
    }

    private function checkInventoryRepairs(array $operations, array $repairLocations): void
    {
        $postedReturns = [];
        $serialKeys = fn (array $movement) => array_map(fn ($entry) => mb_strtolower((string) ($entry['serial_number'] ?? '')),
            $movement['serial_entries'] ?? []);
        foreach ($operations as $operation) {
            $returning = $operation['kind'] === 'repair_return';
            $fromRepair = isset($repairLocations[$operation['warehouse_id'] ?? '']);
            $toRepair = isset($repairLocations[$operation['destination_warehouse_id'] ?? '']);
            $serials = $serialKeys($operation);
            if ($fromRepair !== $returning || $toRepair === $returning || empty($operation['destination_warehouse_id'])
                || $serials === [] || in_array('', $serials, true) || count(array_unique($serials)) !== count($serials)
                || count($serials) * 10000 !== (int) ($operation['quantity_units'] ?? 0)) {
                $this->fail('A repair movement has inconsistent locations or serial quantities.');
            }
            if (! $returning) {
                continue;
            }
            $reference = $operation['original_repair_id'] ?? '';
            $sent = $operations[$reference] ?? [];
            if (($sent['kind'] ?? null) !== 'repair_send' || ($sent['status'] ?? null) !== 'posted'
                || $sent['destination_warehouse_id'] !== $operation['warehouse_id'] || $sent['product_id'] !== $operation['product_id']
                || $sent['movement_date'] > $operation['movement_date'] || array_diff($serials, $serialKeys($sent))) {
                $this->fail('A returned serial does not match its original confirmed repair movement.');
            }
            if (($operation['status'] ?? null) === 'posted') {
                if (array_intersect($serials, $postedReturns[$reference] ?? [])) {
                    $this->fail('The same serial was returned twice against one repair movement.');
                }
                $postedReturns[$reference] = [...($postedReturns[$reference] ?? []), ...$serials];
            }
        }
    }

    private function checkInventoryDispatches(array $dispatches, array $operations): void
    {
        $shared = array_flip(['warehouse_id', 'business_document_id', 'movement_date', 'reference', 'destination',
            'reason', 'status', 'prepared_by', 'reviewed_by', 'review_note']);
        foreach ($dispatches as $reference => $count) {
            $lines = $operations[$reference] ?? [];
            if ($count < 1 || count($lines) !== (int) $count || count(array_unique(array_column($lines, 'product_id'))) !== count($lines)) {
                $this->fail('Recorded delivery dispatch items are incomplete or duplicated.');
            }
            $header = array_intersect_key($lines[0], $shared);
            foreach ($lines as $line) {
                if (($line['kind'] ?? null) !== 'issue' || ($line['quantity_units'] ?? 0) <= 0
                    || array_intersect_key($line, $shared) != $header) {
                    $this->fail('A stock movement disagrees with its recorded delivery dispatch.');
                }
            }
        }
    }

    private function checkPurchaseAmendments(array $requests, array $orders): void
    {
        $issued = [];
        foreach ($orders as $ref => $order) {
            $issued[$order['purchase_request_id']] = $ref;
        }
        $used = $edges = [];
        $scope = ['supplier_id', 'project_id', 'department_id', 'cost_centre_id', 'cost_code_id'];
        foreach ($requests as $ref => $request) {
            $source = $request['replaces_order_id'] ?? null;
            if (! $source) {
                continue;
            }
            $original = $orders[$source] ?? null;
            $originalRequest = $requests[$original['purchase_request_id'] ?? ''] ?? [];
            $replacement = $issued[$ref] ?? null;
            if (! $original || $original['purchase_request_id'] === $ref || ! ($request['amendment_reference'] ?? null)
                || array_filter($scope, fn ($key) => ($request[$key] ?? null) !== ($originalRequest[$key] ?? null))) {
                $this->fail('A purchase amendment must retain its original supplier and accounting scope.');
            }
            if ($replacement) {
                if (isset($used[$source]) || empty($original['closed_at']) || $request['status'] !== 'approved'
                    || $orders[$replacement]['issued_on'] < $original['issued_on']) {
                    $this->fail('An issued amendment must replace one earlier closed purchase order.');
                }
                $edges[$replacement] = $source;
                $used[$source] = true;
            }
        }
        foreach (array_keys($edges) as $child) {
            if (isset($used[$child])) {
                continue;
            }
            for ($current = $child; isset($edges[$current]); $current = $previous) {
                $previous = $edges[$current];
                unset($edges[$current]);
            }
        }
        if ($edges) {
            $this->fail('The issued purchase amendment history contains a cycle.');
        }
    }

    private function checkVatRemittances(array $reviews, array $entries, array $lines, array $accounts, string $currency): void
    {
        $claimed = $receipts = [];
        foreach ($reviews as $review) {
            $source = $review['journal_entry_id'];
            $entry = $entries[$source] ?? [];
            $reference = mb_strtolower(trim($review['authority']).'|'.trim($review['receipt_reference']));
            $active = $review['status'] !== 'declined';
            if (($entry['status'] ?? null) !== 'posted' || ($entry['entry_date'] ?? null) !== $review['paid_on']
                || $review['currency'] !== $currency || ($active && (isset($claimed[$source]) || isset($receipts[$reference])))
                || ($review['status'] === 'confirmed' && empty($entry['has_vat_remittance']))) {
                $this->fail('VAT payment evidence does not reconcile to its posted source or repeats a journal or receipt.');
            }
            if (isset($review['reviewed_by']) && in_array($review['reviewed_by'], [$review['prepared_by'] ?? null, $entry['created_by'] ?? null, $entry['posted_by'] ?? null], true)) {
                $this->fail('VAT payment evidence has a non-independent review.');
            }
            $debit = $cash = 0;
            foreach ($lines[$source] ?? [] as $line) {
                $account = $accounts[$line['account_id']] ?? [];
                if ($line['account_id'] === $review['cash_account_id'] && ($account['type'] ?? null) === 'asset'
                    && in_array($account['subtype'] ?? null, ['cash', 'bank'], true) && $line['debit_minor'] === 0 && $cash === 0) {
                    $cash = $line['credit_minor'];
                } elseif (($account['type'] ?? null) === 'liability' && ($account['subtype'] ?? null) === 'tax' && $line['credit_minor'] === 0) {
                    $debit = $this->add($debit, $line['debit_minor']);
                } else {
                    $this->fail('VAT payment evidence contains a journal line outside the recorded settlement.');
                }
            }
            if ($cash !== $review['amount_minor'] || $debit !== $cash) {
                $this->fail('VAT payment evidence does not reconcile to the original cash and tax amounts.');
            }
            if ($active) {
                $claimed[$source] = $receipts[$reference] = true;
            }
        }
    }

    private function checkSoftwareHistory(array $assets, array $costs, array $amortisations, array $actions, array $entries, array $lines, array $linesByJournal): void
    {
        $claimed = $usedJournals = [];
        $reversed = array_fill_keys(array_filter(array_column($entries, 'reverses_entry_id')), true);
        foreach ($assets as $ref => $asset) {
            $developed = $asset['origin'] === 'developed';
            $active = in_array($asset['status'], ['active', 'disposed'], true);
            $sourceAccount = $developed ? $asset['wip_account_id'] : $asset['asset_account_id'];
            $total = $accumulated = 0;
            $seen = $dates = [];
            foreach ($costs[$ref] ?? [] as $cost) {
                $lineRef = $cost['source_line_id'];
                $line = $lines[$lineRef] ?? [];
                $entry = $entries[$line['journal_entry_id'] ?? ''] ?? [];
                if (isset($seen[$lineRef]) || (($cost['claimed_line_id'] ?? null) !== ($active ? $lineRef : null))
                    || ($line['account_id'] ?? null) !== $sourceAccount || ($line['debit_minor'] ?? null) !== $cost['amount_minor']
                    || ($line['credit_minor'] ?? null) !== 0 || ($entry['status'] ?? null) !== 'posted' || ($entry['source_type'] ?? null) !== 'manual_journal'
                    || ($entry['entry_date'] ?? null) !== $cost['incurred_on'] || $cost['incurred_on'] > $asset['available_on']
                    || ($developed && $cost['incurred_on'] < $asset['criteria_met_on'])
                    || ($active && (isset($claimed[$lineRef]) || isset($reversed[$line['journal_entry_id']])))) {
                    $this->fail('Software cost evidence does not reconcile to its recorded journal debit and eligibility dates.');
                }
                $seen[$lineRef] = true;
                if ($active) {
                    $claimed[$lineRef] = true;
                }
                $total = $this->add($total, $cost['amount_minor']);
            }
            if ($total !== $asset['cost_minor']) {
                $this->fail('Recorded software cost does not reconcile to its evidence.');
            }
            if ($developed && $active) {
                $journal = $asset['recognition_journal_id'];
                $this->checkSoftwareJournal($journal, 'software_recognition', $ref, $asset['available_on'], $total,
                    $asset['asset_account_id'], $sourceAccount, $entries, $linesByJournal[$journal] ?? [], $lines, $usedJournals);
            }
            foreach ($amortisations[$ref] ?? [] as $posting) {
                $date = $posting['posting_on'];
                if (! $active || $date < $asset['available_on'] || isset($dates[$date])
                    || (isset($asset['disposed_on']) && $date >= $asset['disposed_on'])) {
                    $this->fail('A software amortisation precedes availability or repeats a posting date.');
                }
                $dates[$date] = $posting['amount_minor'];
                $journal = $posting['journal_entry_id'];
                $this->checkSoftwareJournal($journal, 'software_amortisation', $posting['ref'], $date, $posting['amount_minor'],
                    $asset['expense_account_id'], $asset['contra_account_id'], $entries, $linesByJournal[$journal] ?? [], $lines, $usedJournals);
                $accumulated = $this->add($accumulated, $posting['amount_minor']);
            }
            if ($accumulated !== $asset['amortised_minor']) {
                $this->fail('Recorded software amortisation does not reconcile to its posted journals.');
            }
            $this->checkSoftwareActions($asset, $actions[$ref] ?? [], $dates, $entries, $lines, $linesByJournal, $usedJournals);
        }
    }

    private function checkSoftwareActions(array $asset, array $actions, array $amortisations, array $entries, array $lines,
        array $linesByJournal, array &$seen): void
    {
        usort($actions, fn ($a, $b) => $a['sequence'] <=> $b['sequence']);
        ksort($amortisations);
        $days = array_keys($amortisations);
        $index = $amortised = $impairment = 0;
        $disposedOn = $impairmentAccounts = null;
        $prior = $asset['available_on'];
        $unimpaired = $asset['cost_minor'];
        $start = CarbonImmutable::parse($prior);
        $ends = $start->addMonthsNoOverflow($asset['useful_life_months']);
        foreach ($actions as $offset => $action) {
            if ($action['sequence'] !== $offset + 1 || ($action['status'] === 'pending' && $offset !== count($actions) - 1)
                || $disposedOn !== null || ! in_array($asset['status'], ['active', 'disposed'], true)) {
                $this->fail('Invalid software asset action chronology.');
            }
            if ($action['status'] !== 'applied') {
                continue;
            }
            $date = $action['effective_on'];
            while (isset($days[$index]) && $days[$index] < $date) {
                $amortised = $this->add($amortised, $amortisations[$days[$index++]]);
            }
            $cutoff = CarbonImmutable::parse($date);
            $carrying = $asset['cost_minor'] - $amortised - $impairment;
            $unimpairedBefore = $unimpaired - SoftwareAssetSchedule::allocated($unimpaired, $start, $ends, $cutoff);
            if ($date < $prior || $carrying < 0 || $action['amortised_before_minor'] !== $amortised
                || $action['impairment_before_minor'] !== $impairment || $action['carrying_before_minor'] !== $carrying
                || $action['unimpaired_before_minor'] !== $unimpairedBefore) {
                $this->fail('Software asset action balances do not reconcile to the preceding recorded history.');
            }
            $before = $impairment;
            $prior = $date;
            if ($action['kind'] === 'life_change') {
                $ends = $cutoff->addMonthsNoOverflow($action['remaining_life_months']);
                $start = $cutoff;
                $unimpaired = $unimpairedBefore;
            } elseif ($action['kind'] === 'disposal') {
                $disposedOn = $date;
                $gain = $action['proceeds_minor'] - $carrying;
                $carrying = 0;
                $expected = array_filter([
                    $asset['asset_account_id'] => [0, $asset['cost_minor']],
                    $asset['contra_account_id'] => $amortised ? [$amortised, 0] : null,
                ]);
                foreach ([['impairment_account_id', $impairment, 0], ['cash_account_id', $action['proceeds_minor'], 0],
                    ['loss_account_id', max(0, -$gain), 0], ['gain_account_id', 0, max(0, $gain)]] as [$role, $debit, $credit]) {
                    if ($debit || $credit) {
                        $account = $action[$role] ?? '';
                        if ($account === '' || isset($expected[$account]) || ($role === 'impairment_account_id' && $account !== ($impairmentAccounts[0] ?? null))) {
                            $this->fail('Software disposal accounts do not match its recorded balances.');
                        }
                        $expected[$account] = [$debit, $credit];
                    }
                }
                $journal = $action['journal_entry_id'];
                $this->assertSoftwareJournal($journal, 'software_disposal', $action['ref'], $date, $expected,
                    $entries, $linesByJournal[$journal] ?? [], $lines, $seen);
            } else {
                $loss = $action['kind'] === 'impairment';
                $target = $loss ? $action['recoverable_minor'] : min($action['recoverable_minor'], $unimpairedBefore);
                $delta = $carrying - $target;
                $accounts = [$action['impairment_account_id'], $action['impairment_expense_id']];
                $impairmentAccounts ??= $accounts;
                if ($accounts !== $impairmentAccounts || ($loss ? $delta <= 0 : ($delta >= 0 || -$delta > $before))) {
                    $this->fail('Invalid software impairment amount, reversal limit or account mapping.');
                }
                $carrying = $target;
                $impairment += $delta;
                $journal = $action['journal_entry_id'];
                $this->checkSoftwareJournal($journal, $loss ? 'software_impairment' : 'software_impairment_reversal', $action['ref'], $date,
                    abs($delta), $accounts[$loss ? 1 : 0], $accounts[$loss ? 0 : 1], $entries, $linesByJournal[$journal] ?? [], $lines, $seen);
            }
            if ($action['carrying_after_minor'] !== $carrying || $action['impairment_after_minor'] !== $impairment
                || $action['schedule_ends_on'] !== $ends->toDateString()) {
                $this->fail('Software asset action results do not reconcile to the recorded schedule and journals.');
            }
        }
        if ($disposedOn !== ($asset['disposed_on'] ?? null) || $impairment !== ($asset['impairment_minor'] ?? 0)) {
            $this->fail('Software disposal or impairment balances are missing their recorded actions.');
        }
    }

    private function checkSoftwareJournal(string $ref, string $type, string $source, string $date, int $minor, string $debit,
        string $credit, array $entries, array $lineRefs, array $lines, array &$seen): void
    {
        $this->assertSoftwareJournal($ref, $type, $source, $date, [$debit => [$minor, 0], $credit => [0, $minor]], $entries, $lineRefs, $lines, $seen);
    }

    private function assertSoftwareJournal(string $ref, string $type, string $source, string $date, array $expected,
        array $entries, array $lineRefs, array $lines, array &$seen): void
    {
        $entry = $entries[$ref] ?? [];
        $matching = [];
        foreach ($lineRefs as $lineRef) {
            $line = $lines[$lineRef];
            $matching[$line['account_id']] = [$line['debit_minor'], $line['credit_minor']];
        }
        ksort($matching);
        ksort($expected);
        if (isset($seen[$ref]) || ($entry['status'] ?? null) !== 'posted' || ($entry['entry_date'] ?? null) !== $date
            || ($entry['source_type'] ?? null) !== $type || ($entry['source_id'] ?? null) !== $source || count($lineRefs) !== count($expected)
            || $matching !== $expected) {
            $this->fail('A posted software journal does not match its recorded source, date, amount and account pair.');
        }
        $seen[$ref] = true;
    }

    private function checkContractHistory(array $contracts, array $obligations, array $movements, array $journals, array $documents, array $amendmentMovements): void
    {
        foreach ($contracts as $ref => $contract) {
            $earned = $price = $billed = $advance = $recognized = $asset = $liability = 0;
            foreach ($obligations[$ref] ?? [] as $line) {
                $price = $this->add($price, isset($line['closed_on']) ? $line['earned_minor'] : $line['price_minor']);
                $earned = $this->add($earned, $line['earned_minor']);
                if (Money::proportion($line['price_minor'], $line['earned_bps'], 10000) !== $line['earned_minor']) {
                    $this->fail('Recorded contract revenue does not agree with its reviewed cumulative measure.');
                }
            }
            foreach ($movements[$ref] ?? [] as $row) {
                $kind = $row['kind'];
                $amount = $row['amount_minor'];
                $status = $row['status'];
                $amendment = $row['contract_amendment_id'] ?? null;
                $recognizedSource = isset($row['contract_obligation_id']) !== isset($amendment);
                if (! in_array($kind, ['invoice', 'credit', 'recognition', 'advance'], true) || $amount === 0
                    || ! in_array($status, ['pending', 'posted', 'declined'], true) || ($kind === 'invoice' && $amount < 0) || ($kind === 'credit' && $amount > 0)
                    || ($kind === 'recognition') !== $recognizedSource || in_array($kind, ['invoice', 'credit'], true) !== isset($row['business_document_id'])
                    || ($kind === 'advance') !== isset($row['advance_review_id'])
                    || ($status === 'posted') !== isset($row['journal_entry_id'])
                    || $row['asset_delta_minor'] - $row['liability_delta_minor'] !== ($kind === 'recognition' ? $amount : -$amount)) {
                    $this->fail('A recorded contract movement has an inconsistent type, amount or balance split.');
                }
                if ($amendment) {
                    $expected = $amendmentMovements[$amendment] ?? [];
                    if ($status !== 'posted' || ! $expected || array_intersect_key($row, $expected) != $expected) {
                        $this->fail('A catch-up movement does not match the recorded amendment and balance split.');
                    }
                    unset($amendmentMovements[$amendment]);
                }
                if (isset($row['business_document_id'])) {
                    $document = $documents[$row['business_document_id']] ?? [];
                    if (isset($document['service_contract_id']) && ($document['service_contract_id'] !== $ref || $document['project_id'] !== $contract['project_id'])) {
                        $this->fail('Recorded billing was assigned to a different service agreement.');
                    }
                }
                if ($status === 'posted') {
                    if (($journals[$row['journal_entry_id']] ?? null) !== 'posted') {
                        $this->fail('A recorded contract movement must reference its posted journal.');
                    }
                    $recognized = \App\Domain\Accounting\SupportedMinor::sum([$recognized, $kind === 'recognition' ? $amount : 0]);
                    $billed = \App\Domain\Accounting\SupportedMinor::sum([$billed, in_array($kind, ['invoice', 'credit'], true) ? $amount : 0]);
                    $advance = \App\Domain\Accounting\SupportedMinor::sum([$advance, $kind === 'advance' ? $amount : 0]);
                    $asset = \App\Domain\Accounting\SupportedMinor::sum([$asset, $row['asset_delta_minor']]);
                    $liability = \App\Domain\Accounting\SupportedMinor::sum([$liability, $row['liability_delta_minor']]);
                }
            }
            if ($price <= 0 || $contract['price_minor'] !== $price || $contract['earned_minor'] !== $earned || $recognized !== $earned
                || $contract['billed_minor'] !== $billed || ($contract['advance_minor'] ?? 0) !== $advance || $billed + $advance > $price
                || $billed < 0 || $advance < 0 || $asset !== max(0, $earned - $billed - $advance) || $liability !== max(0, $billed + $advance - $earned)) {
                $this->fail('Recorded service contract totals and posted movements do not reconcile.');
            }
        }
        if ($amendmentMovements !== []) {
            $this->fail('An approved contract catch-up is missing its posted recognition.');
        }
    }

    private function checkLabourHistory(array $allocations, array $lines, array $journals, array $attributions): void
    {
        $net = [];
        foreach ($attributions as $lineRef => $batchRef) {
            $batch = $allocations[$batchRef];
            $line = $lines[$lineRef];
            $entry = $line['journal_entry_id'];
            $initial = ($batch['journal_entry_id'] ?? null) === $entry;
            $reversal = ($batch['reversal_journal_id'] ?? null) === $entry;
            if ((! $initial && ! $reversal) || $line['account_id'] !== $batch['expense_account_id']
                || ($initial && $line['debit_minor'] <= 0) || ($reversal && $line['credit_minor'] <= 0)) {
                $this->fail('A recorded project labour line does not match its allocation and expense account.');
            }
            $net[$entry] = $this->add($net[$entry] ?? 0, $initial ? $line['debit_minor'] : $line['credit_minor']);
        }
        foreach ($allocations as $ref => $batch) {
            $source = $lines[$batch['source_line_id']];
            $amount = $batch['allocated_minor'];
            $posting = $batch['journal_entry_id'] ?? null;
            $reversal = $batch['reversal_journal_id'] ?? null;
            if (! in_array($batch['status'], ['pending', 'declined', 'posted', 'reversed'], true)
                || $source['debit_minor'] !== $batch['source_minor'] || $source['credit_minor'] !== 0 || $amount <= 0 || $amount > $source['debit_minor']
                || ($posting !== null) !== in_array($batch['status'], ['posted', 'reversed'], true)
                || ($reversal !== null) !== ($batch['status'] === 'reversed')) {
                $this->fail('A payroll allocation has invalid source amounts or lifecycle state.');
            }
            if ($posting !== null && (($journals[$posting]['source_id'] ?? null) !== $ref || ($journals[$posting]['source_type'] ?? null) !== 'labour_allocation'
                || ($net[$posting] ?? 0) !== $amount)) {
                $this->fail('The recorded labour allocation does not reconcile to its posted project cost lines.');
            }
            if ($reversal !== null && (($journals[$reversal]['source_id'] ?? null) !== $ref || ($journals[$reversal]['source_type'] ?? null) !== 'labour_allocation_reversal'
                || ($journals[$reversal]['reverses_entry_id'] ?? null) !== $posting || ($net[$reversal] ?? 0) !== $amount)) {
                $this->fail('The recorded labour reversal does not reconcile to the original project cost lines.');
            }
        }
    }

    private function add(int $left, int $right): int
    {
        if ($left < 0 || $right < 0 || $right > Money::MAX_MINOR - $left) {
            $this->fail('Recorded aggregate money exceeds the supported minor-unit range.');
        }

        return $left + $right;
    }

    private function checkInvoiceSchedules(array $schedules, array $occurrences, array $documents): void
    {
        foreach ($schedules as $schedule) {
            $source = $documents[$schedule['source_document_id']] ?? null;
            $next = $schedule['next_on'] ?? null;
            $end = $schedule['ends_on'] ?? null;
            if (($source['type'] ?? null) !== 'invoice' || $source['recurring_invoice']
                || ! in_array((string) $schedule['interval_months'], ['1', '3', '12'], true)
                || ! preg_match('/^\d{1,3}$/D', (string) $schedule['due_days']) || (int) $schedule['due_days'] > 365
                || ! in_array($schedule['status'], ['pending', 'active', 'paused', 'declined', 'ended', 'completed'], true)
                || ($end && $end < $schedule['starts_on'])
                || (($next !== null) !== in_array($schedule['status'], ['pending', 'active', 'paused'], true))
                || ($next && ($next < $schedule['starts_on'] || ($end && $next > $end)))) {
                $this->fail('A recurring invoice schedule has inconsistent source terms or lifecycle dates.');
            }
        }
        $seenDates = $seenDocuments = [];
        foreach ($occurrences as $item) {
            $key = $item['invoice_schedule_id'];
            $date = $item['scheduled_on'];
            $schedule = $schedules[$key] ?? null;
            $document = $item['business_document_id'] ?? null;
            if (! $schedule || in_array($schedule['status'], ['pending', 'declined'], true)
                || isset($seenDates[$key][$date]) || $date < $schedule['starts_on']
                || (isset($schedule['ends_on']) && $date > $schedule['ends_on'])
                || (isset($schedule['next_on']) && $date >= $schedule['next_on'])) {
                $this->fail('A recurring invoice occurrence is outside its recorded schedule or duplicates a cycle.');
            }
            $seenDates[$key][$date] = true;
            if ($item['kind'] === 'skipped' && ! $document && ! empty($item['note'])) {
                continue;
            }
            if ($item['kind'] !== 'generated' || ! $document || isset($seenDocuments[$document])
                || ($documents[$document]['type'] ?? null) !== 'invoice' || ! $documents[$document]['recurring_invoice']) {
                $this->fail('A recurring invoice occurrence lacks its unique generated invoice or documented skip.');
            }
            $seenDocuments[$document] = true;
        }
        foreach ($documents as $ref => $document) {
            if ($document['recurring_invoice'] && ! isset($seenDocuments[$ref])) {
                $this->fail('A recurring invoice is missing its schedule occurrence.');
            }
        }
    }

    private function fail(string $message): never
    {
        throw new DomainException($message.' The package is inspection-only; no accounting entries were created.');
    }
}
