# Antigravity Completion Report — TSL Business ERP (16-Area Remediation)

**Prepared for:** NTK & independent Codex production-readiness audit  
**Date:** 5 December 2026  
**Checkout:** `C:\Users\NTK\Projects\TSL-Nsikan\TSL_Business_Laravel`  
**Overall Local Scope Status:** **VERIFIED COMPLETE** (ready for independent Codex production-readiness audit)  
**Hosted / Live Deployment Status:** **NOT DEPLOYED — GATED** (pending Codex audit, Finance/Owner sign-offs, hosted environment checks, and explicit NTK authorisation)

---

## 1. Executive Summary & Takeover Reconciliation

When Antigravity took over the shared checkout on 5 December 2026:

1. **Prior work verified:** All actionable local implementation items across all 16 areas of `files/ERP Evaluation Requirements Checklist_Technovative Solutions Ltd..pdf` had been implemented in the working tree, including the final Area 3 correction carrying earlier foreign-bank valuations through already-posted transfer and Quick Transaction reversals (superseding the reversal hold noted in `ANTIGRAVITY_TAKEOVER_2026-12-05.md`).
2. **Interrupted integrated acceptance reconciled:** Both in-progress 682-test integrated runs started before handover had finished with **1 identical failure** out of 682 tests (14,787 assertions):
   - `Tests\Feature\SettingsLifecycleTest::test_revoked_company_context_still_allows_logout_and_authorized_company_switch` asserted a hardcoded redirect to `/dashboard` when switching to a second company where the user had active membership with no assigned role (`dashboard.view` absent).
   - Under Area 16 (`CompanyContext::landingPath()`), `CompanyController::switch()` intentionally redirects members without `dashboard.view` or module grants to `/profile` (preventing an immediate HTTP 403).
   - **Resolution:** Updated `tests/Feature/SettingsLifecycleTest.php` lines 276–277 to assert `assertRedirect('/profile')` plus `$this->get('/profile')->assertOk()`. Zero runtime application files changed.
3. **Final integrated acceptance completed:**
   - **SQLite full suite:** **PASS — 682 tests, 14,792 assertions, 0 failures** (`WORKING/TEMP/erp-software-lifecycle/antigravity-final-sqlite/suite.log`).
   - **Disposable MySQL 8.4.9 full suite:** **PASS — 682 tests, 14,792 assertions, 0 failures** (`WORKING/TEMP/erp-integrated-acceptance/mysql-suite-antigravity-final.log`).
   - **Guarded MySQL 8.4.9 `documents.3` upgrade + rollback-source rehearsal:** **PASS** across `baseline`, `upgrade` (21 → 75 migrations, +54 additive migrations, 203/203 original rows and private signature file preserved, repeat migration no-op), and `rollback-source` (previous `documents.3` source booted on the upgraded MySQL schema without downgrading) (`WORKING/TEMP/erp-integrated-acceptance/mysql-upgrade-antigravity-final.log`, `upgrade-mysql-antigravity-final/probe.log`).
   - **SQLite `documents.3` upgrade + rollback-source rehearsal:** **PASS** carried forward with byte-identical runtime source (`upgrade-sqlite-regulated-signing/probe.log`).
   - **TypeScript (`tsc --noEmit`), isolated Vite build (2,567 modules, 157 manifest entries, 160 assets), Pint (`SettingsLifecycleTest.php`), `php -l`, `git diff --check`, source manifest, and all three published `documents.3` ZIP SHA-256 checksums:** **PASS**.

No live preview deployment, database write, role edit, credential change, or new release ZIP was created. Private credential files (`files/TSL_Business_CURRENT_TEST_CREDENTIALS.json`, `files/TSL_Business_CURRENT_TEST_LOGIN_GUIDE.md`) remain private, Git-ignored, and excluded from this report.

---

## 2. Full 16-Area Checklist Coverage Matrix

Every area from `files/ERP Evaluation Requirements Checklist_Technovative Solutions Ltd..pdf` is mapped below. Local browser, PDF, XLSX, concurrency, and dual-engine test artifacts live under `WORKING/erp-evaluation/` and `WORKING/TEMP/`.

