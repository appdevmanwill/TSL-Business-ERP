# TSL document revisions — live release completion

Candidate: **2026.11.03-documents.3**. Hosted release: **documents3-20261104T124344Z**.
Target: https://playfutures.eu.org. Status: **VERIFIED — deployed to the authorized temporary preview, database updated, bounded live acceptance passed**.

## Delivered

Header artwork alignment supports left/centre/right in Studio and Document Control, including templates and PDF output. The fixed document type is at the right of the customer row; the entered title is centred above the items. Approved final output omits draft wording and Pending Signature, while retaining the mandatory Acceptance/authorised-signature line. Draft copies retain Pending Signature. Explicit authorized signing alone adds signer/image/time; signature size remains 2.62 × 1.06 cm.

Approved unsigned documents can be revised by their creator. Signed-origin documents require active signing delegation. Revision archives the previous state and PDF, retains identity, clears current approval/signature and requires fresh approval. Approve, Sign, Post and Record Payment remain separate. Ledger/payment calculations are unchanged. Posted/paid documents retain the existing correction workflow.

## Exact verification

| Gate | Result |
|---|---|
| Full SQLite suite | PASS — 492 tests / 6,270 assertions |
| Full isolated MySQL suite | PASS — 492 tests / 6,268 assertions |
| Separate-process MySQL concurrency | PASS — 7 scenarios |
| Local browser campaign | PASS — 62 checks |
| Local PDFs | PASS — 44 PDFs / 49 pages |
| TypeScript/Vite, Pint, syntax | PASS — 80 manifest entries / 83 assets; 29 syntax checks |
| New clean extraction | PASS — both original archives; fresh SQLite boot/migrate/repeat, 163 routes, views and HTTP login |
| Clean frontend rebuild | PASS — 84 byte-identical files including manifest |
| Live deployed parity | PASS — 7,420 files |
| Live Neo routes/layout | PASS — 45 observations: 26 desktop, 19 phone; widths 1280/390/320 |
| Live authentication/permissions | PASS — 2 logins; 7 client denials; 5 private-path denials |
| Live HTTP downloads | PASS — 9 PDFs / 12 pages and 2 XLSX files |
| Hosted synthetic revision probe | PASS — 9 checks; transaction fully rolled back; 2 additional PDFs / 2 pages |
| Live UI workflows | PASS — explicit owner signing, signed revision/archive; client revise/edit/save/reapprove; signature controls and alignment |
| Visual live inspection | PASS — two Neo screen-media PDF captures (desktop/mobile), plus final document PDFs |
| Original-data preservation | PASS — 998 original rows / 70 original tables; all fields of 6 original users; 4 durable files |

Local full suites were completed on 3 November and their source/evidence hashes revalidated before packaging. No product code changed during release. Release-only tooling, handoff documentation and credential exclusions were added. Final review ZIP extraction/checksums are recorded separately alongside its immutable archive.

## Database and hosting

One additive migration applied: `2026_11_03_000100_document_revisions`; ledger 20 → 21. Existing documents default to revision 1. Repeat migration was a no-op. Maintenance/debug are off; AI remains off. Pre-fence PHP worker generations retired naturally; zero other database connections remained before final snapshots. Verified private SQL gzip, webroot tar and environment backups exist on the host and locally. Decompression/inventory/checksums passed; a full database restore rehearsal was not performed.

Local rollback directory: `C:\Users\NTK\Projects\TSL-Nsikan\TSL Business Private Demo\documents.3\documents3-20261104T124344Z`. Remote rollback is the sibling `.tsl-releases/documents3-20261104T124344Z/rollback/` outside public_html. Never restore old SQL over new activity or use unguarded old code after revisions exist. The revision migration deliberately refuses destructive down migration.

Original rows and files remain exact. Explicitly authorized additions are two preview test accounts, synthetic company ID 5, its documents/recovery/history/settings and owner memberships in existing companies. No QA financial journal or payment was posted. Only the new owner ID 8 was added to platform administrator configuration; every other environment setting remains unchanged.

## Test access and continuity

The old PDF account names are absent from this database. The owner explicitly authorized replacement superadmin/client accounts and retaining their credentials in `files/`. Use `files/TSL_Business_CURRENT_TEST_CREDENTIALS.json` and `files/TSL_Business_CURRENT_TEST_LOGIN_GUIDE.md` with BrowserOS Neo. Both are Git-ignored and excluded from all release/review packages. Never copy these temporary-preview accounts to permanent production. No passwords or tokens are included here.

## Limits and deferred work

Full business-data ZIP portability of revised history remains explicitly deferred. Such exports safely reject unsupported history; complete database backups retain it. Native Neo screenshot capture timed out; Neo screen-media PDF captures were used and visually checked. Neo refuses offline network emulation: current worker activation, public cache contents and privacy passed, but a real offline navigation and physical-device install were not retested. No email delivery, payment execution, production business restore or permanent-host rollout is claimed. Final business signoff remains with the owner.

## Identity

Deployment ZIP SHA256: `e78b87825004d0512a8b91ea5d5a16054a851bc33ce7e33ffd741c1a28cfd81e`.
Git: `codex/master-integration`, base/HEAD `22c2950de432a30e1d0857352e6566424dc6edda`, intentionally dirty; no commit, push or reset. Earlier documents.2 and predeployment documents.3 ZIPs retain their original bytes/checksums.

Current evidence: `WORKING/releases/documents.3/`; local campaign: `WORKING/document-revisions-2026-11-03/CHECKS.json` and `WORKING/EVIDENCE/2026-11-03-document-revisions/`.
