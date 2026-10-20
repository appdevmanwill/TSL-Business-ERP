# TSL Business — Professional Codebase & Product Audit

**Review date:** 13 October 2026  
**Reviewed package:** `tsl-business-pwa.zip`  
**Primary application:** `index.html`  
**Reviewer perspective:** product architecture, accounting integrity, security, data durability, PWA/offline behavior, maintainability, UX/accessibility, tax-model readiness, migration/rewrite strategy, and testability.

---

## 1. Executive verdict

TSL Business has **good product/domain thinking and a useful prototype**, but the current implementation is **not safe enough to serve as a production accounting system or authoritative statutory-reporting system**.

The strongest part of the package is the thought that went into the business rules: invoices vs proformas/quotes, shared company data, a double-entry ledger, receivables/payables, fixed assets, tax settings, document generation, user roles, and a review-before-save import workflow. The handoff document is also substantially better than what is normally found in a prototype.

The weakness is that the implementation has outgrown its architecture. A 4,300+ line single HTML file combines UI rendering, authentication, permissions, document parsing, accounting rules, journal posting, backup/restore, PDF generation, tax logic, and IndexedDB persistence. This has already caused **two competing financial engines to drift apart**, and several normal edit/delete/payment paths can make the source records and general ledger disagree.

### Recommendation

**Use this codebase as a functional prototype and migration specification, not as the long-term production architecture.** Preserve the validated business requirements and UI concepts, but implement the production version around a server-side relational accounting core with database transactions, immutable posted journals, server-side authorization, audit logging, proper money/currency handling, versioned tax regimes, and automated accounting invariants.

If the current PWA is already being used with real records, apply the P0 containment fixes before adding features and reconcile existing data before migration.

---

## 2. What was actually reviewed

### Package contents

- `index.html` — ~335 KB, 4,327 lines, all application HTML/CSS/JavaScript
- `TECHNICAL_HANDOFF.md` — detailed intended rules and rewrite notes
- `manifest.json`
- `sw.js`
- three image/icon assets

There is **no** package manifest, dependency lockfile, test suite, build system, linter configuration, type system, CI configuration, backend, or database server.

### Basic validation performed

- `manifest.json` parses successfully.
- `sw.js` passes JavaScript syntax checking.
- The application's main inline JavaScript was extracted and passes Node syntax checking.
- Static call-path review was performed for authentication, permissions, invoices/bills, payments, journal creation, fixed assets, financial statements, backup/restore, file import, PDF/Excel dependencies, and PWA caching.
- Deterministic accounting scenarios were exercised against the application logic to check whether source records and ledger output agree.

### Important limitation of this review

The handoff says the FY2025 logic was tested against real filed TSL accounts and matched accountant figures. The ZIP does **not** include the underlying FY2025 dataset or an automated golden test fixture, so that historical-match claim cannot be independently reproduced from this package alone. What can be independently assessed is the code's behavior and consistency under controlled scenarios.

---

## 3. Overall scorecard

| Area | Assessment | Professional view |
|---|---|---|
| Product concept / workflow | **Strong prototype** | Sensible small-business scope and useful document/accounting workflows. |
| Handoff / business-rule documentation | **Strong** | Better than typical prototype documentation; preserves important intent. |
| Accounting architecture | **Promising design, unsafe implementation** | Double entry exists, but lifecycle consistency is broken in several paths. |
| Financial statement correctness | **Production blocker** | Visible formal statements do not consistently use the ledger engine they claim to use. |
| Data integrity / audit trail | **Production blocker** | Hard deletes, non-atomic updates, stale journals, incomplete backups. |
| Security | **Production blocker** | Client-only authorization, weak PIN hashing, stored-XSS patterns, vulnerable import parsers. |
| Multi-currency accounting | **Production blocker when USD is used** | Amounts are summed without exchange-rate/base-currency accounting. |
| Tax engine | **Historical prototype only** | Defaults model an older regime and are not adequate as a 2026 tax engine. |
| PWA/offline design | **Partial** | App shell is cached, but critical CDN dependencies are not truly offline-ready. |
| Maintainability | **Weak** | 4,300+ line monolith, globals, inline events, duplicate calculation paths, no automated tests. |
| UX | **Good prototype** | Attractive and understandable in many places; several labels overpromise implementation. |
| Accessibility | **Needs work** | Missing semantic/ARIA behavior and keyboard/focus/reduced-motion polish. |
| Production readiness | **Not ready** | Requires P0 fixes or, preferably, controlled rewrite/migration. |

---

# 4. What is good and should be preserved

## 4.1 Domain decisions are generally thoughtful

The distinction between Sales Invoice, Proforma, and Quote is valuable. The handoff correctly treats proformas/quotes as prospective rather than confirmed receivables until conversion/payment. That is a sound product rule to preserve.

The separation between a simple cash-oriented dashboard and a formal accrual-oriented accounting view is also a good product concept. The problem is not the concept; it is that the implementation currently does not honor the stated separation consistently.

## 4.2 The double-entry direction is correct

The application defines a chart of ledger accounts, posts debits and credits, calls `assertBalanced()` before posting, and has period-difference logic for isolating P&L activity from cumulative balances. Those are sound building blocks.

The architecture should continue to be deterministic. Accounting calculations should **not** be delegated to generative AI. AI can assist with extraction/categorization suggestions, but posting rules and reports should remain deterministic and testable.

