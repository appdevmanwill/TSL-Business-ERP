# Independent Design, Code & Security Audit — TSL Business ERP

**Date:** 6 December 2026  
**Audited Candidate:** `2026.12.05-erp.1` (base `22c2950de432a30e1d0857352e6566424dc6edda`, live preview `https://playfutures.eu.org`)  
**Reviewers:** Independent Architecture/Design Critic (`egm-design`), Independent White-Box Security Auditor (`egm-codebase-details`), plus deterministic `composer audit` & `npm audit`.  
**Overall Verdict:** **`NEEDS FIXES BEFORE FULL MULTI-USER PRODUCTION`** (Zero Critical security exploits; 2 Critical concurrency deadlock bugs + 1 High upload-guard bypass + High/Medium operational & hardening items to fix before real-money multi-user go-live).

---

## 1. Critical Findings (Architectural Concurrency)

1. **[CRITICAL] InnoDB S-to-X Deadlock Across 9+ Idempotent Routes (`IdempotentPosting`)**
   - `app/Http/Middleware/IdempotentPosting.php:40-43` opens an outer `DB::transaction()` (`attempts = 1`) and writes to `posting_request_receipts` (FK to `companies.id` → acquires InnoDB Shared lock on `companies.id`). Nine downstream services (`ProcurementService`, `InventoryNrvReviews`, `InventoryStockService`, `InventoryAccounting`, `PayrollRegister`, `PayrollBankFiles`, `PayrollSettlements`, `RecurringInvoiceService`) then call `Company::whereKey(...)->lockForUpdate()`, causing guaranteed InnoDB 1213 deadlocks under concurrent same-company requests with retries suppressed.
   - **Fix:** Generalize `annual_budget_locks` into a FK-free company operation lock table and decouple/retry outer idempotency transactions.

2. **[CRITICAL] Inverted Lock Orders & S-to-X Account Lock Upgrade**
   - `PayrollSettlements.php:389-396` locks periods before `companies` (inverse of Tax/Inventory services).
   - `LeasePayments.php:67,84,134` locks `accounts` before `JournalService::post()` locks periods.
   - `JournalService.php:36-37` takes `sharedLock()` on bank/cash accounts before `NativeBankLedger.php:125-127` upgrades to `lockForUpdate()`.
   - **Fix:** Enforce a single global lock order (`company_op_lock` → `fiscal_years` → `accounting_periods` → `accounts` → `bank_accounts` → domain rows) and lock bank/cash accounts with `lockForUpdate()` upfront.

---

## 2. High Findings (Security & Hostinger Operations)

3. **[HIGH — Security] `OfficeArchiveGuard` Bypass via Renamed Extension + `IOFactory::createReaderForFile()` Sniffing + Formula Execution**
   - `app/Services/IntakeService.php:25,38-45`, `app/Services/IntakeExtractor.php:194-208`, `app/Http/Controllers/MigrationController.php:27`, `app/Services/MigrationStudioService.php:25-31,74-88,176-186`.
   - Uploading a crafted `.xlsx` ZIP bomb renamed to `.xls`/`.csv` skips `OfficeArchiveGuard::inspect()` (extension-gated) and invokes PhpSpreadsheet content sniffing (`createReaderForFile`); `MigrationStudioService::cellMinor()` also calls `getCalculatedValue()` on untrusted formulas.
   - **Fix:** Enforce MIME+extension parity, inspect any ZIP-magic file unconditionally with `OfficeArchiveGuard`, instantiate explicit PhpSpreadsheet readers only, and reject formula cells in `MigrationStudioService`.

4. **[HIGH — Hostinger Ops] CLI `artisan` Does Not Auto-Load `../.tsl-config/.env`**
   - `artisan`, `bootstrap/app.php:19`, `routes/console.php`. Must auto-detect `../.tsl-config/.env` before enabling Hostinger cron for recurring invoices and webhooks.

5. **[HIGH — Hostinger Ops] `LocalPdfText` Uses `PHP_BINARY` (`lsphp` on Hostinger) & Lacks `proc_open` Guard**
   - `config/intake.php:4`, `app/Services/LocalPdfText.php:13-24`. Support explicit `TSL_PHP_CLI_PATH` and guard `is_callable('proc_open')`.

6. **[HIGH — Controls] SoD & Control Account Gaps**
   - `WithholdingTax::remit()`, `BankOperations::transfer()`, and manual journals lack optional maker-checker gates; `JournalService::post()` does not yet block direct manual journals to AR (`1100`), AP (`2000`), VAT (`1150`/`2100`), or WHT control accounts.

