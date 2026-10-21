# Preservation and local runtime

## Source recovery

- Canonical checkout: `C:/Users/NTK/Projects/TSL-Nsikan/TSL_Business_Laravel`, `codex/master-integration`.
- Original supplied source checkpoint: `8fba6ed`. The original 14-file security patch `456fca2` is preserved and integrated as `fe2e6ab`.
- Backend checkpoint: `b3382dc1725`; recovery reference: `codex/premerge-backend-20261020`. Private premerge status/diff snapshots are retained under ignored `storage/framework/testing/premerge-20261020`.
- Delivered UI worktree: `C:/Users/NTK/Projects/TSL-Nsikan/TSL_antigravity_ui`, `antigravity/ui`, `a019a9444fc01ee497249fa67f6191df3205294a`. The canonical `ui_worktree` junction points there. It was not reset or overwritten.
- UI merge: `3bff9381c60a6bea7eb5c1be721e7986e11156c6`. Source revision and follow-up history are recorded in SOURCE_REVISION.txt and CHANGES.md.

Use a separate detached worktree for comparison/recovery. Do not reset the canonical source or restore historical ZIPs over current files. Older evidence and the original UI bundle/patch remain local; the new canonical ZIP supersedes the premerge review package.

## Runtime and data boundary

- Laravel: `http://127.0.0.1:8017`, direct local PHP development server using Laravel's installed router and `public` working directory.
- Private isolated MySQL 8.4: `127.0.0.1:33316`, schemas `tsl_business_candidate` and `tsl_business_tests`. The existing system MySQL service was not reconfigured.
- `.env` has local-only generated credentials, `APP_DEBUG=false`, `AI_MODE=off`, database sessions/queue and log mail. Private synthetic fixture/admin secrets remain in ignored `storage/framework/testing/`.
- Guarded test setup refuses destructive database operations outside SQLite `:memory:` or explicitly named localhost MySQL test schema. Browser helpers submit only synthetic candidate data.
- Restore drill makes a fresh disposable schema, compares all row counts, ledger aggregates and restored private-file hashes. Dumps/private ZIPs remain ignored locally; no customer data or credentials are exported.
- Dependency directories are excluded. Reinstall from genuine lockfiles; the portable archive includes the verified production asset build. The review ZIP is a source candidate, not an unattended production installer.

## Reverification

Run the exact commands and environment guards in TEST_RESULTS.md. Run browser suites sequentially on one frozen source/build with the isolated candidate server. Do not run migration-fresh against the candidate or a real database. An initial `artisan serve` process stalled its redirected output pipe; the direct installed Laravel router was verified and used for final browser execution. That was a local runner repair, not an application rewrite.

Production rollback requires independently verified hosted DB/private-storage backups and an approved data reconciliation plan. No production deployment or restore is authorized by these local checkpoints.