## 4.3 Review-before-save import is a good safety UX

Uploaded receipts/statements are converted into drafts and shown for user review before saving. This is the correct philosophy for OCR/extraction, because heuristic extraction will always make mistakes.

## 4.4 Company-wide document numbering is a sensible requirement

The intent that invoice numbers belong to the company, not to individual users, is correct. The current algorithm is unsafe, but the product requirement should be retained.

## 4.5 User attribution is useful

Keeping `profileId`/creator attribution while presenting a shared company ledger is a useful internal-control feature. In the production system, extend this into a complete append-only audit log.

## 4.6 The UI has a coherent business-app direction

The dark/light visual system, dashboard cards, document workflow, AR/AP summaries, fixed asset register, financial tabs, PDF outputs, and role-oriented settings provide a good starting point for a professional redesign rather than a total product rethink.

---

# 5. P0 — Production blockers

These should be resolved before treating the application as authoritative accounting software.

## P0-1. Paid invoices/bills can be double-posted into the ledger after reload

**Code:** `index.html` around lines 1090–1122 and 3297–3330.

`markDocPaid()` does two things:

1. creates a normal `transactions` record for the cash receipt/payment, and
2. separately posts the correct `invoice_payment` / `bill_payment` journal entry.

On the next startup, `backfillLedgerEntries()` loops through **every business transaction**. The payment transaction has no journal entry whose source is `transaction/<tx id>`, so the backfill creates a second P&L posting for it.

For a simple ₦1,000 invoice, the intended accounting is:

- Invoice: Dr AR 1,000 / Cr Revenue 1,000
- Payment: Dr Cash 1,000 / Cr AR 1,000

After backfill, the generated payment transaction can add another:

- Dr Cash 1,000 / Cr Revenue 1,000

That produces Cash 2,000 and Revenue 2,000 instead of 1,000.

### Required fix

Do not represent a document payment as both an independent accounting transaction and an independently posted payment journal unless the relationship is explicit and deduplicated. In the rewrite, create a `payments` entity and `payment_allocations`; post exactly one journal event per business event and enforce a unique idempotency key at the database level.

As an immediate containment patch, exclude auto-generated invoice/bill payment transactions from generic transaction backfill, then write migration/reconciliation logic for data already affected.

---

## P0-2. The visible Financials tabs do not use the accrual ledger even though the UI says they do

**Code:**

- `renderSCITab()` line ~3871 calls legacy `computeSCI()`.
- `renderSFPTab()` line ~3895 calls legacy `computeSFP()`.
- `renderSCEQTab()` line ~3921 calls legacy `computeSFP()`.
- `renderCFSTab()` line ~3936 calls legacy `computeCFS()`.
- `renderNotesTab()` line ~3963 calls legacy functions.
- `renderTaxTab()` line ~4057 calls legacy functions.
- Only `renderLedgerTab()` line ~3987 uses the double-entry ledger.

Yet the Ledger tab explicitly tells the user (lines ~4045–4047) that Income, Position, Cash Flow, Notes, and Tax use the accrual-basis figure.

### Verified consequence

With one **unpaid** invoice for 1,000 and no cash transaction:

- the transaction-based `computeSCI()` reports revenue of **0**,
- the double-entry ledger reports revenue of **1,000**.

Therefore the visible Income Statement can omit accrued invoice revenue while the Ledger tab recognizes it.

### Required fix

There must be **one accounting source of truth**. Formal statements must be generated from posted journals, not from the transaction list. Keep cash-basis dashboard analytics as a separate, clearly labeled management view.

---

## P0-3. Normal edits/deletes can permanently desynchronize operational records and journals

Examples:

- `createDoc()` posts an invoice/bill journal at creation.
- Editing the document updates party/items/amount/dates but does **not** reverse/repost the existing journal.
- `deleteDoc()` deletes the document but leaves its journal.
- `removeTx()` / `adminDeleteEntry()` deletes a transaction but leaves its journal.
- `deleteFixedAsset()` deletes the asset but leaves its purchase journal.

This means the user can see one amount/document in the UI while the general ledger contains another, or the source document can disappear while its accounting effect remains.

### Required fix

Adopt accounting lifecycle states:

- Draft records may be edited/deleted.
- Posted records are immutable.
- Corrections use reversal + corrected repost, credit note, debit note, or void event.
- Journals are append-only except tightly controlled administrative repair tooling.

The source mutation and its journal posting/reversal must occur inside a single database transaction.

---

## P0-4. Business actions are not atomic

IndexedDB operations are performed through many independent read/write transactions. A typical action writes a document, then later writes a journal, then perhaps writes a contact or cash transaction.

If the browser closes, a promise rejects, storage quota is hit, or an error occurs between steps, the system can retain only half of the business event.

### Required fix

In MySQL/MariaDB, wrap every accounting command in one DB transaction:

`BEGIN -> validate -> write source event -> write journal header -> write journal lines -> write audit log -> COMMIT`.

Use unique idempotency keys so retries are safe.

---

## P0-5. VAT is included in Revenue/Expense instead of being posted to VAT control accounts

`computeDocTotals()` calculates subtotal + VAT = grand total.

`journalForInvoiceCreated()` then posts the **entire grand total** as Revenue:

- Dr AR = `doc.amount`
- Cr Revenue = `doc.amount`

