# TSL Business - backend verification handoff

Date: 2026-10-20 (Africa/Lagos)

**PARTIAL PROJECT. Backend verification candidate; not an approved production release.**

The supplied Laravel application was preserved and repaired in place. The received source had no Git repository, so the unchanged supplied tree was checkpointed as `8fba6ed`. Existing changes and the 14-file security patch are preserved in local history. No production deployment, push, tag, billing change or cloud-resource mutation was performed.

## Verified local scope

- Compatible PHP 8.4.24, Laravel 13.38.0, MySQL 8.4.9, Composer, Node and real dependency lockfiles. Isolated MySQL runs on `127.0.0.1:33316`; candidate and test schemas are separate. Credentials and application key remain in ignored local files.
- Owner registration/bootstrap, active tenant membership, scoped permissions and administration, password/session controls, private evidence attachments and safe export labels.
- Exact minor-unit arithmetic; income/expense and document VAT; partial/full payments and FX carrying values; original-account source credits; immutable posted journal models; reversals; explicit periods, checklist evidence and fiscal close snapshots.
- Trial balance, P&L, balance sheet, prior unclosed earnings, reconciled cash movement and honest unclassified cash flow. PDF/XLSX include all four financial statements; CSV exports trial balance.
- Reviewed migration mappings, stored-source checksum verification, tamper refusal, company-wide duplicate-source rejection and explicit import approval. Synthetic sources only.
- `AI_MODE=off` enforces a server ceiling. Manual accounting does not call an AI provider. Agent mode stays disabled. Timeout/response tests use fakes and are labelled accordingly.
- Request UUID receipts replay successful financial submissions once. Validation/domain failures do not consume a UUID. Atomic upserts address the observed MySQL duplicate-lock deadlock. Separate-process concurrency evidence is under `evidence/concurrency-probe.json`.
- Real Chrome login, VAT income, invoice draft/post, page smoke checks and PDF/XLSX/CSV downloads. Dashboard widths 390 and 768 pass containment after a focused layout repair. No page errors, console errors or failed responses in the final baseline browser run.
- Disposable MySQL restore verification compares every table's row count, per-account ledger totals and private-file SHA-256 values. Dumps and generated logins remain private outside this handoff.

Read `TEST_RESULTS.md` for exact evidence and limitations. `SOURCE_REVISION.txt` identifies the backend checkpoint; `SOURCE_HASHES.sha256` identifies delivered source/build bytes. The review ZIP is a reproducible review artifact, not a production certification.

## Frontend integration remains outstanding

Git verified the frontend repository at `C:/Users/NTK/Projects/TSL-Nsikan/TSL_antigravity_ui`, branch `antigravity/ui`. The canonical `ui_worktree` directory is a junction to that same checkout. Antigravity has work in progress; no completed UI patchset was delivered for integration at this checkpoint. Its uncommitted changes were neither reset nor merged. The CLI launch result alone is not proof of completed work or selected model.

`FRONTEND_CONTRACT.md` defines actual routes, props, UUID handling and approvals. `ANTIGRAVITY_HANDOFF.md` retains the bounded UI assignment. When committed UI work is delivered: verify Git location/branch and diff, preserve the backend checkpoint, review and integrate only the intended changes, resolve conflicts, then rerun Laravel on SQLite/MySQL, TypeScript/build, financial/security regressions and full desktop/tablet/mobile browser acceptance. Regenerate source hashes, ZIP and checksums afterward.

## Genuine external gates

1. Authentic `MANAGEMENT ACCT 2023.xlsx` is missing. FY2023 numerical acceptance remains **BLOCKED**; no alleged workbook figures or sheet counts were certified.
2. Actual Hostinger plan, staging deployment, HTTPS, SMTP, scheduler/queue limits, quotas and hosted restore/live verification remain **NOT VERIFIED**. No production authorization was requested or inferred.
3. Full approved UI/PWA acceptance remains **NOT VERIFIED** until Antigravity's committed batch is integrated. Baseline smoke screenshots do not certify the full product.

The financial system remains rules first, AI second. See `BLOCKERS.md` for the unfinished foundations and operational boundaries.
