# M3 reconciled implementation plan and preservation

The current uncommitted M2 tree was inspected and preserved before changes. Branch codex/master-integration; HEAD 22c2950de432a30e1d0857352e6566424dc6edda; starting 857 tracked deletions, 29 tracked modifications, 109 untracked entries. No reset/clean/checkout/restore/commit/push/tag/deploy.

Preservation: `C:\Users\NTK\Projects\TSL-Nsikan\TSL_Business_Archive\2026-10-22\before-m3\source-baseline.zip`, 62,637,066 bytes, 492 source/review files. SHA256 `d360fd3110e41cfff8bee5f4b1f5cbcc39cc93bacf67c8f4b099fb61fb155794`. Manifest retains every source hash and original tracked absences. Private ignored runtime data/configuration was preserved in place, not copied into portable artifacts.

1. Preserve and reconcile actual data ownership, child tables without company IDs, arbitrary metadata, snapshot schema, private files, permissions and audit types.
2. Build explicit versioned projections and dependency closure for company/creator-scoped business exports; never export authentication, credentials, roles or operator backups.
3. Store temporary actor/company-bound archives privately with expiry and cleanup. Include counts, binary inventory and SHA256; hashes establish integrity, not origin authenticity.
4. Build a separate bounded, streaming, non-extracting ZIP inspector with exact manifest/schema/reference checks. Do not reuse the weaker migration Office-file archive guard.
5. Validate recorded financial arithmetic without retaxing or reposting history. Generate durable duplicate/collision reports and expiring package/actor/target/choice-bound dry-run plans. No import execution endpoint.
6. Add capability-based Settings/account-menu access, 10 exact Help topics and responsive 44 px controls.
7. Test on disposable SQLite/MySQL and dedicated 8023 synthetic UI copy; test actual downloads, uploads, errors, mappings, freshness, narrow touch and public-only service-worker cache.
8. Review security/performance, rerun existing PDF/transaction/privacy regressions, update original 115-row register and package source/build/evidence with secret scan and independent hash/CRC verification.

M3 intentionally delivers inspection-only E08. Contacts, projects, financial records, users, privileges, sequences and signature authority cannot be created or overwritten by upload or dry-run planning. An operator recovery path remains separate.