| Area | Original Checklist Scope | Implemented / Already Supported / Deferred | Local Verification & Evidence | Local Verdict | Open Readiness Dependencies (Owner / Finance / Provider / Hosted) |
| --- | --- | --- | --- | --- | --- |
| **1. General Ledger & Financial Accounting** | Double-entry core, balanced TB, IFRS statements, IT-specific CoA accounts, Gross Profit / Cost of Sales isolation (IAS 1), IFRS 15 / IAS 38 / IFRS 16 / WHT / Payroll control accounts, cost-centre/department segments | Double-entry core & 12 fiscal periods retained. Added dedicated control accounts and policies for contract assets, deferred revenue, contract fulfilment costs, WHT, payroll liabilities, software intangibles, leases, supplier recoveries, staff advances, and dedicated bank GLs. Separated Cost of Sales (5000), Gross Profit, and Gross Margin % on Dashboard, Management Report Pack, Income Statement, PDF, and XLSX. Added department, cost-centre, and cost-code dimensions. | Integrated 682-test SQLite/MySQL suites; `WORKING/erp-evaluation/gross-profit-browser.json`, `gross-profit-mobile.png`, `gross-profit-pdf.png`; `REMEDIATION.md` (Gross profit, Financial classifications, Service contracts, Software, Leases). | **VERIFIED** (local) | Finance confirmation of live Chart of Accounts classifications, control account mappings, and legacy balances; hosted acceptance. |
| **2. Accounts Payable & Accounts Receivable** | Sales/Purchase docs, Contact TIN/CAC/entity type & payment terms, Project field on Invoices, formal AR/AP Aging (30/60/90/91–120/120+), WHT on AP/AR settlements, 3-way PO/GRN matching, recurring SLA/subscription billing | Added TIN, CAC/registration number, entity type, and payment days on Contacts; Project selection on New Invoice; dated AR/AP aging through 91–120 and >120 days; WHT settlement & customer credit register; 3-way bill matching (single and multi-order) with original-line & stock-backed credits and supplier recoveries; monthly/quarterly/yearly recurring invoice schedules producing drafts for independent approval. | Integrated 682-test SQLite/MySQL suites (`ContactManagementTest`, `BusinessAnalysisTest`, `RecurringInvoiceWorkflowTest`, `WithholdingSettlementTest`, `ProcurementWorkflowTest`); `contact-profile-browser.json`, `contact-profile-mobile.png`, `recurring-invoice-browser.json`, `recurring-invoice-mobile.png`. | **VERIFIED** (local) | Hosted acceptance; Finance confirmation of recurring schedule reviewer grants and hosted Laravel scheduler activation. |
| **3. Bank Reconciliation & Cash Management** | Enforce 1-to-1 Bank-to-GL mapping (fixing UBA/Stanbic pooled 1000 GL defect), reviewed pooled-bank cutover, native foreign-currency (USD/EUR/GBP) reconciliation, realized & unrealized FX to 6900 (IAS 21 / IAS 7), transfers, statement matching, historical carrying adjustments, Nigerian bank API feeds | Enforced 1-to-1 Bank-to-GL lock with legacy pooled-profile protection; reviewed pooled-bank cutover workflow; native foreign-currency ledgers with proportional carrying-value withdrawals and realized FX to 6900; inter-bank transfers; period-end closing revaluation + Financial Close gate; exact and grouped statement matching; reviewed historical carrying adjustments carrying through verified withdrawals, same-currency transfers, later valuations, and already-posted transfer / Quick Transaction reversals. Direct Nigerian bank API feeds remain external provider work. | Integrated 682-test SQLite/MySQL suites (`BankLedgerMappingTest`, `BankLedgerCutoverTest`, `NativeBankLedgerTest`, `BankOperationsTest`, `BankStatementGroupTest`, `IndependentAccountingActionReviewTest`); `bank-mapping-browser.json`, `bank-cutover-browser.json`, `native-bank-browser.json`, `bank-operations-browser.json`, `grouped-statement-browser.json`, `bank-close-browser.json`, `bank-carrying-browser.json`, `bank-posted-reversal-browser.json` (+ mobile PNGs). Dated hosted observation (4 Dec BrowserOS Neo): preview UBA & Stanbic still pooled on `documents.3`. | **VERIFIED** (local); **OPEN** (direct bank feeds & hosted cutover) | Finance-approved opening statements/tie-outs for UBA & Stanbic cutover; native opening balances for any unverified foreign history; authorised hosted rollout; provider/sandbox access for direct bank feeds. |
| **4. Budgeting & Budget Control** | Company-wide annual GL/department budgets, project cost-category budgets, PO/requisition encumbrance tracking, soft warning / hard spending blocks with approval escalation | Implemented Annual Budgets by account, department, cost centre, cost code, and project with dated versions; requisition and PO commitment/encumbrance tracking; project purchase ceilings; Track-only, Warning (reason required), and Hard-block spending modes for standalone bills, Quick Expenses, requisitions, and PO issue, with independent Finance exception grants and concurrency locking. | Integrated 682-test SQLite/MySQL suites (`AnnualBudgetSpendingTest`, `FinancialBudgetDimensionsTest`, `ProjectPurchaseBudgetTest`); `annual-budget-browser.json`, `annual-spending-browser.json`, `annual-spending-concurrency.json`, `project-budget-browser.json` (+ mobile PNGs). | **VERIFIED** (local) | Finance confirmation of annual/project budget scopes, limits, and exception delegation; hosted activation; optional outbound email/webhook budget notifications. |
| **5. Procurement & Purchase Order Management** | PR → RFQ/Vendor quote comparison → PO → GRN/Delivery confirmation → 3-Way Match Bill with tiered approval limits, OEM licence renewal register | Implemented full PR → RFQ/quote comparison (with private supplier scope PDF) → tiered-limit approval → PO → reviewed PO amendments → GRN/receipt & reviewed receipt corrections → single & multi-order 3-way bill matching → original-line service credits, stock-backed credits, and settled-bill supplier recoveries → OEM licence renewal register. | Integrated 682-test SQLite/MySQL suites (`ProcurementWorkflowTest`, `ProcurementRfqWorkflowTest`, `OemLicenseWorkflowTest`); `procurement-browser.json`, `rfq-browser.json`, `rfq-supplier-scope.pdf`, `order-amendment-browser.json`, `receipt-correction-browser.json`, `multi-order-browser.json`, `allocated-credit-browser.json`, `supplier-recovery-browser.json`, `oem-licence-browser.json` (+ mobile PNGs). | **VERIFIED** (local) | Finance confirmation of role approval limits, 3-way matching activation, competitive-bidding threshold policy (if desired), and supplier recovery GL account; hosted acceptance. |
| **6. Project Costing & Job Costing** | Mandatory Customer/Manager/Budget on active projects, Cost-Code breakdown on 5000 COGS/invoices/expenses/timesheets, engineer timesheet labour allocation, IFRS 15 deferred revenue / WIP / milestones, change orders | Active project saves enforce Customer, active Manager, and positive Budget. Added Finance cost-code policy across project invoices, bills, requisitions, Quick Transactions, and timesheets; engineering timesheets & payroll-based labour allocation; reviewed project change orders (locking terms on leaving Draft); IFRS 15 fixed-price company-currency service contracts (milestones & progress), reviewed amendments (distinct addition, prospective, catch-up), reviewed contract fulfilment costs, and reviewed customer advances. | Integrated 682-test SQLite/MySQL suites (`ProjectRoleCollaborationTest`, `ProjectPurchaseBudgetTest`, `ProjectChangeOrdersTest`, `TimesheetLabourAllocationTest`, `ServiceContractAccountingTest`, `ProjectProfitabilityTest`); `project-change-browser.json`, `labour-browser.json`, `service-contract-browser.json`, `contract-amendment-browser.json`, `contract-costs-browser.json`, `contract-advances-browser.json` (+ mobile PNGs). Dated hosted observation (4 Dec Neo): `/service-contracts` returned 404 on `documents.3`. | **VERIFIED** (local) | Finance confirmation of in-flight contract opening balances and legacy project customer/budget cleanup; separate accounting policy/work if variable or foreign-currency contract consideration is later required; hosted acceptance. |
| **7. Expense & Field / Delivery Cost Tracking** | Lock direct Record & Post behind senior finance / approval queue, Staff expense claims & advance/imprest retirement, multi-page host OCR in Review Inbox | Added owner-confirmed Independent Quick Transaction Review policy (`transactions.prepare` vs posting); Staff Expenses module covering private receipt claims, advances, retirements, unused cash returns, and reviewed corrections; multi-page scanned PDF OCR pipeline in Review Inbox (Windows local OCR / operator-configured Linux Tesseract + Poppler, 24s / 12-page budget) flagging unreadable pages for manual review. | Integrated 682-test SQLite/MySQL suites (`IndependentQuickTransactionReviewTest`, `StaffExpenseWorkflowTest`, `MultipageIntakeOcrTest`, `SourceIntakeTest`); `quick-transaction-browser.json`, `staff-expenses-browser.json`, `staff-expenses-concurrency.json`, `ocr-browser-native.json`, `ocr-browser-fallback.json`, `ocr-multipage-mobile.png`. Dated hosted observation (28 Nov Neo): preview Review Inbox reports OCR unavailable on host. | **VERIFIED** (local); **OPEN** (hosted OCR runtime) | Hosted Linux Tesseract + Poppler executable verification & PHP process permissions; Finance sign-off on staff advance control account & role grants; foreign-currency staff claims if needed. |
| **8. Inventory, Hardware Stock & Licenses Management** | Item/SKU master, warehouses, stock-on-hand, reorder levels, IAS 2 costing (FIFO / weighted average / specific identification), serial/warranty tracking, delivery waybills, automated COGS (Dr 5000 / Cr 1200) | Implemented SKU catalog & Document Studio SKU search/enforcement; warehouse operations (opening counts, receipts, single & multi-item dispatches, printable A4 waybills, transfers, returns); serial/warranty/entitlement register & linked OEM repair depot tracking; IAS 2 FIFO, moving weighted average, and individual serial costing; receipt accrual, bill clearance, variance, invoice COGS release, NRV write-downs & reversals, unbilled & billed supplier returns, and as-of GL 1200 reconciliation. | Integrated 682-test SQLite/MySQL suites (`InventoryWorkflowTest`, `InventoryAccountingWorkflowTest`, `DocumentCatalogTest`); `inventory-browser.json`, `inventory-synthetic-waybill.pdf`, `dispatch-browser.json`, `multi-item-waybill.pdf`, `repair-browser.json`, `repair-dispatch-browser.json`, `inventory-accounting-browser.json`, `individual-cost-browser.json`, `inventory-nrv-browser.json`, `document-catalog-browser.json`, `document-catalog-synthetic.pdf` (+ mobile PNGs). Dated hosted observation (3 Dec Neo): Inventory routes 404 on `documents.3`. | **VERIFIED** (local) | Finance confirmation of live stock classes, cost formula, opening physical counts/valuations, and clearing/variance accounts; reconciled cutover if changing an existing pooled SKU to individual costing; hosted acceptance. |
| **9. Fixed Assets & Software Intangibles Management** | Staff custodian/serial/location register for IT hardware, separate IAS 38 Software Intangibles (capitalisation, amortisation, impairment, disposal), IFRS 16 office/colocation lease schedules | Fixed Assets (IAS 16) retained. Added Equipment Custody register (serial search, staff assignment, handover, inactive-staff filter, returns); IAS 38 Software Intangibles register (purchased & internal development recognition, finite-life straight-line amortisation, prospective life changes, IAS 36 impairment & capped reversals, retirement/disposal); IFRS 16 office/colocation lease register (fixed functional-currency recognition, liability & ROU schedules, interest/depreciation, payment review). | Integrated 682-test SQLite/MySQL suites (`AssetLifecycleTest`, `AssetCustodyTest`, `SoftwareIntangiblesTest`, `LeaseAccountingTest`); `asset-custody-browser.json`, `software-intangibles-browser.json`, `software-lifecycle-browser.json`, `lease-accounting-browser.json` (+ mobile PNGs). | **VERIFIED** (local) | Finance confirmation of legacy asset/software classifications, signed lease terms/discount rates/cash-flow classification; separate work if foreign-currency leases, lease modifications/terminations, or revaluation models are later required; hosted acceptance. |
| **10. Payroll and HR** | Employee master, salary structures, NTA 2025/2026 PAYE, Pension (PRA 2014), NHF, NSITF, ITF, private payslips, bank payment files, engineering timesheet costing | Implemented Employee master & salary structures; reviewed monthly payroll accruals with NTA 2025/2026 PAYE estimator & statutory liabilities (Pension/NHF/NSITF/ITF); private employee A4 PDF payslips; payroll-based project labour allocation; reviewed NGN salary & statutory settlements and bank statement matching; reviewed bank CSV payment files (encrypted beneficiary data, leading-zero preservation, SHA-256 approval); full & partial bank returns and replacement beneficiary CSVs. | Integrated 682-test SQLite/MySQL suites (`ReviewedPayrollWorkflowTest`, `PayrollSettlementWorkflowTest`, `PayrollBankFileWorkflowTest`, `TimesheetLabourAllocationTest`); `payroll-browser.json`, `synthetic-payroll-payslip.pdf`, `payroll-settlement-browser.json`, `payroll-bank-file-browser.json`, `payroll-partial-return-browser.json` (+ mobile PNGs). | **VERIFIED** (local) | Finance validation of live PAYE/statutory account mappings & employee assessments; chosen-bank CSV template import validation; official statutory payroll filing; hosted acceptance. |
| **11. Tax Compliance & Reporting (IFRS & NTA 2025)** | NTA 2025 CIT/Dev Levy/Capital Allowance engine, WHT (AP deductions, remittances, AR credit notes linked to CIT offset), line-level VAT, Contact TIN/CAC, CIT GL posting, IAS 12 Deferred Tax, monthly VAT/WHT schedules, TaxPro Max / NRS e-invoicing | Existing NTA 2025 CIT/Dev Levy/VAT engine retained. Added Contact TIN/CAC/entity type; line-level VAT & exact source credits; dated Finance-approved WHT rules, AP deductions, supplier remittances, full & partial remittance returns, and AR customer credit register; monthly VAT & WHT schedules with independently reviewed VAT payment receipt evidence; current CIT & Dev Levy provision posting, WHT credit offset, and bank settlements; IAS 12 deferred tax schedules & movements; separate VAT/WHT/CIT Finance filing workbooks (XLSX) with independent approval & authority receipt recording. | Integrated 682-test SQLite/MySQL suites (`StatutoryTaxPolicyTest`, `DocumentLineVatTest`, `WithholdingSettlementTest`, `MonthlyTaxScheduleTest`, `CurrentTaxPostingTest`, `DeferredTaxTest`, `TaxFilingPackTest`); `line-vat-browser.json`, `line-vat-invoice.pdf`, `withholding-browser.json`, `withholding-return-browser.json`, `withholding-partial-return-browser.json`, `monthly-tax-browser.json`, `current-tax-browser.json`, `current-tax-management-report.pdf`, `tax-settlement-browser.json`, `tax-settlement-management-report.pdf`, `deferred-tax-browser.json`, `deferred-tax-management-report.pdf`, `tax-filing-browser.json`, `qa-filing-workbook.xlsx`. Dated hosted observation (4 Dec Neo): withholding route 404 on `documents.3`. | **VERIFIED** (local); **OPEN** (authority portals) | Finance confirmation of live VAT/WHT/CIT/deferred-tax rules and account mappings; authorised TaxPro Max blank-template validation; NRS e-invoicing onboarding, certificate, BusinessID, and sandbox acceptance. |
| **12. Management Reporting & Dashboards** | Gross Profit & Gross Margin % isolation, Project/Client P&L, MRR/ARR & Deferred Revenue Waterfall, AR/AP Aging, WHT Credit Register, 13-Week Cash Flow Forecast, PDF & XLSX exports | Implemented Gross Profit & Gross Margin % across Dashboard, Management Report Pack, Income Statement, PDF, and XLSX; comparative Project & Client margin report (losses first, reconciling unassigned ledger activity); AR/AP dated aging (through 91–120 and >120 days); WHT Credit Register; Recurring Revenue (MRR/ARR by currency) & 12-month Deferred Revenue Waterfall reconciled to GL; 13-Week Cash Forecast comparing posted-balance baseline vs collection-delay and cash-event scenarios. | Integrated 682-test SQLite/MySQL suites (`BusinessAnalysisTest`, `ProjectProfitabilityTest`, `CashForecastWorkflowTest`, `ServiceContractAccountingTest`, `RecurringInvoiceWorkflowTest`); `gross-profit-browser.json`, `gross-profit-pdf.png`, `project-margin-browser.json`, `revenue-report-browser.json`, `cash-forecast-browser.json` (+ mobile PNGs). | **VERIFIED** (local) | Hosted acceptance; Finance review of legacy project/client assignments in comparative reports. |
| **13. User Access & Segregation of Duties (SoD)** | Deactivate/restrict Release QA Owner on live tenant, strip excessive grants from `sales-person`, custom role support, specialized IT/Finance roles, server-side Maker-Checker separation | Custom role management supports least-privilege Sales Preparer (`dashboard.view`, `documents.view`, `documents.create`) and specialized Procurement, Inventory, Payroll, Auditor, and Finance Reviewer roles. Implemented server-side independent Maker-Checker enforcement across Documents, Quick Transactions, Payments, Reversals/Period Reopen, Procurement, Inventory, Staff Expenses, Payroll, Contracts, Software, Leases, Tax, and Budgets (tracking creator, reopener, and revision editors). | Integrated 682-test SQLite/MySQL suites (`IndependentDocumentApprovalTest`, `IndependentQuickTransactionReviewTest`, `IndependentPaymentReviewTest`, `IndependentAccountingActionReviewTest`, `SecurityControlsTest`, `DocumentActionSecurityTest`); `approval-browser.json`, `quick-transaction-browser.json`, `payment-review-browser.json`, `accounting-action-browser.json`. Dated hosted observation (27 Nov Neo): live preview `sales-person` still holds excessive grants and Release QA Owner remains active pending owner action. | **VERIFIED** (local); **BLOCKED ON OWNER** (live tenant roles) | Owner confirmation of named company owner, alternate, preparers, reviewers, and posters; live reassignment of `sales-person` grants and QA account restriction/removal; owner activation of SoD policies under Finance Defaults after rollout. |
| **14. Audit Trail & Internal Controls** | Disable unapproved direct posting, dual approval for reversals & period unlocks, immutable append-only audit logs (logins, failures, exports, master-data edits, 403 denials) | Implemented independent review for manual journal reversals, Quick Transaction reversals, and period reopening; read-only company Audit Trail UI (with category/date filters, private raw payload protection, and separate platform-authority view); explicit audit events for login success/failure, logout, company switch, authenticated HTTP 403 denials, approved exports, and master-data/settings writes; SQLite & MySQL append-only DB triggers plus Eloquent update/delete rejection. | Integrated 682-test SQLite/MySQL suites (`CompanyAuditTrailTest`, `IndependentAccountingActionReviewTest`, `FinanceControlTest`); `audit-browser.json`, `accounting-action-browser.json`; MySQL runtime-account immutability probe verified locally. | **VERIFIED** (local); **OPEN** (hosted trigger privilege check) | Hosted MySQL verification that the actual migration account holds `TRIGGER` privilege (including under host binlog policy) and that the ordinary runtime account cannot update/delete audit rows. |
| **15. Automation & Integration Capabilities** | Working host OCR, authenticated REST APIs & signed Webhooks, Nigerian bank/payment/payroll connectors, NRS/FIRS e-invoicing, data portability | Implemented scoped read-only REST API (`/api/v1/catalog`, `/api/v1/invoices`, `/api/v1/status`) with expiring hashed company keys, rate limits, and audit trail (`docs/ERP_INTEGRATION_API.md`); signed HTTPS webhooks for posted invoice & payment events (encrypted signing secrets, HMAC headers, retries, delivery history, scheduler); multipage OCR; file imports & Finance filing workbooks. **Explicitly deferred by owner:** complete revision-history business-data ZIP portability (`NEXT_AGENT.md` — active signer restrictions, immutable archives, and safe export rejection preserved). | Integrated 682-test SQLite/MySQL suites (`IntegrationAccessTest`, `IntegrationWebhookTest`, `MultipageIntakeOcrTest`, `CompanyPortabilityTest`, `PortabilityFinancialSafetyTest`, `ControlledRestoreTest`); `integration-keys-browser.json`, `webhooks-browser.json` (with loopback TLS + HMAC verification), `ocr-browser-native.json`. | **VERIFIED** (local core API/webhooks/OCR); **OPEN** (hosted scheduler/OCR & external connectors); **DEFERRED** (revision-history ZIP portability) | Hosted Laravel scheduler cron & outbound HTTPS/TLS connectivity check; hosted OCR executables; authorised provider/sandbox access for Paystack/Flutterwave/bank/payroll connectors; TaxPro Max & NRS e-invoicing onboarding; owner decision if resuming deferred revision-history portability. |
| **16. Ease of Use & User Experience** | Searchable product/service catalogs, bank-to-GL mapping visibility, role-tailored views, responsive desktop/mobile UX | Implemented accessible role-tailored landing pages (`CompanyContext::landingPath()`) on sign-in, `/`, and company switching (including `/profile` fallback for members without `dashboard.view`, and direct module landings for restricted Procurement/Inventory/etc. roles); searchable SKU/service catalog in Document Studio & Inventory; explicit Bank-to-GL dedicated/shared badges and mapping views; responsive 1280px desktop and 390px mobile UI across all modules. | Integrated 682-test SQLite/MySQL suites (`SettingsLifecycleTest`, `HistoryPrivacyTest`, `PwaManifestTest`, `DocumentCatalogTest`, `HelpFoundationTest`, `ProcurementWorkflowTest`); 68 browser JSON checks and 60 mobile/visual PNG screenshots across all modules under `WORKING/erp-evaluation/`. | **VERIFIED** (local) | Hosted acceptance with configured operational roles via BrowserOS Neo after authorised rollout. |

