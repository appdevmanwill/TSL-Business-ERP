# Repair validation — 2026-10-21

VERIFIED: Both confirmed financial defects are repaired in the isolated `codex/integration-financial` worktree based on canonical f1892b16d2b0461b8effa438bc051b53a1a75d40. The original review/probe artifacts in this directory describe the pre-repair source and remain preserved as defect evidence.

- `SupportedMinor` checks signed SQL aggregate strings before casts, checked gross sums, differences and category totals against +/-9007199254740991. It never converts through floating point or clamps values.
- Statements guard per-account and total trial-balance debit/credit amounts, category results and cash gross activity/opening/closing/net movements. Explanations, reconciliation balances/differences, and migration preview totals use the same policy.
- `FinancialRangeException` GET handling returns an actual HTTP 422 Inertia error page (or exact JSON message), private/no-store, no redirect loop and no partial financial props. Mutation failures preserve ordinary form error behavior. The error message includes no SQL, amounts or exception internals.
- Contra P&L rows now follow category signs, matching category totals and XLSX/PDF behavior; trial-balance signs remain based on the account normal balance.
- Asset register sums now use BigInt and exact integer strings, including cancellation after a combined cost exceeds the safe-number limit. The server verifies each individual JSON operand. The exact formatter displays .93 historical cost, .91 accumulated depreciation and net ₦0.02 in the boundary probe.

PASS: actual isolated application PHPUnit SQLite regressions, 51 tests / 414 assertions, 29.180 seconds, PHP 8.4.24 / PHPUnit 12.5.40. Command: php ../TSL_Business_Laravel/vendor/phpunit/phpunit/phpunit --bootstrap .financial-test-bootstrap.php tests/Unit/SupportedMinorTest.php tests/Feature/FinancialAggregateContractTest.php tests/Feature/AccountingRegressionTest.php tests/Feature/FinancialFrontendContractTest.php tests/Feature/AccountingEdgesTest.php --log-junit "hands-off to ChatGPT/evidence/final-financial-review/repair-regressions.xml" --colors=never.

The local test bootstrap prepends the worktree class map, sets both $_ENV and $_SERVER APP_BASE_PATH to the isolated worktree, and supplies a synthetic testing-only key because no canonical .env is copied. This ensures local bootstrap/app.php and local classes are actually exercised; SQLite :memory: remains forced and the repository test safety guard applies. An earlier run exposed the stale local bootstrap environment setup, which was corrected before the passing run. No runtime credentials were copied.

PASS: `node scripts/verify_financial_aggregates.mjs` exercises the actual exported asset helper and money formatter, including unsafe input refusal, empty totals and the MAX+2 minus MAX cancellation.

PASS: `node ../TSL_Business_Laravel/node_modules/typescript/bin/tsc --noEmit`.

PASS: Pint on all owned changed PHP files and `git diff --check`.

NOT TESTED in this isolated repair: browser interface and MySQL. The lead developer owns full final candidate SQLite/MySQL and browser verification after merging the repair. No production changes, source-history reset, shared database mutation, or canonical source edits were performed.
