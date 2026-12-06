# M3 secure portability and non-destructive inspection

22 October 2026. **VERIFIED local milestone; full parity programme PARTIAL. E08 restore execution remains incomplete. Production NOT AUTHORISED / NOT DEPLOYED.**

The existing M2 application now offers private company/creator-scoped ZIP exports and upload inspection with duplicate/conflict reporting, downloadable reports and expiring dry-run mapping plans. Uploading or planning changes no business records, balances, payment allocations, sequences, privileges or journals. There is no execute route.

## Architecture and impact

`PortableSchema` defines finite projections; `CompanyGraph` performs tenant-scoped selection and reference closure; `CompanyExport` streams JSONL and owned files into a versioned archive; `PrivateArtifacts` verifies storage containment and retention. A separate `PackageInspector` handles untrusted ZIPs without extraction. `FinancialHistoryValidator` checks recorded financial arithmetic. `RestoreInspection` records reports and target-bound plans; `PortabilityAccess` enforces current actor/company authority throughout.

The controller uses authenticated, CSRF-protected company routes and limits export/upload requests to six per minute. A capability-based Settings card and account-menu entry work without requiring general settings-management authority. `Admin/Portability.tsx` provides real ZIP download/upload/share fallback, bounds/error states, inventory, excluded sections, duplicate/conflict mapping, stale-plan checking and an explicitly disabled execution action. All displayed imported content uses React text escaping.

The complete format, capability matrix, field exclusions, paths, bounds, history semantics and encryption decision are in [M3_PACKAGE_FORMAT_2026-10-22.md](M3_PACKAGE_FORMAT_2026-10-22.md). Company exports cover the 42-entity finite registry, not arbitrary database columns or all application configuration.

### Migration and permissions

One additive migration, `2026_10_22_000800_company_portability.php`, creates `portability_artifacts`: UUID, company/creator/subject, kind/scope/status, private path/checksum/bytes, report/summary and expiry. Company/creator deletion is restricted while referenced. Five explicit permissions are introduced:

- `portability.export_own`
- `portability.export_user`
- `portability.export_company`
- `portability.inspect`
- `portability.view_report`

Existing protected company-owner roles receive these permissions; ordinary administrators/users/platform roles do not acquire them automatically. Future company bootstrap uses the catalog. Inspection/report/plan actions require both inspect and view-report permissions. Every artifact additionally belongs to the creating actor and current company. The existing role editor is not expanded in this slice.

Only disposable in-memory SQLite, isolated MySQL `tsl_business_tests` on loopback port 33316, and `storage/app/portability-qa/acceptance.sqlite` were migrated. The dedicated UI fixture was copied from the synthetic M2 acceptance fixture; it runs at `http://127.0.0.1:8023`. The ordinary candidate database, `.env` and production were not migrated or modified.

### Accounting and preservation

Export reads a consistent transaction and writes only artifact/audit metadata. Inspection/planning writes only artifact/report/audit metadata. Financial validators compare recorded decimal amounts, line totals, balanced posted journals and payment/credit settlement relationships without retaxing, changing rates or calling posting/approval services. Historical company/customer/presentation/image snapshots remain history. Source IDs, imported actor names and signatures confer no privileges.

E09's modern equivalent is deliberate non-destruction: no clear-user/company-data feature is introduced, and no raw imported upsert can overwrite accounting history. Any future destructive/restore execution needs a separately designed transactional service, explicit scope, operator recovery snapshot of database plus private files/configuration, proven recovery, accounting policy, period-lock/sequence/privilege checks and repeatable idempotency tests before activation. A portability ZIP is not that recovery set. Existing financial retention/void/reversal paths remain authoritative.

Before M3 edits, 492 non-ignored source/review files and the original Git status/absences were preserved at `C:\Users\NTK\Projects\TSL-Nsikan\TSL_Business_Archive\2026-10-22\before-m3\source-baseline.zip`, 62,637,066 bytes; SHA-256 `d360fd3110e41cfff8bee5f4b1f5cbcc39cc93bacf67c8f4b099fb61fb155794`. Private ignored runtime data remained in place. All 857 pre-existing tracked deletions are preserved. Branch `codex/master-integration`, HEAD `22c2950de432a30e1d0857352e6566424dc6edda`, remains uncommitted.

## Verification

Final machine-readable results are under `docs/evidence/2026-10-22-m3/ACCEPTANCE.json`; exact suite output and JUnit inventory accompany it. The M2 baseline was 224 tests / 2,932 assertions; M3 adds 108 tests while retaining the baseline. Final results are recorded in the handoff after the last regression.

Security coverage includes secret marker exclusion, private attachment bytes, tenant/actor IDOR, denied permissions and revoked authority, expiry/cleanup, missing/foreign files, traversal/absolute/UNC/drive paths, symlinks/special files, duplicate ZIP names/JSON keys, bomb/size/count/ratio bounds, corrupt CRC/hash and recomputed-hash financial tampering, unsupported versions/schema, missing/wrong references, numeric nested ID injection, immutable customer/tax/rate snapshots, duplicate/collision plans and same-timestamp stale-target changes. Pure archive tests do not resolve a business database connection. This is a code/test review, not an external penetration-test attestation.

