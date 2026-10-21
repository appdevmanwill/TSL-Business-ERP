# External-gate verification results — 21 October 2026

**New local checks PASS; authentic input gate BLOCKED; hosted/live/professional acceptance NOT VERIFIED.** No application, build, dependency lock or runtime setting was changed. Exact logs, commands, exits, hashes and retrieval limitations are under `evidence/external-gates-2026-10-21/`.

## Executed in this bounded pass

| Check / exact command | Exit/result | Evidence |
|---|---|---|
| Instruction ZIP SHA-256, complete CRC, entry/path/size safety and document equality | PASS; 2 expected files, no nested extraction | instruction-archive-verification.json |
| `python "hands-off to ChatGPT/evidence/external-gates-2026-10-21/verify_baseline.py"` | 0 PASS | baseline.log; baseline-verification.json; new-checks.json |
| `php scripts/pure_accounting_self_test.php` | 0 PASS — balance/imbalance/malformed-line checks | pure-accounting.log; new-checks.json |
| `python scripts/verify_management_fixture.py` | **2 — expected BLOCKED OWNER INPUT**, not PASS | authentic-workbook.log; approved-input-inventory.json |
| `composer validate --strict` | 0 PASS | staging-review/composer-validate.log |
| `composer check-platform-reqs --no-dev` | 0 PASS | staging-review/composer-platform.log |
| `composer check-platform-reqs --lock --no-dev` | 0 PASS | staging-review/composer-platform-lock.log |
| `php -m` | 0; required local extension inventory inspected | staging-review/php-modules.log |
| `php "hands-off to ChatGPT/evidence/external-gates-2026-10-21/ai-review/configuration-probe.php"` | 0 PASS; mode/presence booleans only, zero requests | ai-review/configuration-probe.json; execution.json |
| `php vendor/bin/phpunit --filter 'SecurityControlsTest::test_ai_' --colors=never` | **0 PASS — 3 tests / 13 assertions** | ai-review/targeted-ai-tests.log; execution.json |

The AI tests use SQLite `:memory:`, `preventStrayRequests` and fake HTTP responses. No real provider, hosted service or customer database was tested. The read-only runtime probe emits no endpoint/token values. Local Composer/PHP were not updated; the existing development Composer age warning is retained and is not a dependency failure.

## Fresh identity/integrity verification

Current tracked baseline is clean at `582419f17277ed47d4bada34d42ac6f8de2715a9`. Application diff from tested source `a542a233d5186ffa507724044686e674cb559045` is empty. The actual UI commit and reviewed UI merge remain ancestors in the existing Git repository.

Canonical preserved ZIP SHA-256: `811a5f5a80e7f336865b23083b5319ecc729343e9bf5166e0204999d103d3b96`. Complete CRC and unsafe/private-path checks PASS; **721 entries**, **277/277** manifest hashes match both archive and checkout. **202/202** frozen application files, **28/28** indexed command logs and **56/56** screenshot hashes match. The prior embedded acceptance/known-secret scan reports remain PASS. This revalidates artifact/evidence integrity, not a new penetration test or a replay of old commands.

The separate final verification checks each new report/evidence hash, reviewed source hashes, command exits, no-source-change boundary and retained archive checksum. See `handoff-verification.json` and `EXTERNAL_GATE_HASHES.sha256`.

## Retained prior execution — not rerun

| Prior accepted check | Original result | Why retained |
|---|---|---|
| SQLite and isolated MySQL framework suites | **99 tests / 947 assertions each PASS** | Tested application/locks/build unchanged; raw logs freshly hash-verified |
| TypeScript, fresh lock installs, production Vite build and dependency audits | PASS at prior execution | Exact source, lockfile and built asset bytes preserved; no dependency mutation |
| Real isolated Chrome financial/general/admin/privacy | **16 + 16 + 24 + 7 = 63 named flows PASS** | Same frozen source/build; all 56 accepted screenshot hashes preserved |
| Multi-process MySQL concurrency | PASS | Existing indexed probe retained; not a new hosted or load test |
| DB + private-file restore | PASS, 59 tables / 138 private files | Local evidence unchanged; hosted restore still NOT VERIFIED |
| PWA privacy, range/FX/credit/lock/reversal/import/security/report export checks | PASS within documented scope | No affected source/config changes; prior complete evidence remains authoritative |

See existing `TEST_RESULTS.md` and `evidence/post-integration/release-checks.json` for exact original commands, environment, failures and final outcomes. This pass deliberately did not rerun full Laravel/MySQL/TypeScript/browser suites or rebuild a frozen candidate merely to duplicate evidence.

No new screenshots were generated: no interface changed and no hosted browser target was provided. The real final screenshots remain under `evidence/post-integration/`. Missing authentic workbook, professional tax signoff, live AI consent/config and hosted target are explicit acceptance gaps, not synthetic PASS results. Source-only Tax-page scope wording is documented separately as a presentation gap, not a newly reproduced arithmetic failure.