If subtotal is 1,000 and VAT is 75, the app posts Revenue = 1,075. A conventional sales posting should distinguish net revenue from output VAT liability.

Bills similarly do not separate recoverable/input VAT.

### Required fix

Add proper tax-control accounts and tax-line metadata. Typical structure:

- Dr Trade Receivable 1,075
- Cr Revenue 1,000
- Cr Output VAT Payable 75

For purchases, distinguish expense/asset base and recoverable input VAT according to the applicable tax treatment.

Tax treatment must be configurable by line/item and effective date rather than inferred only from one document-level VAT checkbox.

---

## P0-6. Multi-currency formal accounting is invalid

Transactions/documents can be NGN or USD, but journal lines contain only numeric debit/credit amounts. They do not contain:

- source currency,
- base currency,
- exchange rate,
- base-currency debit/credit,
- realized/unrealized FX treatment.

`computeTrialBalance()` simply sums numbers. Formal statements format the resulting raw balance using the currently selected `state.currency`.

Therefore `₦100,000 + $500` can become the meaningless numeric total `100,500`.

The legacy formal statement functions also sum transaction/document amounts without currency conversion.

### Required fix

Choose a company functional/base currency. Every monetary posting should capture:

- transaction currency,
- foreign amount,
- FX rate and rate date/source,
- base amount,
- base debit/credit.

Add realized/unrealized FX accounts and explicit revaluation rules. Until that exists, formal accounting should either prohibit mixed currencies or generate separate non-consolidated statements per currency with a prominent limitation.

---

## P0-7. “Full backup” is not actually full, and wipe does not actually wipe all financial stores

`backupAllData()` includes profiles, transactions, contacts, invoices, bills, projects, signatories, settings — but **omits `fixedAssets` and `journalEntries`**.

`confirmClearEntireApp()` clears:

`transactions, profiles, contacts, invoices, bills, projects, meta, signatories`

but **does not clear `fixedAssets` or `journalEntries`**.

A “fresh” app can therefore retain old ledger and asset data. Worse, the automatic “full backup” taken before clearing does not contain those omitted records.

Per-user backup/clear similarly excludes fixed assets and journals.

### Required fix

Immediately fix backup/restore/wipe completeness and add a backup schema version + integrity manifest. Test backup/restore round trips automatically: export all stores, wipe, restore, and assert byte-equivalent/accounting-equivalent state.

For production, browser exports are not a substitute for server backups.

---

## P0-8. File-import dependencies include known vulnerable versions on reachable paths

The application loads directly from CDN:

- PDF.js **3.11.174**
- SheetJS/XLSX **0.18.5**

The app parses user-supplied PDF and spreadsheet bytes directly through those libraries.

### PDF.js

CVE-2024-4367 / GHSA-wgrm-67xf-hhpq affects `pdfjs-dist <= 4.1.392`; the published advisory describes arbitrary JavaScript execution in the hosting origin when malicious PDFs are loaded with the vulnerable evaluation behavior. The app uses 3.11.174 and does not set the documented `isEvalSupported:false` workaround.

### SheetJS

CVE-2023-30533 / GHSA-4r6h-8v6p-xvw6 affects SheetJS CE versions before 0.19.3 when reading crafted files. The code uses `XLSX.read()` on uploads. The old `xlsx` 0.18.5 release is also associated with the later ReDoS advisory that requires a newer SheetJS distribution.

### Required fix

- Remove the vulnerable versions immediately.
- Bundle and pin dependencies rather than loading critical runtime code from floating third-party CDN URLs.
- Use a lockfile and SCA/dependency scanning.
- Parse hostile documents in an isolated worker/process where practical.
- Set size/page/sheet/time limits.
- Apply a strict CSP after removing inline script/event-handler dependence.

---

## P0-9. Stored-XSS patterns exist throughout the rendering model

The application renders most screens by interpolating database/user strings into HTML templates and assigning them via `innerHTML`.

Examples include profile names, transaction notes/categories, contact names, invoice parties/descriptions, signatory data, journal descriptions, and other fields. There is no central HTML escaping/sanitization boundary.

There are at least 31 `innerHTML` assignments and 100+ inline `onclick` attributes. A value containing HTML/event markup can therefore cross from stored data into same-origin executable DOM in multiple places.

This risk is amplified because the same origin can access all IndexedDB data, roles, bank information, signatures, and imported records.

### Required fix

Prefer DOM/text bindings that escape by default. If using React/Vue/Blade, never use raw-HTML rendering for ordinary user values. Add a strict content-security policy and remove inline event handlers. Treat restored/imported JSON as hostile data and validate it before persistence.

---

## P0-10. Authorization is UI-driven and several action functions lack their own permission checks

The handoff states important permissions are checked inside action functions. That is not consistently true.

Examples:

- `setProfileRole()` does not verify that the acting profile is authorized to manage roles.
- `toggleProfilePermission()` has no acting-user authorization guard.
- `adminResetPin()` has no permission guard.
- `updateCOA()`, tax/settings mutations, signatory changes, and `signDoc()` rely substantially on UI visibility rather than action-level authorization.
- `adminDeleteEntry()` deletes a transaction without `canEditRecord()`.
- `confirmClearEntireApp()` itself has no role check. It calls `backupAllData()`, which returns early for a non-super-admin, but then the caller continues into the wipe logic.
- `setView()` accepts any view and has no authorization check.

