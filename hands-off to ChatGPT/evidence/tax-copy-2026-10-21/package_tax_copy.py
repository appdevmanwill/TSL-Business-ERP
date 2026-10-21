"""Package only the accepted copy correction; preserve the previous ZIP forever.

Run after checks. Refuses a dirty application, unexpected source diff, changed
accepted build, missing evidence or replacement of an existing output archive.
"""
from pathlib import Path, PurePosixPath
import datetime
import hashlib
import json
import re
import subprocess
import zipfile

folder = Path(__file__).resolve().parent
root = folder.parents[2]
handoff = root / 'hands-off to ChatGPT'
read = lambda p: json.loads(p.read_text(encoding='utf-8-sig'))
sha = lambda p: hashlib.sha256(p.read_bytes()).hexdigest()
git = lambda *a: subprocess.check_output(['git', *a], cwd=root, text=True).strip()
tested = '3799fc4847a26f4173c98856434c6a4a13dab151'
previous = handoff / 'TSL_Business_RELEASE_CANDIDATE_2026-10-21.zip'
previous_sha = '811a5f5a80e7f336865b23083b5319ecc729343e9bf5166e0204999d103d3b96'
archive = handoff / 'TSL_Business_RELEASE_CANDIDATE_TAX_COPY_2026-10-21.zip'
assert not archive.exists(), 'Output exists; verify it instead of overwriting an accepted artifact.'
assert sha(previous) == previous_sha
assert previous.with_suffix('.zip.sha256').read_text(encoding='utf-8-sig').split()[0] == previous_sha
assert git('branch', '--show-current') == 'codex/master-integration'
assert not git('diff', 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT')
assert not git('diff', '--cached', '--name-only', '--', '.', ':!hands-off to ChatGPT')
assert not git('diff', tested, 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT')
changed = git('diff', '582419f', tested, '--name-only', '--', '.', ':!hands-off to ChatGPT').splitlines()
assert set(changed) == {'resources/js/Layouts/AppLayout.tsx', 'resources/js/Pages/Tax/Index.tsx'}
for ancestor in [tested, '3bff9381c60a6bea7eb5c1be721e7986e11156c6']:
    subprocess.run(['git', 'merge-base', '--is-ancestor', ancestor, 'HEAD'], cwd=root, check=True)
checks = read(folder / 'checks.json')
assert len(checks) == 6 and all(item['exit_code'] == 0 for item in checks)
for item in checks:
    assert sha(folder / item['log']) == item['log_sha256'], item['log']
plain = re.sub(r'\x1b\[[0-?]*[ -/]*[@-~]', '', (folder / 'sqlite.log').read_text(encoding='utf-8-sig'))
assert re.search(r'99 passed \(947 assertions\)', plain)
assert 'OK (99 tests, 947 assertions)' in (folder / 'mysql.log').read_text(encoding='utf-8-sig')
browser = read(folder / 'browser-results.json')
assert browser['status'] == 'PASS' and browser['source_revision'] == tested
assert len(browser['checks']) == 11 and all(item['status'] == 'PASS' for item in browser['checks'])
assert not browser['pageErrors'] and not browser['consoleErrors'] and not browser['requestFailures']
assert browser['cleanup']['disposable_company_removed'] and browser['cleanup']['financial_journals_created'] == 0
assert browser['build_manifest_sha256'] == sha(root / 'public/build/manifest.json')
assert browser['tax_page_sha256'] == sha(root / 'resources/js/Pages/Tax/Index.tsx')
assert browser['layout_sha256'] == sha(root / 'resources/js/Layouts/AppLayout.tsx')
assert browser['script_sha256'] == sha(folder / 'browser_check.mjs')
assert read(folder / 'browser-execution.json')['exit_code'] == 0
for item in browser['screenshots']:
    assert sha(folder / item['path']) == item['sha256']
assert read(folder / 'visual-review.json')['status'] == 'PASS'
review = (folder / 'independent-review.md').read_text(encoding='utf-8')
assert browser['tax_page_sha256'] in review and browser['layout_sha256'] in review

tracked = subprocess.check_output(['git', '-c', 'core.quotepath=false', 'ls-files', '-z'], cwd=root).decode('utf-8').split('\0')
source = {}
for name in filter(None, tracked):
    if name.startswith(('hands-off to ChatGPT/', 'vendor/', 'node_modules/', '.git/')):
        continue
    path = root / name
    assert path.is_file() and path.resolve().is_relative_to(root), name
    source[name] = path
for path in (root / 'public/build').rglob('*'):
    if path.is_file():
        source[path.relative_to(root).as_posix()] = path
assert not (root / 'public/hot').exists()
manifest = {name: sha(path) for name, path in sorted(source.items())}
(handoff / 'SOURCE_HASHES.sha256').write_text(''.join(f'{value}  {name}\n' for name, value in manifest.items()), encoding='utf-8', newline='\n')
acceptance = {
    'status': 'PASS', 'tested_application_revision': tested, 'packaging_head': git('rev-parse', 'HEAD'),
    'application_diff_from_tested_source': [], 'source_changes': changed,
    'build_manifest_sha256': browser['build_manifest_sha256'], 'source_build_files': len(manifest),
    'sqlite': {'tests': 99, 'assertions': 947}, 'mysql': {'tests': 99, 'assertions': 947},
    'targeted_real_browser_checks': 11, 'final_screenshots': len(browser['screenshots']),
    'previous_full_browser_and_concurrency_restore': 'Retained with original source identity; not rerun',
    'tax_scope_presentation': 'TAX-SCOPE-01 resolved; qualified legal acceptance still blocked',
    'production': 'NO-GO / NOT AUTHORIZED', 'previous_zip_sha256': previous_sha,
}
(folder / 'release-acceptance.json').write_text(json.dumps(acceptance, indent=2), encoding='utf-8')
(folder / 'frozen-source.json').write_text(json.dumps({'tested_application_revision': tested, 'files': manifest}, indent=2), encoding='utf-8')
export = dict(source)
for path in handoff.iterdir():
    if path.is_file() and path.suffix in {'.md', '.txt', '.sha256'} and not path.name.endswith('.zip.sha256'):
        export[path.relative_to(root).as_posix()] = path
for directory in [handoff / 'evidence/post-integration', handoff / 'evidence/external-gates-2026-10-21', folder,
                  handoff / 'history/pre-tax-copy-20261021']:
    for path in directory.rglob('*'):
        if path.is_file() and path.suffix not in {'.tmp', '.pyc'} and '__pycache__' not in path.parts:
            assert path.resolve().is_relative_to(root)
            export[path.relative_to(root).as_posix()] = path
for name in ['archive-verification.json', 'independent-archive-verification.json', 'package.log', 'verify.log']:
    export.pop((folder / name).relative_to(root).as_posix(), None)
source_names = set(source)
evidence = {name: sha(path) for name, path in sorted(export.items()) if name not in source_names}
evidence_manifest = handoff / 'TAX_COPY_EVIDENCE_HASHES.sha256'
evidence.pop(evidence_manifest.relative_to(root).as_posix(), None)
evidence_manifest.write_text(''.join(f'{value}  {name}\n' for name, value in evidence.items()), encoding='utf-8', newline='\n')
export[evidence_manifest.relative_to(root).as_posix()] = evidence_manifest

secrets = set()
for line in (root / '.env').read_text(encoding='utf-8').splitlines():
    key, sep, value = line.partition('=')
    if sep and key in {'APP_KEY', 'DB_PASSWORD', 'NTK_AI_ENGINE_TOKEN', 'MAIL_PASSWORD'}:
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
for name in ['browser-fixture.json', 'mysql-admin.json']:
    path = root / 'storage/framework/testing' / name
    if path.is_file():
        collect(read(path))
hits = []
for name, path in export.items():
    data = path.read_bytes()
    if any(secret in data for secret in secrets) or re.search(rb'-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----', data):
        hits.append(name)
assert not hits, 'Known private material match; inspect matching filenames privately.'
scan = {'status': 'PASS', 'files_checked': len(export), 'known_values_compared': len(secrets), 'matching_files': [],
        'scope': 'Known generated local secrets/private-key markers only; not comprehensive secret or penetration certification'}
scan_path = folder / 'secret-scan.json'
scan_path.write_text(json.dumps(scan, indent=2), encoding='utf-8')
export[scan_path.relative_to(root).as_posix()] = scan_path
temporary = archive.with_suffix('.zip.tmp')
assert not temporary.exists(), 'Existing partial artifact must be reviewed first.'
with zipfile.ZipFile(temporary, 'w', zipfile.ZIP_DEFLATED, compresslevel=6) as bundle:
    for name, path in sorted(export.items()):
        parts = PurePosixPath(name).parts
        assert not PurePosixPath(name).is_absolute() and '..' not in parts and ':' not in name
        assert name != '.env' and not name.startswith(('.git/', 'vendor/', 'node_modules/', 'ui_worktree/'))
        assert not name.startswith('storage/') or name.endswith('/.gitignore')
        bundle.write(path, name)
with zipfile.ZipFile(temporary) as bundle:
    assert bundle.testzip() is None and len(bundle.namelist()) == len(set(bundle.namelist()))
    for name, expected in {**manifest, **evidence}.items():
        assert hashlib.sha256(bundle.read(name)).hexdigest() == expected, name
assert sha(previous) == previous_sha, 'Previous ZIP changed'
temporary.rename(archive)
archive_sha = sha(archive)
archive.with_suffix('.zip.sha256').write_text(f'{archive_sha}  {archive.name}\n', encoding='utf-8', newline='\n')
result = {**acceptance, 'created_utc': datetime.datetime.now(datetime.timezone.utc).isoformat(),
          'archive': archive.name, 'sha256': archive_sha, 'bytes': archive.stat().st_size,
          'zip_entries': len(export), 'evidence_manifest_entries': len(evidence),
          'crc_all_entries': 'PASS', 'source_and_evidence_byte_hashes': 'PASS', 'known_secret_scan': scan,
          'previous_zip_preserved': True,
          'excluded': ['runtime .env/credentials', '.git', 'vendor/node_modules', 'private storage/databases/dumps',
                       'workbook bytes', 'other worktrees', 'previous ZIP/bundle/patch', 'self-referential final archive report']}
(folder / 'archive-verification.json').write_text(json.dumps(result, indent=2), encoding='utf-8')
print(json.dumps(result, indent=2))
