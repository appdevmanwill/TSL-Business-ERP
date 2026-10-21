"""Affected release checks, sequentially after the frozen asset build."""
from pathlib import Path
import datetime
import hashlib
import json
import shutil
import subprocess

folder = Path(__file__).resolve().parent
root = folder.parents[2]
commands = [
    ('build', ['npm.cmd', 'run', 'build']),
    ('sqlite', ['php', 'artisan', 'test', '--compact']),
    ('mysql', ['php', 'scripts/test_mysql.php']),
    ('pure-ledger', ['php', 'scripts/pure_accounting_self_test.php']),
    ('worker-policy', ['node', 'scripts/service_worker_test.mjs']),
    ('ui-contracts', ['node', 'scripts/verify_ui_contracts.mjs']),
]
records = []
for name, command in commands:
    started = datetime.datetime.now(datetime.timezone.utc).isoformat()
    command[0] = shutil.which(command[0]) or command[0]
    result = subprocess.run(command, cwd=root, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    log = folder / (name + '.log')
    log.write_bytes(result.stdout)
    records.append({'command': subprocess.list2cmdline(command), 'started_utc': started,
                    'finished_utc': datetime.datetime.now(datetime.timezone.utc).isoformat(),
                    'exit_code': result.returncode, 'log': log.name,
                    'log_sha256': hashlib.sha256(result.stdout).hexdigest()})
    (folder / 'checks.json').write_text(json.dumps(records, indent=2), encoding='utf-8')
    print(f'{name}: exit {result.returncode}', flush=True)
    if result.returncode:
        raise SystemExit(result.returncode)
