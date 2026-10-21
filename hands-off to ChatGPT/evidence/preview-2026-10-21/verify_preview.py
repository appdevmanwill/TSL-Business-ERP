"""Read-only independent checks of the compact preview capsule and rollback files."""
from pathlib import Path, PurePosixPath
import hashlib
import json
import subprocess
import zipfile

folder = Path(__file__).resolve().parent
root = folder.parents[2]
h = root / 'hands-off to ChatGPT'
sha = lambda p: hashlib.sha256(p.read_bytes()).hexdigest()
archive = h / 'TSL_Business_PREVIEW_REVIEW_2026-10-21.zip'
actual = sha(archive)
assert archive.with_suffix('.zip.sha256').read_text(encoding='utf-8-sig').split()[0] == actual
with zipfile.ZipFile(archive) as bundle:
    names = bundle.namelist()
    assert len(names) == len(set(names)) and bundle.testzip() is None
    for name in names:
        p = PurePosixPath(name)
        assert not p.is_absolute() and '..' not in p.parts and ':' not in name
        assert name != '.env' and not name.startswith(('vendor/', 'node_modules/', '.git/', 'ui_worktree/', '.playwright-mcp/'))
        assert not name.startswith('storage/') or name.endswith('/.gitignore')
        assert not name.endswith(('.zip', '.bundle'))
    counts = {}
    for name in ['SOURCE_HASHES.sha256', 'PREVIEW_EVIDENCE_HASHES.sha256']:
        rows = bundle.read('hands-off to ChatGPT/' + name).decode('utf-8-sig').splitlines()
        for row in rows:
            expected, path = row.split('  ', 1)
            assert hashlib.sha256(bundle.read(path)).hexdigest() == expected, path
            assert sha(root / path) == expected, path
        counts[name] = len(rows)
    def read(name):
        return json.loads(bundle.read('hands-off to ChatGPT/evidence/preview-2026-10-21/' + name))
    acceptance = read('release-acceptance.json')
    assert acceptance['status'] == 'PASS'
    tested = acceptance['tested_application_revision']
    commands = read('checks.json')
    assert len(commands) == 14 and all(row['exit_code'] == 0 and row['source_revision'] == tested for row in commands)
    for row in commands:
        assert hashlib.sha256(bundle.read('hands-off to ChatGPT/evidence/preview-2026-10-21/' + row['log'])).hexdigest() == row['log_sha256']
    cleanup = read('cleanup-verification.json')
    assert cleanup['status'] == 'PASS' and not cleanup['deleted']
    for row in cleanup['input_moves'] + cleanup['output_moves']:
        assert sha(root / row['destination']) == row['sha256_after'] == row['sha256_before']
        assert not (root / row['source']).exists()
    for name, expected in cleanup['rollback_sha256'].items():
        assert sha(root / name) == expected
        with zipfile.ZipFile(root / name) as old:
            assert old.testzip() is None
    assert read('secret-scan.json')['status'] == 'PASS'
    assert tested in bundle.read('hands-off to ChatGPT/SOURCE_REVISION.txt').decode('utf-8')
    assert acceptance['build_manifest_sha256'] == sha(root / 'public/build/manifest.json')
    assert read('runtime-verification.json')['status'] == 'PASS'
assert not subprocess.check_output(['git', 'diff', tested, 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT'], cwd=root).strip()
assert not subprocess.check_output(['git', 'diff', 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT'], cwd=root).strip()
result = {'status': 'PASS', 'archive': archive.name, 'sha256': actual, 'bytes': archive.stat().st_size,
          'zip_entries': len(names), 'manifest_entries': counts, 'commands_verified': len(commands),
          'tested_application_revision': tested, 'all_crc_and_byte_hashes': 'PASS',
          'input_moves': len(cleanup['input_moves']), 'output_moves': len(cleanup['output_moves']),
          'rollback_crc_hashes': 'PASS', 'known_secret_scan': 'PASS',
          'owner_visual_review': 'GO', 'production': 'NO-GO / NOT AUTHORIZED',
          'scope': 'Independent read-only package/evidence verification; no hosted or legal certification'}
(folder / 'independent-archive-verification.json').write_text(json.dumps(result, indent=2), encoding='utf-8')
print(json.dumps(result, indent=2))
