<?php

namespace App\Services\Portability;

use App\Services\AnnualFinancialBudget;
use App\Services\Money;
use App\Support\ContactTaxProfile;
use InvalidArgumentException;

/** Explicit data-only export schemas. No database, filesystem, decryption or import side effects. */
final class PortableSchema
{
    private const CURRENCIES = ['NGN', 'USD', 'GBP', 'EUR', 'CAD', 'AUD', 'GHS', 'ZAR', 'KES', 'EGP', 'CHF'];

    private const SETTING_KEYS = ['default_theme', 'pwa_name', 'menu_configuration', 'locale', 'timezone', 'document_defaults', 'document_enabled_currencies'];

    private const DOCUMENT_TYPES = ['invoice', 'bill', 'quote', 'proforma', 'sales_credit', 'purchase_credit'];

    private static ?array $registry = null;

    /** Scalar fields include references; IDs are non-authoritative and remapped by the package layer. */
    public static function entities(): array
    {
        if (self::$registry !== null) {
            return self::$registry;
        }
        $dimensions = ['department_id' => 'departments', 'cost_centre_id' => 'cost_centres', 'cost_code_id' => 'cost_codes'];
        $definitions = [
            'companies' => ['name legal_name slug email phone address country_code base_currency timezone tin vat_number financial_year_start active'],
            'actors' => ['name display_name'],
            'accounts' => ['parent_id code name type subtype normal_balance system active', [], ['parent_id' => 'accounts']],
            'tax_codes' => ['name code rate kind output_account_id input_account_id active effective_from effective_to version usage', [], ['output_account_id' => 'accounts', 'input_account_id' => 'accounts']],
            'number_sequences' => ['key prefix next_number padding'],
            'fiscal_years' => ['name starts_on ends_on status'],
            'accounting_periods' => ['fiscal_year_id name starts_on ends_on status locked_at locked_by', [], ['fiscal_year_id' => 'fiscal_years', 'locked_by' => 'actors']],
            'branches' => ['name code active'], 'departments' => ['name code active'], 'cost_centres' => ['name code active'], 'cost_codes' => ['name code active'],
            'financial_budget_versions' => ['fiscal_year_id project_id account_id department_id cost_centre_id cost_code_id version effective_on amount_minor reference approved_by mode', [],
                ['fiscal_year_id' => 'fiscal_years', 'project_id' => 'projects', 'account_id' => 'accounts', 'approved_by' => 'actors'] + $dimensions],
            'staff_expenses' => ['number kind status currency occurred_on posted_on amount_minor applied_minor cash_change_minor purpose review_note cash_reference submitted_at reviewed_at posted_at advance_id correction_of_id project_id department_id cost_centre_id cost_code_id advance_account_id cash_account_id journal_entry_id created_by reviewed_by posted_by', [],
                ['advance_id' => 'staff_expenses', 'correction_of_id' => 'staff_expenses', 'project_id' => 'projects', 'advance_account_id' => 'accounts', 'cash_account_id' => 'accounts',
                    'journal_entry_id' => 'journal_entries', 'created_by' => 'actors', 'reviewed_by' => 'actors', 'posted_by' => 'actors'] + $dimensions],
            'staff_expense_lines' => ['staff_expense_id account_id description amount_minor', [],
                ['staff_expense_id' => 'staff_expenses', 'account_id' => 'accounts'], ['staff_expense_id', 'staff_expenses']],
            'supplier_recovery_policies' => ['account_id activated_by reference', [], ['account_id' => 'accounts', 'activated_by' => 'actors']],
            'supplier_recoveries' => ['policy_id business_document_id contact_id currency amount_minor base_amount_minor remaining_minor base_remaining_minor', [],
                ['policy_id' => 'supplier_recovery_policies', 'business_document_id' => 'business_documents', 'contact_id' => 'contacts']],
            'supplier_recovery_settlements' => ['supplier_recovery_id bank_account_id target_bill_id journal_entry_id prepared_by reviewed_by kind status settled_on reference review_note amount_minor target_minor exchange_rate base_amount_minor target_base_minor reviewed_at', [],
                ['supplier_recovery_id' => 'supplier_recoveries', 'bank_account_id' => 'bank_accounts', 'target_bill_id' => 'business_documents',
                    'journal_entry_id' => 'journal_entries', 'prepared_by' => 'actors', 'reviewed_by' => 'actors']],
            'close_checklist_items' => ['accounting_period_id key label completed completed_by completed_at evidence', [], ['accounting_period_id' => 'accounting_periods', 'completed_by' => 'actors'], ['accounting_period_id', 'accounting_periods']],
            'contacts' => ['type name email phone address tax_id registration_number entity_type currency payment_terms_days credit_limit_minor', ['metadata']],
            'projects' => ['contact_id manager_id code name description status currency budget_minor contract_value_minor budget_exchange_rate starts_on ends_on completed_on notes terms_locked has_project_changes has_service_contract', [], ['contact_id' => 'contacts', 'manager_id' => 'actors']],
            'project_change_orders' => ['project_id contact_id number status reference evidence_on effective_on scope_change requested_by reviewed_by review_note reviewed_at',
                ['original_terms', 'proposed_terms'], ['project_id' => 'projects', 'contact_id' => 'contacts', 'requested_by' => 'actors', 'reviewed_by' => 'actors'], ['project_id', 'projects']],
            'contract_accounting_policies' => ['asset_account_id liability_account_id fulfilment_account_id configured_by reference', [],
                ['asset_account_id' => 'accounts', 'liability_account_id' => 'accounts', 'fulfilment_account_id' => 'accounts', 'configured_by' => 'actors']],
            'service_contracts' => ['policy_id project_id parent_contract_id customer_id income_account_id department_id cost_centre_id cost_code_id prepared_by reviewed_by reference allocation_basis status agreed_on starts_on ends_on last_posted_on price_minor billed_minor earned_minor advance_minor reviewed_at review_note', [],
                ['policy_id' => 'contract_accounting_policies', 'project_id' => 'projects', 'customer_id' => 'contacts', 'income_account_id' => 'accounts',
                    'parent_contract_id' => 'service_contracts', 'prepared_by' => 'actors', 'reviewed_by' => 'actors'] + $dimensions],
            'contract_obligations' => ['service_contract_id description method basis price_minor earned_bps earned_minor closed_on', [], ['service_contract_id' => 'service_contracts'], ['service_contract_id', 'service_contracts']],
            'contract_amendments' => ['service_contract_id result_contract_id prepared_by reviewed_by kind status reference basis effective_on ends_on before_price_minor before_billed_minor before_earned_minor result_price_minor adjustment_minor review_note reviewed_at', [],
                ['service_contract_id' => 'service_contracts', 'result_contract_id' => 'service_contracts', 'prepared_by' => 'actors', 'reviewed_by' => 'actors']],
            'contract_amendment_lines' => ['contract_amendment_id contract_obligation_id operation description method basis before_price_minor before_earned_minor earned_bps price_minor', [],
                ['contract_amendment_id' => 'contract_amendments', 'contract_obligation_id' => 'contract_obligations'], ['contract_amendment_id', 'contract_amendments']],
            'contract_movements' => ['service_contract_id contract_obligation_id contract_amendment_id business_document_id journal_entry_id prepared_by reviewed_by kind status evidence review_note posting_on target_bps amount_minor asset_delta_minor liability_delta_minor reviewed_at advance_review_id', [],
                ['service_contract_id' => 'service_contracts', 'contract_obligation_id' => 'contract_obligations', 'business_document_id' => 'business_documents',
                    'contract_amendment_id' => 'contract_amendments', 'journal_entry_id' => 'journal_entries', 'prepared_by' => 'actors', 'reviewed_by' => 'actors',
                    'advance_review_id' => 'contract_advance_reviews'], ['service_contract_id', 'service_contracts']],
            'contract_advance_reviews' => ['service_contract_id payment_id parent_id invoice_id journal_entry_id prepared_by reviewed_by kind status posting_on amount_minor before_billing reference reason review_note reviewed_at', [],
                ['service_contract_id' => 'service_contracts', 'payment_id' => 'payments', 'parent_id' => 'contract_advance_reviews',
                    'invoice_id' => 'business_documents', 'journal_entry_id' => 'journal_entries', 'prepared_by' => 'actors', 'reviewed_by' => 'actors']],
            'contract_fulfilment_reviews' => ['service_contract_id contract_obligation_id capitalisation_id source_line_id journal_entry_id prepared_by reviewed_by posting_on kind status reference basis review_note reviewed_at input_minor transferred_bps before_minor carrying_minor unimpaired_minor', [],
                ['service_contract_id' => 'service_contracts', 'contract_obligation_id' => 'contract_obligations', 'capitalisation_id' => 'contract_fulfilment_reviews',
                    'source_line_id' => 'journal_lines', 'journal_entry_id' => 'journal_entries', 'prepared_by' => 'actors', 'reviewed_by' => 'actors']],
            'invoice_schedules' => ['source_document_id prepared_by reviewed_by reference status interval_months due_days month_end starts_on ends_on next_on reviewed_at review_note', [],
                ['source_document_id' => 'business_documents', 'prepared_by' => 'actors', 'reviewed_by' => 'actors']],
            'invoice_occurrences' => ['invoice_schedule_id business_document_id actor_id scheduled_on kind note', [],
                ['invoice_schedule_id' => 'invoice_schedules', 'business_document_id' => 'business_documents', 'actor_id' => 'actors'], ['invoice_schedule_id', 'invoice_schedules']],
            'quick_transactions' => ['contact_id project_id department_id cost_centre_id cost_code_id cash_account_id category_account_id tax_code_id transaction_no type transaction_date currency exchange_rate subtotal_minor tax_minor total_minor description reference status created_by posted_at', [],
                ['contact_id' => 'contacts', 'project_id' => 'projects', 'cash_account_id' => 'accounts', 'category_account_id' => 'accounts', 'tax_code_id' => 'tax_codes', 'created_by' => 'actors'] + $dimensions],
            'business_documents' => ['contact_id project_id service_contract_id department_id cost_centre_id cost_code_id type number status issue_date due_date currency exchange_rate subtotal_minor tax_minor total_minor balance_minor reference notes terms source_document_id converted_from_document_id inventory_supplier_return_id created_by posted_by posted_at',
                ['metadata', 'customer_snapshot', 'presentation', 'presentation_snapshot', 'signature_confirmation'],
                ['contact_id' => 'contacts', 'project_id' => 'projects', 'service_contract_id' => 'service_contracts', 'source_document_id' => 'business_documents', 'converted_from_document_id' => 'business_documents',
                    'inventory_supplier_return_id' => 'inventory_operations', 'created_by' => 'actors', 'posted_by' => 'actors'] + $dimensions],
            'business_document_lines' => ['business_document_id account_id tax_code_id description uom brand quantity unit_price_minor discount_rate subtotal_minor tax_minor total_minor product_id sku_snapshot source_line_id', ['metadata'],
                ['business_document_id' => 'business_documents', 'account_id' => 'accounts', 'tax_code_id' => 'tax_codes', 'product_id' => 'products',
                    'source_line_id' => 'business_document_lines'], ['business_document_id', 'business_documents']],
            'journal_entries' => ['entry_no entry_date description status source_type source_id reverses_entry_id created_by posted_by posted_at has_labour_allocation has_vat_remittance', ['metadata'],
                ['reverses_entry_id' => 'journal_entries', 'created_by' => 'actors', 'posted_by' => 'actors']],
            'journal_lines' => ['journal_entry_id account_id branch_id department_id cost_centre_id cost_code_id debit_minor credit_minor memo native_currency native_amount_minor purchase_bill_match_order_id', [],
                ['journal_entry_id' => 'journal_entries', 'account_id' => 'accounts', 'branch_id' => 'branches',
                    'purchase_bill_match_order_id' => 'purchase_bill_match_orders'] + $dimensions, ['journal_entry_id', 'journal_entries']],
            'timesheets' => ['user_id reviewed_by worked_on status review_note reviewed_at', [], ['user_id' => 'actors', 'reviewed_by' => 'actors']],
            'timesheet_lines' => ['timesheet_id project_id cost_code_id labour_allocation_id minutes activity reallocate_from', [],
                ['timesheet_id' => 'timesheets', 'project_id' => 'projects', 'cost_code_id' => 'cost_codes', 'labour_allocation_id' => 'labour_allocations'], ['timesheet_id', 'timesheets']],
            'labour_allocations' => ['source_line_id expense_account_id journal_entry_id reversal_journal_id prepared_by reviewed_by reversal_requested_by reversed_by starts_on ends_on posting_on reversal_on status reference review_note reversal_reason source_minor allocated_minor', [],
                ['source_line_id' => 'journal_lines', 'expense_account_id' => 'accounts', 'journal_entry_id' => 'journal_entries', 'reversal_journal_id' => 'journal_entries',
                    'prepared_by' => 'actors', 'reviewed_by' => 'actors', 'reversal_requested_by' => 'actors', 'reversed_by' => 'actors']],
            'labour_project_costs' => ['labour_allocation_id project_id journal_line_id', [],
                ['labour_allocation_id' => 'labour_allocations', 'project_id' => 'projects', 'journal_line_id' => 'journal_lines'], ['labour_allocation_id', 'labour_allocations']],
            'payments' => ['contact_id payment_no direction payment_date currency exchange_rate amount_minor unallocated_minor cash_account_id reference notes status created_by posted_by posted_at', [],
                ['contact_id' => 'contacts', 'cash_account_id' => 'accounts', 'created_by' => 'actors', 'posted_by' => 'actors']],
            'payment_allocations' => ['payment_id business_document_id document_amount_minor payment_amount_minor base_allocated_minor fx_gain_loss_minor withholding_minor', [],
                ['payment_id' => 'payments', 'business_document_id' => 'business_documents'], ['payment_id', 'payments']],
            'withholding_rules' => ['account_id direction code name authority rate effective_from effective_to policy_reference approved_by', [],
                ['account_id' => 'accounts', 'approved_by' => 'actors']],
            'withholding_remittances' => ['cash_account_id authority evidence_reference currency exchange_rate amount_minor base_amount_minor remittance_date posted_by', [],
                ['cash_account_id' => 'accounts', 'posted_by' => 'actors']],
            'withholding_remittance_items' => ['remittance_id deduction_id amount_minor base_amount_minor', [],
                ['remittance_id' => 'withholding_remittances', 'deduction_id' => 'withholding_entries'], ['remittance_id', 'withholding_remittances']],
            'withholding_remittance_returns' => ['remittance_id cash_account_id journal_entry_id returned_on cash_currency cash_minor deduction_minor rate_base_minor book_cash_minor evidence_reference reason status prepared_by reviewed_by reviewed_at review_note', [],
                ['remittance_id' => 'withholding_remittances', 'cash_account_id' => 'accounts', 'journal_entry_id' => 'journal_entries',
                    'prepared_by' => 'actors', 'reviewed_by' => 'actors']],
            'withholding_remittance_return_items' => ['return_id remittance_item_id amount_minor base_amount_minor', [],
                ['return_id' => 'withholding_remittance_returns', 'remittance_item_id' => 'withholding_remittance_items'], ['return_id', 'withholding_remittance_returns']],
            'vat_remittance_reviews' => ['journal_entry_id cash_account_id period_start paid_on currency amount_minor authority receipt_reference status prepared_by reviewed_by reviewed_at', [],
                ['journal_entry_id' => 'journal_entries', 'cash_account_id' => 'accounts', 'prepared_by' => 'actors', 'reviewed_by' => 'actors']],
            'withholding_entries' => ['payment_allocation_id withholding_rule_id withholding_remittance_id account_id direction authority currency deducted_on basis_minor amount_minor base_amount_minor exchange_rate evidence_reference rule_snapshot', ['rule_snapshot'],
                ['payment_allocation_id' => 'payment_allocations', 'withholding_rule_id' => 'withholding_rules', 'withholding_remittance_id' => 'withholding_remittances', 'account_id' => 'accounts']],
            'procurement_rfqs' => ['project_id department_id cost_centre_id cost_code_id number purpose status requested_on responses_due_on created_by selected_quote_id selected_by selected_at selection_reason', [],
                ['project_id' => 'projects', 'created_by' => 'actors', 'selected_quote_id' => 'procurement_quotes', 'selected_by' => 'actors'] + $dimensions],
            'procurement_rfq_lines' => ['procurement_rfq_id product_id account_id description uom quantity_units', [],
                ['procurement_rfq_id' => 'procurement_rfqs', 'product_id' => 'products', 'account_id' => 'accounts'], ['procurement_rfq_id', 'procurement_rfqs']],
            'procurement_quotes' => ['procurement_rfq_id supplier_id created_by reference quoted_on valid_until delivery_on currency exchange_rate total_minor base_total_minor terms', [],
                ['procurement_rfq_id' => 'procurement_rfqs', 'supplier_id' => 'contacts', 'created_by' => 'actors']],
            'procurement_quote_lines' => ['procurement_quote_id procurement_rfq_line_id tax_code_id unit_price_minor tax_rate', [],
                ['procurement_quote_id' => 'procurement_quotes', 'procurement_rfq_line_id' => 'procurement_rfq_lines', 'tax_code_id' => 'tax_codes'],
                ['procurement_quote_id', 'procurement_quotes']],
            'purchase_requests' => ['supplier_id project_id department_id cost_centre_id cost_code_id procurement_quote_id replaces_order_id amendment_reference number requested_on purpose currency exchange_rate total_minor base_total_minor status requested_by reviewed_by review_limit_minor reviewed_at review_note withdrawn_at withdrawn_by withdrawal_reason budget_exception_minor budget_exception_ceiling_minor budget_exception_mode', [],
                ['supplier_id' => 'contacts', 'project_id' => 'projects', 'procurement_quote_id' => 'procurement_quotes', 'replaces_order_id' => 'purchase_orders',
                    'requested_by' => 'actors', 'reviewed_by' => 'actors', 'withdrawn_by' => 'actors'] + $dimensions],
            'purchase_request_lines' => ['purchase_request_id product_id tax_code_id account_id description uom quantity_units unit_price_minor tax_rate', [],
                ['purchase_request_id' => 'purchase_requests', 'product_id' => 'products', 'tax_code_id' => 'tax_codes', 'account_id' => 'accounts'],
                ['purchase_request_id', 'purchase_requests']],
            'purchase_orders' => ['purchase_request_id number issued_on issued_by closed_at closed_by close_reason', [],
                ['purchase_request_id' => 'purchase_requests', 'issued_by' => 'actors', 'closed_by' => 'actors']],
            'oem_licenses' => ['supplier_id product_id project_id created_by name entitlement_reference', [],
                ['supplier_id' => 'contacts', 'product_id' => 'products', 'project_id' => 'projects', 'created_by' => 'actors']],
            'oem_license_terms' => ['oem_license_id purchase_order_id recorded_by reviewed_by kind status starts_on ends_on renew_by_on seats evidence_reference review_note reviewed_at', [],
                ['oem_license_id' => 'oem_licenses', 'purchase_order_id' => 'purchase_orders', 'recorded_by' => 'actors', 'reviewed_by' => 'actors'],
                ['oem_license_id', 'oem_licenses']],
            'purchase_receipts' => ['purchase_order_id number received_on reference received_by', [],
                ['purchase_order_id' => 'purchase_orders', 'received_by' => 'actors']],
            'purchase_receipt_lines' => ['purchase_receipt_id purchase_request_line_id quantity_units corrected_units returned_units', [],
                ['purchase_receipt_id' => 'purchase_receipts', 'purchase_request_line_id' => 'purchase_request_lines'], ['purchase_receipt_id', 'purchase_receipts']],
            'purchase_receipt_corrections' => ['purchase_receipt_line_id prepared_by reviewed_by quantity_units status reference reason review_note reviewed_at', [],
                ['purchase_receipt_line_id' => 'purchase_receipt_lines', 'prepared_by' => 'actors', 'reviewed_by' => 'actors']],
            'purchase_bill_matches' => ['purchase_order_id business_document_id supplier_id invoice_reference supplier_invoice_date gross_minor base_gross_minor terms_digest matched_by', [],
                ['purchase_order_id' => 'purchase_orders', 'business_document_id' => 'business_documents', 'supplier_id' => 'contacts', 'matched_by' => 'actors']],
            'purchase_bill_match_lines' => ['purchase_bill_match_id purchase_receipt_line_id quantity_units', [],
                ['purchase_bill_match_id' => 'purchase_bill_matches', 'purchase_receipt_line_id' => 'purchase_receipt_lines'], ['purchase_bill_match_id', 'purchase_bill_matches']],
            'purchase_bill_match_orders' => ['purchase_bill_match_id purchase_order_id project_id department_id cost_centre_id cost_code_id gross_minor tax_minor base_gross_minor base_tax_minor', [],
                ['purchase_bill_match_id' => 'purchase_bill_matches', 'purchase_order_id' => 'purchase_orders', 'project_id' => 'projects'] + $dimensions],
            'bank_accounts' => ['ledger_account_id name bank_name account_number currency active ledger_opened_on', [], ['ledger_account_id' => 'accounts']],
            'bank_transactions' => ['bank_account_id transaction_date description reference amount_minor currency source source_hash status matched_type matched_id', [], ['bank_account_id' => 'bank_accounts'], ['bank_account_id', 'bank_accounts']],
            'bank_statement_match_lines' => ['bank_transaction_id journal_line_id', [],
                ['bank_transaction_id' => 'bank_transactions', 'journal_line_id' => 'journal_lines'], ['bank_transaction_id', 'bank_transactions']],
            'bank_reconciliations' => ['bank_account_id period_end statement_balance_minor ledger_balance_minor difference_minor status completed_by completed_at currency', [], ['bank_account_id' => 'bank_accounts', 'completed_by' => 'actors'], ['bank_account_id', 'bank_accounts']],
            'bank_ledger_cutovers' => ['source_account_id journal_entry_id prepared_by reviewed_by effective_on currency status reference pool_balance_minor retained_balance_minor retained_evidence review_note reviewed_at', [],
                ['source_account_id' => 'accounts', 'journal_entry_id' => 'journal_entries', 'prepared_by' => 'actors', 'reviewed_by' => 'actors']],
            'bank_cutover_allocations' => ['bank_ledger_cutover_id bank_account_id target_account_id opening_balance_minor statement_reference', [],
                ['bank_ledger_cutover_id' => 'bank_ledger_cutovers', 'bank_account_id' => 'bank_accounts', 'target_account_id' => 'accounts'],
                ['bank_ledger_cutover_id', 'bank_ledger_cutovers']],
            'asset_policies' => ['code name version effective_from useful_life_months method tax_class active'],
            'fixed_assets' => ['asset_account_id accum_depr_account_id depr_expense_account_id name category serial_number location custodian acquired_on cost_minor residual_value_minor useful_life_months method accumulated_depreciation_minor status disposed_on disposal_proceeds_minor currency exchange_rate native_cost_minor native_residual_minor acquisition_mode acquisition_line_id archived_at has_custody_history', ['policy_snapshot'],
                ['asset_account_id' => 'accounts', 'accum_depr_account_id' => 'accounts', 'depr_expense_account_id' => 'accounts', 'acquisition_line_id' => 'journal_lines']],
            'asset_custody_events' => ['fixed_asset_id action occurred_on previous_custodian previous_employee_number previous_location custodian employee_number location reference recorded_by', [],
                ['fixed_asset_id' => 'fixed_assets', 'recorded_by' => 'actors'], ['fixed_asset_id', 'fixed_assets']],
            'software_intangibles' => ['name origin status reference criteria_met_on available_on useful_life_months asset_account_id contra_account_id expense_account_id wip_account_id cost_minor amortised_minor impairment_minor disposed_on prepared_by reviewed_by reviewed_at recognition_journal_id', [],
                ['asset_account_id' => 'accounts', 'contra_account_id' => 'accounts', 'expense_account_id' => 'accounts', 'wip_account_id' => 'accounts',
                    'prepared_by' => 'actors', 'reviewed_by' => 'actors', 'recognition_journal_id' => 'journal_entries']],
            'software_intangible_costs' => ['software_intangible_id source_line_id claimed_line_id incurred_on amount_minor', [],
                ['software_intangible_id' => 'software_intangibles', 'source_line_id' => 'journal_lines', 'claimed_line_id' => 'journal_lines'], ['software_intangible_id', 'software_intangibles']],
            'software_amortisations' => ['software_intangible_id posting_on amount_minor journal_entry_id', [],
                ['software_intangible_id' => 'software_intangibles', 'journal_entry_id' => 'journal_entries'], ['software_intangible_id', 'software_intangibles']],
            'company_leases' => ['supplier_id name category status currency reference discount_basis discount_percent interest_cash_class commences_on expires_on'
                .' rou_account_id contra_account_id liability_account_id interest_account_id depreciation_account_id clearing_account_id'
                .' initial_liability_minor rou_cost_minor initial_adjustment_minor accrued_interest_minor depreciation_minor paid_minor accrued_through'
                .' prepared_by reviewed_by reviewed_at recognition_journal_id', [],
                ['supplier_id' => 'contacts', 'rou_account_id' => 'accounts', 'contra_account_id' => 'accounts', 'liability_account_id' => 'accounts',
                    'interest_account_id' => 'accounts', 'depreciation_account_id' => 'accounts', 'clearing_account_id' => 'accounts',
                    'prepared_by' => 'actors', 'reviewed_by' => 'actors', 'recognition_journal_id' => 'journal_entries']],
            'lease_periods' => ['company_lease_id due_on payment_minor opening_minor interest_minor closing_minor cash_interest_minor paid_minor', [],
                ['company_lease_id' => 'company_leases'], ['company_lease_id', 'company_leases']],
            'lease_initial_costs' => ['company_lease_id source_line_id claimed_line_id incurred_on amount_minor', [],
                ['company_lease_id' => 'company_leases', 'source_line_id' => 'journal_lines', 'claimed_line_id' => 'journal_lines'], ['company_lease_id', 'company_leases']],
            'lease_accruals' => ['company_lease_id posting_on interest_minor depreciation_minor journal_entry_id', [],
                ['company_lease_id' => 'company_leases', 'journal_entry_id' => 'journal_entries'], ['company_lease_id', 'company_leases']],
            'lease_payments' => ['company_lease_id cash_account_id paid_on reference status amount_minor cash_interest_minor prepared_by reviewed_by reviewed_at journal_entry_id', [],
                ['company_lease_id' => 'company_leases', 'cash_account_id' => 'accounts', 'prepared_by' => 'actors',
                    'reviewed_by' => 'actors', 'journal_entry_id' => 'journal_entries'], ['company_lease_id', 'company_leases']],
            'lease_payment_allocations' => ['lease_payment_id lease_period_id amount_minor cash_interest_minor', [],
                ['lease_payment_id' => 'lease_payments', 'lease_period_id' => 'lease_periods'], ['lease_payment_id', 'lease_payments']],
            'software_asset_actions' => ['software_intangible_id sequence kind status effective_on evidence_reference remaining_life_months recoverable_minor proceeds_minor'
                .' impairment_account_id impairment_expense_id cash_account_id gain_account_id loss_account_id schedule_ends_on'
                .' amortised_before_minor impairment_before_minor impairment_after_minor carrying_before_minor carrying_after_minor unimpaired_before_minor'
                .' prepared_by reviewed_by reviewed_at journal_entry_id', [],
                ['software_intangible_id' => 'software_intangibles', 'prepared_by' => 'actors', 'reviewed_by' => 'actors',
                    'impairment_account_id' => 'accounts', 'impairment_expense_id' => 'accounts', 'cash_account_id' => 'accounts',
                    'gain_account_id' => 'accounts', 'loss_account_id' => 'accounts', 'journal_entry_id' => 'journal_entries'],
                ['software_intangible_id', 'software_intangibles']],
            'signatories' => ['name title active authorized_user_id', [], ['authorized_user_id' => 'actors']],
            'currency_rates' => ['base_currency currency rate effective_date description active created_by', [], ['created_by' => 'actors']],
            'document_templates' => ['name version active', ['schema']],
            'attachments' => ['attachable_type attachable_id original_name mime_type size sha256 uploaded_by', [], ['uploaded_by' => 'actors']],
            'audit_events' => ['user_id event auditable_type auditable_id', [], ['user_id' => 'actors']],
            'settings' => ['group key', ['value']],
            'products' => ['sku name type sale_price_minor purchase_price_minor active track_stock track_serials reorder_units specific_costing'],
            'warehouses' => ['name active repair_only'],
            'inventory_dispatches' => ['number item_count'],
            'inventory_operations' => ['product_id warehouse_id destination_warehouse_id purchase_receipt_line_id business_document_id original_issue_id original_repair_id source_receipt_operation_id supplier_bill_allocation_id inventory_dispatch_id completed_on number kind status movement_date quantity_units reference destination reason item_snapshot serial_entries prepared_by reviewed_by reviewed_at review_note receipt_exchange_rate adjustment_cost_minor',
                ['item_snapshot', 'serial_entries'], ['product_id' => 'products', 'warehouse_id' => 'warehouses', 'destination_warehouse_id' => 'warehouses',
                    'purchase_receipt_line_id' => 'purchase_receipt_lines', 'business_document_id' => 'business_documents', 'original_issue_id' => 'inventory_operations',
                    'original_repair_id' => 'inventory_operations',
                    'source_receipt_operation_id' => 'inventory_operations', 'supplier_bill_allocation_id' => 'inventory_bill_allocations',
                    'inventory_dispatch_id' => 'inventory_dispatches', 'prepared_by' => 'actors', 'reviewed_by' => 'actors']],
            'stock_movements' => ['product_id warehouse_id movement_date quantity unit_cost_minor type source_type source_id inventory_operation_id quantity_units', [],
                ['product_id' => 'products', 'warehouse_id' => 'warehouses', 'inventory_operation_id' => 'inventory_operations']],
            'inventory_serials' => ['product_id warehouse_id last_operation_id serial_number license_reference warranty_until', [],
                ['product_id' => 'products', 'warehouse_id' => 'warehouses', 'last_operation_id' => 'inventory_operations']],
            'inventory_accounting_policies' => ['method effective_on inventory_account_id receipts_account_id dispatched_account_id cost_of_sales_account_id variance_account_id reference activated_by', [],
                ['inventory_account_id' => 'accounts', 'receipts_account_id' => 'accounts', 'dispatched_account_id' => 'accounts',
                    'cost_of_sales_account_id' => 'accounts', 'variance_account_id' => 'accounts', 'activated_by' => 'actors']],
            'inventory_valuations' => ['product_id inventory_operation_id journal_entry_id offset_account_id entry_date kind quantity_units value_minor allowance_minor receipt_relief_minor', [],
                ['product_id' => 'products', 'inventory_operation_id' => 'inventory_operations', 'journal_entry_id' => 'journal_entries', 'offset_account_id' => 'accounts']],
            'inventory_cost_lots' => ['inventory_valuation_id product_id remaining_units remaining_minor remaining_allowance_minor', [],
                ['inventory_valuation_id' => 'inventory_valuations', 'product_id' => 'products'], ['inventory_valuation_id', 'inventory_valuations']],
            'inventory_identified_units' => ['product_id origin_valuation_id serial_number remaining_units remaining_minor remaining_allowance_minor', [],
                ['product_id' => 'products', 'origin_valuation_id' => 'inventory_valuations']],
            'inventory_identified_amounts' => ['inventory_valuation_id inventory_identified_unit_id quantity_units value_minor allowance_minor', [],
                ['inventory_valuation_id' => 'inventory_valuations', 'inventory_identified_unit_id' => 'inventory_identified_units']],
            'inventory_nrv_reviews' => ['product_id inventory_valuation_id prepared_by reviewed_by assessed_on status quantity_units gross_minor selling_price_minor completion_cost_minor selling_cost_minor prior_allowance_minor allowance_minor write_down_minor reversal_minor reviewed_at serial_number', [],
                ['product_id' => 'products', 'inventory_valuation_id' => 'inventory_valuations', 'prepared_by' => 'actors', 'reviewed_by' => 'actors']],
            'inventory_bill_allocations' => ['business_document_id inventory_valuation_id quantity_units cleared_minor', [],
                ['business_document_id' => 'business_documents', 'inventory_valuation_id' => 'inventory_valuations'], ['business_document_id', 'business_documents']],
            'inventory_dispatch_releases' => ['inventory_valuation_id business_document_id journal_entry_id entry_date cost_minor confirmed_by', [],
                ['inventory_valuation_id' => 'inventory_valuations', 'business_document_id' => 'business_documents', 'journal_entry_id' => 'journal_entries', 'confirmed_by' => 'actors']],
            'employees' => ['employee_no name email basic_salary_minor active'],
            'payroll_runs' => ['period_start period_end status gross_minor deductions_minor net_minor'],
            'payroll_lines' => ['payroll_run_id employee_id gross_minor deductions_minor net_minor', [], ['payroll_run_id' => 'payroll_runs', 'employee_id' => 'employees'], ['payroll_run_id', 'payroll_runs']],
            'tax_returns' => ['tax_regime_id type period_start period_end amount_minor status', [], ['tax_regime_id' => 'tax_regimes']],
            'current_tax_postings' => ['tax_return_id corrects_id journal_entry_id prepared_by reviewed_by expense_account_id cit_account_id levy_account_id top_up_account_id basis_start basis_end posting_on currency exchange_rate cit_minor levy_minor top_up_minor cit_base_minor levy_base_minor top_up_base_minor status reviewed_at', [],
                ['tax_return_id' => 'tax_returns', 'corrects_id' => 'current_tax_postings', 'journal_entry_id' => 'journal_entries',
                    'prepared_by' => 'actors', 'reviewed_by' => 'actors', 'expense_account_id' => 'accounts',
                    'cit_account_id' => 'accounts', 'levy_account_id' => 'accounts', 'top_up_account_id' => 'accounts']],
            'current_tax_settlements' => ['current_tax_posting_id corrects_id withholding_entry_id offset_account_id fx_account_id journal_entry_id prepared_by reviewed_by settled_on kind status authority source_currency functional_currency exchange_rate source_minor source_base_minor cit_minor levy_minor top_up_minor cit_base_minor levy_base_minor top_up_base_minor reviewed_at', [],
                ['current_tax_posting_id' => 'current_tax_postings', 'corrects_id' => 'current_tax_settlements',
                    'withholding_entry_id' => 'withholding_entries', 'offset_account_id' => 'accounts', 'fx_account_id' => 'accounts',
                    'journal_entry_id' => 'journal_entries', 'prepared_by' => 'actors', 'reviewed_by' => 'actors']],
            'deferred_tax_reviews' => ['prior_review_id journal_entry_id prepared_by reviewed_by asset_account_id liability_account_id expense_account_id oci_account_id equity_account_id reported_on currency status reviewed_at', [],
                ['prior_review_id' => 'deferred_tax_reviews', 'journal_entry_id' => 'journal_entries', 'prepared_by' => 'actors',
                    'reviewed_by' => 'actors', 'asset_account_id' => 'accounts', 'liability_account_id' => 'accounts', 'expense_account_id' => 'accounts',
                    'oci_account_id' => 'accounts', 'equity_account_id' => 'accounts']],
            'deferred_tax_items' => ['deferred_tax_review_id code description authority kind attribution source_account_id source_offset_account_id book_minor tax_basis_minor rate_percent difference_minor recognized_basis_minor asset_minor liability_minor unrecognized_minor exception', [],
                ['deferred_tax_review_id' => 'deferred_tax_reviews', 'source_account_id' => 'accounts', 'source_offset_account_id' => 'accounts'],
                ['deferred_tax_review_id', 'deferred_tax_reviews']],
            'tax_regimes' => ['country_code name effective_from effective_to active'],
            'migration_jobs' => ['uuid name status source_type source_filename source_sha256 detected_periods created_by approved_at approved_by', ['detected_periods'], ['created_by' => 'actors', 'approved_by' => 'actors']],
            'migration_items' => ['migration_job_id source_section source_location source_label detected_type period debit_minor credit_minor mapped_account_id confidence validation_status', [], ['migration_job_id' => 'migration_jobs', 'mapped_account_id' => 'accounts'], ['migration_job_id', 'migration_jobs']],
            'migration_imports' => ['migration_job_id source_sha256', [], ['migration_job_id' => 'migration_jobs']],
            'report_templates' => ['name slug category system active'],
        ];
        $registry = [];
        foreach ($definitions as $entity => $definition) {
            $json = $definition[1] ?? [];
            $registry[$entity] = ['fields' => array_values(array_diff(explode(' ', $definition[0]), $json)),
                'json' => $json, 'refs' => $definition[2] ?? [], 'owner' => $definition[3] ?? null];
        }

        return self::$registry = $registry;
    }