Even perfect client-side guards are not a security boundary because users can call JavaScript directly from DevTools.

### Required fix

The production system must enforce authorization on the server for **every** mutation and every sensitive read. Front-end visibility is convenience only.

---

# 6. High-priority accounting and data findings

## P1-1. Document numbering can duplicate after deletion and will race in multi-user use

`nextDocNumberByType()` uses:

`existingDocsOfSameType.length + 1`.

If INV-0001 and INV-0003 remain after INV-0002 is deleted, the next number is again INV-0003.

A multi-user backend would also allow two simultaneous requests to calculate the same next number.

### Fix

Use an atomic `number_sequences` table, a unique constraint on `(company_id, document_type, number)`, and never reuse issued numbers. Decide whether sequences reset by fiscal/calendar year and document type.

---

## P1-2. A signed document can be edited without invalidating its signature

The edit path explicitly preserves signature fields while allowing the user to change amount, items, party, dates, terms, and notes.

The signature is an image reference plus metadata, not a cryptographic digital signature or hash of a frozen document revision.

### Fix

At minimum:

- signing/issuing locks the revision,
- edit requires “create new revision” or void/reissue,
- signature approval is cleared on substantive changes,
- retain signed PDF snapshot and SHA-256 document hash,
- audit who approved what revision and when.

If the product is not implementing PKI-backed signatures, call the feature an **authorized signature image / approval**, not a cryptographic “digital signature.”

---

## P1-3. Posted records can be hard-deleted, undermining auditability

Accounting systems generally need a durable trace of corrections. This app physically deletes records.

### Fix

Use states such as draft, posted, voided, reversed, credited. Keep the original event and append the correcting event. Record actor, timestamp, reason, old values, new values, IP/device/session where appropriate.

---

## P1-4. Bill accounting is hard-coded to Direct Cost

Bill creation/backfill calls `journalForBillCreated(doc, 'direct_cost')` regardless of what the bill is for.

A legal fee, rent, marketing bill, payroll accrual, asset purchase, or utility bill can therefore land in Direct Cost.

### Fix

Every bill line should carry an account/category/tax code. Post the bill from line-level classifications.

---

## P1-5. Chart-of-account mapping can retroactively change one reporting engine but not the journal

Legacy `computeSCI()` classifies historical transactions using the **current** category mapping each time reports are rendered.

Stored journal entries retain the account chosen when they were posted.

Changing a mapping can therefore change cash-basis reports without reclassifying the ledger, increasing divergence.

### Fix

Freeze the account ID on a posted transaction/journal line. A reclassification is a controlled accounting adjustment, not a silent change in a settings map.

---

## P1-6. Money uses binary floating-point throughout

The code uses `Number`, `parseFloat`, multiplication, and ad-hoc `Math.round(...*100)` checks.

### Fix

In the backend use `DECIMAL` with explicit scale or integer minor units, plus a Money abstraction. Define rounding at line, tax, document, and reporting levels. Do not use binary float for statutory accounting amounts.

---

## P1-7. Equity/financing model is incomplete

“Loan/Capital Injection” is mapped as financing and eventually to loan liability account 2100. There is an equity account 3000, but owner/share capital, drawings/dividends, retained earnings/opening balances, and related-party loans are not modeled as distinct business events.

### Fix

Separate:

- share/owner capital,
- retained earnings/accumulated fund,
- dividends/drawings,
- director/shareholder loans,
- third-party loans,
- interest and repayments.

---

## P1-8. Multi-year equity is explicitly unfinished

The handoff itself acknowledges this. The Statement of Changes in Equity displays brought forward as 0 and treats the app as a first reporting year.

### Fix

Introduce fiscal periods, opening balances, closing entries if required by design, retained earnings roll-forward, period locks, and comparatives.

---

## P1-9. Capital-allowance implementation is not a durable tax subledger

The current function applies configured initial/annual rates from current settings. It does not maintain a robust tax written-down-value schedule, historical regime/rate snapshot, disposals, balancing adjustments, carried-forward allowances, or sufficient year-by-year state.

Over multiple years the simplistic repeated allowance model can become economically inconsistent and may exceed what the intended tax basis should allow.

### Fix

Create a tax fixed-asset register separate from accounting depreciation, with tax basis, qualifying expenditure, allowance schedule, cumulative claimed amount, carry-forward, disposals, balancing allowance/charge, and regime-effective dates.

---

## P1-10. “Today” uses UTC rather than business-local calendar date

`todayStr()` uses `new Date().toISOString().slice(0,10)` and monthly filtering uses the same UTC approach.

In Nigeria (UTC+1), during the first hour after local midnight this returns the **previous UTC date**.

### Fix

Use a date-only/business-timezone utility. Store dates as date types and instants as UTC timestamps, with the company timezone explicitly configured.

---

## P1-11. Payment marking is not idempotent

`markDocPaid()` does not robustly guard against a second execution before creating another transaction/journal. Fast repeated actions or direct invocation can generate duplicates.

### Fix

Use a `payments` table and unique idempotency key. A document status should derive from allocated payments rather than from one mutable `paid` flag where partial payments matter.

---

## P1-12. There is no partial payment / allocation / bank-reconciliation model

The app treats “mark paid” as a full-document event. It cannot robustly represent deposits, split payments, one payment covering several invoices, overpayments, withholding, credit notes, bank fees, or reconciliation.

