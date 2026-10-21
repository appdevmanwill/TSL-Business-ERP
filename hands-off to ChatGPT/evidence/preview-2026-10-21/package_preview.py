"""Build one compact safe preview capsule, validate it, then archive old outputs.

Never packages runtime credentials or past ZIPs. All moves are file-only,
project-bounded, non-reparse and hash checked; there is no recursive deletion.
"""
from pathlib import Path, PurePosixPath
import datetime
import hashlib
import json
import os
import stat
import subprocess
import zipfile

folder = Path(__file__).resolve().parent
root = folder.parents[2].resolve()
h = root / 'hands-off to ChatGPT'
read = lambda p: json.loads(p.read_text(encoding='utf-8-sig'))
sha = lambda p: hashlib.sha256(p.read_bytes()).hexdigest()
git = lambda *a: subprocess.check_output(['git', *a], cwd=root, text=True).strip()
acceptance = read(folder / 'release-acceptance.json')
assert acceptance['status'] == 'PASS'
tested = acceptance['tested_application_revision']
assert not git('diff', tested, 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT')
assert not git('diff', 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT')
assert sha(root / 'public/build/manifest.json') == acceptance['build_manifest_sha256']
for command in read(folder / 'checks.json'):
    assert command['exit_code'] == 0 and command['source_revision'] == tested
    assert sha(folder / command['log']) == command['log_sha256']
for name in ['browser/results.json', 'financial-browser/results.json', 'privacy/privacy-results.json']:
    data = read(folder / name)
    assert data.get('status', 'PASS') == 'PASS' and all(item['status'] == 'PASS' for item in data['checks'])
    assert data.get('commit', data.get('source_revision')) == tested
    assert data['build_manifest_sha256'] == acceptance['build_manifest_sha256']
browser = read(folder / 'browser/results.json')
financial = read(folder / 'financial-browser/results.json')
privacy = read(folder / 'privacy/privacy-results.json')
assert not browser['pageErrors'] and not browser['consoleErrors']
assert financial['source_stable'] and not financial['page_errors'] and not financial['console_errors'] and not financial['http_failures']
assert not privacy['pageErrors'] and privacy['end_identity']['source_revision'] == tested
access = read(folder / 'access-review/access-regression.json')
assert access['passed'] and len(access['checks']) == 15 and all(row['pass'] for row in access['checks'])
runtime = read(folder / 'runtime-verification.json')
assert runtime['status'] == 'PASS' and runtime['currently_serving'] and runtime['ai_mode'] == 'off'
assert all(row['exit_code'] == 0 for row in runtime['commands'])
visual = read(folder / 'visual-review.json')
assert visual['status'] == 'PASS'
for row in visual['screenshots']: assert sha(folder / row['path']) == row['sha256']
archive = h / 'TSL_Business_PREVIEW_REVIEW_2026-10-21.zip'
assert not archive.exists(), 'Existing accepted output must not be overwritten.'
stage = archive.with_suffix('.zip.tmp')
assert not stage.exists(), 'A prior staging artifact needs review first.'
plan = read(folder / 'preservation-review/proposed-moves.json')
rollback = {}
for item in plan['moves']:
    if item['source'].endswith('.zip') and item['source'].startswith('hands-off'):
        original, preserved = root / item['source'], root / item['proposed_destination']
        assert original.exists() != preserved.exists(), item['source']
        p = original if original.exists() else preserved
        assert sha(p) == item['sha256_before']
        with zipfile.ZipFile(p) as previous:
            assert previous.testzip() is None
        rollback[item['proposed_destination']] = item['sha256_before']

tracked = subprocess.check_output(['git', '-c', 'core.quotepath=false', 'ls-files', '-z'], cwd=root).decode('utf-8').split('\0')
source = {}
for name in filter(None, tracked):
    if name.startswith(('hands-off to ChatGPT/', 'vendor/', 'node_modules/', '.git/')):
        continue
    # Preserve the approved design archive locally without nesting a 36 MiB
    # historical ZIP inside the current source/evidence review capsule.
    if name == 'docs/reference/TSL_Business_FINAL_UI_UX_HANDOFF.zip':
        continue
    path = root / name
    assert path.is_file() and path.resolve().is_relative_to(root), name
    source[name] = path
for path in (root / 'public/build').rglob('*'):
    if path.is_file(): source[path.relative_to(root).as_posix()] = path
assert not (root / 'public/hot').exists()
manifest = {name: sha(path) for name, path in sorted(source.items())}
(h / 'SOURCE_HASHES.sha256').write_text(''.join(f'{value}  {name}\n' for name, value in manifest.items()), encoding='utf-8', newline='\n')
(folder / 'frozen-source.json').write_text(json.dumps({'tested_application_revision': tested, 'files': manifest}, indent=2), encoding='utf-8')

reports = ['STATUS.md', 'README.md', 'PREVIEW_ACCESS.md', 'CHANGES.md', 'TEST_RESULTS.md', 'VISUAL_REVIEW_INDEX.md',
           'BLOCKERS.md', 'OWNER_INPUTS_REQUIRED.md', 'SOURCE_REVISION.txt', 'SOURCE_HASHES.sha256',
           'HANDOFF_TO_CHATGPT_INDEX.md', 'CLEANUP_REPORT.md', 'ROLLBACK_AND_RUNTIME.md',
           'SECURITY_REVIEW.md', 'FEATURE_PARITY.md', 'FRONTEND_CONTRACT.md']

def exports():
    result = dict(source)
    for name in reports:
        p = h / name
        assert p.is_file(), name
        result[p.relative_to(root).as_posix()] = p
    for p in folder.rglob('*'):
        if not p.is_file() or p.suffix in {'.pyc', '.tmp'} or '__pycache__' in p.parts: continue
        relative = p.relative_to(folder)
        if relative.parts[0] in {'drafts', 'pre-final-harness-confirmation'}: continue
        if p.name in {'archive-verification.json', 'independent-archive-verification.json', 'secret-scan.json', 'package.log', 'verify.log'}: continue
        if p.suffix == '.png' and any(part.startswith('attempt-') for part in relative.parts): continue
        assert p.resolve().is_relative_to(root)
        result[p.relative_to(root).as_posix()] = p
    # Small dated tax references support the owner-input list without importing
    # the older release's massive duplicate browser/history evidence.
    tax = h / 'evidence/external-gates-2026-10-21/tax-review'
    for name in ['TAX_ACCEPTANCE_MATRIX_2026-10-21.md', 'official-sources.json']:
        p = tax / name
        assert p.is_file()
        result[p.relative_to(root).as_posix()] = p
    return result

secrets = set()
for line in (root / '.env').read_text(encoding='utf-8').splitlines():
    key, sep, value = line.partition('=')
    if sep and key in {'APP_KEY', 'DB_PASSWORD', 'NTK_AI_ENGINE_TOKEN', 'MAIL_PASSWORD'}:
        value = value.strip().strip('"').strip("'")
        if len(value) >= 8:
            secrets.add(value.encode())
            if value.startswith('base64:'): secrets.add(value[7:].encode())
def collect(value):
    if isinstance(value, dict):
        for key, child in value.items():
            if isinstance(child, str) and ('password' in key.lower() or key.lower().endswith('token')) and len(child) >= 8:
                secrets.add(child.encode())
            else: collect(child)
    elif isinstance(value, list):
        for child in value: collect(child)
for name in ['browser-fixture.json', 'mysql-admin.json', 'preview-demo-access.json', 'preview-acceptance.json']:
    path = root / 'storage/framework/testing' / name
    if path.is_file(): collect(read(path))

def write_and_verify(contents):
    for name, path in contents.items():
        assert not any(secret in path.read_bytes() for secret in secrets), 'Known credential match in ' + name
    with zipfile.ZipFile(stage, 'w', zipfile.ZIP_DEFLATED, compresslevel=6) as bundle:
        for name, path in sorted(contents.items()):
            p = PurePosixPath(name)
            assert not p.is_absolute() and '..' not in p.parts and ':' not in name
            assert name != '.env' and not name.startswith(('.git/', 'vendor/', 'node_modules/', 'ui_worktree/', '.playwright-mcp/'))
            assert not name.startswith('storage/') or name.endswith('/.gitignore')
            assert not name.endswith(('.zip', '.bundle')), name
            bundle.write(path, name)
    with zipfile.ZipFile(stage) as bundle:
        assert bundle.testzip() is None and len(bundle.namelist()) == len(set(bundle.namelist()))
        for name, path in contents.items():
            assert hashlib.sha256(bundle.read(name)).hexdigest() == sha(path), name

# Validate a source/evidence capsule before touching any rollback candidate.
if not (h / 'CLEANUP_REPORT.md').exists():
    (h / 'CLEANUP_REPORT.md').write_text('# Cleanup verification staging\n\nArchive operations occur only after acceptance and capsule validation.\n', encoding='utf-8')
write_and_verify(exports())

moves = []
for item in plan['moves']:
    if not item['source'].startswith('hands-off to ChatGPT/'): continue
    src, dst = root / item['source'], root / item['proposed_destination']
    assert src.resolve().is_relative_to(h) and dst.resolve().is_relative_to(h)
    assert src.exists() != dst.exists(), item['source']
    for target in [src, dst]:
        for p in [target, *target.parents]:
            if p == root: break
            if os.path.lexists(p):
                assert not (os.lstat(p).st_file_attributes & stat.FILE_ATTRIBUTE_REPARSE_POINT), str(p)
    if not src.exists():
        assert dst.is_file() and sha(dst) == item['sha256_before'], item['source']
        moves.append({'source': item['source'], 'destination': item['proposed_destination'],
                      'bytes': dst.stat().st_size, 'sha256_before': item['sha256_before'],
                      'sha256_after': sha(dst), 'status': 'PASS'})
        continue
    assert src.is_file() and not dst.exists(), item['source']
    before = sha(src); assert before == item['sha256_before']
    for p in [dst.parent, *dst.parents]:
        if p == root: break
        if os.path.lexists(p):
            assert not (os.lstat(p).st_file_attributes & stat.FILE_ATTRIBUTE_REPARSE_POINT), str(p)
    dst.parent.mkdir(parents=True, exist_ok=True)
    for p in [dst.parent, *dst.parents]:
        if p == root: break
        assert not (os.lstat(p).st_file_attributes & stat.FILE_ATTRIBUTE_REPARSE_POINT), str(p)
    src.rename(dst)
    assert sha(dst) == before
    moves.append({'source': item['source'], 'destination': item['proposed_destination'],
                  'bytes': dst.stat().st_size, 'sha256_before': before, 'sha256_after': sha(dst), 'status': 'PASS'})
cleanup = {'status': 'PASS', 'output_moves': moves, 'input_moves': read(folder / 'input-cleanup.json')['moves'],
           'deleted': [], 'rollback_sha256': rollback,
           'retained': ['Git refs/worktrees/source', 'private runtime/credentials/DB/files/backups', 'approved UI references',
                        'all original execution logs/screenshots', 'unique original Antigravity bundle/patch/handoff',
                        'active browser connector .playwright-mcp logs and private browser profiles'],
           'scope': 'No recursive moves/deletion; no reparse point followed; preflight candidate passed before rollback ZIPs moved'}
(folder / 'cleanup-verification.json').write_text(json.dumps(cleanup, indent=2), encoding='utf-8')
lines = ['# Safe workspace cleanup — 21 October 2026', '',
         '**PASS — archived, never deleted.** Six superseded instruction inputs and fifteen prior output reports/ZIP/checksums were moved only after exact path/hash checks. The current preview instruction ZIP and its two documents remain directly in `files/`. Original and latest pre-preview rollback candidates retain their bytes.', '',
         '| Previous location | Preserved location | SHA-256 |', '|---|---|---|']
for row in cleanup['input_moves'] + moves:
    lines.append(f"| `{row['source']}` | `{row['destination']}` | `{row['sha256_after']}` |")
lines += ['', 'Before/after hashes and byte counts are in `evidence/preview-2026-10-21/cleanup-verification.json`. Prior active core reports were copied byte-for-byte to `history/pre-preview-20261021/` before the current reports replaced them; `report-preservation.json` records those copies. No unique source, financial fixture, migration, test, evidence log, backup, Git object/ref/worktree or runtime/private file was deleted.', '',
          'Recovery: copy an archived file back to its recorded former path only after checking current contents and the recorded hash; never overwrite current source or restore old financial data blindly. Inspect historical code in a separate worktree at `codex/pre-preview-20261021`. The old original and Tax-copy ZIP/checksum pairs are under `history/pre-preview-20261021/`; only the new compact review ZIP/checksum remains active for upload.', '',
          'No scratch deletion was justified: active browser-connector logs/profiles, local dependency caches, private databases and ambiguous/unique artifacts were retained. Original UI bundle/patch and contracts remain available. The approved design archive `docs/reference/TSL_Business_FINAL_UI_UX_HANDOFF.zip` is retained locally and excluded from this compact source/evidence capsule. Global caches, unrelated workspaces, system MySQL and personal browser profiles were untouched.', '',
          'Legacy `scripts/package_review.py` targets the old original filename. Do not rerun it for this preview; use the bounded preview packager/verification scripts. This package excludes past ZIPs and massive duplicate evidence; all broader old evidence remains local with its actual historical provenance.']
if (folder / 'evidence-correction.json').is_file():
    lines += ['', 'Final evidence correction: one old harness-failure screenshot was moved into its original attempt archive; the first preview capsule/checksum is preserved under `history/preview-before-evidence-correction-20261021/`. No application source or passing test result changed. See `evidence/preview-2026-10-21/evidence-correction.json` for all paths and hashes. Existing archived outputs were reverified in place, never moved twice or overwritten.']
(h / 'CLEANUP_REPORT.md').write_text('\n'.join(lines) + '\n', encoding='utf-8')
contents = exports()
scan = {'status': 'PASS', 'files_checked': len(contents) + 2, 'known_values_compared': len(secrets), 'matching_files': [],
        'scope': 'Actual generated local credential bytes; not comprehensive secret/penetration certification'}
scan_path = folder / 'secret-scan.json'
scan_path.write_text(json.dumps(scan, indent=2), encoding='utf-8')
contents[scan_path.relative_to(root).as_posix()] = scan_path
evidence = {name: sha(path) for name, path in sorted(contents.items()) if name not in source}
evidence_manifest = h / 'PREVIEW_EVIDENCE_HASHES.sha256'
evidence_manifest.write_text(''.join(f'{value}  {name}\n' for name, value in evidence.items()), encoding='utf-8', newline='\n')
contents[evidence_manifest.relative_to(root).as_posix()] = evidence_manifest
write_and_verify(contents)
for name, expected in rollback.items(): assert sha(root / name) == expected
stage.rename(archive)
digest = sha(archive)
archive.with_suffix('.zip.sha256').write_text(f'{digest}  {archive.name}\n', encoding='utf-8', newline='\n')
result = {**acceptance, 'archive': archive.name, 'sha256': digest, 'bytes': archive.stat().st_size,
          'packaging_head': git('rev-parse', 'HEAD'), 'created_utc': datetime.datetime.now(datetime.timezone.utc).isoformat(),
          'zip_entries': len(contents), 'source_build_entries': len(manifest), 'evidence_entries': len(evidence),
          'crc_and_byte_hashes': 'PASS', 'known_secret_scan': scan, 'cleanup': 'PASS', 'rollback_candidates': rollback,
          'excluded': ['runtime secrets/DB/private files', 'dependency trees', 'Git/other worktrees', 'old ZIPs',
                       'approved design reference ZIP (preserved locally)', 'past massive evidence duplicates',
                       'personal browser data', 'self-referential archive report']}
(folder / 'archive-verification.json').write_text(json.dumps(result, indent=2), encoding='utf-8')
print(json.dumps(result, indent=2))
