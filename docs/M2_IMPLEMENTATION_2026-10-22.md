# TSL Business M2 implementation and review

22 October 2026. **Local source candidate: daily sales workflow, contacts and transaction report exports. Wider parity programme: PARTIAL. Deployment: NOT AUTHORISED / NOT PERFORMED.**

## Requirements and boundary

Read the M2 owner brief, M1 handoff, existing 115-feature register, M1 implementation plan and Settings documentation before coding. Preserve the existing sales Studio and stronger ledger. The owner explicitly permits stopping at a clean verified milestone rather than half-building all remaining features. This delivery completes Priorities A–C. Priority D secure portability/restore and later programme areas remain genuine work, not external blockers invented to close rows.

Newly completed formerly deferred IDs: **D27, B02, B03, E01, E02, E03**. D08 reference visibility is complete. D22/D23 signing, D31/D32 allocation-backed payment and D33 statuses are strengthened. The original classifications and dated M1 outcomes remain in the single parity register; M2 current outcomes are appended to those same rows. All 51 explicit screenshot requirements are mapped in `M2_SCREENSHOT_RECONCILIATION_2026-10-22.md`.

## Preservation

Branch `codex/master-integration`, HEAD `22c2950de432a30e1d0857352e6566424dc6edda`. Starting status: 857 tracked deletions, 22 tracked modifications, 81 untracked entries. No reset, clean, checkout, restoration, commit, merge, push or tag was performed.

Before editing, archived 371 existing non-ignored source/review files, with exact hashes, branch and dirty status, to `C:\Users\NTK\Projects\TSL-Nsikan\TSL_Business_Archive\2026-10-22\before-m2\source-baseline.zip` (51,297,266 bytes). SHA-256 **53365f8eb719516a7e7937f4f2735d253459868e5f7e67dabb107efdcab29417**. Every entry was rehashed and CRC checked. Tracked absences are retained in its manifest; ignored private runtime/configuration remains preserved in place. The M1 review ZIP remains intact. This source baseline is not a production database backup.

## Design and delivered changes

**Document search and status.** New tenant-scoped server query service/controller performs 30-row pagination before rendering. Search covers number, customer snapshot/current owned contact, layout title and reference, with advanced issue/due bounds, type/all types, status, currency and exact amount bounds. Literal wildcard escaping, bounded strings and stable ordering avoid accidental broad matches or unsafe SQL. Query parameters survive pagination/reload; reset and empty states are provided. Selected columns exclude stored image snapshots, signature records and internal ledger metadata. Phone results use cards. New compound indexes support scoped date/status/source paths; contains-text predicates deliberately remain bounded scans inside the selected company rather than pretending to be a full-text search index.

Status labels come from recorded documents, posted payment allocations, posted source credits, linked conversion and the company calendar. Overdue can show partial-payment progress; fully credited and paid are distinguished. The server uses the same precedence for filtering and display. No Sent, Void or other unsupported persisted state was invented. Quote/proforma approval is not labelled an immutable ledger posting.

**Reference visibility and VAT.** `presentation.layout.reference_visible` defaults true for backward compatibility. False hides a retained reference only in client-facing HTML/PDF; internal search/audit/business data is preserved and the choice follows the saved layout. A simple Apply configured VAT checkbox applies the existing company default TaxCode to all current lines. Per-line code selection and the exact server engine remain authoritative; this is not a second percentage calculator or a statutory tax-policy editor.

**Signing.** An administrator assigns an active company user to a signatory in Settings. Only that user, with documents.view and documents.post, can review and confirm the signature on a sales draft. The review hash binds draft revision, full proposed presentation/snapshot, current image bytes, representative and actor. Row locks serialize delegation revocation and signing. Explicit facsimile acknowledgement then finalises through `DocumentService::post`: quotes/proformas approve without journals; invoices post through the existing ledger. Actor, date/time, kind, representative, review hash and audit event persist with frozen output. Changes after review reject confirmation; a closed accounting period rolls back signing and posting together. Issued output cannot be re-signed or rewritten. Existing presentation names/images remain distinct from this authenticated signing confirmation. Legacy read-only reconstruction retains its visible warning and never requires authority to apply a new image or writes a false historical snapshot.

**Full/partial payment.** The invoice shortcut uses the invoice currency, prefills the exact remaining minor-unit balance and payment-date rate, and requires bank/cash, date and acknowledgement. Reference and internal note persist. The server locks the invoice and rejects stale balance, wrong type/status/company, foreign cash, over-allocation and closed periods. `PaymentService` creates the receipt/allocation/journal and handles carrying value and realised FX. No paid flag is manually set. A retry UUID remains stable until success, then rotates so successive partial receipts work in one session. The general Payments page retains cross-currency allocation functionality.

**Contacts.** Bounded company-owned editing shares the create form, preserves unrelated metadata and audits before/after values. Master edits do not rewrite issued customer/presentation snapshots. Customer/both cards start quote, proforma and invoice; supplier/both can start bills. The create route validates contact ownership and permitted type, then Studio prefills the selected contact, currency and usual payment days (including zero). No second contact is created.

