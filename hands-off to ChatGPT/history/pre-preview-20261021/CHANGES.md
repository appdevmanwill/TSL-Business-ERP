# Changes in the consolidated integration candidate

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
- Added complete statement content to PDF/XLSX, exact decimal strings in every exported monetary cell (including the executive summary) and formula-safe user labels. A maximum-value XLSX round-trip regression prevents generic binder float conversion. Added a narrow responsive containment fix and favicon; the approved Antigravity UI was subsequently integrated and verified as described below.
- Added automated financial/security/integration regressions, a separate-process MySQL concurrency probe, browser acceptance helper, isolated test-schema guard and local restore drill. Fixed an early harness environment-inheritance error before relying on final MySQL results; only synthetic local data was affected.

Runtime secrets, database dumps, generated login files, dependency directories and unrelated frontend work are excluded from the portable handoff. All synthetic fixture values are test inputs, not real company/account evidence.


## Reviewed Git integration

- Verified canonical and UI paths/branches, shared base `4bb5bf89cbbe59730e79067a901f399975a90257`, delivered head `a019a9444fc01ee497249fa67f6191df3205294a` and backend parent `b3382dc1725db2f2f410cc24f262e797a0990dd2`. Reviewed all 33 UI/PWA/template paths. Baseline/ancestry and merge evidence are in `evidence/post-integration/premerge-baseline.json`, `git-merge.log` and `merge-resolution.json`.
- Preserved the duplicated canonical UI files and premerge diff privately before merging. Created recovery reference `codex/premerge-backend-20261020`. Used the existing Git ancestry; never used the source ZIP as history or force-applied the UTF-16 patch.
- Merge `3bff9381c60a6bea7eb5c1be721e7986e11156c6` has the real backend/UI parents. CSS conflict: retained approved design and translated existing responsive containment to `tsl` classes. Blade conflict: retained approved viewport/PWA shell and the backend SVG favicon. No secrets, dependencies, private fixtures or build caches were merged.

## Post-merge contract and privacy repairs

- Removed root/authenticated HTML from service-worker caching. The replacement caches only the generic public offline page, SVG favicon and explicitly hashed same-origin JS/CSS. Sensitive pages, Inertia, JSON, reports, exports, attachments and writes stay network-only; no financial replay queue exists. Legacy TSL caches are removed; unrelated caches are preserved.
- Added private no-store headers, encrypted Inertia history, identity/company invalidation and cross-tab boundary notification containing only a nonce. Updated worker installation/cache-header behavior and provided a neutral offline 503 response. Actual browser Back while disconnected exposed uncaught Inertia reload errors; a narrow offline network handler now clears history and opens the public offline page, leaving online/programming errors untouched.
- Reconciled stable financial UUIDs, explicit posting/reversal/depreciation/import confirmations, real validation messages, permission-aware mobile/desktop controls, original source-credit line provenance, dual FX allocation inputs, fiscal-year status and historical bank-date balances.
- Corrected a real HTML payment contract regression: a string contact ID was compared strictly to a hydrated integer. Requests are normalized after validation; tenant-safe contact/document checks remain authoritative. Added real HTTP partial/final and FX payment tests.
- Calendar-only model fields serialize as `YYYY-MM-DD` across timezones; audit datetimes retain their timestamp semantics. Added three-timezone serialization regressions. Final review reproduced UTC form defaults selecting yesterday in Lagos; a shared company-calendar helper now drives six financial forms. Server report/provenance/banking defaults, overdue comparison, tax selection and initial fiscal-year setup use the company clock. Boundary tests cover UTC midnight, year rollover, DST and documented invalid-zone fallback.
- Made money helpers exact, pagination labels plain text, modal focus trapped/restored, themes persistent, semantic text contrast measurable and mobile form targets at least 44px. Repaired an actually overlapping mobile header. Removed unsupported security/tax certification claims.
- Independent review reproduced an over-range aggregate JSON precision defect and contra-income/expense row-sign inconsistency. Added checked server minor-unit aggregates and a private 422 error page, with no redirect loop or rounded figures. Corrected P&L row signs and exact BigInt asset summaries. Policy: `docs/FINANCIAL_RANGE_POLICY.md`.

## Verification and packaging

Actual Chrome workflows supplement framework and standalone accounting/security/concurrency tests; they are not GET-only smoke counts. Test harness defects (wrapped labels, duplicate status badges, Inertia build-version reads, runtime waits and a public-library selector misidentified as page data) were corrected after inspection. Failed attempts remain labelled and preserved. Final evidence names its actual commit/script/build identities.

The canonical sanitized source/build/evidence ZIP supersedes the premerge review archive. Original UI handoff/bundle/patch and historical source/evidence are preserved locally; runtime databases, generated secrets and dependency trees are excluded. No production or paid-service mutation occurred.
