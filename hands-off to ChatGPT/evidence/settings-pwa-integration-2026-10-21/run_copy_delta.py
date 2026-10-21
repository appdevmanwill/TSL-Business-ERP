"""Affected verification for an exactly proven UI-literal-only final correction."""
from pathlib import Path
import subprocess, json, datetime, hashlib, shutil

e = Path(__file__).resolve().parent
root = e.parents[2]
rows = json.loads((e / 'checks.json').read_text(encoding='utf8'))
assert len(rows) == 22 and all(row['exit_code'] == 0 for row in rows)
base = rows[0]['source_revision']
revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=root, text=True).strip()
assert base != revision
proof = json.loads((e / 'copy-delta-source-proof.json').read_text(encoding='utf8'))
assert base == proof['base_revision']
for row in proof['files']:
    old = subprocess.check_output(['git', 'show', base + ':' + row['path']], cwd=root).decode('utf8').replace('\r\n', '\n')
    for before, after in row['literal_replacements'].items():
        assert old.count(before) == 1
        old = old.replace(before, after)
    assert old == (root / row['path']).read_text(encoding='utf8')
before_folder = e / 'pre-copy-pwa-evidence'
before_folder.mkdir(exist_ok=True)
for name in ['public-installability.json', 'pwa-update-browser.json', 'pwa-update-waiting.png']:
    source = e / name
    destination = before_folder / name
    assert not destination.exists()
    shutil.copy2(source, destination)
commands = [
    ('copy-typecheck', ['npm.cmd', 'run', 'typecheck']),
    ('copy-build', ['npm.cmd', 'run', 'build']),
    ('copy-browser', ['node', str(e.relative_to(root) / 'copy_delta_browser.mjs')]),
    ('copy-installability', ['node', str(e.relative_to(root) / 'public_installability.mjs')]),
    ('copy-worker-update', ['node', str(e.relative_to(root) / 'pwa_update_browser.mjs')]),
]
for name, command in commands:
    command[0] = shutil.which(command[0]) or command[0]
    started = datetime.datetime.now(datetime.timezone.utc).isoformat()
    result = subprocess.run(command, cwd=root, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    log = e / (name + '.log')
    log.write_bytes(result.stdout)
    rows.append(dict(name=name, command=subprocess.list2cmdline(command), started_utc=started,
                     finished_utc=datetime.datetime.now(datetime.timezone.utc).isoformat(), exit_code=result.returncode,
                     log=log.name, log_sha256=hashlib.sha256(result.stdout).hexdigest(), source_revision=revision))
    (e / 'checks.json').write_text(json.dumps(rows, indent=2), encoding='utf8')
    print(name + ': exit ' + str(result.returncode), flush=True)
    if result.returncode:
        print(result.stdout.decode('utf8', errors='replace')[-3500:], flush=True)
        raise SystemExit(result.returncode)
assert subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=root, text=True).strip() == revision
print('PASS: exact literal delta and all5 affected verification groups at ' + revision, flush=True)
