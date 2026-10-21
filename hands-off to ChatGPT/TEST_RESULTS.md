# Final verification

Full regression source `7202096588b19a438ddc6368223c1bf21da3dc31`. Final copy-only source `5597e64a33f136b13559f713d43373428f1d5009`, build SHA-256 `7d9d8c3ae58ffba1418b13f6e06d94710d56f5d4fab3a552e055203be10d5708`. The full suite retains its actual revision; no financial/control-flow code changed in the proven literal-only delta.

| Exact command | Exit | Source | UTC start | Log |
|---|---:|---|---|---|
| `C:\Users\NTK\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe\composer.bat validate --strict` | 0 | `7202096588b1` | 2026-10-21T21:54:36.846845+00:00 | `evidence/settings-pwa-integration-2026-10-21/composer-validate.log` |
| `C:\Users\NTK\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe\composer.bat check-platform-reqs --lock --no-dev` | 0 | `7202096588b1` | 2026-10-21T21:54:41.600670+00:00 | `evidence/settings-pwa-integration-2026-10-21/composer-platform.log` |
| `C:\Users\NTK\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe\composer.bat audit --format=json` | 0 | `7202096588b1` | 2026-10-21T21:54:45.821304+00:00 | `evidence/settings-pwa-integration-2026-10-21/composer-audit.log` |
| `"C:\Program Files\nodejs\npm.cmd" run typecheck` | 0 | `7202096588b1` | 2026-10-21T21:54:53.451917+00:00 | `evidence/settings-pwa-integration-2026-10-21/typecheck.log` |
| `"C:\Program Files\nodejs\npm.cmd" run build` | 0 | `7202096588b1` | 2026-10-21T21:55:33.666931+00:00 | `evidence/settings-pwa-integration-2026-10-21/build.log` |
| `C:\Users\NTK\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe\php.EXE artisan test --compact` | 0 | `7202096588b1` | 2026-10-21T21:56:30.012532+00:00 | `evidence/settings-pwa-integration-2026-10-21/sqlite.log` |
| `C:\Users\NTK\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe\php.EXE scripts/test_mysql.php` | 0 | `7202096588b1` | 2026-10-21T21:57:47.971277+00:00 | `evidence/settings-pwa-integration-2026-10-21/mysql.log` |
| `C:\Users\NTK\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe\php.EXE scripts/pure_accounting_self_test.php` | 0 | `7202096588b1` | 2026-10-21T22:00:07.695542+00:00 | `evidence/settings-pwa-integration-2026-10-21/pure-ledger.log` |
| `"C:\Program Files\nodejs\node.EXE" scripts/service_worker_test.mjs` | 0 | `7202096588b1` | 2026-10-21T22:00:08.272189+00:00 | `evidence/settings-pwa-integration-2026-10-21/worker-policy.log` |
| `"C:\Program Files\nodejs\node.EXE" scripts/pwa_management_test.mjs` | 0 | `7202096588b1` | 2026-10-21T22:00:08.773283+00:00 | `evidence/settings-pwa-integration-2026-10-21/pwa-management.log` |
| `"C:\Program Files\nodejs\node.EXE" scripts/privacy_boundary_test.mjs` | 0 | `7202096588b1` | 2026-10-21T22:00:10.073320+00:00 | `evidence/settings-pwa-integration-2026-10-21/privacy-boundary.log` |
| `"C:\Program Files\nodejs\node.EXE" scripts/verify_ui_contracts.mjs` | 0 | `7202096588b1` | 2026-10-21T22:00:11.817658+00:00 | `evidence/settings-pwa-integration-2026-10-21/ui-contracts.log` |
| `"C:\Program Files\nodejs\node.EXE" "hands-off to ChatGPT/evidence/settings-pwa-integration-2026-10-21/public_installability.mjs"` | 0 | `7202096588b1` | 2026-10-21T21:56:29.999255+00:00 | `evidence/settings-pwa-integration-2026-10-21/public-installability.log` |
| `"C:\Program Files\nodejs\node.EXE" scripts/browser_settings_acceptance.mjs` | 0 | `7202096588b1` | 2026-10-21T21:57:01.314478+00:00 | `evidence/settings-pwa-integration-2026-10-21/settings-browser.log` |
| `"C:\Program Files\nodejs\node.EXE" scripts/browser_preview_acceptance.mjs` | 0 | `7202096588b1` | 2026-10-21T22:01:00.104351+00:00 | `evidence/settings-pwa-integration-2026-10-21/preview-browser.log` |
| `"C:\Program Files\nodejs\node.EXE" scripts/browser_financial_acceptance.mjs` | 0 | `7202096588b1` | 2026-10-21T22:02:09.369467+00:00 | `evidence/settings-pwa-integration-2026-10-21/financial-browser.log` |
| `"C:\Program Files\nodejs\node.EXE" scripts/browser_admin_acceptance.mjs` | 0 | `7202096588b1` | 2026-10-21T22:08:31.547054+00:00 | `evidence/settings-pwa-integration-2026-10-21/admin-browser.log` |
| `C:\Users\NTK\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe\php.EXE scripts/prepare_browser_acceptance.php` | 0 | `7202096588b1` | 2026-10-21T22:11:07.329710+00:00 | `evidence/settings-pwa-integration-2026-10-21/prepare-extended-fixture.log` |
| `"C:\Program Files\nodejs\node.EXE" "hands-off to ChatGPT/evidence/settings-pwa-integration-2026-10-21/extended_browser.mjs"` | 0 | `7202096588b1` | 2026-10-21T22:11:08.722651+00:00 | `evidence/settings-pwa-integration-2026-10-21/extended-browser.log` |
| `"C:\Program Files\nodejs\node.EXE" scripts/pwa_privacy_acceptance.mjs` | 0 | `7202096588b1` | 2026-10-21T22:14:57.878997+00:00 | `evidence/settings-pwa-integration-2026-10-21/privacy-browser.log` |
| `C:\Users\NTK\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe\php.EXE scripts/concurrency_probe.php` | 0 | `7202096588b1` | 2026-10-21T22:19:56.018022+00:00 | `evidence/settings-pwa-integration-2026-10-21/concurrency.log` |
| `C:\Users\NTK\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe\php.EXE scripts/local_restore_drill.php` | 0 | `7202096588b1` | 2026-10-21T22:20:07.849585+00:00 | `evidence/settings-pwa-integration-2026-10-21/restore-drill.log` |
| `"C:\Program Files\nodejs\npm.cmd" run typecheck` | 0 | `5597e64a33f1` | 2026-10-21T22:21:19.354961+00:00 | `evidence/settings-pwa-integration-2026-10-21/copy-typecheck.log` |
| `"C:\Program Files\nodejs\npm.cmd" run build` | 0 | `5597e64a33f1` | 2026-10-21T22:21:37.317066+00:00 | `evidence/settings-pwa-integration-2026-10-21/copy-build.log` |
| `"C:\Program Files\nodejs\node.EXE" "hands-off to ChatGPT\evidence\settings-pwa-integration-2026-10-21\copy_delta_browser.mjs"` | 0 | `5597e64a33f1` | 2026-10-21T22:22:29.163850+00:00 | `evidence/settings-pwa-integration-2026-10-21/copy-browser.log` |
| `"C:\Program Files\nodejs\node.EXE" "hands-off to ChatGPT\evidence\settings-pwa-integration-2026-10-21\public_installability.mjs"` | 0 | `5597e64a33f1` | 2026-10-21T22:24:21.795820+00:00 | `evidence/settings-pwa-integration-2026-10-21/copy-installability.log` |
| `"C:\Program Files\nodejs\node.EXE" "hands-off to ChatGPT\evidence\settings-pwa-integration-2026-10-21\pwa_update_browser.mjs"` | 0 | `5597e64a33f1` | 2026-10-21T22:24:34.807757+00:00 | `evidence/settings-pwa-integration-2026-10-21/copy-worker-update.log` |
| `"C:\Program Files\nodejs\node.EXE" "hands-off to ChatGPT\evidence\settings-pwa-integration-2026-10-21\owner_preview_verify.mjs"` | 0 | `5597e64a33f1` | 2026-10-21T22:26:55.811903+00:00 | `evidence/settings-pwa-integration-2026-10-21/owner-preview.log` |

