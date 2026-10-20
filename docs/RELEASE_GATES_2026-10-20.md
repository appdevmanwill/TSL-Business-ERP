# TSL Business — Consolidated Release Gates

**Status:** REPAIRED SOURCE CANDIDATE; NOT PRODUCTION-READY. Scope is the approved Laravel 13 / React 19 / Inertia / MySQL application with Hostinger target and external optional NTK AI Engine. UI reference `docs/reference/TSL_Business_FINAL_UI_UX_HANDOFF.zip` is authoritative. Do not rebuild from scratch or replace the design.

## Gate A — Reproducible baseline

- Compatible PHP >=8.3 and required extensions, Composer, Node/NPM, accessible MySQL; check Hostinger **plan** supports PHP 8.3+, scheduler and queue approach.
- Generate **real** `composer.lock` and `package-lock.json`, commit them. `composer validate`, `composer install`, `npm ci`, `npm run typecheck`, `npm run build` must pass. Do not generate fake locks.
- Laravel app key only in local or secret manager `.env`; no credentials/demo passwords in repository. Storage/framework and bootstrap/cache writable. `php artisan migrate --seed` runs on a throwaway database, not production data.
- `php artisan route:list` + validation of middleware/route names; app boots and logs in.

## Gate B — Deterministic accounting P0

- Registration -> default company -> owner permissions -> login/logout; other tenant users cannot see/write anything in that company.
- Quick income and expense with optional VAT; invoices and supplier bills with/without VAT; source credit notes; partial payments and FX; balanced journals, correct document balances; no double postings, zero/negative allocation and cross-company payload protection.
- Manual journal reversal path; immutable posted entries; period lock and fiscal close; trial balance, P&L, balance sheet and cash flow ledger-derived; independently reconcile balance sheet and net movement; historical and current posting rules defined.
- Migration Studio supports staged workbook analysis, account mapping, duplicate rejection, balanced explicit import and provenance; **actual FY2023 `MANAGEMENT ACCT 2023.xlsx`** is missing from original upload and acceptance remains BLOCKED until authenticated fixture obtained. Previously alleged 48 sheets/2 broken references/8 figures must be independently reproduced, not copied as pass.
- Reports render accurate PDF, XLSX and CSV. Capture numeric assertions and screenshots.

## Gate C — Product UX, security and AI

- Approved design applied consistently to usable end-to-end workflows at desktop/tablet/mobile widths. Basic accessibility, keyboard navigation, contrast, error feedback and performance budget.
- Policies and company scoping checked for every route/API/service (including settings, bank import, role assignment, attachment download, XLSX/PDF export); CSRF, request validation, secrets, password reset, rate limits and secure session cookies checked.
- `AI_MODE=off` disconnects external AI yet all financial features still pass. Chat on must use server-only token, safe timeout, tenant-scoped minimized context. Agent mode no unapproved state changes; optional agent mode may remain disabled for production if approval registry is incomplete.
- PWA installation/offline behavior accurately presented: no claim of safe offline financial posting without conflict/replay protection. Test screenshots and browser logs.

## Gate D — Hostinger staging, rollback, authorized production

- Confirm PHP/extensions, DB privileges, storage path, `/public` document root, HTTPS/TLS, outbound network to NTK API, cron/queue limits and disk quotas on the **actual Hostinger plan**.
- Stage first using separate secrets and test company. Back up DB+private attachments, validate restore on disposable environment, run migrations, test queues and scheduler. Verify exports and AI-off workflows. No production deploy without explicit owner approval.
- Deploy with `APP_DEBUG=false`, `APP_ENV=production`, forced HTTPS, least-privilege DB user, secure cookie/session config; verify health endpoint and rollback readiness. Audit access logs and run smoke tests.

## Final evidence required (one consolidated package)

1. Git commit IDs, change summary and new ZIP + SHA-256 and source manifest.
2. Actual test logs and pass/fail/blocked statuses (do not hide failures).
3. UI browser screenshots/video or image files + accessibility/device checks, named workflow outcomes.
4. Accounting assertion outputs, tenant-permission/security results, migration-source checksum + comparisons.
5. Staging deployment configuration and restore proof; production authorization and smoke tests when permitted.
6. Remaining P1/P2 work classified honestly. Never describe a schema scaffold as a finished workflow.

## Deferred/non-P0 and not to silently overclaim

Full 185-workflow parity, nationwide tax-law certification, fully autonomous AI Agent, OCR of scanned PDFs, bank live feeds, payroll/inventory, advanced offline ledger posting, signed close certificate, mature DOCX Report Studio and complete external APIs are **not** verified features in this source. They need separate development/regulated professional validation as applicable.
