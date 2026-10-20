# Blockers and remaining acceptance

## Required before whole-project completion

| Gate | Status | Required evidence/action |
|---|---|---|
| Antigravity committed UI batch | OUTSTANDING | Deliver committed work from the Git-verified `TSL_antigravity_ui` / `antigravity/ui` checkout. Preserve its in-progress changes. Lead must review/integrate and rerun the complete stack and browser suites. |
| Authentic FY2023 workbook | BLOCKED - MISSING INPUT | Place authenticated source in `files/` or the documented fixture location and preserve provenance/hash. Independently establish sheet structure, references and numerical acceptance. Synthetic trial balances cannot replace it. |
| Actual Hostinger readiness | NOT VERIFIED | Identify the actual application/plan and staging target, then verify PHP/extensions, `/public` root, least-privilege DB, HTTPS/session configuration, SMTP, cron/queue support, disk quotas and restore. Local MySQL is not hosted proof. |
| Production deployment/live acceptance | NOT AUTHORIZED / NOT DONE | Requires explicit owner authorization and a verified staging/rollback gate. |

## Frontend acceptance requirements still outstanding

All supported P0 forms need real contracts, field-level server errors, disabled/pending state, explicit financial confirmation, permissions and stable UUIDs retained until success. Verify partial/full allocations, manual journals/reversals, close/reopen/fiscal close, source credits/attachments, provenance drilldown, bank create/import/reconciliation and migration review/import/rejection. Finish approved navigation, responsive and keyboard behavior, themes and PWA states. Baseline page GETs and a few successful forms do not prove this batch complete.

The backend accepts legacy financial submissions without a UUID for compatibility; these clients do not receive retry-deduplication guarantees. The new UI must supply a stable UUID. Source document posting and migration imports have their own deterministic duplicate controls.

## Explicitly unfinished foundations

- Refunds, credit-on-account, allocation of earlier unapplied payments and automatic source-transaction reversal are unavailable. Source credits reduce only outstanding source balances; paid-document refunds are refused.
- Bank transaction matching/live feeds and native-currency foreign-bank reconciliation are unfinished. CSV/QIF dates require ISO `YYYY-MM-DD`; OFX dates are normalized. Identical CSV occurrences are retained within a statement, but missing bank transaction identifiers still require human reconciliation across ambiguous statements.
- Advanced approvals/tool registry, autonomous AI Agent, payroll/inventory workflows, external financial APIs/webhook delivery, scanned-document OCR, mature DOCX/report builder, role CRUD and full 185-workflow parity remain unfinished.
- Asset registration does not itself post an acquisition. Acquisition must be recorded through the appropriate verified ledger/document workflow. Depreciation uses the documented full-acquisition-month, elapsed-month catch-up convention; jurisdiction-specific tax acceptance is not certified.
- Close reports are reproducible local audit snapshots, not digitally signed professional certificates. No automatic closing transfer to retained earnings is claimed.
- Money currently supports the listed two-decimal currencies; no JPY/KWD-style precision or market-rate feed is claimed.
- Large-ledger/load testing, comprehensive accessibility/PWA/offline acceptance, real SMTP delivery, MariaDB/Hostinger concurrency and live AI provider-envelope compatibility remain NOT VERIFIED. AI-off use does not depend on those provider tests.

No additional production privileges, billing, infrastructure recreation or credential disclosure is needed to review this local handoff.
