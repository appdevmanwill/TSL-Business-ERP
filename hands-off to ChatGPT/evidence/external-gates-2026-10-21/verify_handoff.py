"""Seal supplemental external-gate evidence without changing the release candidate.

No provider or hosted service is contacted. Known local secrets are compared in
memory only; output contains counts and matching filenames, never secret values.
"""
from pathlib import Path
import ast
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
git = lambda *args: subprocess.check_output(['git', *args], cwd=root, text=True).strip()
expected_head = '582419f17277ed47d4bada34d42ac6f8de2715a9'
expected_zip = '811a5f5a80e7f336865b23083b5319ecc729343e9bf5166e0204999d103d3b96'
assert git('rev-parse', 'HEAD') == expected_head
assert not git('status', '--short', '--untracked-files=no')
assert not git('diff', 'a542a233d5186ffa507724044686e674cb559045', '--name-only', '--', '.', ':!hands-off to ChatGPT')
baseline = read(folder / 'baseline-verification.json')
assert baseline['status'] == 'PASS' and baseline['sha256'] == expected_zip
for line in (handoff / 'SOURCE_HASHES.sha256').read_text(encoding='utf-8-sig').splitlines():
    expected, name = line.split('  ', 1)
    assert sha(root / name) == expected, name
archive = handoff / 'TSL_Business_RELEASE_CANDIDATE_2026-10-21.zip'
assert sha(archive) == expected_zip
assert archive.with_suffix('.zip.sha256').read_text(encoding='utf-8-sig').split()[0] == expected_zip
with zipfile.ZipFile(archive) as bundle:
    assert bundle.testzip() is None
instructions = read(folder / 'instruction-archive-verification.json')
assert instructions['integrity'] == 'PASS'
assert sha(Path(instructions['zip'])) == instructions['sha256']
assert not (root / 'files/files').exists()
for item in instructions['documents']:
    assert sha(Path(item['path'])) == item['sha256']
inventory = read(folder / 'approved-input-inventory.json')
assert inventory['status'] == 'BLOCKED OWNER INPUT' and not inventory['authentic_filename_matches']
checks = read(folder / 'new-checks.json')
assert len(checks) == 3
for check in checks:
    assert check['exit_code'] == check['expected_exit_code']
    assert sha(folder / check['log']) == check['log_sha256']
staging = read(folder / 'staging-review/staging-readiness-evidence.json')
assert not staging['staging_target_supplied'] and not staging['staging_deployment_authorized_for_named_target']
assert all(item['exit_code'] == 0 for item in staging['local_commands'])
for name, expected in staging['reviewed_source_hashes'].items():
    assert sha(root / name) == expected, name
for name, expected in staging['evidence_hashes'].items():
    assert sha(folder / 'staging-review' / name) == expected, name
ai = read(folder / 'ai-review/configuration-probe.json')
assert ai['ai_mode'] == 'off' and not ai['endpoint_configured'] and not ai['token_configured']
assert not ai['allow_paid_fallback'] and ai['outbound_requests_performed'] == 0
assert all(mode == 'off' for mode in ai['effective_modes'].values())
execution = read(folder / 'ai-review/execution.json')
assert all(item['exit_code'] == 0 for item in execution['commands'])
assert 'OK (3 tests, 13 assertions)' in (folder / 'ai-review/targeted-ai-tests.log').read_text(encoding='utf-8')
ai_hashes = read(folder / 'ai-review/hashes.json')
for item in ai_hashes['reviewed_source']:
    assert sha(root / item['path']) == item['sha256'], item['path']
for item in ai_hashes['evidence']:
    assert sha(folder / 'ai-review' / item['path']) == item['sha256'], item['path']
tax = read(folder / 'tax-review/tax-code-review-evidence.json')
for item in tax['source_files']:
    assert sha(root / item['path']) == item['sha256'], item['path']
reports = [handoff / name for name in [
    'STAGING_READINESS_STATUS.md', 'EXTERNAL_GATES.md', 'TEST_RESULTS_EXTERNAL.md',
    'CHANGES_EXTERNAL.md', 'BLOCKERS_EXTERNAL.md', 'SOURCE_REVISION_EXTERNAL.txt']]
assert all(path.is_file() and path.stat().st_size > 0 for path in reports)
assert (folder / 'tax-review/TAX_ACCEPTANCE_MATRIX_2026-10-21.md').is_file()
for script in folder.rglob('*.py'):
    ast.parse(script.read_text(encoding='utf-8'), filename=str(script))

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
exports = sorted(reports + [p for p in folder.rglob('*') if p.is_file()])
hits = []
for path in exports:
    payload = path.read_bytes()
    if any(value in payload for value in secrets) or re.search(rb'-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----', payload):
        hits.append(path.relative_to(root).as_posix())
assert not hits, 'Secret/private-key match in supplemental filenames: ' + ', '.join(hits)

result = {
    'status': 'PASS', 'checked_utc': datetime.datetime.now(datetime.timezone.utc).isoformat(),
    'command': 'python "hands-off to ChatGPT/evidence/external-gates-2026-10-21/verify_handoff.py"',
    'exit_code': 0, 'source_head': expected_head, 'application_changes': [],
    'retained_archive_sha256': expected_zip, 'archive_crc': 'PASS',
    'new_command_executions_verified': len(checks) + len(staging['local_commands']) + len(execution['commands']),
    'ai_targeted_tests': {'tests': 3, 'assertions': 13, 'transport': 'FAKE', 'database': 'SQLite :memory:'},
    'reviewed_staging_source_hashes': len(staging['reviewed_source_hashes']),
    'reviewed_ai_source_hashes': len(ai_hashes['reviewed_source']),
    'reviewed_tax_source_hashes': len(tax['source_files']),
    'known_secret_scan': {'status': 'PASS', 'files_checked': len(exports), 'known_values_compared': len(secrets), 'matching_files': [],
                          'scope': 'Known generated local secrets/private-key markers only; no comprehensive secret or penetration certification'},
    'external_gates': {key: 'BLOCKED OWNER INPUT' for key in ['A', 'B', 'C', 'D']},
    'optional_ai_disposition': 'DEFERRED; AI off',
    'presentation_condition': 'TAX-SCOPE-01; source preserved, no new arithmetic failure reproduced',
    'replacement_zip_created': False, 'remote_actions': [], 'production_verdict': 'NO-GO / NOT AUTHORIZED',
}
payload = json.dumps(result, indent=2) + '\n'
(folder / 'handoff-verification.json').write_text(payload, encoding='utf-8')
(folder / 'handoff-verification.log').write_text(payload, encoding='utf-8')
sealed = sorted(reports + [p for p in folder.rglob('*') if p.is_file()])
manifest = ''.join(f'{sha(path)}  {path.relative_to(root).as_posix()}\n' for path in sealed)
(handoff / 'EXTERNAL_GATE_HASHES.sha256').write_text(manifest, encoding='utf-8', newline='\n')
print(payload)
print(f'Supplemental report/evidence hashes sealed: {len(sealed)}')