    public static function excludedSections(): array
    {
        return [
            'users_authentication' => 'Only actor name/display_name descriptors are portable; passwords, tokens, sessions and user security/preferences are excluded.',
            'roles_and_memberships' => 'Company memberships, roles and permission grants are not portable authority.',
            'infrastructure' => 'Sessions, password resets, cache, queues, failures, notifications, posting receipts and migration schema state are excluded.',
            'credentials' => 'API keys, webhooks/deliveries, SMTP, AI, encrypted settings, global/platform configuration and private storage paths are excluded.',
            'intake_review_queue' => 'Unapproved source intake queue and raw OCR text are excluded. Approved draft records include their verified private evidence. Preserve pending intake with an operator backup.',
            'internal_collaboration' => 'Internal review comments/flags remain company-private and are excluded from business portability; retain them in operator recovery.',
            'unstructured_json' => 'Unknown metadata, audit before/after/metadata/IP/user-agent, migration summary/provenance, tax calculations/regime rules, individual payroll allocation plans and payroll breakdown, and report definitions are excluded; structured business fields remain available.',
            'approvals' => 'Dormant polymorphic approval execution is unsupported; issued signature confirmation is historical context only.',
            'assets' => 'Attachment/branding/signature bytes require separately verified managed-file inventory; raw disk/path fields are excluded.',
            'withholding_register' => 'Full deduction evidence and policy history are included in company exports. User exports retain withholding amounts on selected allocations.',
            'procurement_controls' => 'Company exports retain purchasing history and linked order amendments for inspection. Matching rules and approval grants remain tenant controls. Recover active amendment claims and review evidence through a managed backup.',
            'inventory_controls' => 'Company exports retain stock, delivery dispatches, linked repairs, individual costs, valuations and recorded write-down reviews for inspection. Use a managed backup to recover linked stock and cost history, FIFO allocation provenance and private review evidence.',
            'financial_budget_controls' => 'Company exports retain approved budget versions and recorded cost classifications for inspection. Use a managed backup to recover classified history, budget controls and recorded exception approvals.',
            'staff_expense_controls' => 'Company archives retain staff expense records and private evidence for inspection. Use a managed backup to recover approvals, advance balances and control-account configuration.',
            'recurring_invoice_controls' => 'Company exports retain schedule and occurrence history for inspection. Use a managed backup to recover reviewed schedules with their generated invoices.',
            'asset_custody' => 'Equipment custody history requires company export and asset view authority. Use a managed backup to recover employee assignments and custody history.',
            'software_intangibles' => 'The company archive includes software recognition, lifecycle decisions, dated cost links and journals for inspection. Use a managed backup to recover this history and its private review narratives.',
            'company_leases' => 'Company archives include lease schedules and recorded accounting links for inspection. Use a managed backup to recover lease history and its review narratives.',
            'private_payroll' => 'Payroll records require company export and payroll view authority. The archive excludes individual assessment inputs, payslip identity links, payroll controls, private bank proof, payout and return allocations, beneficiary details and bank files. Recover them only through a managed backup.',
            'tax_filing_workbooks' => 'Frozen taxpayer workbooks, independent reviews and authority receipt history are excluded. Use a managed backup to recover this private evidence.',
            'execution' => 'This format supports data export and non-destructive inspection. It does not grant import, posting, signing, privilege or overwrite authority.',
        ];
    }

