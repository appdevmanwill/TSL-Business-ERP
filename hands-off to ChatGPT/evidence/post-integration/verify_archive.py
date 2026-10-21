"""Read-only checksum, CRC, source-manifest and private-path verification."""
from pathlib import Path, PurePosixPath
import hashlib
import json
import zipfile

folder = Path(__file__).resolve().parent
root = folder.parents[2]
handoff = root / 'hands-off to ChatGPT'
archive = handoff / 'TSL_Business_RELEASE_CANDIDATE_2026-10-21.zip'
actual = hashlib.sha256(archive.read_bytes()).hexdigest()
assert archive.with_suffix('.zip.sha256').read_text(encoding='utf-8-sig').split()[0] == actual
with zipfile.ZipFile(archive) as bundle:
    names = bundle.namelist()
    assert len(names) == len(set(names)), 'Duplicate ZIP paths'
    assert bundle.testzip() is None, 'CRC failure'
    for name in names:
        parts = PurePosixPath(name).parts
        assert not PurePosixPath(name).is_absolute() and '..' not in parts
        assert name != '.env' and not name.startswith(('.git/', 'vendor/', 'node_modules/', 'ui_worktree/'))
        assert not name.startswith('storage/') or name.endswith('/.gitignore')
    manifest = bundle.read('hands-off to ChatGPT/SOURCE_HASHES.sha256').decode('utf-8-sig').splitlines()
    for line in manifest:
        expected, name = line.split('  ', 1)
        assert hashlib.sha256(bundle.read(name)).hexdigest() == expected, name
    verification = json.loads(bundle.read('hands-off to ChatGPT/evidence/post-integration/release-evidence-verification.json'))
    assert verification['status'] == 'PASS'
    assert json.loads(bundle.read('hands-off to ChatGPT/evidence/post-integration/secret-scan.json'))['status'] == 'PASS'
result = {'status': 'PASS', 'archive': archive.name, 'sha256': actual, 'bytes': archive.stat().st_size,
          'zip_entries': len(names), 'source_build_manifest_entries': len(manifest),
          'crc_all_entries': 'PASS', 'each_manifest_byte_hash': 'PASS', 'duplicate_or_unsafe_paths': 0,
          'embedded_release_evidence': 'PASS', 'embedded_known_secret_scan': 'PASS',
          'tested_source_revision': verification['tested_source_revision'],
          'scope': 'Independent read-only ZIP verification; no Git ancestry is inferred from an archive.'}
(folder / 'independent-archive-verification.json').write_text(json.dumps(result, indent=2), encoding='utf-8')
print(json.dumps(result, indent=2))
