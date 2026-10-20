# Verification evidence

Environment: local Windows, PHP 8.4.24 / Laravel 13.38.0 / MySQL 8.4.9 / Node 26.7.0. Only synthetic data was used. Final machine-readable results and original logs are in `evidence/`.

| Check | Result | Evidence |
|---|---|---|
| Composer lock install / platform requirements | PASS | `composer-lock-install.log`, `platform-reqs.log` |
| `composer validate --strict` | PASS; installed development Composer emits an age warning | `composer-validate.log` |
| Composer audit | No advisories or abandoned packages returned at this check | `composer-audit.json` |
| `npm ci`, typecheck, production build | PASS | `npm-ci.log`, `typecheck-final.log`, `build-final.log` |
| NPM audit | Zero reported vulnerabilities at this check | `npm-audit.json` |
| Migrations + seeding on isolated MySQL | PASS | `mysql-migrate.log`, `migrate-idempotency.log` |
| Full Laravel unit/feature/integration suite, SQLite | 59 tests / 285 assertions PASS | `tests-final-sqlite.log` |
| Full Laravel suite, separate MySQL test schema | 59 tests / 285 assertions PASS | `tests-final-mysql.log` |
| Failed-validation/domain retry with same UUID | PASS; errors consume no receipt and corrected request posts once | `idempotency-regressions.log`, full suites |
| Separate-process MySQL concurrency | PASS for same-key replay, document posting, duplicate source import and distinct-request sequences | `concurrency-probe.json`, `concurrency-probe-verified.log` |
| PHP syntax / touched code style | PASS as recorded | `php-lint.json`, `pint-check.log`, `pint-*.log` |
| Vendor-free ledger invariant check | PASS | `pure-accounting.log` |
| Route inventory | Application routes booted; latest exact middleware map saved | `routes.json` |
| Real Chrome + running Laravel/MySQL | Login, VAT income, invoice draft/post, page smoke and all report downloads PASS; zero final page/console errors or failed responses | `browser/browser-results.json`, `browser-run-final.log`, PNGs |
| Responsive dashboard containment | PASS at 390 and 768 widths after focused repair; no claim of complete UI acceptance | `browser/dashboard-390.png`, `browser/dashboard-768.png` |
| PDF/XLSX/CSV exports | Four-page PDF rendered/visually inspected; all statement sections and five workbook sheets verified; no executable workbook formulas | `reports/report-checks.json`, report artifacts and `page-*.png` |
| DB + private-file restore | PASS for all table row counts, per-account ledger totals and private file hashes; exact latest counts in JSON | `restore-drill.json`, `restore-drill.log` |
| Authentic FY2023 acceptance | BLOCKED; fixture check exits 2 for missing input | `workbook-fixture.log` |
| Full integrated Antigravity UI/PWA, Hostinger, production | NOT VERIFIED / production not authorized | `STATUS.md`, `BLOCKERS.md` |

## Important failures found and repaired

- Initial Composer conflict came from optional Tinker constraints; Laravel 13 was retained. Initial TypeScript failure came from missing Vite client types.
- Initial framework run exposed missing build output and pre-integration journal construction; the integrated draft-lines-posted construction now passes immutability tests.
- The early MySQL harness inherited local settings. It affected disposable synthetic data, not production; explicit child environment settings and a fail-closed pre-migration test-schema guard now prevent candidate/prod tests. Synthetic browser fixtures were regenerated privately.
- Browser script selector and initial screenshot-path errors were harness defects. Corrected runs and correct-path images supersede the early files.
- Concurrent MySQL requests reproduced an actual insert-ignore/shared-lock upgrade deadlock. Atomic upserts replaced that pattern in request receipts and sequence allocation; final separate-process results demonstrate one replayed event and unique distinct events.
- Rendered validation/domain redirects initially consumed request UUIDs. The transaction now rolls back failed receipts and preserves the original response; correction/retry tests pass.

Earlier failed logs are retained as diagnostic history; only explicitly final/verified results are acceptance evidence. HTTP timeout tests use fake transport failures, not a real provider. Browser evidence precedes Antigravity integration and must be repeated after delivery.