    public static function sanitize(string $entity, array $raw): array
    {
        $schema = self::entities()[$entity] ?? throw new InvalidArgumentException('Unsupported portable entity.');
        if ($entity === 'settings' && (empty($raw['company_id']) || filter_var($raw['encrypted'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || ! in_array($raw['key'] ?? null, self::SETTING_KEYS, true))) {
            return [];
        }
        $automatic = $entity === 'actors' ? ['id'] : ['id', 'company_id', 'created_at', 'updated_at'];
        if (in_array($entity, ['tax_regimes', 'actors'], true)) {
            $automatic = array_diff($automatic, ['company_id']);
        }
        $clean = self::pick($raw, [...$automatic, ...$schema['fields']]);
        if ($entity === 'business_documents' && ! isset($clean['service_contract_id'])) {
            unset($clean['service_contract_id']);
        }
        if ($entity === 'products') {
            if (empty($clean['specific_costing'])) {
                unset($clean['specific_costing']);
            } else {
                $clean['specific_costing'] = true;
            }
        }
        $bookDates = match ($entity) {
            'tax_returns' => ['period_start', 'period_end'],
            'current_tax_postings' => ['basis_start', 'basis_end', 'posting_on'],
            'current_tax_settlements' => ['settled_on'],
            'deferred_tax_reviews' => ['reported_on'],
            'inventory_nrv_reviews' => ['assessed_on'],
            default => [],
        };
        foreach ($bookDates as $field) {
            if (preg_match('/\A(\d{4}-\d{2}-\d{2}) 00:00:00\z/D', (string) ($clean[$field] ?? ''), $date)) {
                $clean[$field] = $date[1];
            }
        }
        if ($entity === 'deferred_tax_items' && isset($clean['exception'])) {
            $clean['exception'] = (bool) $clean['exception'];
        }
        if ($entity === 'contacts') {
            foreach (['registration_number', 'entity_type'] as $field) {
                if (! isset($clean[$field])) {
                    unset($clean[$field]);
                }
            }
        }
        if ($entity === 'journal_entries') {
            if (empty($clean['has_labour_allocation'])) {
                unset($clean['has_labour_allocation']);
            } else {
                $clean['has_labour_allocation'] = true;
            }
            if (empty($clean['has_vat_remittance'])) {
                unset($clean['has_vat_remittance']);
            } else {
                $clean['has_vat_remittance'] = true;
            }
        }
        if ($entity === 'fixed_assets') {
            if (empty($clean['has_custody_history'])) {
                unset($clean['has_custody_history']);
            } else {
                $clean['has_custody_history'] = true;
            }
        }
        if ($entity === 'software_intangibles') {
            if (empty($clean['impairment_minor'])) {
                unset($clean['impairment_minor']);
            }
            if (! isset($clean['disposed_on'])) {
                unset($clean['disposed_on']);
            }
        }
        if ($entity === 'projects') {
            foreach (['has_project_changes', 'has_service_contract'] as $flag) {
                if (empty($clean[$flag])) {
                    unset($clean[$flag]);
                } else {
                    $clean[$flag] = true;
                }
            }
            if (($clean['status'] ?? null) !== 'draft' || empty($clean['terms_locked'])) {
                unset($clean['terms_locked']);
            } else {
                $clean['terms_locked'] = true;
            }
        }
        if ($entity === 'journal_lines' && ! isset($clean['native_currency']) && ! isset($clean['native_amount_minor'])) {
            unset($clean['native_currency'], $clean['native_amount_minor']);
        }
        if ($entity === 'bank_reconciliations' && ! isset($clean['currency'])) {
            unset($clean['currency']);
        }
        if ($entity === 'bank_accounts' && ! isset($clean['ledger_opened_on'])) {
            unset($clean['ledger_opened_on']);
        }
        if ($entity === 'payment_allocations' && ! isset($clean['withholding_minor'])) {
            unset($clean['withholding_minor']);
        }
        // SQLite returns DECIMAL columns as numeric primitives; expose the same
        // fixed decimal strings as the Eloquent casts, never JSON binary floats.
        foreach (['exchange_rate' => 8, 'budget_exchange_rate' => 8, 'rate' => $entity === 'tax_codes' ? 6 : 8, 'tax_rate' => 6, 'quantity' => 4, 'discount_rate' => 6, 'confidence' => 4] as $field => $scale) {
            if (isset($clean[$field]) && (is_int($clean[$field]) || is_float($clean[$field]))) {
                $clean[$field] = number_format($clean[$field], $scale, '.', '');
            }
        }
        foreach ($schema['json'] as $field) {
            if (! array_key_exists($field, $raw)) {
                continue;
            }
            $value = $raw[$field];
            $plainSetting = $entity === 'settings' && ! in_array($raw['key'], ['document_defaults', 'document_enabled_currencies', 'menu_configuration'], true);
            if (is_string($value) && ! $plainSetting) {
                try {
                    $value = json_decode($value, true, 16, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    continue;
                }
            }
            $clean[$field] = self::json($entity, $field, $value, $raw);
        }

        return $clean;
    }

    private static function pick(array $data, array $keys): array
    {
        $result = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && (is_scalar($data[$key]) || $data[$key] === null)) {
                if (is_float($data[$key]) && ! is_finite($data[$key])) {
                    continue;
                }
                $result[$key] = $data[$key];
            }
        }

        return $result;
    }

    private static function rows(mixed $value, callable $sanitizer, int $maximum = 500): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return [];
        }
        if (count($value) > $maximum) {
            throw new InvalidArgumentException('Portable nested collection exceeds its supported limit.');
        }