### Fix

Add:

- bank/cash accounts,
- payments/receipts,
- payment allocations,
- partial outstanding balance,
- reconciliation status,
- import matching and duplicate detection.

---

# 7. Security findings in more detail

## 7.1 PIN hashing is not appropriate for authentication

`hashPin()` uses a single unsalted SHA-256 digest. PINs are short (4–6 digits), so the key space is tiny and hashes are inexpensive to brute-force offline.

There is no server-side session system, no meaningful attempt throttling, and no protection if site storage is copied.

### Fix

For production accounts:

- server-side authentication,
- Argon2id or bcrypt/PBKDF appropriate to the framework,
- unique salts,
- login rate limiting and lockout/backoff,
- CSRF protection,
- secure HTTP-only session cookies,
- optional MFA/passkeys for privileged accounts,
- recovery workflow.

A short PIN may remain only as an optional **secondary local quick-unlock**, never as the principal security mechanism for company accounting data.

## 7.2 IndexedDB data is not encrypted by the PIN

The PIN gates the UI but does not encrypt the underlying records. Anyone with browser-profile/device access or same-origin script execution can potentially access stored data.

## 7.3 Backups expose sensitive data

JSON backups can contain PIN hashes, customer/vendor information, bank details, signature images, and business records. They are unencrypted and intended for download/cloud-folder storage.

### Fix

Production backup is a server responsibility with encryption at rest, access control, retention, restore testing, and audit logging. User exports should be explicitly labeled and optionally encrypted/password-protected if sensitive.

## 7.4 Restore has weak schema validation

Full restore primarily checks for the presence of `profiles` and `transactions`, then merges user-controlled JSON into state/storage. There is no strict schema, type, size, enum, ownership, journal integrity, or HTML-content validation.

### Fix

Versioned import schemas, strict validation, maximum sizes/counts, quarantine/preview, migration code, and server authorization.

## 7.5 Critical dependencies are loaded from third-party CDNs without SRI

The six major libraries are synchronous external scripts. No Subresource Integrity hash or dependency lockfile is present.

Even apart from known CVEs, this increases supply-chain and availability risk.

---

# 8. Import/OCR pipeline findings

## 8.1 Actual receipt attachments are not retained

When manually attaching a file to a transaction, the stored `attachment` field is only the **file name**. The file bytes/content are not preserved.

Uploaded scan/import files are likewise used for extraction and then discarded.

This means the accounting record cannot later prove which receipt/document supported the transaction.

### Fix

Store attachments as real immutable objects with:

- storage key,
- SHA-256 hash,
- original filename,
- MIME type,
- size,
- uploader,
- timestamp,
- link to transaction/document,
- malware/content scanning policy,
- retention policy.

## 8.2 PDF extraction is intentionally partial

Only the first **three PDF pages** are text-read. If little text is found, only **page 1** is rasterized and OCRed. Transactions on later pages of scanned statements can therefore be missed.

## 8.3 Excel import reads only the first worksheet

`wb.SheetNames[0]` is used. Additional sheets are ignored.

## 8.4 Excel bank statements with separate Debit and Credit columns are fragile

The importer searches for a single “amount/debit/credit” key. If a sheet has both Debit and Credit columns, whichever matching column appears first can dominate; blank cells may cause rows to be skipped and transaction type can be inferred from the header rather than the populated side.

## 8.5 Excel import forces currency to NGN

Imported spreadsheet drafts set `currency:'NGN'` and do not inspect a currency column.

## 8.6 OCR/text heuristics are deliberately simple

Transaction splitting requires lines with recognizable date + amount patterns. Detection defaults to `expense` unless credit/received/deposit language is found. This is acceptable only because the user review queue exists.

### Recommendation

Keep heuristic/AI extraction as a suggestion layer and add confidence, duplicate detection, source-page/row provenance, and mandatory review for uncertain rows.

---

# 9. Nigerian tax-model assessment

## 9.1 Current defaults reflect an older tax regime

Current code defaults include:

- small-company threshold: ₦25m,
- medium threshold: ₦100m,
- 20%/30% CIT tiers,
- 2.5% education tax,
- 0.5% minimum tax,
- 66.67% capital-allowance restriction.

Those settings may be useful to reproduce a particular historical FY2025 treatment, but they should **not** be treated as a generic current Nigerian tax engine in 2026.

Nigeria's new tax reforms became operational from 1 January 2026. The signed/gazetted NTA as summarized by KPMG changed the small-company definition (reported as gross turnover not above ₦50m plus fixed-assets threshold of ₦250m, with professional-service exclusions). The new regime also consolidates several levies into a 4% Development Levy for applicable companies. Current 2026 professional guidance also describes different capital-allowance mechanics and minimum-effective-tax concepts for specified larger businesses.

### Required design change

Tax configuration must be **versioned by effective date and taxpayer type**, not represented as a handful of editable global constants.

A good model would have:

- `tax_regimes`
- effective from/to dates
- taxpayer/company qualification rules
- CIT rules
- levy rules
- VAT rules
- capital allowance rules
- exemptions
- minimum tax / minimum ETR rules
- legislative/source note and configuration version

A 2025 report must continue using the 2025 rules even after 2026 settings are installed.

**Important:** tax software should state that calculations are assistance, not a substitute for professional filing review. Current law and NRS guidance should be confirmed for the specific company/year before submission.