---

## 3. Reviewed Source Identity, Change Inventory & Published Baseline Integrity

### 3.1 Exact Source Identity for Independent Codex Verification

| Attribute | Value |
| --- | --- |
| **Repository** | `C:\Users\NTK\Projects\TSL-Nsikan\TSL_Business_Laravel` |
| **Branch** | `codex/master-integration` |
| **Base / HEAD commit** | `22c2950de432a30e1d0857352e6566424dc6edda` (`Record verified integrated candidate, evidence and preserved rollback handoff`) |
| **Working tree state** | Intentionally dirty (preserves all uncommitted and untracked ERP implementation, pre-existing modifications/deletions, and published `documents.3` artifacts; no commit, reset, or push performed) |
| **Final tested source/test manifest** | `WORKING/TEMP/erp-integrated-acceptance/antigravity-final-source.sha256` |
| **Included file count** | **727** source and test files across `app`, `bootstrap`, `config`, `database`, `public` (excluding `public/build/`), `resources`, `routes`, `tests`, `deployment`, `composer.json`, `composer.lock`, `package.json`, `package-lock.json`, `phpunit.xml`, `tsconfig.json`, `vite.config.ts` |
| **Final manifest SHA-256** | `88bcb0119e5549aa6d9b24769447aa47b34d8509b9a68e6125a55751f4452b48` |
| **Runtime parity vs prior Codex manifest** | **Byte-identical** (`runtime_only_identical_to_codex_manifest: true`). Only `tests/Feature/SettingsLifecycleTest.php` changed from Codex's `984e05091f9e176b9d91fa4c7a9f419bd17d076669804b81f995e377496f8122` (`978d0820...` → `68e6f1e2...`). |
| **Antigravity edits in this session** | `tests/Feature/SettingsLifecycleTest.php`, `WORKING/erp-evaluation/REMEDIATION.md`, `docs/handoff/NEXT_AGENT.md`, `docs/handoff/ANTIGRAVITY_COMPLETION_REPORT.md` |

