# Current November release

The current deployed release is documented in [LIVE_DOCUMENT_RELEASE_2026-11-04.md](LIVE_DOCUMENT_RELEASE_2026-11-04.md). Read docs/handoff/NEXT_AGENT.md for BrowserOS Neo and private test-credential pointers. The earlier content below is historical.

# TSL Business final engineering handoff

22 October2026 · Candidate `FINAL-ENGINEERING-2026-10-22`

**ENGINEERING_COMPLETE_OWNER_RELEASE_GATES_PENDING**. This is a local review candidate. Production deployment and ordinary-owner database migration have not been authorised or performed.

## Request, source and preservation

Complete the existing application, preserve the accepted M1/M2/M3 work and original115-feature register, finish locally solvable engineering, test/fix/retest and produce one independently verified review ZIP. One primary agent performed implementation and a separate read-only review pass; no new agents or external development handoffs were required.

Branch `codex/master-integration`; HEAD `22c2950de432a30e1d0857352e6566424dc6edda`. The candidate remains uncommitted. No commit, merge, push, tag, deployment, production mutation, real email, financial-account connection or paid service was used. AI remained off for synthetic acceptance; extraction and accounting use deterministic rules.

The pre-campaign source preservation ZIP is `C:\Users\NTK\Projects\TSL-Nsikan\TSL_Business_Archive\2026-10-22\before-final-completion\source-baseline.zip`, SHA256 `2fb91dd9df41c9c39c1e7af72ace9244044cf003b658f18da521b0e1def6e641`. All857 intentional tracked deletions remain absent. Earlier accepted M1/M2/M3 archives and dependency manifests are unchanged; see `PRESERVATION_VERIFICATION.json`. Runtime credentials, databases, private storage, sessions, dependencies and owner configuration remain outside the review ZIP.

## Final feature reconciliation

Exactly **115 original IDs**: **87 implemented and verified**, **28 preserved stronger equivalents**, **0 externally blocked engineering IDs**, **0 remaining engineering IDs**. The original meanings/classifications and dated M1/M2/M3 outcomes are retained, with an appended final row for every original ID in `docs/PWA_RECONCILIATION_WORKING_2026-10-22.md`. Machine-readable outcomes are in `docs/evidence/2026-10-22-final/FEATURE_OUTCOMES.json`; every listed Help reference resolves to the current registry.

These counts describe supported local engineering. External owner release/use gates below do not imply an authorised production release. Safe equivalents deliberately protect posted records, authentication and private data rather than reproduce destructive local-PWA behavior.

## Verification

| Gate | Final local result | Evidence |
|---|---|---|
| SQLite full suite | PASS403 tests /5,057 assertions | checks/sqlite-final.log |
| MySQL full suite | PASS403 tests /5,057 assertions | checks/mysql-final.log |
| TypeScript + production Vite | PASS | checks/build-current.log |
| Scoped PHP/frontend formatting | PASS | checks/pint-verification.json; checks/prettier-verification.log |
| Composer + npm production audit | PASS0 advisories/vulnerabilities | checks/composer-production-audit.json; checks/npm-production-audit.json |
| Executable privacy/PWA/worker/UI contracts | PASS7 privacy tests,8 worker checks,53 shared UI assertions | checks/privacy-final.log; checks/worker-final.json; checks/pwa-management-final.log; checks/ui-contracts-final.log |
| Real browser acceptance | PASS95 recorded checks /10 harness outputs | BROWSER_ACCEPTANCE_INDEX.json |
| Responsive smoke | PASS13 routes x4 widths =52 observations; actual320 touch journeys also PASS | browser/smoke.json; daily/acceptance.json; transactions/results.json |
| Light/dark/accessibility/performance | PASS13 routes x2 themes, keyboard Help,200% form reflow, labels/targets/sampled contrast | browser/accessibility-performance/acceptance.json |
| PDF | PASS one-page reference,60 rows/five pages, repeated headers/print bounds, branding/signature proof | pdf/render-verification.json; pdf/branding-ui-checks.json |
| Actual export downloads | PASS XLSX sheets/rows/rates/native summaries and PDF filters/rows; desktop/tablet/390/320 | transactions/results.json |
| Source preservation | PASS400 captured verification files;857 original tracked absences; accepted archives/lockfiles unchanged | checks/final-tree-preflight.json; PRESERVATION_VERIFICATION.json |
| Package/secret/CRC/source comparison | See final sidecars, generated and independently checked after ZIP construction | hands-off to ChatGPT/FINAL/ |

