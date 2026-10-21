"""Independent read-only byte/CRC/evidence verification of the new candidate."""
from pathlib import Path, PurePosixPath
import hashlib
import json
import subprocess
import zipfile

folder = Path(__file__).resolve().parent
root = folder.parents[2]
handoff = root / 'hands-off to ChatGPT'
tested = '3799fc4847a26f4173c98856434c6a4a13dab151'
archive = handoff / 'TSL_Business_RELEASE_CANDIDATE_TAX_COPY_2026-10-21.zip'
sha = lambda p: hashlib.sha256(p.read_bytes()).hexdigest()
actual = sha(archive)
assert archive.with_suffix('.zip.sha256').read_text(encoding='utf-8-sig').split()[0] == actual
with zipfile.ZipFile(archive) as bundle:
    names = bundle.namelist()
    assert len(names) == len(set(names)) and bundle.testzip() is None
    for name in names:
        p = PurePosixPath(name)
        assert not p.is_absolute() and '..' not in p.parts and ':' not in name
        assert name != '.env' and not name.startswith(('.git/', 'vendor/', 'node_modules/', 'ui_worktree/'))
        assert not name.startswith('storage/') or name.endswith('/.gitignore')
    counts = {}
    for manifest in ['SOURCE_HASHES.sha256', 'TAX_COPY_EVIDENCE_HASHES.sha256']:
        rows = bundle.read('hands-off to ChatGPT/' + manifest).decode('utf-8-sig').splitlines()
        for row in rows:
            expected, name = row.split('  ', 1)
            assert hashlib.sha256(bundle.read(name)).hexdigest() == expected, name
            assert sha(root / name) == expected, name
        counts[manifest] = len(rows)
    acceptance = json.loads(bundle.read('hands-off to ChatGPT/evidence/tax-copy-2026-10-21/release-acceptance.json'))
    assert acceptance['status'] == 'PASS' and acceptance['tested_application_revision'] == tested
    browser = json.loads(bundle.read('hands-off to ChatGPT/evidence/tax-copy-2026-10-21/browser-results.json'))
    assert browser['status'] == 'PASS' and browser['source_revision'] == tested
    assert browser['build_manifest_sha256'] == sha(root / 'public/build/manifest.json')
    for shot in browser['screenshots']:
        name = 'hands-off to ChatGPT/evidence/tax-copy-2026-10-21/' + shot['path']
        assert hashlib.sha256(bundle.read(name)).hexdigest() == shot['sha256']
    assert json.loads(bundle.read('hands-off to ChatGPT/evidence/tax-copy-2026-10-21/secret-scan.json'))['status'] == 'PASS'
    assert tested in bundle.read('hands-off to ChatGPT/SOURCE_REVISION.txt').decode('utf-8')
assert not subprocess.check_output(['git', 'diff', tested, 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT'], cwd=root).strip()
assert not subprocess.check_output(['git', 'diff', 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT'], cwd=root).strip()
previous = handoff / 'TSL_Business_RELEASE_CANDIDATE_2026-10-21.zip'
assert sha(previous) == '811a5f5a80e7f336865b23083b5319ecc729343e9bf5166e0204999d103d3b96'
report = {'status': 'PASS', 'archive': archive.name, 'sha256': actual, 'bytes': archive.stat().st_size,
          'zip_entries': len(names), 'manifest_entries': counts, 'all_crc_and_manifest_bytes': 'PASS',
          'tested_application_revision': tested, 'final_screenshots': len(browser['screenshots']),
          'known_secret_scan_embedded': 'PASS', 'previous_zip_preserved': True,
          'scope': 'Independent read-only artifact verification; no production or legal approval'}
(folder / 'independent-archive-verification.json').write_text(json.dumps(report, indent=2), encoding='utf-8')
print(json.dumps(report, indent=2))