7. **[HIGH — MariaDB Parity] Non-Canonical JSON Key Ordering in `RecurringInvoiceService::sourceDigest()`**
   - `app/Services/RecurringInvoiceService.php:213-227` hashes JSON without recursive key sorting (risk of digest mismatch across MySQL vs MariaDB).

---

## 3. Medium Findings (Security & Operational Hardening)

8. **[MEDIUM — Security] Tenant-Controlled `smtp_host`/`smtp_port` Lacks Private-IP SSRF Validation** (`AdminController.php:164-179`, `ApplyRuntimeSettings.php:42-71`).
9. **[MEDIUM — Security] Cross-Tenant 404-vs-422 Existence Oracle on 13 Controllers** (validate runs before `abort_unless($model->company_id === $company->id, 404)` — no read/write IDOR, but leaks ID existence).
10. **[MEDIUM — Security] `IntakeController::source()` Omits Sandbox CSP & Strict Inline MIME Check** (`app/Http/Controllers/IntakeController.php:79-88`).
11. **[MEDIUM — Security] `ReportService::pdf()` Inherits Dompdf `enable_javascript => true`** (`app/Services/ReportService.php:26-29`, `config/dompdf.php`).
12. **[MEDIUM — Ops] Webhook IPv6-first pinning & per-tenant fairness (`WebhookTransport`, `WebhookDeliveryRunner`), `PeriodLockService` year-wide exclusive lock & missing `audit_events` composite index, `CompanyExport` long DB transaction during ZIP compression, and `composer audit` (30 advisories across 6 packages) / `npm audit` (1 high: `follow-redirects`).**

---

## 4. Low Findings & Verified Controls

- **Low:** Add IP-level rate limit + constant-time login check on `POST /login`; default `TSL_REGISTRATION_ENABLED=false`; add `sw.js` no-cache & HSTS headers to `deployment/hostinger/root.htaccess`; replace `array_sum` in `management.blade.php:26` with `SupportedMinor::sum`; escape SQL `LIKE` wildcards across 5 controllers; delete stray Windows cache directory `public/%SystemDrive%/` and `%SystemDrive%/`.
- **Verified Strong (Passed Audit):** Session flags/regeneration, `EnsureCompanyContext` suspension & revocation checks, `ApiKeyAuth` hashing/scopes/expiry, zero SQL injection, zero Blade/React XSS, `WebhookTransport` SSRF private-IP/redirect/DNS-pinning defenses, encrypted payroll beneficiary & webhook secrets, integer minor-unit / `BigInt` financial math, and MariaDB live append-only audit triggers.

---

## 5. Additional Live & Disaster-Recovery Checks Passed (6 Dec 2026)

- **Backup Restore Drill (Item #4):** **PASS** — Decompressed `database.sql.gz` (1,766,474 bytes) and `webroot.tar.gz` from `TSL Business Private Demo/erp.1/erp1-20261205T143117Z`, imported into isolated disposable MySQL 8.4.9 (`127.0.0.1:33317`, UTC), and verified **71/71 tables exact native row-hash match**, **1,167/1,167 rows**, **5/5 durable private files**, **21 migrations**, **0 unbalanced journals** (`WORKING/TEMP/erp-restore-drill/latest-drill-result.json`).
- **Live E2E Synthetic Transaction Test in `company5` (Item #3):** **PASS** — Created `INV-000001` (₦10,000 + ₦750 VAT = ₦10,750) → Approved → Posted to live ledger → Recorded full payment (`SYNTH-E2E-PAY-001` into `1000 · Cash & Bank`) → Verified Invoice PDF (`24,135` bytes), Management PDF (`881,479` bytes), Management XLSX (`11,614` bytes), Trial Balance CSV (`241` bytes), and live Audit Trail events on `https://playfutures.eu.org`.
- **Live Access Audit (Item #5 — Read-Only):** Confirmed `Release QA Owner` (User 8) still holds `Company Owner` in Companies 1, 2, and 3 (Technovative Solutions Ltd) in addition to synthetic Company 5, and `sales-person` (Role 8 in Company 3, assigned to John Igaro) still holds 30 permissions including `documents.approve/sign/post/cancel`, `payments.post`, `projects.manage`, and `transactions.post/reverse`. Awaiting NTK confirmation to apply live cleanup.