---

# 10. PWA/offline assessment

## What works

- valid-looking manifest structure and app icons,
- installable standalone intent,
- service worker registered,
- navigation can fall back to cached `index.html`,
- same-origin static assets are cached.

## What does not make it fully offline

The service worker pre-caches only:

- root/index,
- manifest,
- 192/512 icons.

It does **not** pre-cache the CDN libraries or Google fonts; its runtime caching intentionally caches only same-origin 200 responses. Therefore major features such as spreadsheet parsing, PDF processing/generation, OCR, DOCX extraction, and the PDF.js worker may fail offline or after a cold install without prior network availability.

`icons/tsl-logo.png` is not in the explicit pre-cache either.

### Recommendation

Bundle dependencies locally and split/lazy-load heavy tools. Decide explicitly which workflows must be offline-capable. If the production system has a server source of truth, define an offline sync architecture rather than merely caching the UI shell.

---

# 11. Performance and maintainability

## 11.1 Monolithic application structure

`index.html` contains approximately 235 named functions plus all CSS and a large inline base64 logo. UI, persistence, auth, accounting, imports, PDFs, and reporting share globals.

This increases change risk and makes focused testing difficult.

## 11.2 Heavy libraries load at startup

Excel, PDF generation, OCR, PDF parsing, DOCX parsing, fonts, and auto-table are loaded before the user needs them. On mobile, OCR/PDF libraries are expensive.

### Fix

Use module boundaries and lazy imports for document tools.

## 11.3 Duplicate accounting engines are the clearest architecture failure

The code contains legacy transaction-based `computeSCI/SFP/CFS` functions and newer journal-based equivalents. The UI has drifted between them. This is exactly the kind of defect a single authoritative domain service and automated tests prevent.

## 11.4 No automated tests or CI

There are no test files in the package. The most important accounting claims exist only in comments/handoff prose.

### Fix

Automated tests are not optional for the rewrite. They are a release gate.

---

# 12. UX and accessibility assessment

## Good UX choices

- clear business/personal modes,
- review queue before imported data becomes real accounting data,
- clear invoice/proforma/quote distinction,
- AR/AP dashboard summaries by currency,
- PDF invoice generation,
- visible ledger balancing indicator,
- light/dark themes,
- useful creator attribution.

## UX problems to correct

1. **Misleading accrual wording:** formal Financials are described as accrual ledger reports but are not.
2. **“Full backup” wording is inaccurate.**
3. **“Digitally sign” is stronger than what is technically implemented.**
4. **“Attachment” suggests evidence retention, but only filename is saved.**
5. **Hard delete is too easy for posted accounting records.**
6. **No clear posted/draft/void/reversed lifecycle.**
7. **No explicit partial-payment state or balance due.**
8. **No URL routing/history state; browser back/refresh navigation is not app-route aware.**

## Accessibility

The app should add:

- semantic tab/list/dialog patterns,
- keyboard navigation,
- visible focus states,
- label/input associations,
- `aria-live` for status/toasts,
- accessible modal/dialog alternatives to `prompt`/`confirm`,
- reduced-motion support,
- screen-reader text for icon-only actions,
- tested color contrast in both themes.

---

# 13. Recommended production architecture

The handoff already calls for PHP + MySQL. That is a reasonable direction, but I strongly recommend a framework-based architecture rather than a raw PHP port of the current JavaScript.

## Recommended high-level structure

### Server

- Current supported Laravel release or equivalently mature PHP framework
- MySQL/MariaDB
- server-side authentication + RBAC/policies
- queues/jobs for OCR/import/PDF work where needed
- object storage for attachments/signature assets
- scheduled backups
- structured audit log

### Front end

A component-based TypeScript UI is appropriate for this workflow. Laravel + Inertia + React/Vue is a good fit if the team is comfortable with it. A simpler Blade/Alpine front end is also viable if rich offline/import interaction is not a priority.

### PWA/offline

If offline posting is truly required, make IndexedDB a **cache/outbox**, not the authoritative database. Use client-generated UUID/ULID event IDs, sync states, conflict rules, and idempotent server APIs.

If reliable internet is acceptable, an online-first application is substantially simpler and safer.

---

# 14. Recommended relational data model

At minimum:

- `companies`
- `users`
- `roles`
- `permissions`
- role/permission pivots
- `fiscal_periods`
- `accounts`
- `journal_entries`
- `journal_lines`
- `contacts`
- `documents`
- `document_items`
- `document_revisions`
- `payments`
- `payment_allocations`
- `bank_accounts`
- `bank_transactions`
- `reconciliations`
- `fixed_assets`
- `asset_depreciation_runs` or deterministic schedules
- `tax_asset_schedules`
- `projects`
- `attachments`
- `signatories`
- `document_approvals/signatures`
- `number_sequences`
- `tax_regimes`
- `company_tax_elections/settings`
- `audit_logs`
- `idempotency_keys` (or equivalent unique command/event identifiers)

### Journal design

Do not store journal lines as one JSON array if the ledger is central to the product. Normalize them into rows with foreign keys and indexes.

A journal line should include at least:

- account ID,
- debit/credit base amount,
- original currency,
- original amount,
- FX rate where applicable,
- description/reference,
- optional contact/project/tax code dimensions.

---

# 15. Accounting rules that should become hard invariants

