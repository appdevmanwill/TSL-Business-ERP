# Final framework and browser verification

Tested application/source: `a542a233d5186ffa507724044686e674cb559045`, frozen build after fresh lockfile installation. Environment: Windows, PHP 8.4.24, Laravel 13.38.0, MySQL 8.4.9, Node 26.7.0, TypeScript 5.9.3, Vite 7.3.7. `environment.json` records the non-secret runtime. No production data/services were used.

## Final automated checks

| Command / check | Result | Post-integration evidence |
|---|---|---|
| `composer install --no-interaction --prefer-dist` | PASS, genuine lock; no updates needed | composer-install-release.log |
| `composer validate --strict` / `composer check-platform-reqs` | PASS; development Composer age warning retained | composer-validate-release.log / platform-release.log |
| `composer audit --format=json` / `npm audit --json` | PASS; no reported advisories/vulnerabilities at execution time | composer-audit-release.json / npm-audit-release.json |
| `npm ci` | PASS, 113 installed packages, zero reported vulnerabilities; esbuild optional install-script warning retained | npm-ci-release.log |
| `npm run typecheck` / `npm run build` | PASS after fresh installation | typecheck-release.log / build-release.log |
| `php scripts/verify_mysql_schema.php` | PASS, fresh guarded test schema, permission-only seed and zero seeded users | mysql-migrate-seed-release.log |
| `php artisan test --compact` | **99 tests / 947 assertions PASS**, SQLite in memory | tests-release-sqlite.log |
| `php scripts/test_mysql.php` | **99 tests / 947 assertions PASS**, explicit separate MySQL test schema | tests-release-mysql.log |
| `php scripts/pure_accounting_self_test.php` | PASS | pure-accounting-release.log |
| Worker executable policy | 6 checks PASS | service-worker-policy.json / service-worker-release.log |
| Cross-tab identity/history and offline recovery unit tests | 7 tests PASS | privacy-boundary-release.log |
| Exact formatting/status/plain-text pagination | 20 assertions PASS | ui-contracts-release.log |
| Company-calendar defaults / year rollover | PASS, seven client boundary/fallback cases, six callers and 87 focused server assertions | calendar-defaults-release.log / company-calendar-regression.log |
| Asset aggregate precision/cancellation | PASS, BigInt/string totals and unsafe JSON refusal | aggregate-ui-release.log |
| Separate-process MySQL concurrency | PASS; one same-key post/two replays, one document post, one duplicate-source import; unique distinct sequences | concurrency-probe-release.json / .log |
| DB/private-file restore drill | PASS, 59 tables, matching ledger totals, 138 private files | restore-drill-release.json / .log |
| PHP syntax | 143 files PASS | php-lint-release.json |
| Pint reviewed integration files/helpers | PASS | pint-release.log / pint-summary-release.log |

Framework coverage includes tenant/permission boundaries; contact-ID normalization on actual HTTP payment requests; partial/full multi-document and FX allocations; request UUID correction/retry/replay; immutable posted state; source-credit account/VAT provenance and carrying-value rounding; reversal and close controls; import duplicate/tamper rules; exact calendar-date serialization in three timezones; AI off/unavailable fakes; private files/export formulas; contra P&L signs and supported aggregate range refusal on HTML/JSON/Inertia/export routes.

The checked amount range is ±9007199254740991 minor units. Oversized gross/intermediate scopes intentionally refuse the financial view with private HTTP 422. BigInt register display does not enlarge the server posting limit. See docs/FINANCIAL_RANGE_POLICY.md and the independent financial review evidence.

## Real browser acceptance

All four suites passed on `a542a233d5186ffa507724044686e674cb559045` and the same frozen build. Each used clean isolated Chrome and real local Laravel/MySQL; no personal profile was used.

