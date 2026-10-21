"""Publish factual current reports only after final acceptance is complete."""
from pathlib import Path
import hashlib
import json
import re
import subprocess

folder = Path(__file__).resolve().parent
root = folder.parents[2]
h = root / 'hands-off to ChatGPT'
read = lambda p: json.loads(p.read_text(encoding='utf-8-sig'))
checks = read(folder / 'checks.json')
assert len(checks) == 14 and all(row['exit_code'] == 0 for row in checks)
revision = checks[0]['source_revision']
assert all(row['source_revision'] == revision for row in checks)
assert not subprocess.check_output(['git', 'diff', revision, '--name-only', '--', '.', ':!hands-off to ChatGPT'], cwd=root).strip()
browser = read(folder / 'browser/results.json')
financial = read(folder / 'financial-browser/results.json')
privacy = read(folder / 'privacy/privacy-results.json')
assert browser['status'] == 'PASS' and browser['commit'] == revision
assert all(item['status'] == 'PASS' for item in financial['checks']) and financial['commit'] == revision
assert privacy['status'] == 'PASS' and privacy['source_revision'] == revision
plain = re.sub(r'\x1b\[[0-?]*[ -/]*[@-~]', '', (folder / 'sqlite.log').read_text(encoding='utf-8-sig'))
tests, assertions = map(int, re.search(r'Tests:\s+(\d+) passed \((\d+) assertions\)', plain).groups())
assert f'OK ({tests} tests, {assertions} assertions)' in (folder / 'mysql.log').read_text(encoding='utf-8-sig')
shots = sum(len(list((folder / directory).glob('*.png'))) for directory in ['browser', 'financial-browser', 'privacy'])
manifest_sha = hashlib.sha256((root / 'public/build/manifest.json').read_bytes()).hexdigest()
texts = {
'STATUS.md': f'''# TSL Business owner preview — 21 October 2026

**OWNER VISUAL REVIEW: GO. Production: NO-GO / not authorized.** The real existing Laravel application is serving at **http://127.0.0.1:8017/login** on this Windows computer. It is not a public URL. Open it in Chrome and follow `PREVIEW_ACCESS.md` to choose/retrieve the private synthetic demo password. Username: **synthetic-preview-owner**. Select **Synthetic Owner Preview Business** for sample books; all demo records are synthetic.

Tested application revision: `{revision}`, branch `codex/master-integration`. Source/history, the approved UI integration, deterministic accounting and previous verified candidates are preserved. The current compact review package is `TSL_Business_PREVIEW_REVIEW_2026-10-21.zip` plus `.zip.sha256`. `HANDOFF_TO_CHATGPT_INDEX.md` identifies exactly what to upload.

Completed: selected-company logo/fallback linked to a fresh dashboard visit; full readable desktop sidebar and accessible tablet/mobile drawer; one account dropdown with Profile, applicable Settings, mode switch and Sign Out; Escape/outside-click/focus handling; private permission-gated raster logo upload/removal; protected local preview access and reproducible start/stop; safe hash-verified archiving. No new tax or financial calculation was introduced. AI remains off and paid fallback false.

Final execution: **{tests} tests / {assertions} assertions on each SQLite and isolated MySQL**, Composer checks/audit, TypeScript/build, ledger/PWA/privacy/UI contracts PASS. Real isolated Chrome: **{len(browser['checks'])} preview checks, {len(financial['checks'])} financial flows and {len(privacy['checks'])} privacy flows PASS** on the same source/build. Named evidence, screenshots, failed/superseded attempts and limitations are in `TEST_RESULTS.md` and `evidence/preview-2026-10-21/`.

Remaining external inputs are consolidated in `OWNER_INPUTS_REQUIRED.md`: authentic FY2023 workbook/approved figures, qualified Nigerian tax scope/signoff, named authorized Hostinger staging/access/operations inputs and optional explicitly budgeted live AI configuration if offered. None blocks local visual inspection. No production, DNS, billing, external AI or SMTP action occurred.

Automatic approval review blocked a direct Chrome process launch without a specific reason. The supported browser connector successfully opened the real login page; use the URL above in your own browser. No personal-profile or alternate process-launch workaround was used.
''',
'CHANGES.md': f'''# Preview correction changes — 21 October 2026

Base: `2cddd436514f6cd1864f62444a4df8a9a4055744`; tested final application: `{revision}`. Recovery ref: `codex/pre-preview-20261021`. Original UI merge `3bff9381c60a6bea7eb5c1be721e7986e11156c6` and Tax correction `3799fc4847a26f4173c98856434c6a4a13dab151` remain ancestors. No reset, push, tag or deployment.

- `resources/js/Layouts/AppLayout.tsx`, `resources/css/app.css`: company brand/home link with real same-page refresh; private logo or name fallback; readable desktop navigation and tablet/phone drawer with inert background/focus trap; one account dropdown, applicable Settings link, Escape/outside/focus/navigation closure. The mobile bottom bar is hidden while the drawer is open, preserving the last Settings item. Mode control consolidated into the dropdown; theme/company/permissions retained.
- `resources/js/Pages/Admin/Settings.tsx`, `resources/js/types/index.ts`: real logo form and controlled `logo_url` contract. Native file input resets after success; no remote URL or private path is displayed.
- `app/Http/Controllers/CompanyLogoController.php`, `app/Models/Company.php`, `app/Http/Middleware/HandleInertiaRequests.php`, `app/Http/Controllers/AdminController.php`, `routes/web.php`, `tests/Feature/CompanyLogoTest.php`: current-company private PNG/JPEG/WebP upload/serve/remove, settings permission, 2 MiB/2048px limits, MIME verification, no-store/nosniff, managed-path bounds, audit and opaque version URL. Prior arbitrary/legacy files are not exposed or deleted. Replacement version prevents a stale decoded logo; tests cover tenant/MIME/size/path/permissions and replacement.
- `scripts/preview.ps1`, `scripts/preview_access.php`: local-only, guarded, idempotent synthetic owner access; random private credentials protected by Windows ACL; interactive SecureString/stdin password change; verified listener identity and existing-datadir reuse. No database initialization, real-user reset, fixed demo password or credentials in arguments/logs.
- `scripts/prepare_preview_acceptance.php`, `scripts/browser_preview_acceptance.mjs`: guarded synthetic read-only-role/second-company fixtures and real browser acceptance. Default MySQL driver/schema/host/port and AI-off/unpaid policy are mandatory. Demo fixtures are retained privately for inspection.
- `scripts/browser_financial_acceptance.mjs`, `scripts/pwa_privacy_acceptance.mjs`, `scripts/service_worker_test.mjs`: fixed preview evidence destinations selected by `TSL_PREVIEW_ACCEPTANCE=1`; original test behavior preserved and earlier evidence not overwritten.
- Superseded input instructions and handoffs/packages are archived with before/after hashes; current input documents remain directly in `files/`. See `CLEANUP_REPORT.md` for exact recovery paths. Current reports replace the active index; previous report bytes remain in `history/pre-preview-20261021/`.

Financial posting/tax/FX/migration services and their rules are unchanged. The synthetic preview books were created through existing deterministic services. Logo data is private, not part of public attachment storage. Prepared AI code remains optional; no provider calls or Agent execution. Original/Tax-copy ZIP bytes and rollback refs are retained. Recover source in a separate worktree; do not overwrite current source from an old ZIP or roll back ledger data.
''',
'TEST_RESULTS.md': f'''# Final owner-preview acceptance — 21 October 2026

Tested source `{revision}`; build manifest SHA-256 `{manifest_sha}`. PHP 8.4.24 (64-bit), isolated MySQL 8.4 at 127.0.0.1:33316, Laravel 13, Chrome {browser['browser']}, AI_MODE off. Exact commands, timestamps, exits and log hashes are `evidence/preview-2026-10-21/checks.json`.

| Executed check | Final result |
|---|---|
| Composer strict validate / locked production platform / audit | PASS, exit 0; development Composer age warning retained; no dependency update |
| npm typecheck / production build | PASS, exit 0; unchanged genuine lockfiles |
| Full Laravel SQLite `:memory:` | **{tests} tests / {assertions} assertions PASS** |
| Full guarded MySQL `tsl_business_tests` | **{tests} tests / {assertions} assertions PASS** |
| Pure ledger invariants / SW policy / privacy-boundary / UI contracts | PASS; 6 worker checks, 7 boundary tests, 20 money/status/plain-text assertions |
| Real preview Chrome | **{len(browser['checks'])} checks PASS**; actual login/company, brand navigation/fresh dashboard, profile/settings, logo upload/replacement, mode/theme, focus/Escape/outside, 1440/768/390 drawer/overflow, limited permissions and logout |
| Real financial Chrome | **{len(financial['checks'])} flows PASS**, real synthetic Laravel/MySQL writes with AI off; VAT income/expense, actual validation/no write, documents/credits/partial/full/FX allocations, exact retries and reversal |
| Real privacy Chrome | **{len(privacy['checks'])} flows PASS**; public-only cache, private no-store, encrypted history, same-/cross-tab logout/offline/account/company isolation and no offline financial POST queue/replay |
| Secure preview access regression | **15 checks PASS**; owner/SYSTEM-only ACL, idempotency, invalid input/configuration/unknown process refusal; no credential export |

Build finished before final database/browser execution. Every final command is tied to the same source revision. All three browser suites use clean isolated Chrome, real local server and disposable synthetic records, not HTTP-200-only acceptance or mocked props. Final screenshot count: **{shots}**. Suite JSONs retain beginning/end source/build identities, named outcomes and page/console/network findings. Visual inspection scope is recorded separately. No personal profile was used.

The preliminary pre-freeze batch was superseded after independent review identified stale logo replacement, same-file input reset and a default-driver fixture guard. Its completed logs are retained under `attempt-before-final-freeze/`. A cancellation helper initially looped on an empty child list; only that owned helper and the preliminary runner/children were stopped by verified process identity. Web/MySQL servers and their data were retained. The complete final batch above supersedes preliminary counts. The first delegated branding test's session-fixture failures are retained in backend-review; the final full suites include the corrected tests. No failure is hidden behind smoke-test counts.

Further superseded evidence is retained: `attempt-image-ready/` records a harness image-readiness failure corrected by waiting for actual image decoding. Its leftover failure screenshot was archived there during final provenance review; it is excluded from the final screenshot count and compact ZIP. `evidence-correction.json` records the unchanged source/tests and preserved earlier capsule. `attempt-drawer-overlay/` passed its automated checks, but visual inspection found the phone bottom bar overlapping the drawer. The final source hides that bar while the drawer is open, explicitly tests its hidden state, and has fresh final desktop/tablet/phone visual evidence in `visual-review.json`. Earlier passing counts do not override that visual finding.

Prior broad integration and Tax-copy evidence retains its original revisions in archived candidates and `evidence/post-integration/` / `evidence/tax-copy-2026-10-21/`; it is not relabelled as new execution. Separate-process concurrency and DB/private-file restore were not repeated: no posting, allocation, lock, import or storage-backup logic changed. New branding storage and tenant boundaries have fresh framework/browser coverage. Non-disruptive runtime Status/Start and final health are recorded in runtime-verification.json. Stop/cold restart and actual interactive password replacement were not executed while the owner preview remained available; refusal branches/ACL/idempotency were tested and operational code reviewed. No customer books, authentic FY2023 workbook, legal signoff, live AI, hosted SMTP/queue/cron/MariaDB/restore or production acceptance is claimed.

Package verification checks every source/build/evidence byte, CRC, unsafe/private paths, known generated secrets and preserved rollback ZIP hashes. This is bounded artifact/security evidence, not penetration/legal/production certification.
''',
'VISUAL_REVIEW_INDEX.md': '''# Owner visual review index — 21 October 2026

Open http://127.0.0.1:8017/login and use `PREVIEW_ACCESS.md`. The page is a real local application, not a screenshot prototype or remotely accessible deployment. All sample company/customer/supplier/ledger content is synthetic.

| Requested interaction | Implemented evidence |
|---|---|
| Selected-company logo/fallback and clickable home | browser/desktop-dashboard.png; browser/company-branding-settings.png; real dashboard refresh and versioned replacement checks |
| Full desktop sidebar and one account control | browser/desktop-dashboard.png; browser/desktop-account-dropdown.png; browser/account-1440.png |
| Profile/edit/settings, single mode switch and themes | browser/profile.png; real profile/theme/settings/mode actions in browser/results.json |
| Readable tablet/phone drawer and focus behavior | browser/drawer-768.png; browser/drawer-390.png; browser/account-768.png; browser/account-390.png |
| AI-off real financial operations | financial-browser/*.png and results.json; ledger assertions and actual posted documents/allocations |
| Offline/logout/account/company privacy | privacy/*.png and privacy-results.json; cache-inventory.json |

All paths are under `evidence/preview-2026-10-21/`. Screenshot byte hashes and named checks are in the respective JSONs. Screenshots are evidence of executed local states, not hosted certification. The live owner browser may have a different viewport/theme.

One outstanding design-decision list: **none required to complete this bounded request.** The owner may choose their actual logo/branding after inspection. Deferred product features remain labelled; no general redesign, extra avatar or simulated financial action was added. Physical-device/Safari and comprehensive accessibility certification remain outside local Chrome scope. Optional later review: Antigravity IDE, Gemini 3.8 Flash with High thinking if available, one read-only complete UI walkthrough against this frozen candidate; return with named findings/screenshots. No reimplementation or autonomous source changes are requested.
''',
'BLOCKERS.md': '''# Remaining acceptance gates — 21 October 2026

**Local owner visual review: GO. Production: NO-GO / not authorized.** No software blocker remains for the bounded preview/navigation request. Tax wording defect is resolved; logo/dropdown/drawer/access corrections have final local evidence.

`OWNER_INPUTS_REQUIRED.md` is the single consolidated owner-input list: authentic FY2023 workbook/provenance/approved values, qualified Nigerian tax scope/signoff, named authorized Hostinger staging/plan/access/operations inputs, optional explicitly budgeted live AI endpoint/credentials/data scope if offered. Keep AI off if the optional provider gate is deferred. These inputs do not prevent local synthetic visual review.

Actual hosted PHP/extensions/MariaDB/HTTPS/SMTP/queue/cron/private-storage/restore remain NOT VERIFIED. The exact lock needs compatible 64-bit PHP >=8.4.1 within all pinned constraints. No live service, paid provider or deployment is authorized.

Direct shell launch of Chrome was automatically rejected with no specific reason; the supported browser connector opened the real login page, and the owner can open the URL manually. This is not an application startup failure. No alternate process-launch bypass was attempted. No Gemini escalation is needed because no reproduced unresolved implementation blocker remains.
''',
'HANDOFF_TO_CHATGPT_INDEX.md': '''# Exactly what to upload to ChatGPT

Upload these **two files only** from this directory:

1. `TSL_Business_PREVIEW_REVIEW_2026-10-21.zip`
2. `TSL_Business_PREVIEW_REVIEW_2026-10-21.zip.sha256`

The compact ZIP contains current source/build, current reports, exact final test logs and selected synthetic browser screenshots/evidence. Start inside it at `hands-off to ChatGPT/STATUS.md`, `PREVIEW_ACCESS.md`, `CHANGES.md`, `TEST_RESULTS.md`, `VISUAL_REVIEW_INDEX.md`, `BLOCKERS.md` and `CLEANUP_REPORT.md`. Source revision/hashes and machine-readable acceptance are included.

Do not upload `.env`, private demo access JSON, database dumps, actual workbook/private attachments, dependency directories or browser profiles. Prior release ZIPs/checksums and old handoffs are preserved under `history/pre-preview-20261021/`; they are rollback/reference, not extra uploads. Original broader evidence remains local with historical provenance and is not duplicated massively in the compact package.

Owner preview: http://127.0.0.1:8017/login on this Windows computer. Username synthetic-preview-owner; choose/retrieve its password privately using PREVIEW_ACCESS. No password is in this ZIP. Source/code review does not confer production permission.
''',
'README.md': '''# Current TSL Business handoff

Read `STATUS.md` for owner-preview GO versus production NO-GO. Follow `PREVIEW_ACCESS.md` to open the real localhost application and privately set/retrieve the synthetic demo password. `HANDOFF_TO_CHATGPT_INDEX.md` lists exactly the current compact ZIP and checksum to upload.

Current execution and screenshots are under `evidence/preview-2026-10-21/`; current identity is in `SOURCE_REVISION.txt` / `SOURCE_HASHES.sha256`. `OWNER_INPUTS_REQUIRED.md` consolidates external gates. `CLEANUP_REPORT.md` maps hash-verified archives and recovery; no source, history, database, private evidence or unique reference was deleted.

Prior handoffs and original/Tax-copy candidates remain in `history/pre-preview-20261021/` with their original hashes. Broader old evidence remains under its original dated namespace. It is historical, not a new execution claim. Preserve private runtime files locally; never upload passwords, workbooks, dumps or browser profiles. No production deployment is authorized.
''',
'SOURCE_REVISION.txt': f'''TSL Business owner preview — 2026-10-21
Tested application revision: {revision}
Branch: codex/master-integration
Base: 2cddd436514f6cd1864f62444a4df8a9a4055744
Recovery ref: codex/pre-preview-20261021
Canonical checkout: C:/Users/NTK/Projects/TSL-Nsikan/TSL_Business_Laravel
Build manifest SHA256: {manifest_sha}
New evidence: evidence/preview-2026-10-21/
Source/build byte hashes: SOURCE_HASHES.sha256
Final package: TSL_Business_PREVIEW_REVIEW_2026-10-21.zip
Package HEAD/checksum: evidence/preview-2026-10-21/archive-verification.json
Previous ZIPs/checksums: history/pre-preview-20261021/
Original RC SHA256: 811a5f5a80e7f336865b23083b5319ecc729343e9bf5166e0204999d103d3b96
Tax-copy RC SHA256: f6b1e5f2232711b9bc12a0ab95f17ea88a707766a72c512d3b2ab18a1770ba82
No production deployment, paid AI request, remote push or tag.
Documentation-only handoff commits may follow; application/build source equivalence must hold.
''',
'ROLLBACK_AND_RUNTIME.md': '''# Local preview runtime and recovery

Use PREVIEW_ACCESS.md and scripts/preview.ps1 for Status/Start/Stop/SetPassword. Local PHP is 127.0.0.1:8017; isolated MySQL is 127.0.0.1:33316 with existing candidate/test schemas. No new initialization or real-data reseed is needed. Stop closes only the verified PHP web listener; MySQL/data remain intact. Runtime JSON/.env and passwords stay ignored and access controlled.

Source recovery ref: codex/pre-preview-20261021. Old candidates/checksums and prior reports are hash-preserved in history/pre-preview-20261021/. Original UI Git ancestry and other worktrees remain untouched. Use a separate worktree for comparisons; do not reset this checkout or extract old ZIPs over working source.

No production rollback or deployment is authorized. A real hosted upgrade needs verified DB/private-file backups, key custody and an owner-approved data reconciliation/rollback plan. Never restore an older ledger silently. Existing local restore/concurrency evidence remains historical; this preview adds current logo/private-serving and auth/browser checks, not hosted proof.
''',
}
for name, text in texts.items():
    (h / name).write_text(text, encoding='utf-8', newline='\n')
acceptance = {'status': 'PASS', 'tested_application_revision': revision, 'build_manifest_sha256': manifest_sha,
              'sqlite': {'tests': tests, 'assertions': assertions}, 'mysql': {'tests': tests, 'assertions': assertions},
              'browser_checks': {'preview': len(browser['checks']), 'financial': len(financial['checks']), 'privacy': len(privacy['checks'])},
              'screenshots': shots, 'owner_visual_review': 'GO', 'production': 'NO-GO / NOT AUTHORIZED'}
(folder / 'release-acceptance.json').write_text(json.dumps(acceptance, indent=2), encoding='utf-8')
print(json.dumps(acceptance, indent=2))