Evidence root: `docs/evidence/2026-10-22-final/`. `ACCEPTANCE.json` is the final gate index. Browser assertions use a real isolated installed Chrome through Playwright and synthetic accounts; no personal browser profile or real customer data was used. Recorded browser checks include13 route-smoke entries and4 accessibility/performance checks, so they must not be presented as95 distinct user features. The52 responsive route/viewport observations are a separate coverage count. Targeted accessibility acceptance is not a full WCAG certification.

## Delivered behavior

**Sales and correction.** Quote and proforma approval creates no journal or receivable. Conversion retains source snapshots, lines, PO/reference, project and one active conversion link, and creates a numbered unposted Pending Approval invoice. Normal approval posts revenue/receivable once. The confirmed combined full-payment action uses the existing document/payment engines in one transaction. Partial and subsequent full receipts retain dated native amounts, rates, allocations and exact remaining kobo. Retry keys and revision checks reject double posting or stale review.

Unused unposted drafts/prospectives can be cancelled with permission/reason/audit. Numbers, lines and evidence remain; a cancelled converted invoice releases its source for another valid conversion. Posted records cannot be hard-deleted. Outstanding invoice/bill correction uses supported source credits; posted quick transactions use a dated exact reversing journal. Paid/allocated cash history is protected. **This is not a refund or credit-on-account engine**, and no destructive paid-invoice workaround is claimed.

**Portability and E08.** Existing authorised own-user, selected-user and company ZIP export/inspection remains. Formatv2 adds project, TaxCode and asset-policy/acquisition projections; v1 remains inspectable. Complete50-row mapping pages cover all supported source records, including those beyond the old200-record overview. Review source values, resolve actor/master/financial dependencies, select master/draft/historical mode, dry-run, acknowledge scope and type the target company name before execution. Default/unspecified choices skip existing data safely.

Execution uses finite adapters and current permissions; it never imports login/role/signing authority or arbitrary configuration. Operational drafts use normal document validation without restoring approval. Historical financial sources preserve recorded amounts/rates/tax/snapshots and original balanced journals through Migration Studio/JournalService; financial currency must match. Complete financial children/dependencies stay in one transactional unit. Current target state, package hash, mappings, actor and expiry bind the plan. Source provenance prevents duplicate replay or overwriting changed identities. Actual UI acceptance reviewed225 contacts and resumed a3-checkpoint import after reload; completed retry added nothing and posted zero journals. Downloadable inspection and import reports remain private.

Supported bounds are explicit:25MiB decoded execution index, connected financial units up to2,000 records, independent checkpoints and configured archive/record limits. Larger connected histories require narrower coherent export or a separately reviewed operator migration; they are never silently truncated. Existing records are not overwritten. Pending intake discussion/workflow state, internal comments and raw saved tax-calculation JSON are operator-recovery scope; approved business evidence travels with its supported records. A business portability archive is not a full server recovery backup.

**Intake/OCR.** Capture camera/image, PDF, DOCX, CSV, XLSX and XLS evidence into a private Review Inbox. Ten files,10MiB each/25MiB total,500 candidates per capture; structured workbooks are bounded to500 rows/40 columns/20,000 cells. Local Windows OCR and a configurable Tesseract adapter have no paid/network fallback. Scanned PDFs OCR page1 only; every remaining page requires human review. OCR confidence is unavailable and is never fabricated. Real local OCR misread one reference character in QA, demonstrating why review is mandatory.

DOCX archive/XML guards, non-executed spreadsheet formulas, Excel date conversion, deterministic header/debit/credit direction advice and company category defaults produce suggestions only. Bank transfers/loans/capital/settlements must use their proper workflows rather than be assumed income/expense. PDF text extraction runs in a separate credential-free CLI process with128MiB memory/30-second timeout and bounded decompression/nesting/text/pages; unreadable content falls back safely to retained-source manual review. Local raster/OCR tooling availability is an explicit host prerequisite for automated OCR.

