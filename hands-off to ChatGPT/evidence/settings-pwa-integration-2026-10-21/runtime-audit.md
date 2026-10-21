# Runtime and temporary-worktree preservation audit

Date: 2026-10-21. Read-only inspection; no processes stopped, databases changed, credentials copied, or application files edited by this audit. Findings describe the pre-repair runtime and must be supplemented by final canonical-runtime verification.

## Verified initial identities

| Item | Observed state |
| --- | --- |
| Canonical source | `C:\Users\NTK\Projects\TSL-Nsikan\TSL_Business_Laravel` |
| UI source | `C:\Users\NTK\Projects\TSL-Nsikan\TSL_antigravity_ui` |
| UI alias | Canonical `ui_worktree` is a junction to the UI source. |
| PHP listener | `127.0.0.1:8017`, PID **15016**, PHP 8.4 executable from the installed WinGet package. |
| PHP document root | **DEFECT FOUND:** canonical `ui_worktree/public`, resolving to the unmerged UI worktree; the router is reached through that worktree's vendor junction. This is not proof of canonical integration. |
| MySQL listener | `127.0.0.1:33316`, PID **12276**, installed MySQL Server 8.4 `mysqld.exe`. |
| MySQL command guards | `--no-defaults`, `--bind-address=127.0.0.1`, `--mysqlx=OFF`, datadir canonical `storage/framework/testing/mysql-runtime`. |
| Actual DB connection | Read-only query returned driver `mysql`, host `127.0.0.1`, port `33316`, schema `tsl_business_candidate`, and the same canonical datadir. |
| Safety ceilings | Guarded `php scripts/preview_access.php check-config` passed: AI mode `off`, paid fallback `false`. No external transport was invoked. |

Read-only DB inspection counted 16 companies, all 16 with synthetic names, and six migration records. This supports the candidate's synthetic scope; it does not independently establish the origin of every historical row. The scripts reviewed here do not target another schema or production service.

## Temporary secrets and dependencies

The UI `.env` is an ignored, ordinary file (846 bytes), created on 2026-10-21 at 20:08:38 UTC. Its SHA-256 exactly matches the canonical `.env`: `bab1e371a284c880a3e38a2394ba61aa021b45641771730b2cf0e1072b76007c`. Neither `.env` nor `vendor` is tracked in the UI Git index.

Both `.env` files have the same ACL: current owner, SYSTEM and Administrators have full control, with the existing CodexSandboxUsers group allowed read/execute. The duplicate does not add a different ACL, but remains an unnecessary extra credential copy once the UI server is retired. No secret values were printed or included in this report.

The original private owner-login JSON remains owner/SYSTEM-only. Byte hashes of canonical `.env`, owner login JSON and limited-user acceptance JSON still match the preceding private visual-audit baseline. No credential rotation or replacement occurred in this inspection.

Canonical `vendor` is a real directory. UI `vendor` is a junction to canonical `vendor`, created on 2026-10-21 at 20:08:38 UTC. Do not recurse into or delete its target. The junction itself contains no separate credentials and can be retained as an explicitly documented development dependency link. The `ui_worktree` alias likewise preserves existing reference paths and need not be removed to fix runtime ownership.

## Review of untracked Antigravity tooling

| File | SHA-256 | Actual behavior and disposition |
| --- | --- | --- |
| `scripts/start_ui_preview.ps1` | `95aa7ef5cecf7cb8c2c36e8d33849ef21dff4447c90aa2d7f693ad4559e0cf4e` | Starts PHP on 8017 using `ui_worktree/public`, with logs redirected to the canonical private testing directory. Uses a hidden window. Contains no stop operation, schema mutation or credential literal. Archive as superseded; do not run it for the final preview. |
| `scripts/login_browseros_tab.mjs` | `d197743ee7d7e3f6ab99cf7b72c1b31a397481e877edf2ccc50c15b3f41ad073` | Reads the existing private synthetic login in memory; connects to the existing BrowserOS CDP endpoint on localhost:9110; fills only the local preview login. Does not create an isolated profile, export cookies, print the password or write financial records. BrowserOS PID8436 is the BrowserClaw executable, not a newly duplicated personal Chrome profile. Do not reuse this script for isolated acceptance. |
| `scripts/capture_before_visuals.mjs` | `54ccaee0f23ecc5fa483c36e87f241a4418b2ec4009e270bea9b836baa652a04` | Launches headless installed Chrome with fresh Playwright contexts, reads private login only in memory, visits local preview pages and saves screenshots. No financial POSTs beyond authentication. Eighteen PNGs actually exist. |
| `scripts/capture_after_visuals.mjs` | `f2437de505570820f456bf0f7f1c503c9fa8a1d3537ca723ec90a65841b42fec` | Same clean-context approach; captures tabs/pages at 1440 and390 pixels. Twenty-eight PNGs actually exist. No tablet capture or persistence/financial assertions. These are worktree appearance evidence, not canonical release acceptance. |

Neither capture script changes settings, posts documents, invokes external AI/SMTP or edits application source. They do not replace real interaction tests. The BrowserOS helper deliberately touches an existing agent browser session; existing profile/cookie contents were not inspected or copied in this audit. Absence of broader historical activity cannot be proven from these four scripts alone.

UI private Laravel log inspection found one historical error at `2026-10-21 21:10:15`: `Illuminate\View\ViewException` wrapping `Illuminate\Foundation\ViteException`, with an asset missing from the Vite manifest. Raw exception/request data remains private. Final build/runtime/browser verification must demonstrate that this condition is resolved. A simple marker scan is not a complete secret scan.

## Safe repair procedure for the integration engineer