Codex can verify exact parity between the reviewed working tree and this tested candidate with:

```powershell
Set-Location 'C:\Users\NTK\Projects\TSL-Nsikan\TSL_Business_Laravel'
python -c "import hashlib, subprocess; from pathlib import Path; root=Path('.').resolve(); dirs=['app','bootstrap','config','database','public','resources','routes','tests','deployment']; rf=['composer.json','composer.lock','package.json','package-lock.json','phpunit.xml','tsconfig.json','vite.config.ts']; files=subprocess.check_output(['git','ls-files','-c','-o','--exclude-standard','-z','--',*dirs,*rf],cwd=root).decode().split('\0'); inc=sorted({n for n in files if n and (root/n).is_file() and not n.startswith(('public/build/','bootstrap/cache/'))}); m=''.join(f'{hashlib.sha256((root/n).read_bytes()).hexdigest()}  {n}\n' for n in inc); assert m==Path('WORKING/TEMP/erp-integrated-acceptance/antigravity-final-source.sha256').read_text(encoding='utf-8'); print('MATCH', len(inc), hashlib.sha256(m.encode()).hexdigest())"
```

### 3.2 Source & Migration Change Inventory (vs Base `22c2950de432a30e1d0857352e6566424dc6edda`)

- **Source/test file counts (`git status --short` across manifest directories):** **91 modified (`M`)**, **470 untracked (`??`)**, **0 deleted (`D`)** within runtime/test directories:
  - `app/`: 57 modified, 236 untracked
  - `bootstrap/`: 1 modified
  - `config/`: 2 modified, 4 untracked
  - `database/`: 69 untracked (including the 54 additive ERP migrations since `documents.3`)
  - `deployment/`: 1 untracked
  - `public/`: 1 modified, 2 untracked
  - `resources/`: 24 modified, 86 untracked
  - `routes/`: 3 modified
  - `tests/`: 3 modified, 72 untracked