Actual Chromium UI acceptance covers three export scopes and downloaded ZIPs, valid upload inspection, duplicate preview, dry-run plan/recheck/report, malformed upload and ten exact Help topics. The full own-export/upload/plan/report journey is repeated at 1440, 768, 390 and 320 px, including touch and 44 px controls. Actual service-worker caches contained no private portability URLs. Neo separately displayed the local authenticated portability interface. Native OS share destinations, physical mobile devices and hosted operation are NOT VERIFIED.

Existing Document Studio reference PDF remains one page (net NGN720,000 / VAT54,000 / total774,000; advance541,800 / balance232,200). The 60-line PDF remains five pages with repeated headers and printable text bounds. Existing filtered transaction XLSX/PDF UI passes its nine checks. Eight privacy/PWA tests pass. Build performs TypeScript checking and Vite production compilation. Relevant Pint/Prettier, Composer production audit and npm production audit are recorded.

A synthetic in-memory capacity probe exported 5,000 contacts (5,043 total records) into 1,881,390 bytes, self-inspected successfully, posted zero journals, used 48,234,496 peak bytes under a 128 MiB cap and took 17.39 seconds locally. This demonstrates a bounded local case, not hosted throughput. Whole-package limits remain enforced; no queue/cloud infrastructure was added.

The final test pass initially exposed concurrent test processes clearing the same Laravel `Storage::fake` directory. The failure logs are retained as `checks/storage-collision-*.log`. `Tests\TestCase` and the standalone capacity probe now supply a process-specific fake-storage token; this does not change application storage or database selection. Both full suites were rerun after isolation. Test-only 512 MiB PHP limits are explicit; application/hosting settings were not changed.

### Help

Ten exact topics were added (29 total): `backup-basics`, `business-data-export`, `user-scoped-export`, `restore-inspection`, `duplicate-detection`, `conflict-resolution`, `posted-record-protection`, `backup-file-safety`, `synced-folder-backups`, `operator-vs-company-backup`. They explain company ownership, dependencies, partial restore status, conflicts, history protection, unencrypted ZIP handling and the absence of cloud connectors. No paid services or infrastructure were added; AI remains off.

## Limits and rollback

E08 is **PARTIAL**: inspection, reports and the first 200 mapping candidates are implemented; executable restore, full-plan pagination, binary restoration, privileged remapping and all record creation remain unavailable. M3 does not restore historical PWA JSON directly, infer authenticity from checksums, create users/roles, or restore accounts/posted entries/rates/signature authority. Arbitrary unsupported JSON is excluded rather than silently copied. PHP/web-server upload limits may be lower than the 25 MiB application cap; the interface shows the effective PHP limit. The synthetic helper's higher upload limit is process-local only.

24-hour access expiry works without cron; physical deletion still needs scoped access or the scheduled prune command. Durable reports contain business-history summaries and require protected datastore retention. ZIPs are unencrypted; users must protect downloaded copies. Hosting HTTPS, scheduled pruning, real operator recovery, deployment and live acceptance remain unverified/unauthorised.

Source rollback must compare the before-M3 manifest and reverse only M3 changes while preserving owner cleanup and M1/M2 work; never restore an old ZIP over the current working tree. Remove/disable M3 routes/UI before removing code. Prefer retaining the additive table and permissions once used. Migration `down()` drops artifact metadata but deliberately keeps permission definitions/grants; it does not delete private ZIPs or restore business history. Back up and reconcile private files/reports before any authorised schema rollback. No rollback or destructive database command was executed.

## Continuation

Five modernised IDs close: E05, E06, E07, E09, E11. E08 remains partial; 42 programme IDs remain in the original reconciliation register. Do not reopen M1/M2 architecture or treat this package as a deployment candidate accepted for production.

Next bounded slice: T04–T11 receipt/vendor-bill intake. Start in this local checkout from the preserved M3 candidate. Following this task's explicit routing preference, use local Codex / GPT-6.1 Sol / High for file isolation, tenant/permission checks, extraction limits and accounting-policy review, then Medium for ordinary UI/tests after the policy is fixed. Return to High for the independent security/accounting review before acceptance. Verify model/runtime availability before any handoff; these are continuation recommendations, not evidence that an external runtime was used here.

Inspect existing Attachment/MigrationStudio capabilities first. Add upload → extract → review → explicit draft vendor bill/transaction only; keep migration separate, preserve original evidence and require human correction/approval before posting. Reuse private company paths and finite untrusted-file bounds. No OCR/provider/cloud billing activation, accounting mutation or intake implementation belongs to M3. Return for independent security/accounting review before accepting that slice.
