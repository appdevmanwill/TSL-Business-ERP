# TSL Business staging readiness — 21 October 2026

**Bounded local readiness pass: completed. External acceptance: BLOCKED OWNER INPUT. Production: NO-GO.** No deployment is authorized or performed. The existing local release candidate remains preserved; this report supplements it and does not certify production or replace its ZIP.

The owner-provided instruction ZIP passed SHA-256, complete CRC, path/entry and size checks. Both documents are directly in the existing `files/` directory: the matching instruction TXT was reused and the independent review was extracted. Both were read in full. No nested `files/files/`, application extraction or source overwrite was performed. See `evidence/external-gates-2026-10-21/instruction-archive-verification.json`.

## Gate verdict

| Gate | Final verdict | Remaining acceptance |
|---|---|---|
| A — authentic FY2023 | **BLOCKED OWNER INPUT** | Original `MANAGEMENT ACCT 2023.xlsx`, provenance and reviewer-approved expected values are absent from approved inputs. No authentic import or reconciliation was possible. |
| B — Nigerian tax | **BLOCKED OWNER INPUT** | Qualified period/business-specific tax decisions and written signoff absent. Engineering acceptance matrix prepared; configurable VAT is not tax certification. |
| C — live AI | **BLOCKED OWNER INPUT / optional DEFERRED** | Effective endpoint, credential and explicit scoped test/data/request/budget approval absent. AI remains off; accounting does not depend on it. |
| D — Hostinger staging | **BLOCKED OWNER INPUT** | Named target, actual plan, least-privilege access and target-specific deployment/test authorization absent. Hosted operations remain NOT VERIFIED. |

`EXTERNAL_GATES.md` maps each verdict to evidence and a bounded acceptance sequence. `BLOCKERS_EXTERNAL.md` separates unavailable inputs from a confirmed presentation gap: the Tax page overstates WHT/company-tax/return compilation capability and calls a tax-code fallback a seeded regime. No new incorrect ledger arithmetic was reproduced. These capabilities must not be offered based on this page; correction or an explicit launch restriction remains a prelaunch condition. No redesign or source changes were made in this external-gate pass.

## Preserved candidate and verification

- Tested application/source: `a542a233d5186ffa507724044686e674cb559045`.
- Current Git HEAD: `582419f17277ed47d4bada34d42ac6f8de2715a9`, `codex/master-integration`; application bytes equal the tested source. Original history and completed UI merge ancestry verified.
- Retained ZIP: `TSL_Business_RELEASE_CANDIDATE_2026-10-21.zip`, **87,869,831 bytes**.
- SHA-256: `811a5f5a80e7f336865b23083b5319ecc729343e9bf5166e0204999d103d3b96`; sidecar and all CRCs match.
- Fresh integrity verification: **277/277** source/build entries in ZIP and checkout, **202/202** frozen source files, **28/28** prior command logs and **56/56** screenshots match.
- New execution: Composer strict validation and both installed/locked production platform checks PASS; pure ledger invariants PASS; targeted AI hard-off/timeout/untrusted-output tests **3 tests / 13 assertions PASS**, isolated SQLite and fake HTTP only.

The previous **99 tests / 947 assertions on each SQLite and MySQL**, **63 named Chrome flows**, concurrency and restore results are retained, with their evidence hashes freshly verified. They were not rerun or relabelled as new executions. No application/config/lock/build change required another full suite or replacement archive. `TEST_RESULTS_EXTERNAL.md` records the distinction.

**Staging runtime correction:** the existing lock requires **64-bit PHP at least 8.4.1 within all pinned constraints**, despite older generic guidance saying 8.3+. Locally verified PHP 8.4.24 passes. Use the dated staging checklist's exact-lock requirements; do not change dependencies to fit an unverified hosting plan.

No production/remote service, DNS, billing, personal browser, real financial data or live provider was changed or contacted. No paid API request or external message was sent. Reports, safe evidence and hashes are under this handoff directory; runtime secrets and financial workbook bytes are excluded. Next action is one authorized staging acceptance batch once the listed owner inputs and boundaries exist.
