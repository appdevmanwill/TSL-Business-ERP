# M3 business portability format, version 1

22 October 2026. This specifies the implemented local candidate. An archive is a portable business-history copy, not an operator disaster-recovery backup or permission to post/import anything. Restore execution is unavailable.

## Container and manifest

The ZIP contains exactly `manifest.json`, declared `records/<entity>.jsonl` files and declared `files/<uuid>.<extension>` binaries. Records are UTF-8 JSON objects, one per line. Directories, additional entries, duplicate/case-colliding names, symlinks, special files, encrypted entries and unsupported compression are rejected. The inspector streams entries without extracting the ZIP.

The manifest has exactly these keys:

| Key | Contract |
| --- | --- |
| `format` | `tsl-business-portability` |
| `schema_version`, `export_version` | Integer `1`; unknown versions fail closed |
| `package_id` | UUID identifying this archive, not an authority token |
| `generated_at` | ISO timestamp |
| `application` | `{version, revision}`; source provenance, not authentication |
| `source_company` | `{ref, name, base_currency}` |
| `scope` | `own`, `user` or `company` |
| `subject_actor_ref` | Creator descriptor reference for own/user scope; null for company |
| `sections` | Unique registered entity names represented by record files |
| `counts` | Exact per-section record counts |
| `files` | Complete inventory, including bytes and SHA-256 for every record/binary file |
| `excluded_sections` | Explicit descriptions of intentionally unsupported/excluded data |
| `accounting_policy` | Exactly `history-only; no posting authority` |

Record inventory entries contain `path`, `kind: records`, `entity`, `bytes`, `sha256`, `records`. Binary inventory entries contain `path`, `kind: attachment` or `branding`, `bytes`, `sha256`, `mime_type` and the required record/role association. `manifest.json` is not self-hashed. SHA-256 and ZIP CRC detect integrity changes; someone who can change the data can recompute them. They establish neither author identity nor authenticity.

## Identity, ownership and scopes

Each record uses `ref` and `company_ref`, not writable local numeric IDs. The company reference is an opaque `companies:<hash>` source identifier. Other references use `<entity>:<source-id>`. Actor references describe historical participants; they cannot create a login, membership, role or signatory authorisation. Unknown historical source identifiers are opaque provenance references, not target IDs.

Every query is scoped to the selected company. Tables without `company_id` are reached through their company-owned parent. Every required live reference must exist in the same package and have the expected entity type. Known polymorphic associations have explicit allowed model/entity mappings. Historical immutable snapshots may refer to a master record that no longer exists; those references are provenance, not new permissions or restoration instructions.

| Scope | Seed selection | Dependency closure |
| --- | --- | --- |
| Own created records | Current actor's `created_by` business documents, quick transactions, payments, journals and supported creator-owned records, with corresponding module-view permission | Required contacts, projects, accounts, recorded taxes/rates, actors, child lines, settlements, source documents and permitted evidence |
| Selected company user's records | Explicitly authorised administrator selects an existing company participant; the selection is not personal ownership | Same closure; a shared payment may require other allocated documents to preserve meaningful history |
| Full company | All company-owned records covered by the finite projection registry | Parent-owned child tables, referenced tax regimes, safe settings and private branding/evidence |

Contacts/projects have no reliable creator column in this application. Own/user exports include them only when needed by the selected history. A bank account needed by a document does not pull the account's unrelated bank transactions into a creator-scoped export. A removed participant becomes a neutral former-participant descriptor rather than exposing a foreign user's current profile.

## Finite projections and exclusions

`PortableSchema::entities()` is the executable field/JSON/reference contract for 42 entities: companies, actors, accounts, tax codes, number sequences, fiscal years, periods, branches, departments, cost centres, close checklist items, contacts, projects, quick transactions, business documents and lines, journals and lines, payments and allocations, bank accounts/transactions/reconciliations, fixed assets, signatories, currency rates, document templates, attachments, audit events, settings, products, warehouses, stock movements, employees, payroll runs/lines, tax returns/regimes, migration jobs/items/imports and report templates. Empty sections may be absent. Presence in the registry is not permission to restore that entity.

Selected scalar fields and finite structured snapshots retain recorded decimals, tax identity and amounts, exchange rates, customer/company presentation, document terms, payment stages and historical raster images. SQLite decimal scalars are canonicalised to their declared decimal scale. They are never recalculated using today's tax/rate/master settings.

