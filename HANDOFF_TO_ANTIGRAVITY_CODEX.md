# TSL Business — Master Handoff to Antigravity / Codex

You are continuing an existing TSL Business production rebuild. Do not restart discovery and do not redesign the approved UI.

## Authority order

1. Newest explicit NTK instruction.
2. Verified current runtime/project state.
3. This source tree and BUILD_STATUS.md.
4. Included UI/UX reference package.
5. Product vision / audit references.
6. Older history.

## Immediate mission

Do **not** add new product scope first. Turn this source package into a verified running Laravel 13 application.

Run:

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
# configure MySQL
php artisan migrate --seed
php artisan test
npm run typecheck
npm run build
php artisan serve
```

Then exercise and repair, in this order:

1. Registration -> company bootstrap -> login.
2. Company context + role/permission enforcement.
3. Quick income/expense -> balanced journal.
4. Invoice with VAT -> AR/revenue/output VAT journal.
5. Bill with VAT -> expense/input VAT/AP journal.
6. Customer receipt -> cash/AR; supplier payment -> AP/cash.
7. Partial payment allocation and document balance.
8. Period lock prevents posting.
9. Journal reversal path.
10. Trial balance / P&L / Balance Sheet / Cash Flow reconcile.
11. Upload `tests/Fixtures/MANAGEMENT ACCT 2023.xlsx`; preserve detected mixed periods and broken refs; validate staged migration.
12. Management PDF/XLSX/CSV output.
13. Settings, themes and responsive shell.
14. External NTK AI Engine disabled: accounting still fully works.
15. Enable AI Chat against real NTK API and verify timeout/fallback isolation.

## Non-negotiable accounting rules

- Integer minor units for money.
- One statutory ledger.
- Debit = credit always.
- Posted records are corrected, not destructively rewritten.
- VAT is separate from revenue/expense.
- Ledger is functional currency; source keeps transaction currency/exchange rate.
- Historical imports are staged and cannot invent transactions.
- Locked periods prevent normal posting.

## UI

Use the included `TSL_Business_FINAL_UI_UX_HANDOFF.zip` when present. It defines the intended 185-interface visual system. Do not mechanically build 185 unique components; build a reusable design system that realizes those workflows.

## Completion evidence

Before claiming completion, provide:
- migrations/tests/build output
- browser screenshots/acceptance evidence
- accounting invariant results
- FY2023 migration fixture evidence
- security/permission checks
- source commit/hash
- canonical ZIP + SHA256