- **Additive ERP Migrations since `documents.3` baseline (21 → 75 migrations; +54 total):**
  1. `2026_11_27_000100_quick_transaction_preparation_permission.php`
  2. `2026_11_27_000200_accounting_action_requests.php`
  3. `2026_11_27_000300_payment_reviews.php`
  4. `2026_11_27_000400_protect_audit_history.php`
  5. `2026_11_27_000500_add_native_bank_ledger_amounts.php`
  6. `2026_11_27_000600_create_withholding_records.php`
  7. `2026_11_27_000700_create_procurement_workflow.php`
  8. `2026_11_27_000800_create_inventory_operations.php`
  9. `2026_11_28_000100_create_inventory_accounting.php`
  10. `2026_11_28_000200_create_project_purchase_budget_controls.php`
  11. `2026_11_28_000300_create_cost_codes_and_annual_budgets.php`
  12. `2026_11_28_000400_add_annual_budget_spending_controls.php`
  13. `2026_11_28_000500_create_staff_expense_workflow.php`
  14. `2026_11_28_000600_create_procurement_rfq_workflow.php`
  15. `2026_11_28_000700_create_purchase_receipt_corrections.php`
  16. `2026_11_28_000800_add_linked_supplier_stock_returns.php`
  17. `2026_11_28_000900_link_billed_supplier_returns_and_credits.php`
  18. `2026_11_28_001000_add_supplier_recoveries.php`
  19. `2026_11_28_001100_create_oem_license_register.php`
  20. `2026_11_28_001200_create_project_change_orders.php`
  21. `2026_11_28_001300_create_reviewed_timesheets.php`
  22. `2026_11_29_000100_create_service_contract_accounting.php`
  23. `2026_11_29_000200_create_recurring_invoice_schedules.php`
  24. `2026_11_29_000300_add_reviewed_payroll_register.php`
  25. `2026_11_29_000400_create_payroll_settlements.php`
  26. `2026_11_29_000500_create_payroll_bank_files.php`
  27. `2026_11_29_000600_add_tax_profile_to_contacts.php`
  28. `2026_11_29_000700_create_asset_custody_events.php`
  29. `2026_11_29_000800_create_software_intangible_register.php`
  30. `2026_11_29_000900_create_software_asset_actions.php`
  31. `2026_11_30_001000_create_lease_accounting_register.php`
  32. `2026_12_02_001000_link_document_lines_to_catalog.php`
  33. `2026_12_02_002000_link_mixed_vat_credit_lines.php`
  34. `2026_12_02_003000_create_vat_remittance_reviews.php`
  35. `2026_12_03_000100_create_current_tax_postings.php`
  36. `2026_12_03_000200_create_current_tax_settlements.php`
  37. `2026_12_03_000300_create_deferred_tax_reviews.php`
  38. `2026_12_03_000400_create_tax_filing_packs.php`
  39. `2026_12_03_000500_create_payroll_bank_return_lines.php`
  40. `2026_12_03_000600_link_purchase_order_amendments.php`
  41. `2026_12_03_000700_add_inventory_nrv_reviews.php`
  42. `2026_12_03_000800_add_purchase_bill_order_allocations.php`
  43. `2026_12_03_000900_link_purchase_allocations_to_journal_lines.php`
  44. `2026_12_03_001000_create_inventory_dispatch_groups.php`
  45. `2026_12_03_001100_track_serialised_stock_repairs.php`
  46. `2026_12_03_001200_track_individual_inventory_costs.php`
  47. `2026_12_03_001300_review_service_contract_amendments.php`
  48. `2026_12_04_000100_review_pooled_bank_cutovers.php`
  49. `2026_12_04_000200_review_withholding_remittance_returns.php`
  50. `2026_12_04_000300_support_grouped_bank_statement_matches.php`
  51. `2026_12_04_000400_allocate_partial_withholding_returns.php`
  52. `2026_12_04_000500_add_reviewed_contract_fulfilment_costs.php`
  53. `2026_12_04_000600_add_reviewed_contract_advances.php`
  54. `2026_12_04_000700_add_managed_webhook_deliveries.php`