        return array_values(array_map(fn ($row) => is_array($row) ? $sanitizer($row) : [], $value));
    }

    private static function json(string $entity, string $field, mixed $value, array $raw): mixed
    {
        if ($value === null) {
            return null;
        }
        if ($entity === 'settings') {
            return self::setting((string) $raw['key'], $value);
        }
        if (! is_array($value)) {
            return [];
        }
        if ($entity === 'document_templates') {
            return self::layout($value);
        }
        if ($field === 'detected_periods') {
            return self::rowsOfScalars($value, 200);
        }
        if ($entity === 'contacts') {
            return self::pick($value, ['contact_person']);
        }
        if ($entity === 'fixed_assets' && $field === 'policy_snapshot') {
            return self::pick($value, ['code', 'name', 'version', 'effective_from', 'useful_life_months', 'method', 'tax_class', 'source']);
        }
        if ($entity === 'project_change_orders') {
            return self::pick($value, ['currency', 'contract_value_minor', 'budget_minor', 'budget_exchange_rate', 'starts_on', 'ends_on']);
        }
        if ($entity === 'inventory_operations') {
            return match ($field) {
                'item_snapshot' => self::pick($value, ['sku', 'name', 'warehouse', 'destination_warehouse', 'invoice_number']),
                'serial_entries' => self::rows($value, fn ($row) => self::pick($row, ['serial_number', 'license_reference', 'warranty_until']), 100),
                default => [],
            };
        }
        if ($entity === 'withholding_entries' && $field === 'rule_snapshot') {
            return self::pick($value, ['code', 'name', 'rate', 'policy_reference', 'effective_from', 'effective_to']);
        }
        if ($entity === 'journal_entries') {
            $metadata = self::pick($value, ['currency', 'exchange_rate', 'source_sha256', 'depreciation_period']);
            if (($raw['source_type'] ?? null) === 'lease_payment') {
                $metadata += self::pick($value, ['lease_cash_interest_minor', 'lease_interest_cash_class']);
            }
            if (($raw['source_type'] ?? null) === 'bank_carrying_adjustment') {
                $metadata += self::pick($value, ['valuation_entry_no', 'original_entry_no', 'kind']);
            }

            return $metadata;
        }
        if ($entity === 'business_document_lines') {
            $clean = self::pick($value, ['gross_subtotal_minor', 'document_discount_minor', 'sales_category']);
            if (isset($value['custom_values'])) {
                $clean['custom_values'] = self::customValues($value['custom_values']);
            }
            if (array_key_exists('tax', $value)) {
                $clean['tax'] = is_array($value['tax']) ? self::pick($value['tax'], ['code', 'name', 'rate', 'version', 'account_id']) : null;
            }
            if (is_array($value['vat_posting'] ?? null)) {
                $clean['vat_posting'] = self::pick($value['vat_posting'], ['account_id', 'detail_account_id', 'base_subtotal_minor', 'base_tax_minor', 'prior_credited_minor']);
            }

            return $clean;
        }
        if ($entity !== 'business_documents') {
            return [];
        }

        return match ($field) {
            'metadata' => self::documentMetadata($value), 'customer_snapshot' => self::customer($value),
            'presentation' => self::presentation($value), 'presentation_snapshot' => self::snapshot($value),
            'signature_confirmation' => self::confirmation($value), default => [],
        };
    }

    private static function customer(array $value): array
    {
        return self::pick($value, ['name', 'address', 'contact_person', 'email', 'phone', 'tax_id']);
    }

    private static function layout(array $value): array
    {
        $clean = self::pick($value, ['schema_version', 'title', 'theme_color', 'logo_visible', 'letterhead_visible', 'letterhead_align', 'tax_identity_visible', 'amount_words_visible', 'reference_visible', 'header_mode', 'company_name_visible', 'address_visible', 'email_visible', 'phone_visible', 'tin_visible', 'vat_visible']);
        foreach (['columns' => ['key', 'label', 'visible'], 'blocks' => ['key', 'visible', 'align'], 'custom_columns' => ['key', 'label']] as $key => $allowed) {
            if (isset($value[$key])) {
                $clean[$key] = self::rows($value[$key], fn ($row) => self::pick($row, $allowed), ['columns' => 11, 'blocks' => 5, 'custom_columns' => 3][$key]);
            }
        }

        return $clean;
    }

    private static function terms(array $value): array
    {
        $clean = self::pick($value, ['mode', 'text']);
        if (isset($value['stages'])) {
            $clean['stages'] = self::rows($value['stages'], fn ($row) => self::pick($row, ['label', 'percentage']), 6);
        }

        return $clean;
    }

    private static function presentation(array $value): array
    {
        $clean = self::pick($value, ['template_id']);
        foreach (['bank_account_ids', 'signatory_ids'] as $key) {
            if (isset($value[$key])) {
                $clean[$key] = self::rowsOfScalars($value[$key], 4);
            }
        }
        if (isset($value['layout']) && is_array($value['layout'])) {
            $clean['layout'] = self::layout($value['layout']);
        }
        if (isset($value['payment_terms']) && is_array($value['payment_terms'])) {
            $clean['payment_terms'] = self::terms($value['payment_terms']);
        }

        return $clean;
    }

    private static function snapshot(array $value): array
    {
        $clean = self::pick($value, ['schema_version', 'captured_at', 'provenance', 'logo_data', 'letterhead_data', 'finalized_at']);
        if (isset($value['company']) && is_array($value['company'])) {
            $clean['company'] = self::pick($value['company'], ['name', 'legal_name', 'email', 'phone', 'address', 'tin', 'vat_number']);
        }
        if (isset($value['customer']) && is_array($value['customer'])) {
            $clean['customer'] = self::customer($value['customer']);
        }
        if (array_key_exists('template', $value)) {
            $clean['template'] = is_array($value['template']) ? self::pick($value['template'], ['id', 'name', 'version']) : null;
        }
        foreach (['banks' => ['id', 'name', 'bank_name', 'account_number', 'currency'], 'signatories' => ['id', 'name', 'title', 'signature_data'],
            'payment_schedule' => ['label', 'percentage', 'amount_minor']] as $key => $allowed) {
            if (isset($value[$key])) {
                $clean[$key] = self::rows($value[$key], fn ($row) => self::pick($row, $allowed), $key === 'payment_schedule' ? 6 : 4);
            }
        }
        if (isset($value['payment_terms']) && is_array($value['payment_terms'])) {
            $clean['payment_terms'] = self::terms($value['payment_terms']);
        }

        return $clean;
    }

    private static function confirmation(array $value): array
    {
        $clean = self::pick($value, ['version', 'kind', 'user_id', 'actor_name', 'confirmed_at', 'signed_at', 'review_sha256']);
        if (isset($value['signatory']) && is_array($value['signatory'])) {
            $clean['signatory'] = self::pick($value['signatory'], ['id', 'name', 'title']);
        }

        return $clean;
    }

    private static function documentMetadata(array $value): array
    {
        $clean = self::pick($value, ['ledger_effect', 'base_total_minor', 'base_tax_minor', 'base_balance_minor', 'customer_saved_from_document', 'duplicated_from_document_id', 'clone_warning', 'procurement_reference', 'contract_billing', 'contract_advance_applied_minor', 'recurring_invoice']);
        if (is_array($value['approval'] ?? null)) {
            $clean['approval'] = self::pick($value['approval'], ['user_id', 'at', 'review_sha256']);
        }
        if (is_array($value['document_adjustments'] ?? null)) {
            $adjustments = $value['document_adjustments'];
            $clean['document_adjustments'] = self::pick($adjustments, ['gross_subtotal_minor', 'discount_minor', 'net_subtotal_minor', 'tax_minor', 'total_minor']);
            if (is_array($adjustments['input'] ?? null)) {
                $clean['document_adjustments']['input'] = self::pick($adjustments['input'], ['account_id', 'sales_category', 'discount_type', 'discount_value', 'tax_code_id', 'tax_mode']);
            }
        }
        foreach (['detail_subtotals', 'base_details'] as $key) {
            if (! isset($value[$key]) || ! is_array($value[$key])) {
                continue;
            }
            if (count($value[$key]) > 500) {
                throw new InvalidArgumentException('Too many portable account buckets.');
            }
            $clean[$key] = [];
            foreach ($value[$key] as $account => $minor) {
                if (preg_match('/^(?:accounts:[A-Za-z0-9_-]{1,128}|[1-9][0-9]*)$/D', (string) $account) && (is_int($minor) || is_string($minor))) {
                    $clean[$key][$account] = $minor;
                }
            }
        }

        return $clean;
    }

    private static function customValues(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        if (count($value) > 3) {
            throw new InvalidArgumentException('Too many portable custom columns.');
        }
        $clean = [];
        foreach ($value as $key => $text) {
            if (preg_match('/^[a-z][a-z0-9_]{0,23}$/D', (string) $key) && (is_string($text) || $text === null)) {
                $clean[$key] = $text;
            }
        }

        return $clean;
    }

    private static function rowsOfScalars(mixed $value, int $maximum): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return [];
        }
        if (count($value) > $maximum) {
            throw new InvalidArgumentException('Portable scalar collection exceeds its supported limit.');
        }

        return array_values(array_filter($value, fn ($item) => is_string($item) || is_int($item)));
    }

    private static function setting(string $key, mixed $value): mixed
    {
        if ($key === 'document_defaults') {
            if (! is_array($value)) {
                return [];
            }
            $clean = self::pick($value, ['template_id', 'due_days', 'terms', 'notes', 'default_tax_code_id', 'currency']);
            foreach (['bank_account_ids', 'signatory_ids'] as $field) {
                if (isset($value[$field])) {
                    $clean[$field] = self::rowsOfScalars($value[$field], 4);
                }
            }
            if (isset($value['presentation']) && is_array($value['presentation'])) {
                $clean['presentation'] = self::layout($value['presentation']);
            }
            if (isset($value['payment_terms']) && is_array($value['payment_terms'])) {
                $clean['payment_terms'] = self::terms($value['payment_terms']);
            }

            return $clean;
        }
        if ($key === 'menu_configuration') {
            return self::rows($value, fn ($row) => self::pick($row, ['href', 'label', 'visible', 'order']), 50);
        }
        if ($key === 'document_enabled_currencies') {
            return self::rowsOfScalars($value, 11);
        }

        return is_scalar($value) || $value === null ? $value : null;
    }

    /** Scalar/nested type checks; graph, package byte limits and duplicate checks belong to inspection. */
    public static function validateRow(string $entity, array $row): array
    {
        $schema = self::entities()[$entity] ?? null;
        if (! $schema) {
            return ['Unsupported portable entity.'];
        }
        $allowed = [...$schema['fields'], ...$schema['json'], 'id', 'ref', 'company_ref', 'created_at', 'updated_at'];
        if (! in_array($entity, ['actors', 'tax_regimes'], true)) {
            $allowed[] = 'company_id';
        }
        $errors = [];
        foreach (array_diff(array_keys($row), $allowed) as $key) {
            $errors[] = 'Unsupported field: '.$key;
        }
        foreach ($row as $key => $value) {
            if ($value === null) {
                continue;
            }
            if (in_array($key, $schema['json'], true)) {
                if ($entity !== 'settings' && ! is_array($value)) {
                    $errors[] = $key.' must be structured JSON.';
                }
                if (is_array($value) && self::json($entity, $key, $value, $row) != $value) {
                    $errors[] = $key.' contains unsupported nested fields or types.';
                }

                continue;
            }
            if (! is_scalar($value)) {
                $errors[] = $key.' must be a scalar.';

                continue;
            }
            if ($key === 'ref' && ! self::portableReference($value, $entity)) {
                $errors[] = 'ref must identify this portable entity.';
            }
            if ($key === 'company_ref' && ! self::portableReference($value, 'companies')) {
                $errors[] = 'company_ref must identify a portable company.';
            }
            if ($key !== 'tax_id' && ($key === 'id' || str_ends_with($key, '_id') || str_ends_with($key, '_by')) && ! self::identifier($value)) {
                $errors[] = $key.' must be a positive source identifier.';
            }
            if (str_ends_with($key, '_minor') && (! self::integer($value) || abs((float) $value) > Money::MAX_MINOR)) {
                $errors[] = $key.' is outside supported integer minor units.';
            }
            if (in_array($key, ['currency', 'base_currency', 'native_currency', 'cash_currency'], true) && ! in_array($value, self::CURRENCIES, true)) {
                $errors[] = $key.' is not a supported currency.';
            }
            if (in_array($key, ['exchange_rate', 'budget_exchange_rate', 'rate', 'quantity', 'discount_rate', 'confidence'], true) && ! preg_match('/^[+-]?\d{1,18}(?:\.\d{1,8})?$/D', (string) $value)) {
                $errors[] = $key.' must be a plain decimal with at most eight fractional places.';
            }
            if (in_array($key, ['active', 'system', 'completed', 'terms_locked', 'has_project_changes', 'has_labour_allocation', 'has_vat_remittance', 'has_service_contract', 'has_custody_history', 'month_end'], true) && ! in_array($value, [true, false, 0, 1, '0', '1'], true)) {
                $errors[] = $key.' must be boolean.';
            }
            if (in_array($key, ['exchange_rate', 'budget_exchange_rate'], true) && (! is_numeric($value) || (float) $value <= 0 || ! preg_match('/^\d{1,10}(?:\.\d{1,8})?$/D', (string) $value))) {
                $errors[] = 'exchange_rate must be positive with at most eight fractional places.';
            }
            if ((in_array($key, ['discount_rate', 'confidence'], true) || ($entity === 'tax_codes' && $key === 'rate')) && (! is_numeric($value) || (float) $value < 0 || (float) $value > 1)) {
                $errors[] = $key.' must be between zero and one.';
            }
            if (in_array($key, ['issue_date', 'due_date', 'transaction_date', 'payment_date', 'entry_date', 'effective_date', 'starts_on', 'ends_on', 'renew_by_on', 'evidence_on', 'effective_on', 'acquired_on', 'disposed_on', 'period_start', 'period_end', 'effective_from', 'effective_to', 'movement_date', 'financial_year_start', 'worked_on', 'posting_on', 'reversal_on', 'reallocate_from', 'scheduled_on', 'next_on', 'assessed_on'], true) && ! self::date($value)) {
                $errors[] = $key.' must be an ISO calendar date.';
            }
            if (is_string($value) && (in_array($key, ['description', 'scope_change'], true) ? mb_strlen($value) : strlen($value)) > (in_array($key, ['notes', 'terms', 'evidence'], true) ? 10000 : (in_array($key, ['description', 'scope_change'], true) ? 4000 : 2000))) {
                $errors[] = $key.' exceeds the supported text length.';
            }
            if (in_array($key, ['sha256', 'source_sha256', 'source_hash'], true) && ! preg_match('/^[a-f0-9]{64}$/D', (string) $value)) {
                $errors[] = $key.' must be a SHA-256 digest.';
            }
            if (isset($schema['refs'][$key]) && is_string($value) && str_contains($value, ':') && ! self::portableReference($value, $schema['refs'][$key])) {
                $errors[] = $key.' points to the wrong portable entity.';
            }
        }
        if ($entity === 'settings' && (! in_array($row['key'] ?? null, self::SETTING_KEYS, true))) {
            $errors[] = 'Unsupported portable setting.';
        }
        if ($entity === 'bank_accounts' && isset($row['ledger_opened_on']) && ! self::date($row['ledger_opened_on'])) {
            $errors[] = 'ledger_opened_on must be an ISO calendar date.';
        }
        if ($entity === 'withholding_remittance_returns' && (! self::date($row['returned_on'] ?? null) || ($row['cash_minor'] ?? 0) <= 0
            || ! in_array($row['status'] ?? null, ['pending', 'approved', 'declined'], true))) {
            $errors[] = 'Invalid withholding cash return amount, date or review status.';
        }
        if ($entity === 'withholding_remittance_return_items' && (($row['amount_minor'] ?? 0) <= 0 || ($row['base_amount_minor'] ?? -1) < 0)) {
            $errors[] = 'Invalid withholding cash return allocation.';
        }
        if ($entity === 'settings' && array_key_exists('value', $row)) {
            if (in_array($row['key'] ?? '', ['default_theme'], true) && ! in_array($row['value'], ['system', 'light', 'dark'], true)) {
                $errors[] = 'Unsupported default theme.';
            }
            if (($row['key'] ?? '') === 'locale' && ! in_array($row['value'], ['en-NG', 'en-GB', 'en-US'], true)) {
                $errors[] = 'Unsupported locale.';
            }
            if (($row['key'] ?? '') === 'timezone' && (! is_string($row['value']) || ! in_array($row['value'], \DateTimeZone::listIdentifiers(), true))) {
                $errors[] = 'Unsupported timezone.';
            }
            if (($row['key'] ?? '') === 'document_enabled_currencies' && (! is_array($row['value']) || array_diff($row['value'], self::CURRENCIES))) {
                $errors[] = 'Unsupported enabled currency.';
            }
        }
        if ($entity === 'business_documents' && isset($row['type']) && ! in_array($row['type'], self::DOCUMENT_TYPES, true)) {
            $errors[] = 'Unsupported document type.';
        }
        if ($entity === 'contacts') {
            if (isset($row['type']) && ! in_array($row['type'], ['customer', 'supplier', 'both'], true)) {
                $errors[] = 'Unsupported contact type.';
            }
            if (isset($row['entity_type']) && (! is_string($row['entity_type']) || ! isset(ContactTaxProfile::ENTITY_TYPES[$row['entity_type']]))) {
                $errors[] = 'Unsupported contact entity type.';
            }
            if (isset($row['registration_number']) && (! is_string($row['registration_number']) || trim($row['registration_number']) !== $row['registration_number']
                || mb_strlen($row['registration_number']) > ContactTaxProfile::REGISTRATION_LIMIT
                || preg_match(ContactTaxProfile::REGISTRATION_PATTERN, $row['registration_number']) !== 1)) {
                $errors[] = 'Invalid contact registration number.';
            }
        }
        if ($entity === 'timesheet_lines' && (! self::integer($row['minutes'] ?? null) || $row['minutes'] < 1 || $row['minutes'] > 1440
            || isset($row['project_id']) !== isset($row['cost_code_id']))) {
            $errors[] = 'Invalid timesheet minutes or project classification.';
        }
        if ($entity === 'contract_obligations' && (! in_array($row['method'] ?? null, ['milestone', 'progress'], true)
            || ($row['price_minor'] ?? 0) <= 0 || ! self::integer($row['earned_bps'] ?? null) || $row['earned_bps'] < 0 || $row['earned_bps'] > 10000
            || ($row['method'] === 'milestone' && ! in_array((int) $row['earned_bps'], [0, 10000], true))
            || ($row['earned_minor'] ?? -1) < 0 || $row['earned_minor'] > $row['price_minor'])) {
            $errors[] = 'Invalid service obligation price, method or recorded progress.';
        }
        if ($entity === 'project_change_orders') {
            $status = $row['status'] ?? null;
            if (! in_array($status, ['pending', 'approved', 'declined'], true) || isset($row['effective_on']) !== ($status === 'approved')
                || isset($row['reviewed_at']) !== ($status !== 'pending') || (isset($row['effective_on']) && $row['effective_on'] < ($row['evidence_on'] ?? ''))
                || (isset($row['reviewed_by']) && ($status === 'pending' || $row['reviewed_by'] === ($row['requested_by'] ?? null)))) {
                $errors[] = 'Invalid project change review history.';
            }
            foreach (['original_terms', 'proposed_terms'] as $field) {
                $terms = $row[$field] ?? null;
                if (! is_array($terms) || ! self::validProjectTerms($terms)) {
                    $errors[] = 'Invalid project terms snapshot.';
                }
            }
            if (($row['original_terms']['currency'] ?? null) !== ($row['proposed_terms']['currency'] ?? null)) {
                $errors[] = 'A recorded project change must preserve its contract currency.';
            }
        }
        if ($entity === 'oem_license_terms') {
            $allowed = match ($row['kind'] ?? null) {
                'initial' => ['approved'],
                'renewal' => ['pending', 'approved', 'declined'],
                default => [],
            };
            if (! in_array($row['status'] ?? null, $allowed, true)
                || ! self::integer($row['seats'] ?? null) || $row['seats'] < 1 || $row['seats'] > 2147483647
                || ($row['starts_on'] ?? '') > ($row['ends_on'] ?? '') || ($row['renew_by_on'] ?? '') > ($row['ends_on'] ?? '')) {
                $errors[] = 'Invalid licence term dates, seat count or lifecycle state.';
            }
            $reviewed = ($row['kind'] ?? null) === 'renewal' && in_array($row['status'] ?? null, ['approved', 'declined'], true);
            if (isset($row['reviewed_at']) !== $reviewed || (isset($row['reviewed_by'])
                && (! $reviewed || $row['reviewed_by'] === ($row['recorded_by'] ?? null)))) {
                $errors[] = 'Invalid licence renewal review history.';
            }
        }
        if ($entity === 'payments' && isset($row['direction']) && ! in_array($row['direction'], ['receipt', 'payment'], true)) {
            $errors[] = 'Unsupported payment direction.';
        }
        if (isset($row['status'])) {
            $statuses = match ($entity) {
                'business_documents' => ['draft', 'approved', 'posted', 'paid', 'cancelled'], 'journal_entries', 'quick_transactions', 'payments' => ['draft', 'posted'],
                'fixed_assets' => ['active', 'archived', 'disposed', 'retired'],
                'fiscal_years' => ['open', 'closed'], 'accounting_periods' => ['open', 'locked'],
                'migration_jobs' => ['uploaded', 'analysing', 'review', 'failed', 'imported'], default => null,
            };
            if ($statuses && ! in_array($row['status'], $statuses, true)) {
                $errors[] = 'Unsupported '.$entity.' status.';
            }
        }
        if (in_array($entity, ['asset_policies', 'fixed_assets'], true)) {
            if (isset($row['useful_life_months']) && (! self::integer($row['useful_life_months']) || $row['useful_life_months'] < 1 || $row['useful_life_months'] > 1200)) {
                $errors[] = 'Unsupported asset useful life.';
            }
            if (isset($row['method']) && $row['method'] !== 'straight_line') {
                $errors[] = 'Unsupported depreciation method.';
            }
            if (isset($row['tax_class']) && ! in_array($row['tax_class'], [1, 2, 3], true)) {
                $errors[] = 'Unsupported asset tax class.';
            }
        }
        if ($entity === 'asset_custody_events') {
            foreach (['custodian' => 255, 'employee_number' => 255, 'location' => 150, 'reference' => 255,
                'previous_custodian' => 255, 'previous_employee_number' => 255, 'previous_location' => 255] as $field => $limit) {
                if (isset($row[$field]) && (! is_string($row[$field]) || mb_strlen($row[$field]) > $limit)) {
                    $errors[] = 'Invalid custody event '.$field.'.';
                }
            }
            $validMovement = match ($row['action'] ?? null) {
                'assign' => filled($row['custodian'] ?? null) && filled($row['employee_number'] ?? null),
                'return' => filled($row['previous_custodian'] ?? null) && ! isset($row['custodian']) && ! isset($row['employee_number']),
                default => false,
            };
            if (! $validMovement || ! self::date($row['occurred_on'] ?? null) || blank($row['location'] ?? null) || blank($row['reference'] ?? null)) {
                $errors[] = 'Invalid recorded custody movement.';
            }
        }
        if ($entity === 'software_intangibles') {
            $developed = ($row['origin'] ?? null) === 'developed';
            $recognised = in_array($row['status'] ?? null, ['active', 'disposed'], true);
            $disposed = ($row['status'] ?? null) === 'disposed';
            $impairment = $row['impairment_minor'] ?? 0;
            if (! in_array($row['origin'] ?? null, ['purchased', 'developed'], true)
                || ! in_array($row['status'] ?? null, ['pending', 'active', 'declined', 'disposed'], true)
                || ! self::date($row['available_on'] ?? null)
                || ($disposed !== isset($row['disposed_on'])) || ($disposed && (! self::date($row['disposed_on']) || $row['disposed_on'] < $row['available_on']))
                || ($developed && (! self::date($row['criteria_met_on'] ?? null) || $row['criteria_met_on'] > $row['available_on']))
                || ($developed !== isset($row['wip_account_id'])) || (! $developed && isset($row['criteria_met_on']))
                || (($developed && $recognised) !== isset($row['recognition_journal_id']))
                || ! self::integer($row['useful_life_months'] ?? null) || $row['useful_life_months'] < 1 || $row['useful_life_months'] > 1200
                || ! self::integer($row['cost_minor'] ?? null) || $row['cost_minor'] < 1
                || ! self::integer($row['amortised_minor'] ?? null) || $row['amortised_minor'] < 0 || $row['amortised_minor'] > $row['cost_minor']
                || ! self::integer($impairment) || $impairment < 0 || $impairment > $row['cost_minor'] - $row['amortised_minor']
                || (! $recognised && ((int) $row['amortised_minor'] !== 0 || (int) $impairment !== 0))) {
                $errors[] = 'Invalid software asset recognition history.';
            }
        }
        if (in_array($entity, ['software_intangible_costs', 'software_amortisations'], true)) {
            $date = $entity === 'software_amortisations' ? 'posting_on' : 'incurred_on';
            if (! self::date($row[$date] ?? null) || ! self::integer($row['amount_minor'] ?? null) || $row['amount_minor'] < 1
                || (isset($row['claimed_line_id']) && $row['claimed_line_id'] !== ($row['source_line_id'] ?? null))) {
                $errors[] = 'Invalid recorded software cost or amortisation.';
            }
        }
        if ($entity === 'software_asset_actions') {
            $kind = $row['kind'] ?? null;
            $status = $row['status'] ?? null;
            $impairmentAction = in_array($kind, ['impairment', 'reversal'], true);
            if (! in_array($kind, ['life_change', 'impairment', 'reversal', 'disposal'], true)
                || ! in_array($status, ['pending', 'applied', 'declined'], true)
                || ! self::integer($row['sequence'] ?? null) || $row['sequence'] < 1 || $row['sequence'] > 4294967295
                || ! self::date($row['effective_on'] ?? null) || ! self::date($row['schedule_ends_on'] ?? null)
                || (($kind === 'life_change') !== isset($row['remaining_life_months']))
                || (isset($row['remaining_life_months']) && (! self::integer($row['remaining_life_months']) || $row['remaining_life_months'] < 1 || $row['remaining_life_months'] > 1200))
                || ($impairmentAction !== isset($row['recoverable_minor'], $row['impairment_account_id'], $row['impairment_expense_id']))
                || (($kind === 'disposal') !== isset($row['proceeds_minor']))
                || (($status === 'applied' && $kind !== 'life_change') !== isset($row['journal_entry_id']))) {
                $errors[] = 'Invalid software asset action state.';
            }
            foreach (['amortised_before_minor', 'impairment_before_minor', 'impairment_after_minor', 'carrying_before_minor',
                'carrying_after_minor', 'unimpaired_before_minor', 'recoverable_minor', 'proceeds_minor'] as $amount) {
                if (($row[$amount] ?? 0) < 0) {
                    $errors[] = 'Software action amounts must be nonnegative.';
                }
            }
        }
        if ($entity === 'company_leases') {
            $rate = $row['discount_percent'] ?? null;
            $active = ($row['status'] ?? null) === 'active';
            if (! in_array($row['status'] ?? null, ['pending', 'active', 'declined'], true)
                || ! in_array($row['category'] ?? null, ['office', 'colocation'], true)
                || ! in_array($row['interest_cash_class'] ?? null, ['financing', 'operating'], true)
                || ! (is_string($rate) || is_int($rate)) || ! preg_match('/^\d{1,3}(?:\.\d{1,6})?$/D', (string) $rate) || $rate > 100
                || ! self::date($row['commences_on'] ?? null) || ! self::date($row['expires_on'] ?? null) || $row['expires_on'] <= $row['commences_on']
                || ($active !== isset($row['recognition_journal_id']))
                || (isset($row['accrued_through']) && (! $active || ! self::date($row['accrued_through']) || $row['accrued_through'] < $row['commences_on']))) {
                $errors[] = 'Invalid lease terms or review state.';
            }
        }
        if ($entity === 'lease_initial_costs' && (! self::date($row['incurred_on'] ?? null) || ($row['amount_minor'] ?? 0) == 0
            || (isset($row['claimed_line_id']) && $row['claimed_line_id'] !== ($row['source_line_id'] ?? null)))) {
            $errors[] = 'Invalid lease opening evidence.';
        }
        if ($entity === 'vat_remittance_reviews' && (! self::date($row['period_start'] ?? null) || ! str_ends_with($row['period_start'], '-01')
            || ! self::date($row['paid_on'] ?? null) || $row['paid_on'] < $row['period_start'] || ($row['amount_minor'] ?? 0) <= 0
            || ! in_array($row['status'] ?? null, ['pending', 'confirmed', 'declined'], true)
            || (($row['status'] === 'pending') === isset($row['reviewed_at'])))) {
            $errors[] = 'Invalid VAT remittance date, amount or review state.';
        }
        if ($entity === 'current_tax_postings' && (! self::date($row['basis_start'] ?? null) || ! self::date($row['basis_end'] ?? null)
            || ! self::date($row['posting_on'] ?? null) || $row['basis_start'] > $row['basis_end'] || $row['basis_end'] > $row['posting_on']
            || ! in_array($row['status'] ?? null, ['pending', 'posted', 'declined'], true)
            || (($row['status'] === 'pending') === isset($row['reviewed_at'])))) {
            $errors[] = 'Invalid current tax basis dates, posting date or review state.';
        }
        if ($entity === 'current_tax_settlements' && (! self::date($row['settled_on'] ?? null)
            || ! in_array($row['kind'] ?? null, ['credit', 'cash'], true)
            || (($row['kind'] ?? null) === 'credit') !== isset($row['withholding_entry_id'])
            || ! in_array($row['status'] ?? null, ['pending', 'posted', 'declined'], true)
            || (($row['status'] === 'pending') === isset($row['reviewed_at']))
            || (($row['status'] === 'posted') !== isset($row['journal_entry_id']))
            || ($row['source_minor'] ?? 0) <= 0 || ($row['source_base_minor'] ?? 0) <= 0)) {
            $errors[] = 'Invalid current tax settlement dates, source amounts or review state.';
        }
        if ($entity === 'deferred_tax_reviews' && (! self::date($row['reported_on'] ?? null)
            || ! in_array($row['status'] ?? null, ['pending', 'posted', 'declined'], true)
            || (($row['status'] === 'pending') === isset($row['reviewed_at']))
            || ($row['status'] !== 'posted' && isset($row['journal_entry_id'])))) {
            $errors[] = 'Invalid deferred tax date or review state.';
        }
        if ($entity === 'deferred_tax_items' && (! in_array($row['kind'] ?? null, ['asset', 'liability', 'loss', 'credit'], true)
            || ! in_array($row['attribution'] ?? null, ['expense', 'oci', 'equity'], true)
            || ! is_bool($row['exception'] ?? null) || ! preg_match('/^[A-Z0-9][A-Z0-9_-]{0,31}$/D', $row['code'] ?? '')
            || ! preg_match('/^\d{1,3}(?:\.\d{1,6})?$/D', (string) ($row['rate_percent'] ?? '')))) {
            $errors[] = 'Invalid deferred tax item, presentation or rate.';
        }
        if ($entity === 'lease_periods' && (! self::date($row['due_on'] ?? null) || ($row['payment_minor'] ?? 0) <= 0
            || ($row['opening_minor'] ?? -1) < 0 || ($row['closing_minor'] ?? -1) < 0 || ($row['interest_minor'] ?? -1) < 0
            || ($row['paid_minor'] ?? -1) < 0 || ($row['paid_minor'] ?? 0) > ($row['payment_minor'] ?? 0)
            || ($row['cash_interest_minor'] ?? -1) < 0 || ($row['cash_interest_minor'] ?? 0) > ($row['payment_minor'] ?? 0))) {
            $errors[] = 'Invalid lease instalment dates or amounts.';
        }
        if ($entity === 'lease_accruals' && (! self::date($row['posting_on'] ?? null) || ($row['interest_minor'] ?? -1) < 0
            || ($row['depreciation_minor'] ?? -1) < 0 || (($row['interest_minor'] ?? 0) === 0 && ($row['depreciation_minor'] ?? 0) === 0))) {
            $errors[] = 'Invalid lease accrual dates or amounts.';
        }
        if ($entity === 'lease_payments' && (! self::date($row['paid_on'] ?? null)
            || ! in_array($row['status'] ?? null, ['pending', 'posted', 'declined'], true)
            || ((($row['status'] ?? null) === 'posted') !== isset($row['journal_entry_id'])))) {
            $errors[] = 'Invalid lease payment status or date.';
        }
        if (in_array($entity, ['lease_payments', 'lease_payment_allocations'], true)
            && (($row['amount_minor'] ?? 0) <= 0 || ($row['cash_interest_minor'] ?? -1) < 0 || $row['cash_interest_minor'] > $row['amount_minor'])) {
            $errors[] = 'Invalid lease payment amounts.';
        }
        if ($entity === 'tax_codes' && isset($row['usage']) && ! in_array($row['usage'], ['sales', 'purchase', 'both'], true)) {
            $errors[] = 'Unsupported TaxCode usage.';
        }
        if ($entity === 'financial_budget_versions' && array_key_exists('mode', $row)) {
            if (! in_array($row['mode'], array_keys(AnnualFinancialBudget::MODES), true)) {
                $errors[] = 'Unsupported annual budget spending mode.';
            }
            unset($row['mode']);
        }
        self::nestedErrors($row, '', $errors);

        return array_values(array_unique($errors));
    }

    private static function identifier(mixed $value): bool
    {
        return (is_int($value) || is_string($value)) && (preg_match('/^[1-9][0-9]{0,18}$/D', (string) $value) === 1 || self::portableReference($value));
    }

    private static function portableReference(mixed $value, ?string $entity = null): bool
    {
        if (! is_string($value)) {
            return false;
        }
        if ($entity === null && preg_match('/^source:[a-f0-9]{64}$/D', $value)) {
            return true;
        }
        if (! preg_match('/^([a-z][a-z0-9_]{0,50}):([A-Za-z0-9_-]{1,128})$/D', $value, $match)) {
            return false;
        }

        return isset(self::entities()[$match[1]]) && ($entity === null || $match[1] === $entity);
    }

    private static function validProjectTerms(array $terms): bool
    {
        if (count($terms) !== 6 || ! in_array($terms['currency'] ?? null, self::CURRENCIES, true)) {
            return false;
        }
        foreach (['budget_minor', 'contract_value_minor'] as $field) {
            if (! self::integer($terms[$field] ?? null) || $terms[$field] < 0 || $terms[$field] > Money::MAX_MINOR) {
                return false;
            }
        }
        $rate = $terms['budget_exchange_rate'] ?? null;
        if (! array_key_exists('budget_exchange_rate', $terms) || ($rate !== null && (! is_string($rate) || ! preg_match('/^\d{1,10}\.\d{8}$/D', $rate) || ! preg_match('/[1-9]/', $rate)))) {
            return false;
        }
        foreach (['starts_on', 'ends_on'] as $field) {
            if (! array_key_exists($field, $terms) || ($terms[$field] !== null && ! self::date($terms[$field]))) {
                return false;
            }
        }

        return ! isset($terms['starts_on'], $terms['ends_on']) || $terms['starts_on'] <= $terms['ends_on'];
    }

    private static function integer(mixed $value): bool
    {
        return (is_int($value) || is_string($value)) && preg_match('/^-?\d{1,16}$/D', (string) $value) === 1;
    }

    private static function date(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private static function nestedErrors(array $value, string $prefix, array &$errors, int $depth = 0): void
    {
        if ($depth > 12) {
            $errors[] = 'Nested data exceeds supported depth.';

            return;
        }
        foreach ($value as $key => $item) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($item)) {
                self::nestedErrors($item, $path, $errors, $depth + 1);

                continue;
            }
            if (is_object($item) || is_resource($item)) {
                $errors[] = $path.' contains unsupported data.';

                continue;
            }
            if (preg_match('/^(password|password_hash|remember_token|smtp_password|app_key|api_key|token|secret|source_path|signature_path|logo_path|disk|path)$/iD', (string) $key)) {
                $errors[] = $path.' is not portable.';
            }
            if (in_array($key, ['logo_data', 'letterhead_data', 'signature_data'], true) && $item !== null
                && (! is_string($item) || strlen($item) > 3 * 1024 * 1024 || ! preg_match('#^data:image/(png|jpeg|webp);base64,[A-Za-z0-9+/]*={0,2}$#D', $item))) {
                $errors[] = $path.' must be a bounded raster data URI.';
            }
            if ($key === 'theme_color' && (! is_string($item) || ! preg_match('/^#[0-9a-fA-F]{6}$/D', $item))) {
                $errors[] = $path.' must be a six-digit colour.';
            }
            if ($key === 'letterhead_align' && ! in_array($item, ['left', 'center', 'right'], true)) {
                $errors[] = $path.' must be left, center or right.';
            }
            if (in_array($key, ['visible', 'logo_visible', 'letterhead_visible', 'tax_identity_visible', 'amount_words_visible', 'reference_visible', 'company_name_visible', 'address_visible', 'email_visible', 'phone_visible', 'tin_visible', 'vat_visible', 'customer_saved_from_document'], true)
                && ! in_array($item, [true, false, 0, 1, '0', '1'], true)) {
                $errors[] = $path.' must be boolean.';
            }
            if ($key === 'header_mode' && ! in_array($item, ['standard', 'artwork_replace'], true)) {
                $errors[] = $path.' has an unsupported header mode.';
            }
            $target = match ($path) {
                'metadata.document_adjustments.input.account_id' => 'accounts',
                'metadata.document_adjustments.input.tax_code_id' => 'tax_codes',
                'metadata.tax.account_id', 'metadata.vat_posting.account_id', 'metadata.vat_posting.detail_account_id' => 'accounts',
                'metadata.approval.user_id' => 'actors',
                default => null,
            };
            if ($target && $item !== null && (! self::identifier($item)
                || (is_string($item) && str_contains($item, ':') && ! self::portableReference($item, $target)))) {
                $errors[] = $path.' points to an invalid portable '.$target.' record.';
            }
            if ($path === 'metadata.document_adjustments.input.tax_mode' && $item !== 'line') {
                $errors[] = $path.' has an unsupported VAT calculation mode.';
            }
            if ($key === 'align' && ! in_array($item, ['left', 'center', 'right'], true)) {
                $errors[] = $path.' has an unsupported alignment.';
            }
            if ($key === 'mode' && ! in_array($item, ['text', 'percentage'], true)) {
                $errors[] = $path.' has an unsupported payment-term mode.';
            }
            if ($key === 'percentage' && (! is_string($item) && ! is_int($item) || ! preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D', (string) $item) || (float) $item <= 0 || (float) $item > 100)) {
                $errors[] = $path.' must be a percentage above zero and no more than 100.';
            }
            if (is_string($item) && ! in_array($key, ['logo_data', 'letterhead_data', 'signature_data'], true)
                && ($key === 'description' ? mb_strlen($item) : strlen($item)) > (in_array($key, ['notes', 'terms', 'evidence'], true) ? 10000 : ($key === 'description' ? 4000 : 2000))) {
                $errors[] = $path.' exceeds the supported text length.';
            }
            if (str_ends_with((string) $key, '_minor') && $item !== null && (! self::integer($item) || abs((float) $item) > Money::MAX_MINOR)) {
                $errors[] = $path.' has invalid integer minor units.';
            }
        }
    }
}
