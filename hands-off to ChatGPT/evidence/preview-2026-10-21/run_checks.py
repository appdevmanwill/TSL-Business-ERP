"""One sequential acceptance batch; preserve previous evidence namespaces."""
from pathlib import Path
import datetime
import hashlib
import json
import os
import shutil
import subprocess

folder = Path(__file__).resolve().parent
root = folder.parents[2]
commands = [
    ('composer-validate', ['composer.bat', 'validate', '--strict']),
    ('composer-platform', ['composer.bat', 'check-platform-reqs', '--lock', '--no-dev']),
    ('composer-audit', ['composer.bat', 'audit', '--format=json']),
    ('typecheck', ['npm.cmd', 'run', 'typecheck']),
    ('build', ['npm.cmd', 'run', 'build']),
    ('sqlite', ['php', 'artisan', 'test', '--compact']),
    ('mysql', ['php', 'scripts/test_mysql.php']),
    ('pure-ledger', ['php', 'scripts/pure_accounting_self_test.php']),
    ('worker-policy', ['node', 'scripts/service_worker_test.mjs']),
    ('privacy-boundary', ['node', 'scripts/privacy_boundary_test.mjs']),
    ('ui-contracts', ['node', 'scripts/verify_ui_contracts.mjs']),
    ('preview-browser', ['node', 'scripts/browser_preview_acceptance.mjs']),
    ('financial-browser', ['node', 'scripts/browser_financial_acceptance.mjs']),
    ('privacy-browser', ['node', 'scripts/pwa_privacy_acceptance.mjs']),
]
records = []
env = {**os.environ, 'TSL_PREVIEW_ACCEPTANCE': '1', 'TSL_PRIVACY_ACCEPTANCE_READY': '1'}
for name, command in commands:
    revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=root, text=True).strip()
    command[0] = shutil.which(command[0]) or command[0]
    started = datetime.datetime.now(datetime.timezone.utc).isoformat()
    result = subprocess.run(command, cwd=root, env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    log = folder / (name + '.log')
    log.write_bytes(result.stdout)
    records.append({'name': name, 'command': subprocess.list2cmdline(command), 'started_utc': started,
                    'finished_utc': datetime.datetime.now(datetime.timezone.utc).isoformat(), 'exit_code': result.returncode,
                    'log': log.name, 'log_sha256': hashlib.sha256(result.stdout).hexdigest(), 'source_revision': revision,
                    'environment': {'TSL_PREVIEW_ACCEPTANCE': '1', 'TSL_PRIVACY_ACCEPTANCE_READY': '1'}})
    (folder / 'checks.json').write_text(json.dumps(records, indent=2), encoding='utf-8')
    print(f'{name}: exit {result.returncode}', flush=True)
    if result.returncode:
        print(result.stdout.decode('utf-8', errors='replace')[-2200:], flush=True)
        raise SystemExit(result.returncode)