### 3.3 Published `documents.3` Baseline Archive Integrity (Unmodified)

No new ERP deployment ZIP has been cut yet (release packaging follows Codex's independent audit and NTK's authorisation, using a new release identity). All three published `documents.3` archives remain intact and matched their recorded checksums in `WORKING/releases/documents.3/FINAL_PACKAGE_IDENTITY.json`:

| Archive | Path | Verified SHA-256 | Status |
| --- | --- | --- | --- |
| Deployment ZIP | `DEPLOY_MANUAL/READY_TO_UPLOAD/TSL_Business_DOCUMENT_REVISIONS_CLIENT_TEST_documents.3.zip` | `e78b87825004d0512a8b91ea5d5a16054a851bc33ce7e33ffd741c1a28cfd81e` | **MATCH** (all 7,322 extracted private app files verified byte-for-byte) |
| Live-verified Review ZIP | `HANDOFF_TO_CHATGPT/CURRENT/TSL_Business_DOCUMENT_REVISIONS_REVIEW_documents.3_LIVE_VERIFIED.zip` | `a3f88cbc3a43070104b10baf020945a9ecbad85e11faf7b7fe9b9ac0505eec77` | **MATCH** |
| Preserved Pre-live Review ZIP | `WORKING/releases/documents.3/artifacts/TSL_Business_DOCUMENT_REVISIONS_REVIEW_documents.3.zip` | `860d698d962ef32e24bce2d08f169add02df91a6a51690b8c3c8172643725f31` | **MATCH** |

---

## 4. Final Integrated Verification Checks

**Local test runtime:** Windows, PHP `8.4.24 (cli)`, MySQL `8.4.9`, Node `v26.12.1`, `AI_MODE=off`, isolated storage paths, and disposable test databases (`:memory:` SQLite and guarded loopback MySQL `127.0.0.1:33317` / `tsl_business_tests` / ordinary account `tsl_qa_runner` / binary logging disabled). Port `33317` verified released after completion (`port_33317_in_use=False`).

### 4.1 Automated Test Suites, Build & Hygiene (Current Candidate)

| Check | Exact Command | Result | Evidence Path |
| --- | --- | --- | --- |
| Focused company-switch & landing check | `.\WORKING\TEMP\erp-software-lifecycle\run-sqlite.ps1 -Filter 'SettingsLifecycleTest\|HistoryPrivacyTest\|PwaManifestTest' -Run 'antigravity-switch-fix'` | **PASS** — 29 tests, 431 assertions (15s) | `WORKING/TEMP/erp-software-lifecycle/antigravity-switch-fix/suite.log` |
| **Full integrated SQLite suite** | `.\WORKING\TEMP\erp-software-lifecycle\run-sqlite.ps1 -Filter '.' -Run 'antigravity-final-sqlite'` | **PASS** — **682 tests, 14,792 assertions**, 0 failures (16:39.863) | `WORKING/TEMP/erp-software-lifecycle/antigravity-final-sqlite/suite.log` |
| **Full integrated MySQL 8.4.9 suite** | `.\WORKING\TEMP\erp-withholding-partial-returns\run-disposable-mysql.ps1 -Filter '.'` | **PASS** — **682 tests, 14,792 assertions**, 0 failures (28:47.191) | `WORKING/TEMP/erp-integrated-acceptance/mysql-suite-antigravity-final.log` |
| TypeScript typecheck | `npx tsc --noEmit` | **PASS** (exit 0) | `WORKING/TEMP/erp-integrated-acceptance/antigravity-build.log` |
| Isolated Vite production build | `npx vite build --outDir WORKING/TEMP/erp-integrated-acceptance/antigravity-vite-build` | **PASS** — 2,567 modules, 157 manifest entries, 160 assets (43.92s; `public/build` untouched) | `WORKING/TEMP/erp-integrated-acceptance/antigravity-build.log`, `antigravity-final-manifest.json` |
| PHP syntax, Pint & Git whitespace | `php -l tests/Feature/SettingsLifecycleTest.php`, `php vendor/bin/pint --test tests/Feature/SettingsLifecycleTest.php`, `git diff --check` | **PASS** (0 syntax errors, Pint passed, `git diff --check` exit 0) | `WORKING/TEMP/erp-integrated-acceptance/antigravity-build.log` |
| Final source manifest & baseline parity | Manifest generator over 727 files + 7,322 `documents.3` baseline ZIP entries | **PASS** — SHA-256 `88bcb0119e5549aa6d9b24769447aa47b34d8509b9a68e6125a55751f4452b48` | `WORKING/TEMP/erp-integrated-acceptance/antigravity-final-source.sha256`, `antigravity-final-manifest.json` |

