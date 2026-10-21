"""Read-only verification of the retained candidate and its execution evidence.

Run from any directory. Outputs only this dated evidence directory; never
rebuilds, extracts the application, rewrites the old candidate, or contacts a host.
"""
from pathlib import Path, PurePosixPath
import datetime
import hashlib
import json
import subprocess
import zipfile

folder = Path(__file__).resolve().parent
root = folder.parents[2]
handoff = root / 'hands-off to ChatGPT'
prior = handoff / 'evidence/post-integration'
tested = 'a542a233d5186ffa507724044686e674cb559045'
expected_zip = '811a5f5a80e7f336865b23083b5319ecc729343e9bf5166e0204999d103d3b96'
archive = handoff / 'TSL_Business_RELEASE_CANDIDATE_2026-10-21.zip'
digest = lambda data: hashlib.sha256(data).hexdigest()
read = lambda path: json.loads(path.read_text(encoding='utf-8-sig'))
git = lambda *args: subprocess.check_output(['git', *args], cwd=root, text=True).strip()
head = git('rev-parse', 'HEAD')
assert git('branch', '--show-current') == 'codex/master-integration'
assert not git('diff', tested, '--name-only', '--', '.', ':!hands-off to ChatGPT'), 'Application differs from tested revision'
assert not git('status', '--short', '--untracked-files=no'), 'Tracked baseline changed'
for ancestor in [tested, '3bff9381c60a6bea7eb5c1be721e7986e11156c6', 'a019a9444fc01ee497249fa67f6191df3205294a']:
    subprocess.run(['git', 'merge-base', '--is-ancestor', ancestor, head], cwd=root, check=True)
zip_hash = digest(archive.read_bytes())
assert zip_hash == expected_zip
assert archive.with_suffix('.zip.sha256').read_text(encoding='utf-8-sig').split()[0] == zip_hash
with zipfile.ZipFile(archive) as bundle:
    names = bundle.namelist()
    assert len(names) == len(set(names)) and bundle.testzip() is None
    for name in names:
        path = PurePosixPath(name)
        assert not path.is_absolute() and '..' not in path.parts and ':' not in name
        assert name != '.env' and not name.startswith(('.git/', 'vendor/', 'node_modules/', 'ui_worktree/'))
        assert not name.startswith('storage/') or name.endswith('/.gitignore')
    manifest = bundle.read('hands-off to ChatGPT/SOURCE_HASHES.sha256').decode('utf-8-sig').splitlines()
    for line in manifest:
        expected, name = line.split('  ', 1)
        assert digest(bundle.read(name)) == expected, 'Archive byte mismatch: ' + name
        assert digest((root / name).read_bytes()) == expected, 'Checkout byte mismatch: ' + name
    assert tested in (handoff / 'SOURCE_REVISION.txt').read_text(encoding='utf-8-sig')
    for name in ['release-evidence-verification.json', 'secret-scan.json']:
        assert json.loads(bundle.read('hands-off to ChatGPT/evidence/post-integration/' + name))['status'] == 'PASS'
frozen = read(prior / 'frozen-source.json')
assert frozen['tested_source_revision'] == tested
for name, expected in frozen['files'].items():
    assert digest((root / name).read_bytes()) == expected, name
index = read(prior / 'release-checks.json')
for command in index['commands']:
    assert command['exit_code'] == 0 and digest((prior / command['log']).read_bytes()) == command['log_sha256'], command['log']
screenshots = index['screenshot_sha256']
for name, expected in screenshots.items():
    assert digest((prior / name).read_bytes()) == expected, name
result = {
    'status': 'PASS', 'checked_utc': datetime.datetime.now(datetime.timezone.utc).isoformat(),
    'git_head': head, 'branch': git('branch', '--show-current'), 'tested_source_revision': tested,
    'application_diff_from_tested_source': [], 'tracked_baseline_changes': [],
    'ui_merge_and_ui_commit_ancestry': 'PASS',
    'archive': str(archive.relative_to(root)), 'archive_bytes': archive.stat().st_size,
    'sha256': zip_hash, 'sidecar_matches': True, 'zip_crc': 'PASS',
    'zip_entries': len(names), 'archive_and_checkout_source_build_hashes': len(manifest),
    'frozen_application_hashes': len(frozen['files']),
    'prior_command_log_hashes': len(index['commands']), 'prior_screenshot_hashes': len(screenshots),
    'verification_scope': 'Fresh integrity/ancestry verification; previous acceptance executions retained, not rerun or relabelled as new execution.'
}
(folder / 'baseline-verification.json').write_text(json.dumps(result, indent=2), encoding='utf-8')
print(json.dumps(result, indent=2))
