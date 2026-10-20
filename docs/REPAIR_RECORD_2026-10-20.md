# Repair Record — 20 October 2026

## Source provenance and modifications

Started from `TSL_Business_Laravel_Full_Handoff.zip` (uploaded SHA-256 `6c1bd90839a96a2807b6d70bf0eb23ff4c0f4a6aa37883c5a676d6acde5979ca`), not from the differently named earlier ZIP in conversation. Original ZIP passed integrity check. All approved UI reference materials are retained under `docs/reference` without alteration. No vendor, node_modules, generated build or local `.env` included.

### Code changes

- Added explicit 36 route permissions catalogue, repeatable `DatabaseSeeder`, and per-company owner role/permissions initialization in `CompanyBootstrapService`, including when a new owner registers without first running db:seed.
- Enforced registration setting on GET **and POST**, and made account/company bootstrap atomic.
- Document posting now locks the source document and runs ledger write + document state changes in one transaction. Added balance limit for source credit notes rather than silently generating unapplied credit, pending a documented refund/credit-on-account design.
- Staged migration import now requires `review`, nonempty mappings and atomic row lock/post/status update; mapping requires a tenant-owned active account and reviewed job.
- Payment allocations disallow drafts, zero/negative settlement amounts and contact mismatch when payment identifies a contact.
- Tenant checks added for bank selection/account creation, document and quick-transaction references, payment contacts and project/asset foreign keys. Admin user role validation happens before creating a user; journal reversal endpoint added and transaction protected. Period-close and posting use accounting period locks to reduce concurrent close/post races.
- Default paid AI fallback set false; external AI still optional and cannot be authoritative. Created required Laravel writable directories.
- Added vendor-free accounting test, Laravel PHPUnit feature/unit scaffolds, `phpunit.xml` with disposable SQLite test env. Added honest missing FY2023 workbook sentinel and README correction.

### Verification done in this container

- PHP lint across delivered PHP source and tests (see `VERIFICATION_2026-10-20.txt` for measured number).
- Vendor-free ledger balancing/imbalance/malformed-line tests executed, PASS.
- Original ZIP SHA/integrity verified; package creation integrity/checksum to be recorded separately.

### Explicitly NOT verified / blocking

- Cannot run `composer install`, Laravel boot, database migrations or framework PHPUnit in this container: Composer missing; no `vendor/`; local PHP extensions (including mbstring and PDO database driver) not all available.
- `npm install` failed due `EAI_AGAIN` (network/DNS to npm registry); no `package-lock.json`, `node_modules`, `tsc` framework typecheck or Vite runtime bundle verified. Syntax-only TS parse is different from typecheck.
- Actual `MANAGEMENT ACCT 2023.xlsx` was **not** present in the original ZIP. A failed/missing fixture check is intentional; don't fabricate 48-sheet acceptance.
- No browser or Hostinger staging tested, no real SMTP/API and no approved production access; there is no claim of world-class certification or feature completeness.
- Some feature-matrix entries are foundations/scaffolds (agent registry/approvals, OCR, payroll/inventory, external API, all 185 screens, advanced reporting and offline financial conflict handling). Require design and real acceptance.

This record supersedes 17 October BUILD_STATUS/VERIFY claims for **this repaired copy**. Get authoritative runtime evidence through the two-agent master before using real business accounts.
