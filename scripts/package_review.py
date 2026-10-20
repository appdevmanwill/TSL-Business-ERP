#!/usr/bin/env python3
"""Create a source/build/evidence review ZIP without local secrets or runtime data."""
from __future__ import annotations

import hashlib
import json
import re
import subprocess
import zipfile
from pathlib import Path

root = Path(__file__).resolve().parents[1]
out = root / 'hands-off to ChatGPT'
archive = out / 'TSL_Business_RELEASE_CANDIDATE_2026-10-20.zip'
sidecar = archive.with_suffix('.zip.sha256')
tracked = subprocess.check_output(['git', '-c', 'core.quotepath=false', 'ls-files', '-z'], cwd=root).decode('utf-8').split('\0')
revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=root).decode().strip()
dirty_source = subprocess.check_output(['git', 'diff', 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT'], cwd=root).decode().strip()
if dirty_source:
    raise RuntimeError('Commit reviewed source before packaging: ' + dirty_source)
source: dict[str, Path] = {}
for name in filter(None, tracked):
    if name.startswith(('hands-off to ChatGPT/', 'vendor/', 'node_modules/', '.git/')):
        continue
    path = root / name
    if path.is_file() and path.resolve().is_relative_to(root):
        source[name] = path
for path in (root / 'public/build').rglob('*'):
    if path.is_file():
        source[path.relative_to(root).as_posix()] = path
if (root / 'public/hot').exists():
    raise RuntimeError('A development hot-file is active; freeze the reviewed build before packaging.')
manifest = {name: hashlib.sha256(path.read_bytes()).hexdigest() for name, path in sorted(source.items())}
(out / 'SOURCE_HASHES.sha256').write_text(''.join(f'{digest}  {name}\n' for name, digest in manifest.items()), encoding='utf-8', newline='\n')

# Compare exported bytes to actual generated local secrets without ever printing their values.
secrets: set[bytes] = set()
for line in (root / '.env').read_text(encoding='utf-8').splitlines():
    key, sep, value = line.partition('=')
    if sep and key in {'APP_KEY', 'DB_PASSWORD', 'NTK_AI_ENGINE_TOKEN', 'MAIL_PASSWORD'}:
        value = value.strip().strip('"').strip("'")
        if len(value) >= 8:
            secrets.add(value.encode())
            if value.startswith('base64:'):
                secrets.add(value[7:].encode())
def collect_passwords(value):
    if isinstance(value, dict):
        for key, child in value.items():
            if isinstance(child, str) and ('password' in key.lower() or key.lower().endswith('token')) and len(child) >= 8:
                secrets.add(child.encode())
            else:
                collect_passwords(child)
    elif isinstance(value, list):
        for child in value:
            collect_passwords(child)

for name in ['browser-fixture.json', 'mysql-admin.json']:
    path = root / 'storage/framework/testing' / name
    if path.is_file():
        collect_passwords(json.loads(path.read_text(encoding='utf-8')))
export = dict(source)
for path in out.glob('*'):
    if path.is_file() and path.suffix in {'.md', '.txt', '.sha256'} and path != sidecar and not path.name.endswith('.zip.sha256'):
        export[path.relative_to(root).as_posix()] = path
for path in (out / 'evidence/post-integration').rglob('*'):
    if path.is_file() and not path.name.endswith('.tmp'):
        export[path.relative_to(root).as_posix()] = path
hits: list[str] = []
for name, path in export.items():
    payload = path.read_bytes()
    if any(secret in payload for secret in secrets) or re.search(rb'--(?:extension_server_)?csrf_token\s+[0-9a-fA-F]{8}-[0-9a-fA-F-]{27,}', payload):
        hits.append(name)
scan = {'status': 'FAIL' if hits else 'PASS', 'files_checked': len(export), 'generated_secret_values_checked': len(secrets), 'matching_files': hits, 'scope': 'Known generated local secrets and native control-token arguments. No blanket certification of all possible secrets.'}
scan_path = out / 'evidence/post-integration/secret-scan.json'
scan_path.write_text(json.dumps(scan, indent=2), encoding='utf-8')
if hits:
    raise RuntimeError('Portable handoff secret scan failed; inspect matching file names in secret-scan.json.')
export[scan_path.relative_to(root).as_posix()] = scan_path
verification_path = out / 'evidence/post-integration/archive-verification.json'
export.pop(verification_path.relative_to(root).as_posix(), None)
temporary = archive.with_suffix('.zip.tmp')
with zipfile.ZipFile(temporary, 'w', zipfile.ZIP_DEFLATED, compresslevel=6) as bundle:
    for name, path in sorted(export.items()):
        bundle.write(path, name)
with zipfile.ZipFile(temporary) as bundle:
    if bundle.testzip() is not None:
        raise RuntimeError('Archive CRC verification failed.')
    for name, digest in manifest.items():
        if hashlib.sha256(bundle.read(name)).hexdigest() != digest:
            raise RuntimeError(f'Source changed during packaging: {name}')
    if any(name == '.env' or name.startswith(('node_modules/', 'vendor/', '.git/')) or (name.startswith('storage/') and not name.endswith('/.gitignore')) for name in bundle.namelist()):
        raise RuntimeError('Private/runtime/dependency files entered the source review archive.')
temporary.replace(archive)
digest = hashlib.sha256(archive.read_bytes()).hexdigest()
sidecar.write_text(f'{digest}  {archive.name}\n', encoding='utf-8')
verification = {'status': 'PASS', 'source_revision': revision, 'archive': archive.name, 'sha256': digest, 'bytes': archive.stat().st_size, 'source_and_build_files': len(manifest), 'archive_entries': len(export), 'crc_verified': True, 'source_bytes_rechecked_in_zip': True, 'excluded': ['.env', '.git', 'vendor', 'node_modules', 'runtime databases/dumps', 'generated logins/admin secrets', 'other worktrees', 'premerge logs/ZIP/bundle/patch (preserved separately)']}
verification_path.write_text(json.dumps(verification, indent=2), encoding='utf-8')
print(json.dumps(verification))