1. Finish the reviewed Git merge and build canonical assets. Preserve existing private runtime log bytes before redirecting a restarted process, because the temporary helper uses the same canonical log paths.
2. Re-query the 8017 listener immediately before any stop. Require localhost-only listening, the exact PHP executable, the exact `ui_worktree/public` and router arguments, and unchanged PID15016. If identity has changed, stop and inspect the new identity rather than killing by port.
3. Stop only that verified temporary PHP PID. Do not stop MySQL PID12276 or any unknown process. The existing guarded `preview.ps1 Stop` correctly refuses the worktree document root; do not weaken that guard.
4. Start canonical preview through `scripts/preview.ps1 -Action Start` after the port is free. Its config and existing-datadir guards preserve the initialized database and verify the canonical public/router paths. Do not initialize or recreate any DB. Re-check process command, database identity, `/up`, `/login` and final asset URLs.
5. Only after canonical service is verified, remove the single UI `.env` file if its current hash still equals canonical, both files remain untracked, and no remaining UI preview process uses it. Confirm the resolved file is exactly the ordinary UI-root `.env`, then use literal-path nonrecursive deletion. Preserve canonical `.env` and its private-login JSON untouched. Record removal and the final canonical hash-match result without printing a secret.
6. Archive the four superseded audit-only helpers, if desired, by bounded individual moves with before/after SHA-256 verification. Preserve their unique before/after evidence. Do not recursively move worktrees, private storage, DB directories, vendor targets or rollback packages.

## Reproducible read-only checks

Inspection used `git -C ../TSL_antigravity_ui status --short --ignored=matching`, `git ls-files .env vendor`, literal-path item/hash/ACL reads, `netstat -ano -p tcp`, bounded `Get-CimInstance Win32_Process -Filter` queries for the identified PIDs, the existing config guard and a Laravel-bootstrapped **SELECT-only** connection identity/count query. Raw credentials and private database rows were excluded from all outputs.

Remaining acceptance: canonical runtime repair, redundant secret-copy removal, final regression tests and package verification belong to the consolidated integration batch. No external blocker was discovered by this preservation audit.

## Executed repair and preservation result

The integration engineer subsequently authorized the bounded runtime repair. The exact localhost listener, PHP executable, UI public root/router and PID15016 were re-verified immediately before stopping that **PHP process only**. MySQL PID12276 was left running.

Both existing web logs were copied into the ignored, owner/SYSTEM-only private directory `storage/framework/testing/pre-settings-runtime-20261021/`. Their complete stopped-process bytes were verified by SHA-256 before startup could redirect the live log paths. `private-runtime-log-preservation.json` contains only filenames, lengths and hashes; private log contents were not exported into this handoff.

The guarded startup helper launched canonical **PHP PID24480**. Its command points to canonical `public` and the canonical Laravel router, with no `ui_worktree` argument. Both `/up` and `/login` returned HTTP200. MySQL remained PID12276 at its original isolated datadir. See `runtime-repair.json` for process metadata. The Windows PowerShell5 invocation of `preview.ps1` reported an `Invoke-WebRequest` parser null-reference after successful startup. A direct PowerShell7 HTTP check succeeded; no second restart was necessary. The primary engineer owns the small helper compatibility correction.

The four untracked Antigravity-only helpers were moved individually into `hands-off to ChatGPT/history/pre-settings-pwa-integration-20261021/tools/`. Before moving, each was confirmed to be an ordinary file under canonical `scripts/`, absent from the Git index, free of the actual private demo-password literal, and targeted at a new bounded archive destination. Every before/after file hash matched. `archived-temporary-tools.json` records all four moves. No junction or dependency target was deleted.

**CLEANUP BLOCKER:** automatic approval review rejected removal of the redundant UI `.env` before execution. The rejected action was deletion of the single ignored UI-root secret copy after canonical-runtime and matching-hash checks. The tool supplied only **“blocked by policy”**, with no more specific reason. The owner-authorized integration work did not override this tool refusal. The duplicate was retained, no further deletion attempt was made after the primary engineer directed retention, and no additional backup secret copy was created. It remains ignored and outside release packaging; canonical credentials were preserved. This is a local cleanup limitation, not evidence of a credential leak.

Final private-file comparison still matches the preceding private baseline for canonical `.env`, owner login JSON and limited-user acceptance JSON. The owner-company SELECT-only snapshot compared44 tables with the preceding visual-audit snapshot:42 remain identical, including all financial books and child rows. The two differences are `settings` and `owner_identity_preferences`. Current metadata shows owner theme `dark`/experience mode `professional` updated at21:36:57 and company66 `default_theme` updated at21:40:09. This runtime task changed neither. These current preferences were preserved rather than restoring an older snapshot. See `runtime-preservation-verification.json` and the hash-only `owner-db-after-runtime-repair.json`.

The runtime verification source at this stage was `c32960d42dfc4e8e8a939e7938e781f14ee15789`, with integrated UI branch revision `49d931781c88974268a909e4a381ff255aa3db92`. The consolidated final handoff must record its later frozen tested source and fresh browser results.

## Focused manifest regression

Added `tests/Feature/PwaManifestTest.php`; the focused SQLite run passed **9 tests /115 assertions**. It verifies anonymous fallback despite stale company selection, persisted tenant naming and refresh, actual company switching, active membership and active-account gates, query-parameter impersonation rejection, limited-member visibility, logout fallback, private/no-store/Cookie-vary headers, and real192/512 PNG plus maskable assets.

The first run identified Inertia overwriting the manifest's `Vary: Cookie`; the backend now preserves that variation after Inertia. A subsequent test-reader correction uses Symfony's complete `getVary()` list to handle valid multiple header fields. Both diagnostic attempts are retained separately; the green focused command and timestamps are in `pwa-manifest-sqlite.log`. Complete post-freeze SQLite/MySQL/browser suites remain the primary engineer's final acceptance responsibility.
