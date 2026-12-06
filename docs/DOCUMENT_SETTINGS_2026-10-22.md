# Document control centre — 22 October 2026

## Scope and status

Implemented locally: a company-scoped control centre at `/admin/settings/documents`, linked from existing Settings. This extends the existing settings, Company, BankAccount, Signatory, NumberSequence and private-file architecture. It introduces no external service or subscription. Production deployment and production migration are **NOT AUTHORIZED**.

Sections:

- **Company & branding:** editable display/legal identity, contact/address, TIN and VAT registration; link to the existing logo manager; separate private header artwork.
- **Documents & templates:** shared document defaults, versioned named layouts, ordered/visible columns and sections, constrained custom columns, alignment and accent colour; payment presets and custom percentage stages; default bank and signatory selection; VAT code, due days, customer notes and terms.
- **Currencies & exchange rates:** enabled supported two-decimal currencies, exact manual rates and effective-date history. “Revise” prefills a new history entry. Earlier entries remain unchanged.
- **Bank accounts:** reuse existing banking/ledger entities, manage client-facing details and active state. The existing functional-currency banking invariant remains enforced. Foreign-currency bank reconciliation/accounts are outside this milestone.
- **Signatories:** existing reusable entities, active state, names/offices, optional private image uploads with explicit display-authorisation acknowledgement. The UI distinguishes image reproduction from actual electronic signing or approval.
- **Document numbering:** manage unreserved format and move the next number forward. Reserved series keep prefix/padding; existing documents are never renamed.

## Data and rendering contract

`DocumentSettingsService::defaults(companyId)` returns `presentation`, `template_id`, `payment_terms`, `bank_account_ids`, `signatory_ids`, `due_days`, `terms`, `notes`, `default_tax_code_id` and `currency`. The existing `SettingService` stores these under `document_defaults` in the `documents` group. Supported enabled currencies use `document_enabled_currencies`.

Presentation and payment terms are validated by the common `DocumentPresentationService`, avoiding a second schema or accounting engine. Selected references must belong to the selected company and be active. Missing or inactive default masters are omitted from new-draft defaults and surfaced through `options().defaultWarnings`; reads never rewrite old documents or stored history. The administrator can review and save the refreshed defaults.

`resolveRate(companyId, currency, date)` returns exactly `1.00000000` for the functional currency. Foreign currencies resolve the latest active rate effective on or before the document date, with the newest row winning a same-date tie. It returns null where no applicable rate is available. Changing defaults does not update any existing document, transaction or ledger row.

`options(companyId)` supplies document-safe bank/signatory choices, active template revisions, enabled currencies, rate history and defaults. It excludes raw signature/letterhead paths and ledger-account details from the client-document options. The administrator page separately receives ledger links for authorised bank management.

## Migration

`2026_10_22_000600_document_studio.php` adds nullable customer/presentation/snapshot JSON to `business_documents` and nullable conversion linkage with a company/source uniqueness constraint. It creates `document_templates` and `currency_rates`. No historical document is destroyed, inferred, renumbered or automatically finalised. Existing rows remain valid without snapshots; the document renderer separately reports the limits of reconstructed legacy presentation.

After independent acceptance, a separately authorised operator should preserve a full verified database/private-storage backup, run the normal migration procedure against the intended deployment and verify the migration ledger. This task has not run migrations against the existing local runtime or production database.

## Security, preservation and rollback

All settings mutations require `settings.manage`. Controllers derive company ownership from the authenticated selected-company context, never from submitted company IDs. Referenced bank accounts, signatories, templates, tax and ledger accounts are checked against it. Significant settings, rate, branding and numbering mutations record audit events. Private image reads require current company ownership plus document-view or settings permission, and use private/no-store responses.

Letterhead and signature uploads use MIME/content/dimension checks, UUID filenames and local private storage. SVG, executable payloads and arbitrary paths are rejected. Raw image paths never enter options. Existing issued documents depend on the document backend’s validated image-byte snapshots, preserving output across subsequent branding changes. Prior private artwork is retained so administrative changes do not destructively erase those files; controlled retention/cleanup is a future operational concern.

Application rollback can restore the preserved source candidate without deleting the additive schema. **Do not blindly run migration rollback after using the Studio:** dropping the new columns/tables would discard snapshots, templates and rate history. Restore the complete verified database/storage backup when a data rollback is required and authorised. Never reset the database as part of routine deployment.

## Verification

`php artisan test --compact --filter=DocumentSettingsTest --no-ansi` exercises permissions, tenant/reference isolation, identity/base-currency protection, persisted layout/payment/bank/signatory defaults, versioned templates, hostile schemas, exact effective-dated rate resolution, historical document-rate preservation, currency validation, bank ledger preservation, private uploads and ownership, signature acknowledgement, inactive defaults and forward-only numbering. Exact final counts are recorded in the consolidated implementation report.

`npm run typecheck` checks the complete application. Browser/device and PDF parity evidence belongs to the consolidated milestone QA; source inspection and these tests alone are not production or physical-device acceptance.