Reviewers include/exclude/edit lines and extracted values, compare indexed vendor/reference and vendor/date/currency/amount/file-hash duplicate signals, acknowledge legitimate duplicates with a reason, save the current revision and explicitly create a vendor-bill, expense or income draft. Source amounts and line/tax totals must reconcile. Actual source bytes/checksums follow the draft. Normal posting remains a second authorised action and rechecks tax/period rules. Real seven-format acceptance yielded ten candidates; expense/income posting and dated correction were exercised through the interface.

**Projects/dashboard/team.** Projects now include customer, reference, description, manager, native budget/contract, explicit planning FX, dates, notes and controlled status transitions. Linked documents preserve projects through conversion. Actual revenue/cost/profit comes from posted source journals; cash collections and native invoicing remain labelled separately. Budget remaining/overrun, margin, collection ratio and deadlines are traceable; missing legacy planning FX is not guessed. Only unused draft projects may be deleted; financially used projects archive.

Dashboard cash currency groups remain distinct from base accrual, with top expense accounts, dated AR/AP/prospective totals, recent paging and finite permission-filtered activity. Private record comments/flags support audited review/resolution without changing money or appearing on customer outputs. Company custom roles enforce the actor's held-permission ceiling, protected owner/system roles and last active owner; unrelated company memberships are preserved. Profile recovery/password/session behavior remains secure, with independent accessible password visibility controls.

**Reports/classifications.** Native-currency aging uses inclusive buckets and dated payments/credits at the cutoff, including invoices currently paid; quotes/proformas and unposted sources are excluded. Open prospective pipeline shows age/validity/conversion without becoming revenue. Cash operating result, total cash movement and accrual results have explicit different meanings, exclusions and reconciliation/coverage warnings. Equity opening/movements/period-profit reconciles to closing balance sheet. Notes partition revenue, direct/staff/operating costs, PPE/other assets, liabilities and equity, including accumulated unclosed earnings; permitted account drilldowns page posted lines. Date presets retain flexible explicit periods. New-work classification defaults snapshot existing company accounts and do not reclassify history.

F11 retains its original meaning: idempotent legacy ledger backfill. Missing-source-journal discrepancies lead to the established source-hashed, mapped, balanced Migration Studio review/import. No app-load backfill or automatic reposting was introduced.

**Assets and statutory reports.** Versioned asset-class policies and native/base acquisition snapshots support a new cash purchase with retry protection, an exact existing capitalisation-line link without double posting, or explicit unposted opening register. New opening assets must link recorded capitalisation before depreciation/disposal. The existing exact full-month catch-up depreciation engine remains. Archive/reactivate and balanced disposal/retirement preserve original cost/depreciation; disposal cash proceeds classify as investing cash flow.

Ordinary TaxCodes have authorised rate/use/date/active/version/default management; historical document tax snapshots remain unchanged. Statutory calculations use the official-source effective-dated `NG-CIT-2026-10-22-v1` policy, reviewed NGN facts, transparent adjustments/loss/allowance schedules, current applicable levy/exemption/floor treatment, and reproducible saved rules/inputs/ledger fingerprints. Calculation retry with changed reviewed inputs is rejected. No tax journal, payment, filing or professional tax certification is created. Central reviewed policy versions replace unrestricted staff rate editing. Only the supported ordinary Nigerian resident single-trade scope wholly within its effective period is activated; specialist/MNE/incentive/insurance/petroleum/free-zone/cross-regime computations require their own verified rules. See `docs/STATUTORY_SOURCE_EVIDENCE_2026-10-22.md` for source dates, conflicts and authority.

**PWA/Help/Settings.** Public worker `public-v5` caches only approved public icons/scripts/styles/offline HTML. Private financial/auth/JSON/download responses never become offline cache, and financial writes are not queued. Offline navigation shows a generic503 shell and reconnect action. Actual waiting update, explicit reload confirmation, cache inspection, logout/back, company switching and second-account isolation passed in one browser.55 Help topics retain the original tutorials plus exact new workflow articles, hover/focus/tap controls and permission-aware screen links. Settings reaches roles, classifications/TaxCodes, document controls, assets, statutory reports, projects, intake and portability. Routine business work does not require operator code; a law change appropriately requires a reviewed policy version.