1. Every posted journal balances exactly.
2. A business event posts at most one intended journal event (idempotent).
3. Posted journal entries are immutable; correction = reversal/new entry.
4. Posted source documents cannot silently change the underlying accounting.
5. AR control balance equals open invoice/payment allocations.
6. AP control balance equals open bill/payment allocations.
7. Trial balance total debits = total credits.
8. Statement of Financial Position balances.
9. Cash-flow closing cash reconciles to balance-sheet cash.
10. Document number is unique and never reused after issue.
11. VAT control totals reconcile to taxable line items.
12. Every base-currency journal amount has a documented conversion where source currency differs.
13. Period locks prevent unauthorized back-dating into closed periods.
14. Every privileged change has an audit event.

---

# 16. Automated test plan

## Accounting unit tests

Cover at least:

- manual cash income/expense,
- invoice create,
- invoice full/partial payment,
- invoice void/credit note,
- proforma/quote conversion,
- bill create/payment,
- bill classification,
- VAT sale/purchase,
- asset purchase/depreciation/disposal,
- capital injection,
- shareholder/director loan,
- loan repayment/interest,
- FX sale/payment and revaluation,
- opening balances,
- fiscal year close/roll-forward.

## Invariant/property tests

Generate many randomized events and assert:

- every journal balances,
- reload/retry is idempotent,
- AR/AP reconcile,
- SFP balances,
- cash flow reconciles,
- duplicate document numbers cannot occur,
- rounding never leaves unexplained pennies/kobo.

## Golden accounting fixtures

Turn the real, anonymized FY2025 dataset referenced by the handoff into a committed test fixture with the accountant-approved expected outputs.

Do **not** rely on the sentence “it matched once.” Make the exact match executable on every build.

## Security/RBAC tests

Test every API route as:

- unauthenticated,
- user,
- admin with each permission combination,
- super admin,
- cross-company/tenant user if multi-company support is added.

## E2E tests

Critical journeys:

- sign in,
- create invoice,
- receive payment,
- verify AR and ledger,
- create/pay bill,
- import statement,
- approve transactions,
- generate financial statements,
- backup/export,
- role management,
- void/reverse posted records.

## Import parser tests

- malicious PDFs/XLSX,
- oversized files,
- multiple PDF pages,
- multi-sheet Excel,
- Debit/Credit column formats,
- CSV variants,
- date formats,
- duplicate statement imports,
- currencies.

---

# 17. Recommended implementation order

## P0 — Stabilize before additional features

1. Freeze/backup any real dataset and reconcile current journals to source records.
2. Fix invoice/bill payment double-post/backfill behavior.
3. Make formal financial statements use the journal engine only.
4. Disable hard editing/deleting of posted accounting events; implement reversal/void semantics.
5. Correct VAT accounting.
6. Prevent mixed-currency formal statements until proper FX accounting exists.
7. Fix backup/restore/wipe completeness and test a full round trip.
8. Upgrade/replace vulnerable PDF/Excel parsers and bundle dependencies.
9. Escape/sanitize rendered user data; remove unsafe raw HTML flows.
10. Add action-level authorization guards as a containment measure, while planning server-side RBAC.

## P1 — Build the production accounting core

11. Move to relational server-side source of truth.
12. Normalize journal headers/lines.
13. Add payments + allocations + reconciliation.
14. Add safe number sequences.
15. Add audit trail and period locks.
16. Add proper money/decimal and FX model.
17. Add tax-regime versioning for historical and 2026+ rules.
18. Freeze/revision signed/issued documents.
19. Preserve actual evidence attachments.
20. Build automated accounting/RBAC/E2E tests.

## P2 — Product hardening and polish

21. Lazy-load document processing libraries.
22. Improve offline/sync architecture if offline posting is required.
23. Add accessibility semantics and keyboard support.
24. Add financial report packs/exports.
25. Add contextual help/onboarding.
26. Add observability, error reporting, backup health, and restore drills.

---

# 18. What I would preserve vs replace

## Preserve

- product scope,
- document types and their intended accounting semantics,
- review-before-post import flow,
- shared company ledger concept,
- creator attribution,
- dashboard/report UX ideas,
- chart-of-account classification concept,
- fixed asset feature concept,
- deterministic accounting philosophy,
- accountant-approved historical fixture once captured,
- letterhead/PDF presentation requirements,
- company-wide numbering requirement.

## Replace / redesign

- one-file architecture,
- browser IndexedDB as sole source of truth,
- client-only authentication/authorization,
- short SHA-256 PIN authentication,
- duplicate cash and accrual accounting engines,
- hard deletion of posted records,
- JSON journal-line blobs as the production ledger model,
- floating-point money,
- raw `innerHTML` rendering of user data,
- CDN-loaded critical dependencies,
- global mutable tax constants,
- signature-image-only notion of “digital signing,”
- filename-only attachment handling,
- length-based document numbering.

---

# 19. Specific verified discrepancies between handoff and implementation

The handoff is useful, but it should not be treated as evidence that the current source already behaves exactly as described.

### Handoff claim: formal Financials use ledger/accrual logic

Current source: Income/Position/Equity/Cash Flow/Notes/Tax tabs call legacy transaction-based functions. Only Ledger uses the journal engine.

### Handoff claim: corrected ledger cash-flow logic should not reintroduce depreciation double subtraction

