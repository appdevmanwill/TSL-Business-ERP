# Remaining gates and supported limits

## External acceptance gates

| Gate | Status | Required evidence |
|---|---|---|
| Authentic `MANAGEMENT ACCT 2023.xlsx` | **BLOCKED: original input absent** | Original authenticated workbook, SHA-256 and provenance; independent mapping and numerical reconciliation. Synthetic migration fixtures prove controls only. |
| Live NTK AI provider | **NOT VERIFIED** | Approved real endpoint/configuration and actual provider-envelope, failure and cost behavior. Local AI-off accounting and fake-transport tests do not certify it. |
| Nigerian 2026 tax/legal acceptance | **NOT VERIFIED** | Qualified review of actual tax obligations, rates, effective dates and reporting rules. Configurable VAT and local tests are not professional signoff. |
| Hostinger/staging operations | **NOT VERIFIED** | Actual target access/authorization; PHP/extensions, MariaDB behavior, public root, HTTPS/session controls, SMTP delivery, queue/cron, quotas, private storage and hosted restore. Local MySQL proof does not establish hosting acceptance. |
| Production deployment/live acceptance | **NOT AUTHORIZED / NOT DONE** | Explicit owner authorization after staging and rollback gates. |

Antigravity delivery and Git integration are complete. They are no longer blockers. Final local test evidence is listed in TEST_RESULTS.md; release status remains candidate until the external gates are satisfied.

## Explicitly deferred product scope

- Refunds, paid-document credits, credit-on-account and later allocation of an unapplied payment have no supported workflow. Source credits are bounded by outstanding original balances/account/VAT provenance. Direct reversal is restricted to manual journals.
- Bank matching/live feeds and foreign-bank native-currency reconciliation remain deferred. CSV/QIF inputs require ISO dates. Identical occurrences are retained within a statement; ambiguous statements without bank IDs still require human review.
- Payroll, inventory, role CRUD, advanced approvals, autonomous AI Agent, external APIs/webhooks, scanned OCR, mature Report Studio/DOCX and full 185-design parity remain deferred. Existing foundation pages do not simulate these features.
- Asset registration is separate from acquisition posting. Browser acceptance explicitly discloses ledger-assisted acquisition setup. Depreciation uses the documented full-acquisition-month and elapsed-month catch-up convention; tax depreciation policy is not certified.
- Fiscal close produces a reproducible local JSON snapshot, not a digitally signed professional certificate or automatic retained-earnings transfer. A closed FY has no reopen endpoint.
- Money supports the listed two-decimal currencies and explicit bounded integer-minor-unit range. Over-range report aggregates must fail visibly rather than silently round. JPY/KWD precision and market-rate feeds are not claimed.
- High-volume production load, physical-device/Safari behavior and comprehensive accessibility certification remain NOT VERIFIED. The named Chrome keyboard, contrast and responsive checks cover the measured local scope.

Already displayed information cannot be remotely erased from a disconnected device. The PWA never stores private pages/payloads or queues financial writes; cooperating tabs and later navigation enforce authentication/company boundaries.
