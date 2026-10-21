"""Validate a sanitized replacement before archiving any preceding candidate."""
from pathlib import Path, PurePosixPath
import hashlib, json, os, stat, subprocess, zipfile, datetime

e = Path(__file__).resolve().parent
root = e.parents[2].resolve()
h = root / 'hands-off to ChatGPT'
sha = lambda p: hashlib.sha256(p.read_bytes()).hexdigest()
read = lambda p: json.loads(p.read_text(encoding='utf-8-sig'))
git = lambda *a: subprocess.check_output(['git', *a], cwd=root, text=True).strip()
acceptance = read(e / 'release-acceptance.json')
assert acceptance['status'] == 'PASS'
tested = acceptance['tested_application_revision']
assert not git('diff', tested, 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT')
assert not git('diff', 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT')
assert sha(root / 'public/build/manifest.json') == acceptance['build_manifest_sha256']
archive = h / 'TSL_Business_SETTINGS_PWA_RC_2026-10-21.zip'
stage = archive.with_suffix('.zip.tmp')
assert not archive.exists() and not stage.exists()
old = h / 'TSL_Business_PREVIEW_REVIEW_2026-10-21.zip'
old_hash = '71b39abb06f064e69dcfde8a311b365f9ad945a4c143b3ff631f158f754bbe86'
assert sha(old) == old_hash
with zipfile.ZipFile(old) as z:
    assert z.testzip() is None

def ordinary(path):
    assert path.resolve().is_relative_to(root), str(path)
    for part in [path, *path.parents]:
        if part == root:
            break
        if os.path.lexists(part):
            assert not (os.lstat(part).st_file_attributes & stat.FILE_ATTRIBUTE_REPARSE_POINT), str(part)

source = {}
tracked = subprocess.check_output(['git', '-c', 'core.quotepath=false', 'ls-files', '-z'], cwd=root).decode().split('\0')
for name in filter(None, tracked):
    if name.startswith(('hands-off to ChatGPT/', 'vendor/', 'node_modules/', '.git/')):
        continue
    if name == 'docs/reference/TSL_Business_FINAL_UI_UX_HANDOFF.zip':
        continue
    p = root / name
    ordinary(p)
    assert p.is_file()
    source[name] = p
for p in (root / 'public/build').rglob('*'):
    if p.is_file():
        ordinary(p)
        source[p.relative_to(root).as_posix()] = p
assert not (root / 'public/hot').exists()
source_hashes = {name: sha(p) for name, p in sorted(source.items())}
(h / 'SOURCE_HASHES.sha256').write_text(''.join(f'{value}  {name}\n' for name, value in source_hashes.items()), encoding='utf8')
(e / 'frozen-source.json').write_text(json.dumps({'revision': tested, 'files': source_hashes}, indent=2), encoding='utf8')
reports = ['STATUS.md', 'CURRENT_STATUS.md', 'README.md', 'CHANGES.md', 'TEST_RESULTS.md', 'BLOCKERS.md',
           'OWNER_INPUTS_REQUIRED.md', 'PREVIEW_ACCESS.md', 'SETTINGS_CAPABILITY_MATRIX.md', 'SECURITY_REVIEW.md',
           'SOURCE_REVISION.txt', 'SOURCE_HASHES.sha256', 'HANDOFF_TO_CHATGPT_INDEX.md', 'VISUAL_REVIEW_INDEX.md',
           'FEATURE_PARITY.md', 'FRONTEND_CONTRACT.md', 'CLEANUP_REPORT.md', 'ROLLBACK_AND_RUNTIME.md', 'PACKAGING_SCOPE.md']
previous = h / 'history/pre-settings-pwa-20261021'
provenance = ['ANTIGRAVITY_SETTINGS_PWA_HANDOFF.md', 'SETTINGS_CAPABILITY_MATRIX.md', 'CODEX_BACKEND_CONTRACTS.md',
              'FEATURE_COPY_CHANGELOG.md', 'ANTIGRAVITY_VISUAL_AUDIT.md', 'ANTIGRAVITY_UI_HANDOFF.md']
secrets = set()
for line in (root / '.env').read_text(encoding='utf8').splitlines():
    key, sep, value = line.partition('=')
    if sep and key in ['APP_KEY', 'DB_PASSWORD', 'NTK_AI_ENGINE_TOKEN', 'MAIL_PASSWORD']:
        value = value.strip().strip('"').strip("'")
        if len(value) >= 8:
            secrets.add(value.encode())
            if value.startswith('base64:'):
                secrets.add(value[7:].encode())
def collect(value):
    if isinstance(value, dict):
        for key, child in value.items():
            if isinstance(child, str) and ('password' in key.lower() or key.lower().endswith('token')) and len(child) >= 8:
                secrets.add(child.encode())
            else:
                collect(child)
    elif isinstance(value, list):
        for child in value:
            collect(child)
for name in ['preview-demo-access.json', 'preview-acceptance.json', 'browser-fixture.json', 'mysql-admin.json']:
    collect(read(root / 'storage/framework/testing' / name))

def exports():
    entries = dict(source)
    for name in reports:
        p = h / name
        assert p.is_file(), name
        entries[p.relative_to(root).as_posix()] = p
    for name in provenance:
        p = previous / name
        assert p.is_file(), name
        entries[p.relative_to(root).as_posix()] = p
    for p in e.rglob('*'):
        if p.is_file() and '__pycache__' not in p.parts and p.name != 'archive-verification.json':
            if p.suffix.lower() == '.png':
                # Keep failed-attempt diagnostics and the current46 images;
                # avoid exporting repeated historical Settings screenshots.
                if 'settings-browser' in p.parts:
                    latest = sorted((e / 'settings-browser').glob('*/results.json'))[-1].parent
                    if p.parent != latest and not p.name.startswith('failure'):
                        continue
                    if p.parent == latest and p.name.startswith(('settings-', 'dashboard-', 'profile-', 'invoice-readable-', 'report-health-')):
                        continue
                if 'pre-copy-pwa-evidence' in p.parts:
                    continue
            entries[p.relative_to(root).as_posix()] = p
    return entries

def validate(entries):
    for name, p in entries.items():
        ordinary(p)
        safe = PurePosixPath(name)
        assert not safe.is_absolute() and '..' not in safe.parts and ':' not in name
        assert name != '.env' and not name.startswith(('.git/', 'vendor/', 'node_modules/', 'ui_worktree/', '.playwright-mcp/'))
        assert not name.startswith('storage/') or name.endswith('/.gitignore')
        assert not name.endswith(('.zip', '.bundle'))
        assert not any(secret in p.read_bytes() for secret in secrets), 'Known credential match in ' + name
    with zipfile.ZipFile(stage, 'w', zipfile.ZIP_DEFLATED, compresslevel=6) as z:
        for name, p in sorted(entries.items()):
            z.write(p, name)
    with zipfile.ZipFile(stage) as z:
        assert z.testzip() is None
        assert len(z.namelist()) == len(set(z.namelist())) == len(entries)
        for name, p in entries.items():
            assert hashlib.sha256(z.read(name)).hexdigest() == sha(p), name

(h / 'CLEANUP_REPORT.md').write_text('# Cleanup staging\n\nArchive moves occur only after the replacement source/evidence capsule validates.\n', encoding='utf8')
(h / 'PACKAGING_SCOPE.md').write_text('''# Review capsule scope

The capsule contains the committed application source, locked dependency manifests, compiled public assets, current reports, exact command logs/results/source identities, current46 screenshot index, supplemental financial/admin/migration/privacy evidence, failed-attempt diagnostics and preserved original agent handoffs.

Repeated historical Settings PNGs are retained locally under the evidence/settings-pwa-integration-2026-10-21/settings-browser attempt folders, while the current release screenshots are supplied in final-copy-browser and owner-preview. The test JSONs retain their original screenshot hashes/provenance. No failure logs/results were hidden. Older massive evidence folders, rollback ZIPs and the original design archive remain local rather than being nested into this review ZIP.

Credentials, environment/private access files, database dumps/private uploads, dependency trees, Git objects/worktrees and browser profiles are excluded. SOURCE_HASHES.sha256 covers every exported source/build entry; EVIDENCE_HASHES.sha256 covers exported report/evidence entries. The ZIP is a review snapshot, not a substitute for Git ancestry or an authorized production deployment.
''', encoding='utf8')
(h / 'ROLLBACK_AND_RUNTIME.md').write_text(f'''# Runtime and rollback

Canonical source `{tested}` runs at http://127.0.0.1:8017/login through PHP24480 and existing isolated MySQL12276. Use scripts/preview.ps1 Status/Start; the Windows PowerShell5 path was executed. No production runtime changed.

Recovery reference codex/pre-settings-pwa-20261021 preserves baseline4fe8aab. Previous verified preview ZIP/checksum are retained under history/superseded-root-output-20261021/ with original SHA256{old_hash}. Do not restore old financial data or overwrite the active checkout blindly. Inspect old source separately; source rollback and database recovery are distinct decisions.

Private .env, databases, access JSON, logs/backups and the vendor junction target remain local. Redundant UI .env cleanup is partial because automatic review rejected deletion. No production release, push, tag or deployment was authorized.
''', encoding='utf8')
validate(exports())
obsolete = ['TSL_Business_PREVIEW_REVIEW_2026-10-21.zip', 'TSL_Business_PREVIEW_REVIEW_2026-10-21.zip.sha256',
            'ANTIGRAVITY_HANDOFF.md', 'ANTIGRAVITY_SETTINGS_PWA_HANDOFF.md', 'ANTIGRAVITY_UI_HANDOFF.md',
            'ANTIGRAVITY_VISUAL_AUDIT.md', 'CODEX_BACKEND_CONTRACTS.md', 'FEATURE_COPY_CHANGELOG.md',
            'antigravity_ui.bundle', 'antigravity_ui.patch', 'npm-install.log', 'PREVIEW_EVIDENCE_HASHES.sha256']
moves = []
for name in obsolete:
    src, dst = h / name, h / 'history/superseded-root-output-20261021' / name
    ordinary(src)
    ordinary(dst)
    assert src.is_file() and not dst.exists(), name
    before = sha(src)
    dst.parent.mkdir(parents=True, exist_ok=True)
    ordinary(dst.parent)
    src.rename(dst)
    assert sha(dst) == before
    moves.append({'source': src.relative_to(root).as_posix(), 'destination': dst.relative_to(root).as_posix(), 'sha256_before': before, 'sha256_after': sha(dst)})
assert sha(h / 'history/superseded-root-output-20261021' / old.name) == old_hash
(e / 'cleanup-verification.json').write_text(json.dumps({'status': 'PASS', 'moves': moves, 'deleted': [],
    'retained': ['source/history/worktrees', 'databases/private records/credentials', 'all unique evidence/references/rollback ZIPs', 'UI vendor junction target'],
    'blocked': 'Redundant private ignored UI .env deletion rejected by automatic review; retained'}, indent=2), encoding='utf8')
(h / 'CLEANUP_REPORT.md').write_text('# Verified cleanup\n\nOld root outputs were archived only after the replacement capsule validated; every moved file matched its before/after SHA256. No unique file was deleted. All previous root reports were also preserved before rewriting. See cleanup-verification.json, report-preservation.json and archived-temporary-tools.json. Four temporary Antigravity helpers were hash-archived. Source/history, dependencies, databases/private records, unique evidence, approved references and rollback ZIPs remain.\n\nUI .env removal remains PARTIAL: automatic approval review rejected that single redundant secret-copy deletion (“blocked by policy”). It is retained privately and excluded from the package. No workaround was attempted.\n', encoding='utf8')
(e / 'secret-scan.json').write_text(json.dumps({'status': 'PASS', 'known_values_compared': len(secrets), 'matching_files': [], 'scope': 'Actual local generated credential bytes; no values exported; not comprehensive penetration certification'}, indent=2), encoding='utf8')
entries = exports()
evidence_hashes = {name: sha(p) for name, p in sorted(entries.items()) if name not in source}
manifest_path = h / 'EVIDENCE_HASHES.sha256'
manifest_path.write_text(''.join(f'{value}  {name}\n' for name, value in evidence_hashes.items()), encoding='utf8')
entries[manifest_path.relative_to(root).as_posix()] = manifest_path
validate(entries)
stage.rename(archive)
digest = sha(archive)
archive.with_suffix('.zip.sha256').write_text(f'{digest}  {archive.name}\n', encoding='utf8')
result = {**acceptance, 'archive': archive.name, 'sha256': digest, 'bytes': archive.stat().st_size,
    'zip_entries': len(entries), 'source_build_entries': len(source), 'crc_and_byte_hashes': 'PASS',
    'known_secret_scan': 'PASS', 'previous_candidate_sha256': old_hash, 'packaging_head': git('rev-parse', 'HEAD')}
(e / 'archive-verification.json').write_text(json.dumps(result, indent=2), encoding='utf8')
print(json.dumps(result, indent=2))