SQLite and isolated MySQL each passed **127 tests / 1409 assertions**. The guarded MySQL runner migrates/tests only existing disposable `tsl_business_tests` on localhost33316; owner books are not recreated. Locked npm ci installed113 packages, audit0 findings; Composer audit passed. PHP syntax and runtime checks are recorded separately.

| Browser suite | Passed named outcomes |
|---|---:|
| settings | 16 |
| preview | 13 |
| financial | 16 |
| admin | 24 |
| privacy | 7 |
| extended | 16 |
| Final copy/layout delta | 3 viewport groups / 41 current screenshots |

These are actual interactions supplemented by authenticated ledger reads, not a200-only smoke count. Settings save/reload, two current-session contexts, accepted/rejected/unapplied report ranges, explanations and three exports, navigation, financial posting/credits/allocations/retry/reversal, users/role boundaries, close/checklist/lock/reopen/FY-close, offline/logout/account/company privacy are covered. Synthetic migration, FX, source-credit and period security are also in full framework tests.

Final checks.json gives commands, exits, UTC timestamps, revisions and log hashes. Intermediate failed harness attempts and green predecessor logs remain preserved separately. Expected offline/CSP/permission denials are retained; browser runtime exceptions are not accepted. Physical-device installation, authentic FY2023, tax/legal acceptance and live/hosted services remain NOT VERIFIED.