| Suite | Final result | Named scope and evidence |
|---|---|---|
| Financial | 16 / 16 PASS, zero page/console/HTTP failures; source hashes unchanged | VAT income/expense, real server error/no ledger change, invoice/bill draft/post, source credit, partial/full multi-document and FX allocation, exact UUID replay, original-preserving reversal, and company-date midnight boundary. `financial-browser/results.json` / PNGs. |
| General/responsive | 16 / 16 PASS, zero page/console errors | Registration/bootstrap, company access, bank import/reimport/date reconciliation, synthetic mapping/import/duplicate/tamper refusal, two CSRF uploads/private download, report filters/provenance/downloads, projects/assets, AI off, measured contrast and 1440/768/390 navigation/table containment. `browser/browser-results.json` / PNGs. |
| Admin/close | 24 / 24 PASS, zero runtime/network failures | Profile/theme restoration, modal keyboard/focus, limited role create/suspend/reactivate, hidden writes plus server-denied actions, settings restoration, nine keyboard evidence reviews, lock/reopen invalidation and UI FY close/JSON. `admin-browser/results.json` / PNGs. Second-year prerequisite setup is explicitly server-assisted; no genuine FY2023 acceptance. |
| PWA/privacy | 7 / 7 PASS, zero JavaScript exceptions; start/end identities unchanged | Legacy-cache deletion/public-only inventory, no-store private page/JSON/exports/attachment, encrypted history, same-/cross-tab logout offline history, company/account switching and attachment denial, offline POST not queued/replayed. `privacy/privacy-results.json` / cache inventory / PNGs. |

Independent parsers checked the actual browser downloads: four PDF statement pages, five XLSX sheets, zero formulas, exact text monetary cells including the executive summary, 11 identical CSV/XLSX trial rows, and reconciled P&L/balance/cash arithmetic. All four rendered PDF pages were visually inspected. `reports/report-checks.json`, `visual-review.json` and `page-*.png` record the proof. These exports were captured during the report flow; subsequent synthetic asset operations add ledger events, so the later final restore snapshot has a different event set.

The final machine-readable release index records exact commands, log hashes, exit codes, environment and final screenshot hashes. Direct authenticated HTTP/ledger assertions and server-assisted prerequisites are disclosed in the suite JSON rather than described as UI-only actions.

## Preserved failures and scope

- The initial full aggregate test omitted Inertia's actual compiled asset version and correctly got 409. The test now reuses the rendered version; production version handling was not weakened. The failed logs remain under `tests-release-*-version-attempt.log`.
- I initially overlapped a SQLite run with Vite's replacement of build output, briefly removing its manifest. The build-overlap failure is retained; final SQLite ran after build completion. This was verification sequencing, not an accounting failure.
- A broad Pint scope included the unchanged historical pure invariant script's compact formatting. Its failure remains in `pint-legacy-script-scope.log`; reviewed integration files/helpers pass. The pure script's syntax and behavior pass.
- Privacy attempt 3 assumed a dashboard login destination even when Laravel correctly restored an intended protected route; completed Inertia actions and intended-route handling were added. Attempt 4 passed every privacy isolation flow but found uncaught offline history reload network errors. A narrow offline-only Inertia exception handler now clears history and opens the public offline page; online/programming/response errors are not suppressed and seven VM tests cover the boundary.
- Financial browser attempt e5e0523 assumed 1901 had no open period, but prior admin acceptance had legitimately created/reopened that year. The server correctly posted a balanced synthetic transaction. The rerun inspects the actual period catalogue and selects an uncovered date; no posted history was deleted or overwritten.
- The XLSX executive summary used the generic binder, which converted decimal strings to numeric cells. An isolated actual round-trip test failed on that cell type; explicit text cells now preserve the maximum supported amount across all five sheets. The expanded aggregate suite passed 10 tests / 210 assertions before canonical full-suite verification. Both before/after logs are retained under reports/summary-regression/.
- Earlier browser harness failures are preserved in named attempt directories. Actual defects found in those runs (contact type mismatch and overlapping mobile header) were repaired and retested. Wrapped-label/status selectors, version reads, network-idle waits and a public-library selector mistaken for private page data were harness defects.
- Provider timeout/envelope tests use fake transport. Live provider, authentic FY2023 workbook, tax signoff, SMTP, hosted queue/cron/MariaDB/restore, physical devices and production are not certified by local results. See BLOCKERS.md.

Exact reproduction commands are in `evidence/post-integration/COMMANDS.md`. The final machine-readable index records log hashes and exit codes. Original failed evidence remains diagnostic history, not final PASS evidence.


Final evidence verification PASS: `release-evidence-verification.json` checks all accepted source/build bytes, both complete framework logs, the four suite identities/outcomes, concurrency, restore, report parsers and external workbook gate. `release-checks.json` records 28 commands and hashes all 56 final screenshots. Package CRC/manifest/private-path/known-secret checks are recorded by the archive verifiers; SHA-256 is supplied beside the canonical ZIP.