### 4.2 Upgrade, Repeat-Migration & Rollback-Source Rehearsals (Local Rehearsal Evidence)

Both SQLite and guarded MySQL 8.4.9 rehearsed upgrading an authentic fixture created by the extracted `documents.3` private application (`WORKING/releases/documents.3/final-extracted/20261104T135458648244Z/deploy/_tsl_private_app`), including a posted signed invoice, archived PDF, private signature file, and balanced journal:

| Engine | Exact Command / Probe | Baseline → Upgrade | Original Data Preservation | Repeat Migrate | Rollback-Source Boot (No Downgrade) | Evidence |
| --- | --- | --- | --- | --- | --- | --- |
| **SQLite** | `WORKING/TEMP/erp-integrated-acceptance/run-upgrade.ps1 -Engine sqlite -Run regulated-signing` (runtime source byte-identical to final candidate) | 21 → 75 migrations (+54 migrations, +36 permissions, +36 owner grants) | 203/203 original rows across 71 tables (`retained_original_rows: true`), 1/1 private file (`retained_private_files: true`), archived PDF `d5f7ae2a...`, NGN 750.00 open invoice, balanced ledger | `repeat_migrate_noop: true` | **PASS** — previous `documents.3` source booted on upgraded schema and read identical records | `WORKING/TEMP/erp-integrated-acceptance/upgrade-sqlite-regulated-signing/probe.log` |
| **MySQL 8.4.9** | `WORKING/TEMP/erp-integrated-acceptance/run-mysql-upgrade.ps1 -Run antigravity-final` | 21 → 75 migrations (+54 migrations, +36 permissions, +36 owner grants) | 203/203 original rows across 71 tables (`retained_original_rows: true`), 1/1 private file (`retained_private_files: true`), archived PDF `1af91b93...`, NGN 750.00 open invoice, balanced ledger | `repeat_migrate_noop: true` | **PASS** — previous `documents.3` source booted on upgraded MySQL schema and read identical records | `WORKING/TEMP/erp-integrated-acceptance/mysql-upgrade-antigravity-final.log`, `upgrade-mysql-antigravity-final/probe.log` |

Individual feature-level migration probes recorded throughout `WORKING/erp-evaluation/REMEDIATION.md` also confirmed that destructive `down()` rollbacks are refused once feature records exist, preserving journal history, audit rows, and protected files.

### 4.3 Local Browser, PDF, XLSX & Concurrency Evidence (Carried Forward Across Milestones)

All milestone UI/export checks were executed on isolated local Chrome viewports (1280px desktop and 390px mobile) with AI off, zero uncaught page errors, and verified database/fingerprint readbacks:

- **Evidence corpus in `WORKING/erp-evaluation/`:** **68** browser acceptance JSON logs, **60** mobile/desktop visual PNG captures, **10** rendered PDF artifacts (invoices, multi-item & single-item waybills, supplier RFQ scope, credit note, payslip, and management reports with current/deferred tax), **1** inspected OOXML Excel filing workbook (`qa-filing-workbook.xlsx`, 6 valid sheets, 0 formula cells), and **2** dedicated multi-connection concurrency JSON records (`annual-spending-concurrency.json`, `staff-expenses-concurrency.json`), plus separate MySQL concurrency checks documented in `REMEDIATION.md` for bank mappings, foreign bank withdrawals, exact/grouped statement matching, procurement deliveries/bill claims, inventory dispatches/NRV write-downs, project budget approvals, and payroll settlements.
- **Unresolved local test failures:** **None (0)**.

### 4.4 Distinction Between Local Rehearsal and Hosted Preview Evidence

All ERP implementation evidence above is **local / deployment-rehearsal evidence**. The hosted preview at `https://playfutures.eu.org` still runs the verified `2026.11.03-documents.3` baseline (`documents3-20261104T124344Z`, database `ledger21`). Authenticated read-only BrowserOS Neo observations collected on the hosted preview remain dated pre-rollout baselines:
- **27 Nov 2026:** Confirmed `sales-person` excess grants and active Release QA Owner in Technovative Solutions Ltd preview tenant.
- **28 Nov 2026:** Confirmed preview `/intake` reports OCR unavailable on host (scanned PDF first-page limit).
- **3 Dec 2026:** Confirmed Inventory and Delivery Dispatches routes return HTTP 404 on `documents.3`.
- **4 Dec 2026:** Confirmed UBA and Stanbic IBTC still show pooled ₦2,167,000.00 balance; `/service-contracts` and withholding routes return HTTP 404 on `documents.3`.

---

## 5. Readiness Recommendation, Blockers & Cutover / Rollback Plan

### 5.1 Recommendation

**READY FOR INDEPENDENT CODEX PRODUCTION-READINESS AUDIT.**  
All approved local ERP functionality across all 16 checklist areas is implemented and verified at **682/682 passing tests (14,792 assertions)** on both SQLite and disposable MySQL 8.4.9, with green `documents.3` upgrade and rollback-source rehearsals on both database engines, green TypeScript/Vite build, clean hygiene, and intact `documents.3` release archives.

**NOT YET AUTHORISED FOR LIVE UPLOAD OR PRODUCTION CUTOVER.** Live rollout must wait for: (1) Codex's independent audit of this report and checkout, (2) NTK's explicit deployment authorisation, and (3) resolution of the operational and hosted gates below.

### 5.2 Open Release & Operational Readiness Gates

1. **Owner & Tenant Access Governance (Area 13 — Required before enabling SoD policies):**
   - Confirm named company owner, named alternate, and operational user/role assignments (preparers, reviewers, signatories, posters, auditors).
   - Strip approval/signing/posting/cancellation/payment/reversal/export grants from live `sales-person`.
   - Deactivate/remove or restrict Release QA Owner to a synthetic tenant; never copy temporary preview test accounts into permanent production.
2. **Finance Policy, Opening Balances & Control Account Approvals (Areas 1, 3–6, 8–11):**
   - **Area 3 (Bank cutover):** Finance-approved statements, cutover date, and reconciled opening split for pooled UBA & Stanbic IBTC (plus any retained cash and native balances for foreign accounts).
   - **Areas 1, 4, 5, 8:** Confirmed live CoA mappings, annual/project budget limits & exception delegates, procurement approval limits & 3-way matching activation, supplier recovery account, inventory cost formula (FIFO / weighted average / individual serial SKUs), and reconciled opening stock counts/values.
   - **Areas 6, 9, 10, 11:** Reviewed in-flight contract balances, legacy asset/software/lease classifications and discount rates, live PAYE/statutory account mappings and payroll approval roles, live VAT/WHT/CIT/deferred-tax rules and account mappings.