**Transaction exports.** The quick income/expense register adds server filters and company-calendar shortcuts, 40-row pagination and XLSX/PDF downloads. Reports contain selected dates/filters, narration/reference, accounts/contact/project, original amounts/currency, saved rate and base totals. Currency groups remain separate. XLSX contains Transactions, Currency Summary and Report Scope sheets; every cell is explicitly text to stop spreadsheet formula execution and preserve exact long decimals. This intentional exact-text contract is explained in the workbook. PDF uses repeated item headers and page numbers. Creator display names require users.manage; original journal references require accounting.view. No profile emails, passwords, settings or metadata are exported. Limits: 5,000 XLSX / 500 PDF rows, with a request to narrow filters. A synthetic 5,000-row workbook was generated under a 128 MiB process cap; this is local capacity evidence, not hosted performance acceptance. The register shows original quick transactions; separate corrections/reversals are disclosed, not silently netted into cash flow or profit.

## Security and accounting review

All new routes remain under authenticated session/company/CSRF middleware and explicit permissions. Document reads/mutations validate company ownership server-side. Export requires both transactions.view and reports.export. Contact update cannot submit company IDs or arbitrary metadata. Signing cannot grant posting power or apply another user's confirmed signature. Payment uses invoice-derived currency/contact/allocations, server minor units and a stale-balance guard; idempotency middleware protects retries. No arbitrary HTML, CSS, URLs, upload parser, cloud service or executable backup input was added. Sensitive state changes are audited. Exports use private UUID temporary files and delete them after sending; error cleanup also removes partial output.

Independent review added seven edge-case tests and found a legacy signature-read permission regression and a UI retry-key issue; both were fixed and covered. No posted journal editing or direct prospective-document payment was introduced. M1 historical tax, rates, customer/company/image snapshots, sequences, source credits and period locks remain under full regression. All financial browser activity used synthetic SQLite fixtures; backend tests used disposable SQLite/MySQL test schemas. No real business posting, email, cloud mutation or production call was made.

## Schema and rollback

Two additive migrations: `2026_10_22_000700_document_search_indexes.php` adds three scoped document indexes; `2026_10_22_000700_document_signing.php` adds nullable signatory authorised-user FK, document signature-confirmation JSON and payment internal notes. No historic financial backfill or rate/tax rewrite. Only disposable test schemas and the dedicated `storage/app/studio-qa/acceptance.sqlite` fixture were migrated. The ordinary candidate database and `.env` were not changed.

For rollback, use the before-M2 source manifest/archive while preserving pre-existing owner changes and rebuild assets. After new data exists, prefer code rollback retaining additive columns; dropping columns loses confirmation/note evidence and requires an authorised matching database recovery plan. No production rollback operation was performed.

## Export capability inventory

| Function | PDF | Print | Share/download | XLSX | CSV | JSON / backup |
|---|---|---|---|---|---|---|
| Saved business documents | Yes, M1 retained | HTML print view; native dialog unverified | PDF download and Web Share fallback | No | No | No portable document backup |
| Unsaved sales Studio proof | Yes, explicit pagination proof | Saved output has print view | Open/download PDF proof | No | No | No |
| Management financial reports | Existing retained | Browser/PDF printing; native device unverified | Report downloads | Existing retained | Existing retained | No company backup |
| Quick income/expense history | **M2 yes** | Downloaded PDF can be printed; no dedicated print action | **M2 PDF/XLSX downloads**; no new native share action | **M2 yes** | No new CSV | No |
| Company/user portability and restore | Not delivered | Not applicable | No new package workflow | No | No | **Remaining E05–E09/E11** |

No Drive/Dropbox/OneDrive connector, full backup, restore/merge or raw ID import is claimed. Data portability is the next coherent priority.

## Help and responsive QA

Six exact tutorials/context hints added: document-search, document-status, document-signing, record-payment, contact-management, transaction-export. The Help Centre now has 19 topics; existing hover/focus/tap/Escape behaviour and the optional first-document tour remain. Help links do not grant endpoint permissions. All new complex delivered functions have a concise hint and exact-topic link.

Fresh evidence covers desktop 1440, tablet 768, phone 390 and narrow 320, plus touch contexts: contact add/edit/start; document search, signature preview/confirmation, partial/full allocation and output; transaction filtering and actual downloads. Browser acceptance files, screenshots, downloaded synthetic reports and exact counts are consolidated in `M2_HANDOFF.md`. No physical device, OS share sheet, printer, SMTP delivery or production behaviour is claimed.

PDF regression retains exact net NGN 720,000, VAT 54,000, total 774,000 and 70/30 stages 541,800/232,200, one-page output, identical browser/PDF fonts and printable bounds. The stable reference proof explicitly suppresses the synthetic runtime's mutable branding so it tests the same unbranded M1 layout. The 60-row proof remains five pages with all rows and repeating headers; issued-image preservation also has backend security coverage. A tall letterhead or extra signature content may legitimately increase page count.

## Remaining programme and limitations

47 IDs remain listed exactly in the register and handoff. No unfinished area was labelled implemented or externally blocked to reach zero. General TaxCode administration, secure backup/restore-preview, receipt/OCR intake, project actuals, aging/pipeline, role editing, financial enhancements, assets and statutory engine are not newly delivered. Current-law verification and qualified policy review are required before later statutory numerical activation. No new paid dependency, hosting project, account, resource or infrastructure was introduced.

The PHP test process uses 512 MiB because the combined XLSX/PDF regression peaks around 146 MiB; this is a runner-only setting. Application/hosting memory settings are unchanged. Existing host support/physical-device/legal/workbook gates remain separate from this source milestone. Compiled assets and private local runtimes are not evidence of deployment.
