# Final owner-preview acceptance — 21 October 2026

Tested source `33e6d467c67281a35cfcdc3c616375691a733417`; build manifest SHA-256 `65608bb060a2b2292013417834652ed02ccefdab749d69dde6f086a588024eb0`. PHP 8.4.24 (64-bit), isolated MySQL 8.4 at 127.0.0.1:33316, Laravel 13, Chrome 155.0.8059.80, AI_MODE off. Exact commands, timestamps, exits and log hashes are `evidence/preview-2026-10-21/checks.json`.

| Executed check | Final result |
|---|---|
| Composer strict validate / locked production platform / audit | PASS, exit 0; development Composer age warning retained; no dependency update |
| npm typecheck / production build | PASS, exit 0; unchanged genuine lockfiles |
| Full Laravel SQLite `:memory:` | **106 tests / 1083 assertions PASS** |
| Full guarded MySQL `tsl_business_tests` | **106 tests / 1083 assertions PASS** |
| Pure ledger invariants / SW policy / privacy-boundary / UI contracts | PASS; 6 worker checks, 7 boundary tests, 20 money/status/plain-text assertions |
| Real preview Chrome | **13 checks PASS**; actual login/company, brand navigation/fresh dashboard, profile/settings, logo upload/replacement, mode/theme, focus/Escape/outside, 1440/768/390 drawer/overflow, limited permissions and logout |
| Real financial Chrome | **16 flows PASS**, real synthetic Laravel/MySQL writes with AI off; VAT income/expense, actual validation/no write, documents/credits/partial/full/FX allocations, exact retries and reversal |
| Real privacy Chrome | **7 flows PASS**; public-only cache, private no-store, encrypted history, same-/cross-tab logout/offline/account/company isolation and no offline financial POST queue/replay |
| Secure preview access regression | **15 checks PASS**; owner/SYSTEM-only ACL, idempotency, invalid input/configuration/unknown process refusal; no credential export |

Build finished before final database/browser execution. Every final command is tied to the same source revision. All three browser suites use clean isolated Chrome, real local server and disposable synthetic records, not HTTP-200-only acceptance or mocked props. Final screenshot count: **28**. Suite JSONs retain beginning/end source/build identities, named outcomes and page/console/network findings. Visual inspection scope is recorded separately. No personal profile was used.

The preliminary pre-freeze batch was superseded after independent review identified stale logo replacement, same-file input reset and a default-driver fixture guard. Its completed logs are retained under `attempt-before-final-freeze/`. A cancellation helper initially looped on an empty child list; only that owned helper and the preliminary runner/children were stopped by verified process identity. Web/MySQL servers and their data were retained. The complete final batch above supersedes preliminary counts. The first delegated branding test's session-fixture failures are retained in backend-review; the final full suites include the corrected tests. No failure is hidden behind smoke-test counts.

Further superseded evidence is retained: `attempt-image-ready/` records a harness image-readiness failure corrected by waiting for actual image decoding. Its leftover failure screenshot was archived there during final provenance review; it is excluded from the final screenshot count and compact ZIP. `evidence-correction.json` records the unchanged source/tests and preserved earlier capsule. `attempt-drawer-overlay/` passed its automated checks, but visual inspection found the phone bottom bar overlapping the drawer. The final source hides that bar while the drawer is open, explicitly tests its hidden state, and has fresh final desktop/tablet/phone visual evidence in `visual-review.json`. Earlier passing counts do not override that visual finding.

Prior broad integration and Tax-copy evidence retains its original revisions in archived candidates and `evidence/post-integration/` / `evidence/tax-copy-2026-10-21/`; it is not relabelled as new execution. Separate-process concurrency and DB/private-file restore were not repeated: no posting, allocation, lock, import or storage-backup logic changed. New branding storage and tenant boundaries have fresh framework/browser coverage. Non-disruptive runtime Status/Start and final health are recorded in runtime-verification.json. Stop/cold restart and actual interactive password replacement were not executed while the owner preview remained available; refusal branches/ACL/idempotency were tested and operational code reviewed. No customer books, authentic FY2023 workbook, legal signoff, live AI, hosted SMTP/queue/cron/MariaDB/restore or production acceptance is claimed.

Package verification checks every source/build/evidence byte, CRC, unsafe/private paths, known generated secrets and preserved rollback ZIP hashes. This is bounded artifact/security evidence, not penetration/legal/production certification.
