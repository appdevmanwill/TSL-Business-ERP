# Document Studio implementation checkpoint

Scope: local implementation and review only. No deployment or live financial operations authorised.

## Reconciled baseline

- Canonical current working directory, including all pre-existing uncommitted hosting/cleanup changes, is the implementation base; do not restore old archives over it.
- Git HEAD: `22c2950de432a30e1d0857352e6566424dc6edda`, branch `codex/master-integration`.
- Complete PWA inspection and 115-feature reconciliation retained in `PWA_RECONCILIATION_WORKING_2026-10-22.md` before substantial coding.
- Baseline: PHPUnit 140 tests / 1,621 assertions PASS (SQLite in memory).
- Preserved source: sibling `TSL_Business_Archive/2026-10-22/before-document-studio/source-baseline.zip`, SHA-256 `24d653575563c5c40eb1cf7ec0b965a90a48139797fe0541084d322c73f550f1`; manifest records source bytes and original dirty status. Existing local environment/databases/assets remain in place.

## Coherent milestone

1. Extend existing document calculation/posting services with pure preview calculation, draft editing, customer snapshots and manual contact capture, immutable presentation snapshots, safe duplication and quote/proforma conversion into an invoice draft.
2. Reuse company, bank, signatory, number sequence and SettingService entities; add normalised templates/manual rate history and Settings controls. Preserve base-currency and posted-rate invariants.
3. Render browser preview and PDF from the same escaped Blade view, exact server totals and constrained schema; include selected bank/signatories, branding, tax identity, payment stages, amount in words and controlled custom columns.
4. Provide sales Document Studio with phone cards, efficient desktop editor, deterministic server preview, selection/default controls and accessible contextual help. Preserve specialised credit-note provenance flows.
5. Add searchable deep-linked Help and optional dismissible user-scoped walkthroughs.
6. Test financial/tenant/permission/snapshot/rate/export boundaries, build, visually verify desktop/tablet/phone using synthetic isolated local data, then package a secret-free review archive with checksum.

## Boundaries and acceptance

Financial calculations remain exact integer minor units in existing Money/DocumentService. Quotes/proformas must not post journals; invoice conversion must not post automatically. Draft preview must not consume document numbers or create contacts. Issued documents must not read changed master data for their archived presentation. Legacy documents without a historical snapshot must be identified honestly. No browser financial caching or external API dependency is introduced. No paid resources are required.

Feature completion is assessed from working UI, backend validation/permissions, tests and applicable visual evidence; remaining programme gaps stay in the matrix rather than being claimed complete.

## Work routing

Codex retains accounting architecture, tenant/security and snapshot work; bounded parallel agents own document backend/rendering, Settings, and Help. The current inherited session model is used without claiming verified external OpenCode/Antigravity provider availability. Local implementation is independently checked through regression and interface evidence; a later self-review is not described as an independent external audit.

## Recovery

Restore only selected changed source files from the preserved baseline after saving newer user work. Do not reset Git, restore an old environment, overwrite databases or reseed existing data. New migrations are additive and must be run only against an explicitly authorised database; local UI QA uses a new disposable SQLite database. Before any later authorised hosting update, preserve the deployed source/database/private files and apply normal migration/rollback gates.