Excluded: passwords and hashes; authentication/session/remember/recovery/verification/API tokens; MFA; user emails/login identifiers/preferences; memberships/roles/permissions; SMTP/webhook/AI/API credentials; `.env`, encryption keys, platform/global settings, infrastructure configuration; arbitrary audit before/after/metadata/IP/user-agent content; storage paths. Only non-encrypted company settings `default_theme`, `pwa_name`, `menu_configuration`, `locale`, `timezone`, `document_defaults`, `document_enabled_currencies` are eligible.

Unsupported arbitrary JSON is explicitly listed in each package: tax-return calculation blobs, tax-regime rules, payroll-line breakdowns, report-template definitions and migration summary/provenance payloads. Dedicated approval history and active security/signature authority are not restored. The package is deliberately not a lossless server image; use an operator-managed database/private-files/configuration recovery set for complete service recovery.

## Evidence files and limits

Only verified private company files can be included. Attachment parents must be an owned business document or quick transaction; stored size/hash must match the actual bytes. Safe generated paths replace source filenames/paths. Supported attachment extensions are PDF, PNG, JPG, WebP, TXT, CSV, XLSX and DOCX with compatible actual MIME types. This is structural/type validation, not antivirus scanning; files are never executed or automatically opened. Branding/snapshot images are bounded raster content; SVG, external URLs and arbitrary data URIs are rejected.

| Limit | Default |
| --- | --- |
| ZIP/upload | 25 MiB, further restricted by PHP/web-server upload limits |
| Expanded content | 100 MiB |
| One file / one JSON record | 20 MiB / 8 MiB |
| Records / ZIP entries | 20,000 / 1,000 |
| Compression ratio | At most 200:1 |
| Inspector / complete export work | Bounded 30-second synchronous work checks |
| Server package retention / mapping-plan life | 24 hours / 30 minutes |

Export writes streamed JSONL with stored compression, preventing repetitive legitimate rows from tripping the compression-ratio guard. Inspection checks declared and streamed sizes, SHA-256, CRC, counts, JSON depth, duplicate JSON keys, exact fields/types/dates/enums/decimals and reference closure. Accounting validation checks recorded document totals/line sums, posted journal balance, settlement arithmetic, source-credit currency/rate and attachment inventory consistency. These checks do not certify all historical accounting policy or lawful tax treatment.

## Inspection and dry-run planning

Upload creates only a private artifact and audit event. A durable reviewed/blocked report shows inventory, exclusions, warnings and aggregate duplicate/conflict classifications. Exact matching requires source-company identity, source ID and content agreement. A similar number/name is a possible conflict, never an instruction to overwrite. Foreign packages require explicit review acknowledgement.

The first 200 mapping candidates are reviewable; aggregate counts cover the whole bounded package. Choices default to skip. Target candidates come only from the current company. A proposed new contact/project or draft document is a plan choice only. Posted financial history, actors, rates, sequences and signatory authority cannot be activated by this plan.

Plans bind the actual uploaded package hash, actor, company, current target-content fingerprint, explicit choices and expiry. Rechecking revalidates authority, package bytes and current target state, including changes with unchanged timestamps. The report is downloadable JSON (`tsl-business-inspection-report/v1`). There is no import/execute endpoint, raw upsert, ledger repost or business-record mutation.

## Confidentiality and lifecycle

**Version 1 ZIPs are unencrypted.** This is disclosed before download/upload. No proprietary encryption/password-recovery format was introduced. Use device encryption, restricted folders, trusted transfer and independent encrypted backups for confidentiality. Never treat a shared archive link or hash as authority. Hosted transport must use HTTPS; localhost verification does not prove hosted security.

Server files live on the private local disk under company/UUID directories. Downloads require the creating actor, current company membership and current scope permission; UUID possession grants nothing. Files expire after 24 hours; access is denied independently of cleanup. Scoped access and the hourly `tsl:portability-prune` schedule remove expired files. The command also removes only recognised old generated files in orphan UUID workspaces. Reports/audit metadata remain access-controlled. Production cron execution is not verified.

Share uses the actual ZIP through supported Web Share, otherwise an ordinary download. A user may save that download in an existing synced folder. Drive/Dropbox/OneDrive connectivity, delivery, remote retention and automatic cloud backup are not implemented or claimed.
