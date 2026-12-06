# Live database update — 25 October 2026

Status: **DATABASE UPDATED / VERIFIED**. Target: https://playfutures.eu.org.

NTK manually uploaded the accepted `2026.10.24-documents.2` ZIP and authorised the live database update and website checks. No application ZIP was uploaded or rebuilt by this operation. All **7,413** uploaded package files matched the accepted deployment archive byte-for-byte, with no missing or changed files.

## Database and preservation

Applied exactly the three reviewed migrations, taking the live ledger from **17 to 20**:

- `2026_10_24_000100_document_recovery_drafts`
- `2026_10_24_000200_document_multiline_descriptions`
- `2026_10_24_001100_document_action_permissions`

All **928 original rows across 69 original tables** were preserved exactly during migration, using complete row-hash multisets and exact insertion counts. The only additions were three migration records, two permissions and fourteen permission-role grants. Recovery drafts started empty; descriptions widened to required TEXT with their collation and values preserved. The new table's keys, indexes and three cascading foreign keys passed verification. Repeating the scoped migrations succeeded and made no changes.

Maintenance fenced new web writes; no cron or queue/scheduler workers were present, active queries drained and successive pre-migration fingerprints were stable. Current SQL and the complete uploaded webroot were backed up outside public_html, downloaded privately, decompressed/inventoried and checked against remote SHA256 values. SQL restoration was not rehearsed. No old SQL was restored, and no reset, reseed, rollback, financial backfill or signing operation was performed.

After website QA, all **70 table counts** and all **69 non-user table row-hash multisets** matched the post-migration baseline. Every protected column of all six users matched; only QA user 1's `last_login_at` and `updated_at` changed through two recorded logins. A service-worker-controlled Studio autosave created one temporary blank QA recovery draft despite browser request blocking. Its exact UUID and timestamps matched the QA session. It was privately backed up and removed only after a locked, exact full-row comparison. No pre-existing draft was removed. Final preservation checks passed after that cleanup.

## Missing configuration and original asset recovery

The manually uploaded site had no authoritative `.tsl-config/.env`. Recovered the exact verified private backup, SHA256 `710a47656fbf297389a1931707e6b2f78531d1f479ba912df3d2c0cafcac9622`, outside public_html with private permissions. No values were changed. Its database identity matched the earlier live inspection; PHP 8.4.26, MariaDB 11.8.9, production mode, debug off and AI off were verified.

The existing company 3 signature and letterhead files were also missing. Recovered the original PNG bytes from matching existing document snapshots, with tenant/profile references and unchanged configuration timestamps checked. Multiple snapshots contained identical image hashes; later snapshots postdated the existing configuration. Created only the missing private files, rejecting symlinks and using exclusive writes. Both resolve through the actual live rendering service. No profile, document or signing metadata was changed and no signature was applied.

## Live website acceptance

**99 retained/focused browser check groups passed; zero unresolved application failures.** Verified existing HTTPS login, health 200, thirty authenticated read routes, fifteen responsive observations at widths 1280/390/320, ten application assets, four report downloads, secure session cookies, financial-response no-store headers, private-path denial, PWA activation and public offline fallback. No JavaScript errors were observed. An incorrect PWA test regex was corrected and the affected test rerun successfully; the original harness result remains in private evidence.

Four existing unsigned document PDFs were downloaded over authenticated HTTPS, text/bounds checked, rendered and visually inspected: four pages passed, with blank authorised-signature lines and Pending Signature. QA inspected companies 1 and 2 and restored the initial company 1 session selection. The available browser account has no company 3 membership, so company 3 signed-document browser access was **NOT TESTED**; no memberships or credentials were changed to bypass that restriction.

The existing company 3 signed document 9 and unsigned document 11 were separately rendered with the actual live server CLI and downloaded privately for verification. Both one-page A4 PDFs passed independent visual inspection with no clipping or out-of-page text. Signed output retained the existing image and signing state; its reconstructed RGBA pixels exactly matched the recovered original PNG, and its displayed size was 26.20009 × 10.59991 mm, matching the required 26.2 × 10.6 mm within PDF rounding. Unsigned output retained the blank line and Pending Signature without an image. This was read-only rendering, not a new signing action or browser impersonation. Combined PDF coverage is six document PDFs / six pages: four authenticated browser downloads and two hosted CLI renders.

## Evidence and backup identity

Safe evidence: `WORKING/EVIDENCE/2026-10-25-live-database-update/`. SQL, environment, images, business PDFs, screenshots and credentials remain in private operational storage, outside the repository and ordinary review handoff.

Operation: `db-documents2-20261025T053845Z`. Private hosted backup: the existing site's `.tsl-releases/db-documents2-20261025T053845Z/rollback/`. A matching private local copy is retained under the project's sibling `TSL Business Private Demo/2026-10-25/database-update/` folder.

| Backup | SHA256 |
| --- | --- |
| database.sql.gz | `f40d780f7ab0fd15eb209e719fc0ee5d40f8acad9a02ef5e732713c848b969ee` |
| webroot.tar.gz | `89671eba9bdc9761206bca5b403710bbe002b38e8f9be0623580b990b5fb741e` |

Maintenance is off. Existing documents.2 deployment ZIP remains unchanged: SHA256 `961276067eb69128a9c2858c113562d8be56b65628ecb7578e25a9cee4b371bf`. No further upload package is required for this database update. Git remains on `codex/master-integration`, base HEAD `22c2950de432a30e1d0857352e6566424dc6edda`, with the accepted uncommitted candidate and intentional deletions preserved; no commit, push, tag, billing or infrastructure changes were performed.
