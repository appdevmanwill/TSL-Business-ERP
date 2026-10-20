# Changes in the backend verification batch

- Preserved supplied source at `8fba6ed`; retained independent accounting/security branches and integrated reviewed local commits. No history reset or production work.
- Removed optional incompatible Tinker dependency, generated genuine Composer/NPM lockfiles, installed dependencies, added missing hashing/logging configuration and Vite client typings, and booted a disposable localhost MySQL runtime.
- Replaced permissive monetary parsing and float calculations with bounded exact decimal arithmetic. Corrected VAT/FX rounding, same-currency settlement rules, cumulative carrying values, account-specific credit provenance and zero-functional-value credit completion.
- Restricted direct journal reversal to manual journals; blocked model-level mutation/appending/deletion of posted journals. Required an explicit, open, nonoverlapping period/fiscal year.
- Corrected balance-sheet contra signs and prior earnings. Cashflow now reconciles opening/closing cash and exposes unclassified movements instead of guessing from descriptions.
- Added close checklist updates with reviewer evidence and audit events, explicit fiscal-year creation, all-period fiscal close and a reproducible JSON close report. This is not a signed accounting certificate or an automatic retained-earnings transfer.
- Added deterministic paginated KPI provenance at `/reports/explain` and fiscal-year props for the UI.
- Added durable request receipts keyed by tenant/user/operation/UUID. Corrected rendered-error receipt handling and an actual concurrent MySQL lock-upgrade deadlock using atomic upserts; sequence allocation uses the same exclusive-lock pattern.
- Hardened company membership suspension, platform-only registration policy, role assignment, settings allowlists/secret serialization, session metadata and password-session revocation.
- Enforced AI hard-off/server ceiling, disabled agent execution, defaulted paid fallback off, bounded provider timeouts, minimized context and whitelisted untrusted responses. Provider tests are simulated, not live certification.
- Added tenant/permission-scoped private upload/download endpoints. Disabled unused generic local-disk serving and retained financial evidence against ordinary deletion.
- Hardened migration archive/dimension limits, strict financial cells, explicit mapping review, ambiguous/multiple trial-balance sheets, source provenance and duplicate/tampered source rejection.
- Corrected bank dates, malformed rows, one-sided CSV columns, identical transaction occurrences, atomic imports and repeat-file detection. Foreign-currency reconciliation is explicitly refused pending a native-currency subledger.
- Made depreciation atomic and account-validated, date-aware and cumulative over elapsed months; rounded tiny costs finish within useful life. Asset registration remains separate from acquisition posting.
- Added complete statement content to PDF/XLSX, exact decimal strings in exported statement cells and formula-safe user labels. Added a narrow responsive containment fix and favicon; this is not a replacement for Antigravity's approved UI batch.
- Added automated financial/security/integration regressions, a separate-process MySQL concurrency probe, browser acceptance helper, isolated test-schema guard and local restore drill. Fixed an early harness environment-inheritance error before relying on final MySQL results; only synthetic local data was affected.

Runtime secrets, database dumps, generated login files, dependency directories and unrelated frontend work are excluded from the portable handoff. All synthetic fixture values are test inputs, not real company/account evidence.