3. **Hosted Environment & Privilege Verification (Areas 7, 14, 15 — Required during authorised rollout):**
   - Verify the hosted MySQL migration account has `TRIGGER` privileges (compatibility with `2026_11_27_000400_protect_audit_history.php` under hosted binary-logging policy) and confirm the ordinary hosted runtime account is blocked from modifying/deleting `audit_events`.
   - Verify Linux Tesseract + Poppler executable paths and PHP process permissions for Review Inbox multipage OCR (Area 7).
   - Enable and verify hosted Laravel scheduler cron for recurring invoice drafts (every 15 min) and signed webhook deliveries (every minute), plus outbound HTTPS/TLS connectivity (Areas 2, 15).
4. **External Provider & Statutory Authority Dependencies (Areas 3, 10, 11, 15 — Independent of core ERP rollout):**
   - Chosen-bank payroll CSV import validation (Area 10).
   - Authorised TaxPro Max blank-template validation for uploaded return compatibility (Area 11).
   - NRS e-invoicing onboarding, certificate, BusinessID, and sandbox acceptance (Areas 11, 15).
   - Authorised provider/sandbox access for Nigerian bank feeds and payment gateway/payroll connectors (Areas 3, 15).
   - Explicitly deferred: complete revision-history business-data ZIP portability (resume only if authorised by NTK).

### 5.3 Pre-Cutover & Rollback Requirements (Once Authorised by NTK)

1. Cut a new, uniquely named ERP release ZIP from this audited source (preserving all `documents.3` archives unmodified), verify SHA-256 and clean-extraction boot/build parity, and exclude `files/TSL_Business_CURRENT_TEST_CREDENTIALS.json` and `files/TSL_Business_CURRENT_TEST_LOGIN_GUIDE.md`.
2. Take and verify private pre-release database dump, webroot/private-files backup, and current migration ledger (`21`) on the target host and locally before applying any change.
3. Apply the 54 additive migrations (`21 → 75`) cleanly, verify repeat-run no-op and pre-existing row/file preservation, then execute authenticated BrowserOS Neo acceptance against synthetic company records (`Approve → Sign → Post → Record Payment`, independent review, dedicated bank ledger, withholding, procurement, inventory, reporting, audit trail, API/webhooks).
4. **Rollback rule:** Because ERP migrations are additive and intentionally refuse destructive `down()` migrations once records exist, rollback returns application code to the prior release while retaining the upgraded schema and any newly recorded history (verified by both SQLite and MySQL `rollback-source` rehearsals). Never overwrite new accounting activity with an older SQL dump.

---

## 6. Authorised Live Preview Deployment Addendum (`2026.12.05-erp.1`)

Following NTK's explicit authorisation on 5 December 2026 to push this verified candidate to the live preview website for manual testing (while Codex tokens are unavailable), the candidate was packaged, backed up, migrated, cut over, and verified live on `https://playfutures.eu.org`:

- **Release Identity:** Candidate `2026.12.05-erp.1`, hosted release `erp1-20261205T143117Z`.
- **Deployment Package:** `DEPLOY_MANUAL/READY_TO_UPLOAD/TSL_Business_ERP_CLIENT_TEST_2026-12-05_erp.1.zip` (7,823 files, secret scan PASS, SHA-256 `7fe6132a9990e90deb3b71e432ef9cc3ec0b2b4dab727ce5acaba9e25976c3e1`). All prior `documents.3` ZIPs remain untouched and verified against their original SHA-256 checksums.
- **Verified Pre-Cutover Backups:** Captured and SHA-256 verified both remotely (`<host-site>/.tsl-releases/erp1-20261205T143117Z/rollback/`) and locally (`TSL Business Private Demo/erp.1/erp1-20261205T143117Z/`): `database.sql.gz`, `webroot.tar.gz`, `environment.private`, and original/post-migration row fingerprints.
- **Live Migration & Data Preservation:** Applied all 54 additive ERP migrations on Hostinger MariaDB 11.8.9 (`21 → 75` migrations; `71 → 156` tables; `+36` permissions; `+152` system-owner role grants). Preserved **1,167/1,167 original rows** across all 71 pre-existing tables, **5/5 durable private files**, and protected `.env` byte-for-byte. Repeat `artisan migrate --force` verified 100% no-op.
- **Live Audit Trigger Verification (Area 14 Hosted Gate Closed):** Both `audit_events_prevent_update` and `audit_events_prevent_delete` triggers installed natively on MariaDB 11.8.9 (`log_bin=0`, `TRIGGER` granted). A rolled-back transaction probe verified both `UPDATE` and `DELETE` are blocked with `'Audit history is append-only.'` and left 0 probe rows.
- **Live HTTP & Authenticated BrowserOS Neo Acceptance:**
  - HTTP checks: `/login` (200), `/api/v1/status` (200), `/_tsl_private_app/.env` (403), `/_tsl_private_app/composer.json` (403).
  - Authenticated BrowserOS Neo verified 22 live routes cleanly with zero errors: `/login`, `/dashboard` (Gross Profit, Cost of Sales, Gross Margin verified live), `/banking`, `/banking/ledger-cutovers`, `/procurement`, `/inventory`, `/service-contracts`, `/recurring-invoices`, `/staff-expenses`, `/timesheets`, `/payroll`, `/tax/withholding`, `/tax/monthly`, `/tax/deferred`, `/tax/filing`, `/accounting/budgets`, `/admin/audit`, `/reports/cash-forecast`, `/reports/project-profitability`, `/assets/software`, `/admin/settings/integrations`, and `/admin/settings/finance`.
- **Hosted Environment Observations for NTK:** PHP `8.4.28`, maintenance OFF, debug OFF, AI OFF. On this shared Hostinger plan, `pdftoppm`/`tesseract` are not installed (Review Inbox gracefully falls back to text/structured parsing and manual-review flagging), and Hostinger cron is not yet enabled (needed only when you want automated 15-min recurring draft generation and 1-min webhook dispatch).
- **Evidence:** `WORKING/releases/erp.1/live-acceptance.json`, `WORKING/releases/erp.1/live-state.json`, `WORKING/releases/erp.1/PACKAGE_IDENTITY.json`.
