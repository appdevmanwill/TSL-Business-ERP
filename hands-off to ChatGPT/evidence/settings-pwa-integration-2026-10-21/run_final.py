"""One frozen-source batch; isolated framework tests may run alongside browser QA."""
from pathlib import Path
from concurrent.futures import ThreadPoolExecutor
import datetime, hashlib, json, os, shutil, subprocess, threading

folder = Path(__file__).resolve().parent
root = folder.parents[2]
core = [
    ('composer-validate', ['composer.bat', 'validate', '--strict']),
    ('composer-platform', ['composer.bat', 'check-platform-reqs', '--lock', '--no-dev']),
    ('composer-audit', ['composer.bat', 'audit', '--format=json']),
    ('typecheck', ['npm.cmd', 'run', 'typecheck']),
    ('build', ['npm.cmd', 'run', 'build']),
    ('sqlite', ['php', 'artisan', 'test', '--compact']),
    ('mysql', ['php', 'scripts/test_mysql.php']),
    ('pure-ledger', ['php', 'scripts/pure_accounting_self_test.php']),
    ('worker-policy', ['node', 'scripts/service_worker_test.mjs']),
    ('pwa-management', ['node', 'scripts/pwa_management_test.mjs']),
    ('privacy-boundary', ['node', 'scripts/privacy_boundary_test.mjs']),
    ('ui-contracts', ['node', 'scripts/verify_ui_contracts.mjs']),
]
evidence_path = folder.relative_to(root).as_posix()
browser = [
    ('public-installability', ['node', evidence_path + '/public_installability.mjs']),
    ('settings-browser', ['node', 'scripts/browser_settings_acceptance.mjs']),
    ('preview-browser', ['node', 'scripts/browser_preview_acceptance.mjs']),
    ('financial-browser', ['node', 'scripts/browser_financial_acceptance.mjs']),
    ('admin-browser', ['node', 'scripts/browser_admin_acceptance.mjs']),
    ('prepare-extended-fixture', ['php', 'scripts/prepare_browser_acceptance.php']),
    ('extended-browser', ['node', evidence_path + '/extended_browser.mjs']),
    ('privacy-browser', ['node', 'scripts/pwa_privacy_acceptance.mjs']),
]
tail = [('concurrency', ['php', 'scripts/concurrency_probe.php']), ('restore-drill', ['php', 'scripts/local_restore_drill.php'])]
ordered = [name for name, _ in core + browser + tail]
records = {}
lock = threading.Lock()
env = {**os.environ, 'TSL_SETTINGS_ACCEPTANCE': '1', 'TSL_SETTINGS_ACCEPTANCE_READY': '1',
       'TSL_ADMIN_BROWSER_READY': '1', 'TSL_PRIVACY_ACCEPTANCE_READY': '1'}
revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=root, text=True).strip()

def batch(commands):
    for name, command in commands:
        assert subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=root, text=True).strip() == revision
        command = list(command)
        command[0] = shutil.which(command[0]) or command[0]
        started = datetime.datetime.now(datetime.timezone.utc).isoformat()
        result = subprocess.run(command, cwd=root, env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
        log = folder / (name + '.log')
        log.write_bytes(result.stdout)
        record = dict(name=name, command=subprocess.list2cmdline(command), started_utc=started,
                      finished_utc=datetime.datetime.now(datetime.timezone.utc).isoformat(), exit_code=result.returncode,
                      log=log.name, log_sha256=hashlib.sha256(result.stdout).hexdigest(), source_revision=revision)
        with lock:
            records[name] = record
            (folder / 'checks.json').write_text(json.dumps([records[n] for n in ordered if n in records], indent=2), encoding='utf8')
            print(name + ': exit ' + str(result.returncode), flush=True)
            if result.returncode:
                print(result.stdout.decode('utf8', errors='replace')[-3500:], flush=True)
        if result.returncode:
            return False
    return True

if not batch(core[:5]):
    raise SystemExit(1)
with ThreadPoolExecutor(max_workers=2) as pool:
    framework_future = pool.submit(batch, core[5:])
    browser_future = pool.submit(batch, browser)
    success = framework_future.result() and browser_future.result()
if not success or not batch(tail):
    raise SystemExit(1)
assert len(records) == 22
print('PASS: all22 command groups on ' + revision, flush=True)
