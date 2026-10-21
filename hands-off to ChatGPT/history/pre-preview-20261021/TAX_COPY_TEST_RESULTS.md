# Tax wording verification — 21 October 2026

Tested application: `3799fc4847a26f4173c98856434c6a4a13dab151`. Production asset manifest SHA-256: `bccc0a01f0acd8f510466ad4c54f5c268d5c55f145ed1841ecc2613283505b89`. Build completed before framework/browser checks and remained unchanged throughout acceptance. Environment remains Windows, PHP 8.4.24, local isolated MySQL 8.4, Node 26.7.0, Chrome 155.0.8059.80; AI off.

Evidence paths below are under `evidence/tax-copy-2026-10-21/`.

| Executed command/check | Result | Exact evidence |
|---|---|---|
| `npm run typecheck` | Exit 0 | typecheck.log (captured console output and exit) |
| `npm run build` | Exit 0 | build.log; checks.json |
| `php artisan test --compact` | **99 tests / 947 assertions**, exit 0, SQLite `:memory:` | sqlite.log; checks.json |
| `php scripts/test_mysql.php` | **99 tests / 947 assertions**, exit 0, guarded `127.0.0.1:33316 / tsl_business_tests` | mysql.log; checks.json |
| `php scripts/pure_accounting_self_test.php` | Exit 0 PASS | pure-ledger.log |
| `node scripts/service_worker_test.mjs` | Exit 0 PASS, six policy checks | worker-policy.log |
| `node scripts/verify_ui_contracts.mjs` | Exit 0 PASS, 20 assertions | ui-contracts.log |
| `php -l "hands-off to ChatGPT/evidence/tax-copy-2026-10-21/tax_browser_fixture.php"` | Syntax PASS | Guarded metadata helper also executed successfully in real browser acceptance |
| `node "hands-off to ChatGPT/evidence/tax-copy-2026-10-21/browser_check.mjs"` | **11 checks PASS**, exit 0 | browser-results.json; browser-execution.json; browser.log |
| Independent backend/copy comparison | PASS | independent-review.md with exact Tax/Layout hashes |
| Human visual inspection | PASS within stated scope | visual-review.json |

`run_checks.py` records exact resolved executables, timestamps, exits and log hashes; it runs checks sequentially after build. Tests refuse real databases. The candidate's existing private MySQL data directory and PHP router were restarted locally without initialization, credential changes or fixture replacement. Existing system MySQL and real services were untouched.

## Browser scope and data

Real isolated Chrome used the existing private synthetic owner and a new disposable company with reserved synthetic country `XZ`. No personal browser profile or mocked Inertia response was used. The empty view came from real null/empty Laravel props. The populated view used explicitly synthetic saved metadata/return rows, not computed tax or filed returns. Amount `12345` minor units remained `123.45` in the existing formatter.

Checks exercised unauthenticated redirect, real login/company switch, implemented/configurable/unavailable disclosures, no invented default regime, empty/saved return text at **1440/768/390**, no page overflow, untrusted JSON displayed as inert text, keyboard focus, actual Tax/Reports Inertia navigation and logout protection. Seven final PNGs are hashed in browser-results.json. There were **zero page errors, console errors or failed requests**. Beginning/end source/build identities match. The helper refused nonlocal/AI-enabled databases and any fixture with journals; cleanup removed only its own disposable company and metadata. **Zero financial journals were created.** Existing financial/private source data was not used as a fixture.

## Preserved attempt and testing limits

`attempt-1/` retains the first browser script/result/log/screenshot. Its company-switch wait incorrectly required an `X-Inertia` header on the dashboard request; the actual boundary can perform a full reload. The final harness waits for the real dashboard response and completed load, then independently validates the real company props. The first attempt cleaned up its disposable company and found no page/console error. No application behavior was weakened to satisfy the test. The final helper also allows a new run only after confirming its prior disposable fixture was cleaned up.

The correction is displayed copy, an informational icon and navigation text only. Full framework suites add financial/security regression coverage; concurrency/restore/full financial/admin/privacy browser suites were not repeated because those implementations/configuration are unchanged. Prior full browser, concurrency and restore evidence is preserved with its original source identity and is not claimed as newly executed. No live AI, real FY2023 workbook, professional tax signoff, hosted SMTP/queue/cron/MariaDB/restore, physical-device or production acceptance is claimed.

Packaging occurs only after the above PASS results. `archive-verification.json` and the new ZIP sidecar record exact artifact identity; `verify_tax_copy.py` independently checks CRC, all source/evidence hashes, excluded private paths and prior ZIP preservation. Known-secret scans are bounded checks, not comprehensive penetration certification.