Current source contains the corrected `computeCFSFromLedger()`, but the visible Cash Flow tab calls the older `computeCFS()` path, so the corrected implementation is not actually the displayed formal statement.

### Handoff claim: action-level permission checks prevent direct bypass

Current source has multiple privileged action functions without permission checks.

### Handoff claim: backfill is idempotent

It is idempotent per `(sourceType, sourceId)` **for the entries it recognizes**, but auto-generated document payment transactions become a different source type/id and can therefore receive an unintended extra journal on reload.

### Handoff claim: multi-currency views generally group by currency

Some dashboard/export views do; formal accounting calculations do not maintain a proper currency dimension and can sum raw values.

---

# 20. Additional medium/low findings

- `uid()` uses timestamp + `Math.random`; use database IDs/ULID/UUID in production.
- No database-enforced uniqueness exists for journal source events.
- No company/tenant key is present because the browser implicitly represents one company; add explicit company IDs in production.
- `companySettings` is a large mutable JSON blob; normalize settings that affect accounting/audit history.
- Changing current tax/asset-class settings can alter historical calculations; effective-date settings are required.
- No period-close/lock mechanism prevents backdating.
- No credit-note/debit-note workflow.
- No invoice cancellation/void history.
- No asset disposal/impairment/revaluation/residual-value workflow.
- No inventory accounting if the product later needs stock.
- No bank-account-level ledger; “Cash and Bank” is one aggregate account.
- No account reconciliation workflow.
- No retained actual scan attachment.
- No file size/page/time guards are obvious in the import path.
- No MIME/content signature validation beyond extension/accept attributes.
- Only first Excel sheet is imported.
- Only first three PDF text pages are read; OCR fallback uses first page.
- Excel currency is forced to NGN.
- `confirm`/`prompt` dialogs provide limited validation and accessibility.
- PWA theme colors are not perfectly consistent between HTML and manifest.
- Default logo exists both as an external image and a large inline base64 constant, increasing HTML weight.
- No CSP, SRI, dependency lockfile, linting, formatting enforcement, or CI.
- No observability/error telemetry for production diagnosis.
- No documented backup retention/restore drill.
- No migration framework for relational schema evolution yet.

---

# 21. Release gates I would require before production

I would not sign off a production release until all of the following are evidenced:

1. P0 accounting defects fixed and migrated/reconciled.
2. 100% of formal statements derive from one journal source of truth.
3. Automated FY2025 golden fixture matches approved figures exactly.
4. VAT postings validated by an accountant/tax professional.
5. 2026 tax-regime logic independently reviewed and versioned.
6. Every posted business event is atomic and idempotent.
7. Posted records use reversal/void/credit mechanisms, not hard delete.
8. RBAC is server enforced with tests.
9. Authentication uses production-grade password/session controls.
10. XSS/CSP/dependency findings remediated.
11. File parsers are patched, sandboxed/limited, and hostile-file tested.
12. Full backup + restore successfully reproduces balances and source records.
13. Multi-currency policy is either fully implemented or explicitly disabled for formal accounts.
14. Trial balance and SFP invariants pass continuously.
15. Browser/mobile E2E acceptance passes on supported devices.
16. Accessibility baseline passes keyboard and screen-reader checks.
17. Production monitoring, logging, backups, and rollback procedure are in place.

---

# 22. Final professional opinion

This is **worth continuing**. It is not a throwaway prototype: there is a real product structure here, and the handoff captures useful accounting/product decisions. But the right next move is not to keep adding screens to this single-file PWA.

The code has reached the point where architecture is now the main risk. The most consequential defects — payment double-posting, ledger/report divergence, stale journals after edits/deletes, incomplete backup/wipe, VAT treatment, mixed-currency aggregation, and authorization/security gaps — all come from trying to run a multi-user accounting system as a mutable browser state application without a transactional server-side domain model.

My recommended decision is therefore:

> **Preserve the requirements, validated historical rules, UI direction, and accounting intent. Stabilize the existing PWA enough to protect any current data, then perform the planned PHP/MySQL rewrite as a proper accounting platform rather than a line-for-line port.**

The production rewrite should treat the general ledger as the authoritative accounting record, make posted events immutable, use atomic database transactions and server-side authorization, retain evidence attachments, version tax logic, support money/FX correctly, and make the accountant-approved dataset a permanent automated regression suite.

---

## External security/tax references checked during this review

- GitHub Advisory Database: **CVE-2024-4367 / GHSA-wgrm-67xf-hhpq**, PDF.js arbitrary JavaScript execution; affected `pdfjs-dist <= 4.1.392`, patched at 4.2.67; published workaround includes `isEvalSupported:false`.
- GitHub Advisory Database: **CVE-2023-30533 / GHSA-4r6h-8v6p-xvw6**, SheetJS prototype pollution when reading crafted files; affects versions before 0.19.3.
- Nigeria State House: new tax laws scheduled/implemented from **1 January 2026**.
- KPMG Nigeria update on the gazetted Nigeria Tax Act 2025: small-company definition changed from the older ₦25m model; KPMG's signed-version update reports ₦50m gross-turnover and ₦250m fixed-asset thresholds, with professional-service exclusion.
- PwC/KPMG Nigeria 2025–2026 tax-reform analysis: new **4% Development Levy** for applicable companies and broader changes to the corporate tax/capital-allowance framework.

