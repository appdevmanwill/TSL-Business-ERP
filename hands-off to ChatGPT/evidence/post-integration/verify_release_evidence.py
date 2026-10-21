"""Independently assert this candidate's execution evidence and frozen source bytes."""
from pathlib import Path
import hashlib
import json
import re
import subprocess

folder = Path(__file__).resolve().parent
root = folder.parents[2]
read = lambda name: json.loads((folder / name).read_text(encoding='utf-8-sig'))
digest = lambda path: hashlib.sha256(path.read_bytes()).hexdigest()
frozen = read('frozen-source.json')
revision = frozen['tested_source_revision']
for name, expected in frozen['files'].items():
    assert digest(root / name) == expected, f'Source changed: {name}'
assert digest(root / 'public/build/manifest.json') == frozen['build_manifest_sha256']
assert not subprocess.check_output(['git', 'diff', 'HEAD', '--name-only', '--', '.', ':!hands-off to ChatGPT'], cwd=root).strip()
counts = []
for name, pattern in [('tests-release-sqlite.log', r'Tests:\s+(\d+) passed \((\d+) assertions\)'),
                      ('tests-release-mysql.log', r'OK \((\d+) tests, (\d+) assertions\)')]:
    # Retain the exact raw console log; remove ANSI controls only for parsing.
    plain = re.sub(r'\x1b\[[0-?]*[ -/]*[@-~]', '', (folder / name).read_text(encoding='utf-8-sig'))
    match = re.search(pattern, plain)
    assert match, f'No complete passing suite: {name}'
    counts.append(tuple(map(int, match.groups())))
assert counts == [(99, 947), (99, 947)]
executions = read('browser-suite-exit-codes.json')
assert isinstance(executions, list) and len(executions) == 4
assert {row['suite'] for row in executions} == {'financial', 'general-responsive', 'admin-close', 'privacy'}
assert all(row['exit_code'] == 0 for row in executions)

privacy = read('privacy/privacy-results.json')
assert privacy['status'] == 'PASS' and privacy['source_revision'] == revision
assert privacy['end_identity']['source_revision'] == revision and not privacy['pageErrors']
assert all(row['status'] == 'PASS' for row in privacy['checks'])
assert privacy['build_manifest_sha256'] == frozen['build_manifest_sha256']
financial = read('financial-browser/results.json')
assert financial['commit'] == revision and financial['source_stable']
assert all(row['status'] == 'PASS' for row in financial['checks'])
assert not financial['page_errors'] and not financial['console_errors'] and not financial['http_failures']
assert financial['build_manifest_sha256'] == frozen['build_manifest_sha256']
general = read('browser/browser-results.json')
assert general['source_revision'] == revision and all(row['status'] == 'PASS' for row in general['checks'])
assert not general['pageErrors'] and not general['consoleErrors']
assert general['script_sha256'] == digest(root / 'scripts/browser_acceptance.mjs')
admin = read('admin-browser/results.json')
assert admin['commit'] == revision and all(row['status'] == 'PASS' for row in admin['checks'])
assert not admin['pageErrors'] and not admin['networkErrors']
for name, expected in admin['source_sha256'].items():
    assert digest(root / name) == expected
assert read('browser/synthetic-ledger-snapshot.json')['balanced']
assert read('concurrency-probe-release.json')['status'] == 'PASS'
restore = read('restore-drill-release.json')
assert restore['status'] == 'PASS' and restore['private_file_count'] > 0 and restore['table_counts']
assert read('service-worker-policy.json')['status'] == 'PASS'
assert read('php-lint-release.json')['status'] == 'PASS'
assert read('reports/report-checks.json')['status'] == 'PASS'
assert read('workbook-gate.json')['status'] == 'BLOCKED'
summary = {'status': 'PASS', 'tested_source_revision': revision,
           'sqlite': {'tests': counts[0][0], 'assertions': counts[0][1]},
           'mysql': {'tests': counts[1][0], 'assertions': counts[1][1]},
           'browser_flows': {'financial': len(financial['checks']), 'general_responsive': len(general['checks']),
                             'admin_close': len(admin['checks']), 'privacy': len(privacy['checks'])},
           'frozen_source_files_verified': len(frozen['files']), 'build_manifest_sha256': frozen['build_manifest_sha256'],
           'private_files_restored': restore['private_file_count'], 'tables_restored': len(restore['table_counts']),
           'release_verdict': 'Local release candidate; production NO-GO pending external gates; no deployment authorized'}
(folder / 'release-evidence-verification.json').write_text(json.dumps(summary, indent=2), encoding='utf-8')
print(json.dumps(summary, indent=2))
