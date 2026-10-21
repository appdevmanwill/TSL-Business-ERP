# Independent final financial review — 2026-10-21

Scope: read-only canonical source inspection and pure PHP/Node probes. No Laravel bootstrap, database calls, browser launch, migration, runtime mutation, or canonical writes. Source hashes are in `source-manifest.json`. This review supplements the earlier real financial browser acceptance (15 PASS at commit 73ea928a9532f2faf04b626446b584476a21bd98); it is not a fresh end-to-end run of the latest commit.

## DEFECT FOUND — Aggregate JSON rounding can silently change a supported small combined total

`FinancialStatementService.php:24-29,63-66` accumulates and emits integer monetary aggregates without applying Money::MAX_MINOR at the read boundary. `Reports/Index.tsx:312,542` adds liabilities and equity as JavaScript numbers. Repeated valid postings can take one gross account/category aggregate above MAX_MINOR while a combined total remains small.

Pure probe reproducer, each journal balanced and individually <= 9007199254740991 minor:

1. Cash Dr MAX / Liability Cr MAX.
2. Cash Dr 2 / Liability Cr 2.
3. Equity Dr MAX / Cash Cr MAX.

PHP produces assets=2, liabilities=9007199254740993, equity=-9007199254740991 and balanced=true. JSON parsing changes liabilities to 9007199254740992. The browser expression then produces safe integer 1 and the actual canonical Money formatter displays ₦0.01, where the exact total is ₦0.02. The standalone unsafe liability correctly renders an em dash; this does not protect arithmetic cancellation performed before formatting.

The individual posting limit is enforced by JournalService.php:46-48. `Money::toDecimal` already explicitly refuses this oversized liability for exports. The confirmed inconsistency is the unguarded JSON read path and its derived UI total, not a failure of the individual posting limit or the exact formatter itself.

Bounded repair: explicitly refuse financial report/evidence monetary values outside +/-Money::MAX_MINOR before JSON transport; check gross debit/credit aggregates as well as net and category totals, and explanation totals. Prefer this declared-range refusal to a broad contract conversion. Add a regression with individually valid repeated postings and cancellation proving an explicit accounting validation response rather than a rounded success payload. Ensure additions use checked integer arithmetic to avoid eventual PHP integer overflow. Do not silently clamp values.

Evidence: `arithmetic-probe.php`, `php-probe.json`, `transport-probe.cjs`, `node-probe.json` load the real Money/LedgerInvariant/FinancialStatementService method and canonical UI formatter without bootstrapping Laravel. This is a deterministic arithmetic/contract reproduction; the three journals were not posted to the shared candidate DB.

## DEFECT FOUND — Contra P&L row signs disagree with totals at ordinary values

`FinancialStatementService.php:35-42` calculates revenue as credit-debit and expense as debit-credit but passes through trial-balance `balance_minor`, which follows the account normal balance (`:29`). The account creation endpoint permits normal_balance=debit for income and normal_balance=credit for expense (`AccountingController.php:36-45`). The UI renders these row balances (`Reports/Index.tsx:362,396`).

Actual incomeStatement fixture probe: income/debit Dr1000 -> total revenue=-1000 but row balance=+1000; expense/credit Cr500 -> total expense=-500 but row balance=+500. The real formatter therefore shows ₦10.00/₦5.00 in the rows while the signed totals are -₦10.00/-₦5.00. PDF and XLSX already calculate category signs directly, so the inconsistency is limited to returned P&L row balance_minor/UI rendering.

Bounded repair: normalize income-statement row balance_minor to credit-debit for revenue and debit-credit for expenses before returning the rows. Preserve trial-balance normal-balance semantics. Add a regression with one contra revenue and contra expense, verify row totals and PDF/XLSX agree. No account restriction or chart rewrite is required.

## Reviewed fixes — no additional confirmed defect

- PaymentService.php:59 normalizes supplied HTML string contact IDs to integers; absent/null remains null. Controller validation and Laravel empty-string conversion precede this service. The existing `FinancialFrontendContractTest` covers real HTTP string IDs, two-document partial/final receipts, and separate FX document/payment amounts. The earlier actual browser acceptance covered these workflows. No new runtime test was run in this review.
- IdempotentPosting.php validates UUID, hashes normalized complete payload under company/user/operation, holds the unique receipt lock inside the posting transaction, replays completed redirects, refuses changed payloads, and rolls back unsuccessful receipt creation. Existing retry tests plus earlier browser same-UUID replay remain the proof. Missing UUID compatibility is an intentional existing legacy path, not classified as a new defect.
- The 13 calendar models serialize calendar fields as date:Y-m-d and retain posted_at/locked_at/etc as timestamps. `CalendarDateContractTest` explicitly exercises UTC, Lagos, and Los Angeles plus nullable dates and real timestamps. No calendar regression found by inspection.
- Source credits use original source contact/currency/rate, original account and VAT provenance, cumulative native/base reversal apportionment, carrying-value reductions, explicit 6900 rounding differences, and a recorded zero-functional-value final split where necessary. Existing tiny-credit and source-credit regressions cover the previously fixed cases. No new reproducible source-credit defect was identified.
- 6900 FX Gain/Loss is an expense/debit account: gain credits correctly reduce signed expenses; loss debits increase them. Existing direct statement signs are correct. The contra-row defect above concerns custom opposite-normal-balance accounts, not the supplied FX account.

No production deployment or release assertion is made by this review.
