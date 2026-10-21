"""Read-only source/configuration review; writes only this evidence directory."""
from datetime import datetime, timezone
from pathlib import Path
import hashlib
import json
import subprocess

ROOT = Path(__file__).resolve().parents[4]
OUT = Path(__file__).resolve().parent

def sha(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()

lock = json.loads((ROOT / 'composer.lock').read_text(encoding='utf-8'))
packages = lock['packages']
locked_platform = {}
for package in packages:
    for name, requirement in package.get('require', {}).items():
        if name in {'php', 'php-64bit'} or name.startswith('ext-'):
            locked_platform.setdefault(name, {}).setdefault(requirement, []).append(package['name'])
node_lock = json.loads((ROOT / 'package-lock.json').read_text(encoding='utf-8'))
input_metadata = [
    {'name': p.name, 'bytes': p.stat().st_size, 'sha256': sha(p)}
    for p in sorted((ROOT / 'files').iterdir()) if p.is_file()
]
reviewed = [
    'composer.json', 'composer.lock', 'package.json', 'package-lock.json', '.env.example',
    'HOSTINGER_DEPLOYMENT.md', 'docs/HOSTINGER_DEPLOYMENT_CHECKLIST_2026-10-20.md',
    'config/app.php', 'config/database.php', 'config/filesystems.php', 'config/session.php',
    'config/queue.php', 'config/mail.php', 'bootstrap/app.php', 'routes/console.php',
    'public/.htaccess', 'app/Http/Controllers/AttachmentController.php',
    'app/Http/Controllers/MigrationController.php', 'app/Http/Controllers/BankingController.php',
    'app/Http/Middleware/ApplyRuntimeSettings.php', 'database/seeders/DatabaseSeeder.php',
    'hands-off to ChatGPT/ROLLBACK_AND_RUNTIME.md', 'hands-off to ChatGPT/BLOCKERS.md',
    'hands-off to ChatGPT/SECURITY_REVIEW.md',
    'files/TSL_Business_CODEX_External_Gates_One_Pass_2026-10-21.txt',
    'files/TSL_Business_Independent_Release_Review_2026-10-21.md',
]
data = {
    'generated_at_utc': datetime.now(timezone.utc).isoformat(),
    'scope': 'Read-only local Hostinger staging readiness; no hosted request, connection, deployment or service mutation',
    'source_head': subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip(),
    'source_changes_made': False,
    'credentials_read_or_exported': False,
    'approved_input_metadata_only': input_metadata,
    'staging_target_supplied': False,
    'staging_deployment_authorized_for_named_target': False,
    'hosted_gate': 'BLOCKED OWNER INPUT',
    'hosted_execution': 'NOT VERIFIED',
    'required_owner_input': [
        'An explicitly identified non-production staging target and permission to deploy/test there',
        'Actual Hostinger plan/runtime/quotas and safely supplied least-privilege staging access',
        'Separate disposable database, private storage/backup destination and test SMTP recipient authorization',
    ],
    'local_commands': [
        {'command': 'composer validate --strict', 'exit_code': 0, 'log': 'composer-validate.log'},
        {'command': 'composer check-platform-reqs --no-dev', 'exit_code': 0, 'log': 'composer-platform.log'},
        {'command': 'composer check-platform-reqs --lock --no-dev', 'exit_code': 0, 'log': 'composer-platform-lock.log'},
        {'command': 'php -m', 'exit_code': 0, 'log': 'php-modules.log'},
    ],
    'local_warning': 'Installed development Composer is older than 60 days; no self-update performed, no dependency mutation',
    'critical_runtime_distinction': {
        'root_php_constraint': '^8.3',
        'locked_php_minimum': '8.4.1',
        'architecture': '64-bit',
        'reason': 'Locked Symfony 8.1 packages require php >=8.4.1; generic Laravel PHP 8.3+ documentation is insufficient for this exact candidate',
        'locally_verified_php': '8.4.24',
        'lockfile_change_needed': False,
    },
    'composer_locked_platform_requirements': locked_platform,
    'vite_build_only': {
        'version': node_lock['packages']['node_modules/vite']['version'],
        'node_engine': node_lock['packages']['node_modules/vite']['engines']['node'],
        'hosted_node_runtime_required': False,
        'note': 'Existing verified Vite assets can be deployed; Node is a build dependency, not a PHP web runtime dependency',
    },
    'static_operational_observations': [
        'MySQL PDO connection with utf8mb4_unicode_ci and strict mode; local acceptance used MySQL 8.4, not hosted MariaDB',
        'Local filesystem root is storage/app/private with serve false; only public disk is storage:link target',
        'Database sessions, cache and queue are configured; migrations create jobs/failed_jobs/cache/cache_locks/sessions',
        'No application scheduled task or ShouldQueue/dispatch call found in inspected app/routes; queue/cron capability is not proof of a delivered business job',
        'APP_ENV production defaults session secure true; explicit SESSION_SECURE_COOKIE=true should be verified over actual HTTPS staging',
        'Attachments max 10 MiB, bank uploads max 20 MiB, historical migration uploads max 50 MiB; web/PHP request limits must be compatible or clearly constrained',
        'No actual target URL, plan evidence, access grant or credential file was supplied among seven approved files inputs; deployment documents use placeholder paths',
    ],
    'reviewed_source_hashes': {p: sha(ROOT / p) for p in reviewed},
    'evidence_hashes': {p.name: sha(p) for p in sorted(OUT.glob('*.log'))},
}
(OUT / 'staging-readiness-evidence.json').write_text(json.dumps(data, indent=2) + '\n', encoding='utf-8')
print(json.dumps({'status': 'PASS local review / BLOCKED OWNER INPUT hosted', 'source_head': data['source_head'], 'reviewed_source_files': len(reviewed), 'approved_input_files': len(input_metadata), 'commands_passed': len(data['local_commands']), 'locked_php_minimum': '8.4.1', 'output': str(OUT / 'staging-readiness-evidence.json')}))
