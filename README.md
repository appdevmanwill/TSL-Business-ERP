# TSL Business

**Accounting Intelligence & Financial Management Platform**

> Bring your books. Keep your history. Run your business. Understand your numbers.

This repository is the production rebuild foundation for TSL Business. It replaces the legacy browser-only prototype with a server-authoritative Laravel architecture while preserving the useful product workflows.

## Core product rule

TSL Business is a **complete rule-based accounting system first**. AI is optional support through the separate NTK AI Engine API. If AI is disabled or unavailable, accounting, posting, reporting, migration review, banking, users, tax, projects and assets must continue to operate.

## Stack

- Laravel 13 target / PHP 8.3+
- React 19 + TypeScript + Inertia + Vite
- MySQL/MariaDB for Hostinger production
- Database sessions/cache/queues
- PWA shell
- External NTK AI Engine adapter
- PhpSpreadsheet, DomPDF, PDFParser

## Implemented foundation

- Split-screen authentication, registration control, forgot/reset password
- User profile preferences, Simple vs Professional mode, light/dark UI
- Multi-company context, roles/permissions, administration settings
- Integer-minor-unit money model
- One authoritative double-entry journal and balancing invariant
- Fiscal years, accounting periods and financial-close controls
- Chart of Accounts, manual journals, trial balance
- Quick Income & Expenses for non-accountants
- Invoices, bills, quotes, proformas and credit-note architecture
- VAT control-account posting
- Receivables/payables payments and allocations with FX settlement design
- Banking, statement imports and reconciliation foundation
- Contacts, projects and fixed assets/depreciation
- Ledger-derived P&L, Balance Sheet, Cash Flow and Trial Balance
- Management PDF / Excel / CSV export foundation
- Historical Financial Migration Studio with staged mapping/provenance
- FY2023 acceptance fixture **not included in original received ZIP**; obtain separately and validate before claiming migration acceptance
- Tax-regime/versioning architecture
- Optional external AI Chat/Assist/Agent adapter with Free-First routing metadata
- Audit/governance data model, approvals and notifications schema
- API keys/webhooks data model
- Attachment/signatory schema
- Local disposable MySQL backup/restore verification with private-file checksums; hosted/company backup administration remains unfinished
- Optional inventory/payroll data-model scaffolding
- Responsive PWA-oriented visual shell

## Local install

This package intentionally does **not** include `vendor/` or `node_modules/`.

```bash
cp .env.example .env
composer install
php artisan key:generate
npm ci
php artisan migrate --seed
php artisan storage:link
npm run build
php artisan serve
```

**No demo login or production credentials are seeded.** Register an owner in a properly isolated development environment after seeding permissions. Disable public registration before production launch unless explicitly required.

## Verification

Before accepting changes:

```bash
php scripts/pure_accounting_self_test.php
python3 scripts/verify_management_fixture.py
php artisan test
npm run typecheck
npm run build
```

See `BUILD_STATUS.md` and `HANDOFF_TO_ANTIGRAVITY_CODEX.md` before continuing.


## Current verified handoff

See `hands-off to ChatGPT/STATUS.md`, `TEST_RESULTS.md` and `FEATURE_PARITY.md` for the integrated release candidate and named post-merge evidence. Antigravity commit `a019a94` was merged through reviewed Git ancestry. Authentic FY2023, live provider, legal tax and hosted acceptance remain external gates; earlier build notes are historical. No production deployment is authorized by this repository.
