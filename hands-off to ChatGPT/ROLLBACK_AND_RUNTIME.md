# Preservation, runtime and next integration

## Checkpoints

- Supplied source checkpoint: `8fba6ed`.
- Preserved security implementation: original `456fca2` (14 files), integrated as `fe2e6ab`, with subsequent bounded follow-ups.
- Accounting implementation: original `9a866bf`, integrated as `12e1255`.
- Consolidated backend baseline: `22e334a`; final source revision is recorded in `SOURCE_REVISION.txt`.
- Canonical checkout: `C:/Users/NTK/Projects/TSL-Nsikan/TSL_Business_Laravel`, branch `codex/master-integration`.
- Frontend checkout verified with Git: `C:/Users/NTK/Projects/TSL-Nsikan/TSL_antigravity_ui`, branch `antigravity/ui`. Canonical `ui_worktree` is a junction to it. Do not create a replacement or reset its in-progress work.

No original source or frontend changes were discarded. Review history/diffs before choosing a checkpoint. A safe source comparison can use a separate detached worktree; do not reset the active canonical checkout or restore old source over current work.

## Local runtime

- Laravel: `http://127.0.0.1:8017`.
- Private, isolated MySQL instance: `127.0.0.1:33316`; schemas `tsl_business_candidate` and `tsl_business_tests`.
- Existing system MySQL service on its original port was not reconfigured.
- Generated app/database/login secrets remain in ignored `.env` and `storage/framework/testing/`; never copy them into the review ZIP or chat. The UI agent can read the generated synthetic browser fixture privately at `storage/framework/testing/browser-fixture.json` if required.
- Private dumps/restored files and disposable restore schemas are retained locally. `evidence/restore-drill.json` identifies their measured proof without exporting credentials or SQL dumps.

The helper scripts refuse environments other than the named isolated runtime. `tests/TestCase.php` refuses destructive test setup outside in-memory SQLite or the explicit localhost MySQL test schema. These helpers are not production backup automation.

## Reverification commands

```text
composer install --no-interaction --prefer-dist
composer validate --strict
composer check-platform-reqs
npm ci
npm run typecheck
npm run build
php artisan test --compact
php scripts/test_mysql.php
php scripts/concurrency_probe.php
node scripts/browser_acceptance.mjs
php scripts/local_restore_drill.php
```

The browser helper uses a clean Chrome context and private synthetic fixture. It writes real form submissions into the synthetic candidate; repeated runs intentionally create additional test events. The concurrency probe creates a separate synthetic company. Neither is suitable for real books. The browser helper is baseline QA and may need selector adaptation after the delivered UI changes, with failures investigated rather than hidden.

## UI integration gate

Wait for committed Antigravity delivery and its evidence. Verify the actual worktree/branch/commit with Git again. Preserve the backend revision and review the complete UI diff, then integrate with local conflict resolution. Keep source/financial/security code authoritative and reconcile the contract, including stable UUIDs, fiscalYears props, error responses, safe AI text, source credits and attachments. Run the entire automated and real-browser regression suite afterward and regenerate manifests, ZIP and SHA-256. Do not mark the project complete while this gate remains outstanding.

Production rollback requires separately verified hosted DB/private-storage backups and an owner-approved data reconciliation plan. No production restore/deployment authority is implied by these local checkpoints.
