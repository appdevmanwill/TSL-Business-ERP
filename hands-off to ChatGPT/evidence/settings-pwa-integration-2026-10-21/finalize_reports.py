"""Generate final reports only after the complete frozen-source batch passes."""
from pathlib import Path
import hashlib, json, subprocess, datetime, re

e = Path(__file__).resolve().parent
root = e.parents[2]
h = root / 'hands-off to ChatGPT'
read = lambda p: json.loads(p.read_text(encoding='utf-8-sig'))
sha = lambda p: hashlib.sha256(p.read_bytes()).hexdigest()
git = lambda *a: subprocess.check_output(['git', *a], cwd=root, text=True).strip()
checks = read(e / 'checks.json')
assert len(checks) == 28 and all(x['exit_code'] == 0 for x in checks)
regression_base = checks[0]['source_revision']
tested = checks[-1]['source_revision']
assert all(x['source_revision'] == regression_base for x in checks[:22])
assert all(x['source_revision'] == tested for x in checks[22:])
proof = read(e / 'copy-delta-source-proof.json')
assert proof['base_revision'] == regression_base
changed = git('diff', regression_base, 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT').splitlines()
assert sorted(changed) == sorted(row['path'] for row in proof['files'])
for row in proof['files']:
    original = subprocess.check_output(['git', 'show', regression_base + ':' + row['path']], cwd=root).decode('utf8').replace('\r\n', '\n')
    expected = original
    for old, new in row['literal_replacements'].items():
        assert expected.count(old) == 1
        expected = expected.replace(old, new)
    assert expected == (root / row['path']).read_text(encoding='utf8')
assert not git('diff', tested, 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT')
assert not git('diff', 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT')
for x in checks:
    assert sha(e / x['log']) == x['log_sha256']
settings_path = sorted((e / 'settings-browser').glob('*/results.json'))[-1]
suites = {
    'settings': read(settings_path),
    'preview': read(e / 'browser/results.json'),
    'financial': read(e / 'financial-browser/results.json'),
    'admin': read(e / 'admin-browser/results.json'),
    'privacy': read(e / 'privacy/privacy-results.json'),
    'extended': read(e / 'extended-browser/browser-results.json'),
}
for name, result in suites.items():
    assert all(x['status'] == 'PASS' for x in result['checks']), name
    assert result.get('status', 'PASS') == 'PASS', name
    assert result.get('commit', result.get('source_revision')) == regression_base, name
    assert not result.get('pageErrors', result.get('page_errors', [])), name
assert suites['settings']['restore_status'] == 'PASS'
assert suites['financial']['source_stable']
assert not suites['preview']['consoleErrors']
manifest = sha(root / 'public/build/manifest.json')
regression_manifest = suites['settings']['build_manifest_sha256']
for name in ['settings', 'preview', 'financial', 'privacy']:
    assert suites[name]['build_manifest_sha256'] == regression_manifest
delta = read(e / 'final-copy-browser/results.json')
owner = read(e / 'owner-preview/results.json')
assert owner['status'] == 'PASS' and not owner['page_errors']
assert owner['source_revision'] == tested and owner['build_manifest_sha256'] == manifest
assert delta['status'] == 'PASS' and not delta['page_errors']
assert delta['source_revision'] == tested and delta['build_manifest_sha256'] == manifest
for name in ['public-installability.json', 'pwa-update-browser.json']:
    result = read(e / name)
    assert result['status'] == 'PASS' and result['source_revision'] == tested and result['build_manifest_sha256'] == manifest
for file in ['concurrency-probe.json', 'restore-drill.json']:
    assert read(e / file)['status'] == 'PASS'
sqlite_text = re.sub(r'\x1b\[[0-?]*[ -/]*[@-~]', '', (e / 'sqlite.log').read_text(encoding='utf8', errors='replace'))
assert '127 passed (1409 assertions)' in sqlite_text
assert 'OK (127 tests, 1409 assertions)' in (e / 'mysql.log').read_text(encoding='utf8', errors='replace')
archive_name = 'TSL_Business_SETTINGS_PWA_RC_2026-10-21.zip'
summary = {
    'status': 'PASS', 'tested_application_revision': tested,
    'full_regression_revision': regression_base, 'full_regression_build_sha256': regression_manifest,
    'build_manifest_sha256': manifest,
    'browser_counts': {name: len(r['checks']) for name, r in suites.items()},
    'framework': {'sqlite': [127, 1409], 'mysql': [127, 1409]},
    'production': 'NO-GO / NOT AUTHORIZED',
    'local_cleanup': 'PARTIAL: automatic review rejected redundant UI .env deletion',
    'created_utc': datetime.datetime.now(datetime.timezone.utc).isoformat(),
}
(e / 'release-acceptance.json').write_text(json.dumps(summary, indent=2), encoding='utf8')

def write(name, content):
    (h / name).write_text(content.rstrip() + '\n', encoding='utf8', newline='\n')

write('STATUS.md', f'''# Integrated Settings/PWA release candidate

**VERIFIED: local owner preview GO. Production NO-GO / not authorized. Local secret-copy cleanup PARTIAL.**

Tested source `{tested}` on `codex/master-integration` includes Antigravity `49d9317` through reviewed Git merge `c32960d`. The real application runs at http://127.0.0.1:8017/login from the canonical checkout and existing isolated MySQL. No Git reset, database recreation, deployment, paid API activation or SMTP message occurred.

The batch completes V01–V08, actual Settings persistence/effects, private branding, company timezone/money locale/theme preferences, correct current sessions, truthful SMTP/AI diagnostics and manageable public-only PWA caching. Reports, explanations and exports use the same server-accepted dates; unapplied or rejected inputs cannot relabel old amounts. Accounting works with AI Off.

Both full framework suites passed **127 tests / 1,409 assertions**, with the complete financial/browser/security batch at `{regression_base}`. Five final literal text corrections in three UI files were separately verified at `{tested}` with exact source proof, TypeScript/build, fresh screenshots and actual PWA installation/update diagnostics. No financial or control-flow code changed in that delta. TEST_RESULTS.md records each revision and limitation.

Current review capsule: `{archive_name}` and its `.sha256`. The previous verified preview ZIP remains byte-identical in rollback history. HANDOFF_TO_CHATGPT_INDEX.md names only the two upload files.

Authentic FY2023, qualified tax acceptance and authorized hosted staging/operations remain external gates. Live AI stays optional and Off. Physical-device native installation and hosted cross-browser acceptance are not claimed. See OWNER_INPUTS_REQUIRED.md.

Automatic approval review rejected deletion of the single redundant UI-worktree `.env` copy with only “blocked by policy”. It remains private, ignored, unused by canonical preview and excluded from packaging. No deletion workaround was attempted.
''')
write('CURRENT_STATUS.md', (h / 'STATUS.md').read_text(encoding='utf8'))
write('SOURCE_REVISION.txt', f'''TESTED_APPLICATION_REVISION={tested}
FULL_REGRESSION_REVISION={regression_base}
FINAL_DELTA=Five literal UI text replacements only; exact source proof and fresh build/browser/PWA evidence.
BRANCH=codex/master-integration
BASELINE=4fe8aab54f97bc3279ab2579a6ab18df3b1533c5
ANTIGRAVITY_UI=49d931781c88974268a909e4a381ff255aa3db92
REVIEWED_MERGE=c32960d42dfc4e8e8a939e7938e781f14ee15789
RECOVERY_REF=codex/pre-settings-pwa-20261021
BUILD_MANIFEST_SHA256={manifest}
LOCAL_PREVIEW=http://127.0.0.1:8017/login
AI_MODE=off
PAID_FALLBACK=false
PRODUCTION=NOT_AUTHORIZED
Previous preview ZIP SHA256=71b39abb06f064e69dcfde8a311b365f9ad945a4c143b3ff631f158f754bbe86
The ZIP is a sanitized snapshot, not Git ancestry. Repository history/worktrees are preserved. Later handoff-only commits do not change the tested application.
''')
write('HANDOFF_TO_CHATGPT_INDEX.md', f'''# Upload only these two files

1. `{archive_name}`
2. `{archive_name}.sha256`

The ZIP contains source/build, reports, capability matrix, exact logs, source/evidence hashes, screenshots and agent provenance. Do not upload .env, private access JSON, database dumps, dependency trees or browser profiles. Prior ZIPs are rollback history.
''')
rows = ['# Final verification', '', f'Full regression source `{regression_base}`. Final copy-only source `{tested}`, build SHA-256 `{manifest}`. The full suite retains its actual revision; no financial/control-flow code changed in the proven literal-only delta.', '', '| Exact command | Exit | Source | UTC start | Log |', '|---|---:|---|---|---|']
for x in checks:
    rows.append(f"| `{x['command']}` | {x['exit_code']} | `{x['source_revision'][:12]}` | {x['started_utc']} | `evidence/settings-pwa-integration-2026-10-21/{x['log']}` |")
rows += ['', 'SQLite and isolated MySQL each passed **127 tests / 1409 assertions**. The guarded MySQL runner migrates/tests only existing disposable `tsl_business_tests` on localhost33316; owner books are not recreated. Locked npm ci installed113 packages, audit0 findings; Composer audit passed. PHP syntax and runtime checks are recorded separately.', '', '| Browser suite | Passed named outcomes |', '|---|---:|']
for name, result in suites.items():
    rows.append(f"| {name} | {len(result['checks'])} |")
rows.append(f"| Final copy/layout delta | {len(delta['checks'])} viewport groups / {len(delta['screenshots'])} current screenshots |")
rows += ['', 'These are actual interactions supplemented by authenticated ledger reads, not a200-only smoke count. Settings save/reload, two current-session contexts, accepted/rejected/unapplied report ranges, explanations and three exports, navigation, financial posting/credits/allocations/retry/reversal, users/role boundaries, close/checklist/lock/reopen/FY-close, offline/logout/account/company privacy are covered. Synthetic migration, FX, source-credit and period security are also in full framework tests.', '', 'Final checks.json gives commands, exits, UTC timestamps, revisions and log hashes. Intermediate failed harness attempts and green predecessor logs remain preserved separately. Expected offline/CSP/permission denials are retained; browser runtime exceptions are not accepted. Physical-device installation, authentic FY2023, tax/legal acceptance and live/hosted services remain NOT VERIFIED.']
write('TEST_RESULTS.md', '\n'.join(rows))
write('CHANGES.md', f'''# Changes and preservation

Canonical baseline `4fe8aab54f97bc3279ab2579a6ab18df3b1533c5` was the verified common ancestor of UI `49d931781c88974268a909e4a381ff255aa3db92`. Recovery reference `codex/pre-settings-pwa-20261021` preserves it. Real merge `c32960d42dfc4e8e8a939e7938e781f14ee15789` has both expected parents and no conflicts. The original Antigravity screenshot folders contain18 before/28 after images, rather than28 before; they are historical worktree appearance evidence. The fresh final interactions supersede those claims. The supplied bundle verified; no forced patch application, backend overwrite or reset occurred. Existing dirty handoffs were preserved first.

All19 UI files were reviewed against actual routes/props. V01–V08 repairs cover accepted report/explanation dates, contained sessions and true current flags, readable document/journal controls and row labels,44px explanation targets, bounded ledger health and honest migration/project/AI scope. Full sidebar, brand refresh, single profile dropdown and mobile drawer remain.

Backend changes add group-scoped Settings validation, authoritative atomic company timezone persistence, company locale/theme/today props, safe current-session booleans and truthful SMTP/AI diagnostics. SMTP secrets retain exact numeric/whitespace strings, stay encrypted, never flash after validation and cannot inherit global credentials/DSNs at tenant hosts. Request configuration/transports are restored even on failure. No financial formulas, tax rates, posting permissions or idempotency rules changed; no migration was added.

PWA changes provide actual public192/512 PNG/maskable icons, a private no-store selected-company manifest with generic guest fallback, non-sensitive install labels, native prompt capture across navigation, actual worker/build diagnostics, observed updates and explicit safe reload. Cleanup is limited to known public caches. Private financial responses/logos/exports/attachments and writes never enter Cache Storage; no offline financial queue exists.

Runtime audit proved8017 previously served the UI worktree. Only verified PHP PID15016 was stopped; canonical PHP PID24480 now serves canonical/public/router. Isolated MySQL PID12276/datadir and credentials were preserved. Windows PowerShell5 startup was repaired/tested. Four temporary helpers were hash-archived; the vendor junction target and all worktrees remain. Redundant UI .env deletion was automatically rejected and is documented as retained.

Failed browser attempts were test-harness defects, retained with their source/logs. One failed cleanup affected only synthetic QA calendar defaults; Africa/Lagos was restored with unchanged journals. The full batch at `{regression_base}` supersedes intermediate evidence. Final screenshots identified five additional literal copy corrections; their exact replacement proof and fresh source `{tested}` checks are recorded separately. No calculation, permission or control-flow code changed in that final delta. No owner financial books, private login passwords or production services were reset. Final owner login verifies the preserved revenue1250000, expense250000 and profit1000000 minor-unit examples without financial/settings writes.
''')
cap = (e / 'settings-capabilities-reviewed.md').read_text(encoding='utf8')
old = '**Scope:** actual integrated working source, based on merge `c32960d42dfc4e8e8a939e7938e781f14ee15789` with the subsequent integration corrections still uncommitted at this review.'
cap = cap.replace(old, f'**Scope:** final integrated source `{tested}` after full framework/browser acceptance.')
cap = cap.replace('The final handoff must identify the frozen, fully tested source revision separately.', 'TEST_RESULTS.md records final command/flow outcomes.')
write('SETTINGS_CAPABILITY_MATRIX.md', cap)
gates = (e / 'external-gates-consolidated-draft.md').read_text(encoding='utf8').replace('— reviewed draft,', '— final consolidated list,').replace('`settings-capabilities-reviewed.md`', '`SETTINGS_CAPABILITY_MATRIX.md`')
write('OWNER_INPUTS_REQUIRED.md', gates)
write('BLOCKERS.md', '''# Remaining gates

No unresolved reproduced accounting, Settings or PWA defect blocks the verified local synthetic preview. Production remains NO-GO.

- BLOCKED: original authentic MANAGEMENT ACCT2023 workbook, provenance and independently approved mappings/expected balances.
- BLOCKED: qualified Nigerian tax acceptance for the actual entity/effective periods. WHT/CIT/PAYE and automated return calculation/filing remain unavailable product scope.
- NOT VERIFIED: named authorized Hostinger staging/runtime/extensions/MariaDB/HTTPS, queue/cron, hosted backup/restore/rollback and separately authorized controlled SMTP delivery.
- DEFERRED: optional live AI acceptance. AI Off and paid fallback disabled remain mandatory without explicit bounded test authorization.
- NOT VERIFIED: physical-device native installation and hosted cross-browser acceptance; local Chromium diagnostics are separate evidence.
- LOCAL CLEANUP PARTIAL: automatic approval review rejected redundant UI .env deletion (“blocked by policy”). It is private, ignored, unused by canonical preview and excluded from all packages.

OWNER_INPUTS_REQUIRED.md consolidates exact inputs. No intractable technical defect required Gemini4 escalation. No deployment, spending or external-provider action is authorized.
''')
write('SECURITY_REVIEW.md', f'''# Local candidate security review

Source `{tested}`. Full tenant/role/accounting/security regressions and real privacy browser suites passed. This is not a penetration or professional compliance certification.

Private logos remain selected-company/permission scoped raster files, versioned and no-store. Session props expose only IP, user agent, activity and server-computed current boolean, never IDs/tokens/payloads. Password changes preserve existing session invalidation. SMTP passwords are encrypted exact strings, blank-preserved, excluded from props/validation flash and not trimmed. Tenant hosts cannot inherit platform credentials/DSNs; request configuration and cached transports are restored, including exceptions. Saving sends no mail; the selected transport remains log.

AI Off is the server ceiling and paid fallback is false. Transport tests use mocks. Provider configuration presence is not connectivity evidence. Answers render as untrusted plain text. AI cannot approve/post/edit/reverse financial records; accounting remains functional without it.

The manifest is private/no-store and varies by Cookie; guest metadata/icons are generic. Installed labels can remain visible after logout, so the UI requests a non-sensitive label. Worker and browser tests verify network-only financial/auth/JSON/private-file/export routes, generic offline503, no write queue, logout/history and company/account separation. Only known old public caches are cleaned; unrelated/private sentinels and local/session storage survive. Updates wait for explicit safe reload.

Original owner credentials, financial rows and isolated database were preserved. Temporary private logs and restore backups are owner/SYSTEM protected and excluded from packaging. Automatic approval review rejected UI .env cleanup; no workaround or secret export occurred. Source/package scanning compares actual local generated credential bytes without printing them. Composer/npm audit results do not certify absence of every vulnerability.

Expected CSP/offline/permission denials remain in evidence. Databases/dumps, credentials, dependency trees, browser profiles/cookies and runtime/private files are excluded from the ZIP.
''')
previous = h / 'history/pre-settings-pwa-20261021'
access = (previous / 'PREVIEW_ACCESS.md').read_text(encoding='utf8').replace('Settings → General & Theme', 'Settings → Company Profile & Branding')
access = access[:access.index('The supported browser connector opened')] + '''The canonical integrated application is running at the URL above. Windows PowerShell5 startup passed after its parser compatibility correction. SOURCE_REVISION.txt and TEST_RESULTS.md identify the current source and fresh evidence. Localhost is available only on this Windows computer.

Owner review: inspect Dashboard/Reports, edit filters before applying, open all Settings tabs, Profile sessions, themes and company switching. Use synthetic books. Give feedback with page URL, viewport and expected/actual behavior; never include passwords or private books. Installed labels should be non-sensitive and may remain on the device after logout. Physical-device installation remains owner acceptance.
'''
write('PREVIEW_ACCESS.md', access)
write('README.md', '''# Current review capsule

Start with STATUS.md, TEST_RESULTS.md and SETTINGS_CAPABILITY_MATRIX.md. PREVIEW_ACCESS.md describes private owner access. OWNER_INPUTS_REQUIRED.md consolidates external gates. SOURCE_REVISION.txt and manifests identify source/build/evidence. HANDOFF_TO_CHATGPT_INDEX.md lists only two upload files.

RULES FIRST, AI SECOND. Accounting works with AI Off. This local review release candidate does not authorize production deployment.
''')
write('FEATURE_PARITY.md', (previous / 'FEATURE_PARITY.md').read_text(encoding='utf8') + f'''

## Final Settings/PWA and visual corrections

Source `{tested}` provides real theme/locale/timezone/install-label effects, private manifest, safe version/update/cache controls, current sessions and truthful SMTP/AI status. V01–V08 have post-integration browser evidence. The185-design reference inventory is not185 implemented workflows. Role editing, MFA/passkeys, off-site backups, live feeds, email workflows and tax filing remain unavailable. SETTINGS_CAPABILITY_MATRIX.md defines actual scope; TEST_RESULTS.md records execution.
''')
contract = (previous / 'FRONTEND_CONTRACT.md').read_text(encoding='utf8').replace('timezone:string;logo_path:string|null', 'timezone:string;logo_url:string|null;today:string;locale:string;default_theme:string')
write('FRONTEND_CONTRACT.md', f'''# Current Settings/PWA contracts

Source `{tested}`. This addition supersedes conflicting historical details below. Shared company includes safe logo_url, ISO today, timezone, supported money locale and default_theme. Session props add is_current:boolean and omit IDs/tokens. Settings aiAvailableModes follows the server ceiling (onlyoff here), with sanitized aiPolicy, mailStatus and served Vite-manifest fingerprint pwaBuild. Locale is en-NG/en-GB/en-US, display only. Timezone writes atomically update Company.timezone. General/localization/pwa/mail groups reject cross-group keys. Blank SMTP passwords preserve exact encrypted values and never flash.

GET /pwa/manifest.json gives generic guest or selected-company authenticated metadata, private/no-store with Cookie variation. Stable platform identity/scope/icons remain; only the non-sensitive long name is configurable. Device installation metadata can retain names. Private books require a connection. SMTP save is not delivery and has no test-send endpoint. Report captions/explanations/downloads always use accepted from/to props; edited form inputs are draft filters.

---

''' + contract)
shots = []
for directory, result in [(e / 'final-copy-browser', delta), (e / 'owner-preview', owner)]:
    for item in result.get('screenshots', []):
        p = directory / item['path']
        assert sha(p) == item['sha256']
        shots.append({'path': p.relative_to(h).as_posix(), 'sha256': sha(p)})
update_image = e / 'pwa-update-waiting.png'
assert update_image.is_file()
shots.append({'path': update_image.relative_to(h).as_posix(), 'sha256': sha(update_image)})
(e / 'screenshot-index.json').write_text(json.dumps({'source': tested, 'screenshots': shots}, indent=2), encoding='utf8')
write('VISUAL_REVIEW_INDEX.md', '# Final screenshots\n\nCurrent release screenshots at1440/768/390px (mobile844px high); full regression screenshots retain their original source revision in the evidence folders. Password fields are masked. Appearance inspection and interaction assertions are separate evidence; no blanket accessibility or hosted/device certification is claimed.\n\n' + '\n'.join('- `' + row['path'] + '`' for row in shots))
print(json.dumps({'reports_prepared': True, 'tested_source': tested, 'screenshots': len(shots), 'browser_counts': summary['browser_counts']}, indent=2))