## Security, performance and migration impact

See `docs/FINAL_READ_ONLY_REVIEW_2026-10-22.md` for the separate source review pass and repaired findings. Private artifacts require current actor/company/permission and integrity checks; hashes are integrity evidence, not archive authenticity or malware certification. Known-secret and private-key-marker scanning has a documented finite scope. Passwords, keys, tokens, cookies and actual databases never enter the review package.

Pagination, indexed candidate fingerprints, bounded extraction/archive/restore work and route-level Vite splitting remain.26 read-only local light/dark requests measured median923ms/max1270ms TTFB on the synthetic loopback PHP runtime; these are not hosted/mobile-network benchmarks. The runner uses512MiB for cumulative full-suite tests; this does not change the web PHP memory policy.

Seven additive campaign migrations follow the accepted M3 migration:000900 cancellation permission;001000 controlled restore review/provenance/checkpoints;001100 project/collaboration/role controls;001200 correction permission;001300 source intake;001400 asset/tax policy history;001500 intake duplicate indexes. SQLite and isolated MySQL test execution verifies the migration chain. **No campaign migration ran against the ordinary owner/candidate database.** Its existing configuration is retained, so later normal-runtime use requires an authorised schema upgrade; the verified synthetic preview is `http://127.0.0.1:8024` with isolated database/private files. Old fixture runtimes are not final-candidate evidence.

## Owner release gates and recovery

1. Review/authorise a specific hosted release. Confirm the actual Hostinger PHP/extensions, MySQL schema/migration ledger, private storage, HTTPS/document-root/access rules, mail/scheduler and resource limits. Configure a trusted PHP CLI for isolated PDF extraction and available raster/OCR tools; automated hosted OCR is not verified. No live SMTP or real message was sent.
2. Preserve and verify a coordinated operator backup of the actual database, private files and protected configuration before upgrading. The review ZIP excludes those items and is not a disaster-recovery backup. Use forward repairs or coordinated recovery after data exists; do not casually run migration rollback or restore historical source over active records.
3. Qualified review of the actual company's statutory facts, scope, relief/carry balances and any later law/order precedes filing/use. The engine's local arithmetic/source tests are not professional tax acceptance.
4. Supply the authentic historical management workbook for source-to-ledger owner-data acceptance. Synthetic fixtures and older reports do not prove that workbook's import or reconciliation.
5. Test physical Android/iOS camera capture, OS installation/native sharing, device/accessibility behavior and realistic network/performance. Browser capability/download fallbacks are implemented; physical-device proof is not fabricated.
6. After explicit deployment authorisation, perform hosted migration/recovery checks, production smoke/UAT and live acceptance of the affected journeys. Production completion requires that separate authorised deployment and live verification.

No paid infrastructure, billing, canonical resource recreation or third-party accounting authority was introduced. Recover the code baseline from the preserved source ZIP if needed, retain current work/private files first, and use the separate coordinated operator backup for data recovery. The accepted M1/M2/M3 archives remain intact for provenance, not automatic rollback over current data.

## Review package

`hands-off to ChatGPT/FINAL/TSL_Business_FINAL_ENGINEERING_REVIEW_2026-10-22.zip` contains current source, matching built frontend, migrations, tests, concise project/reference docs, retained dated handoffs, final115-feature outcomes and intentional synthetic evidence. It excludes nested/superseded ZIPs, runtime/private files, credentials, databases, Git internals, vendor and node_modules. Dependencies install from the unchanged lockfiles.

Alongside it: SHA256 sidecar, source manifest, change/deletion inventory, working-tree status, secret scan, scope report, archive CRC/source checks and independent fresh-process current-tree verification. The archive hash and counts live in those sidecars to avoid a circular hash inside the ZIP. Independent verification rehashes every packaged file against the active tree, resolves built-manifest assets, checks all115 IDs and all857 intentional absences. No release action follows automatically from successful verification.
