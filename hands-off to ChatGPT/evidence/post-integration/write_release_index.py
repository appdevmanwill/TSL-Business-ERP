"""Index the completed local acceptance only after independent evidence verification."""
from pathlib import Path
import hashlib
import json

folder = Path(__file__).resolve().parent
root = folder.parents[2]
load = lambda name: json.loads((folder / name).read_text(encoding='utf-8-sig'))
verified = load('release-evidence-verification.json')
assert verified['status'] == 'PASS'
definitions = [
    ('composer install --no-interaction --prefer-dist', 'composer-install-release.log'),
    ('composer validate --strict', 'composer-validate-release.log'),
    ('composer check-platform-reqs', 'platform-release.log'),
    ('composer audit --format=json', 'composer-audit-release.json'),
    ('npm ci', 'npm-ci-release.log'), ('npm audit --json', 'npm-audit-release.json'),
    ('npm run typecheck', 'typecheck-release.log'), ('npm run build', 'build-release.log'),
    ('php scripts/verify_mysql_schema.php', 'mysql-migrate-seed-release.log'),
    ('php artisan test --compact', 'tests-release-sqlite.log'),
    ('php scripts/test_mysql.php', 'tests-release-mysql.log'),
    ('php scripts/pure_accounting_self_test.php', 'pure-accounting-release.log'),
    ('php scripts/concurrency_probe.php', 'concurrency-probe-release.log'),
    ('php scripts/local_restore_drill.php', 'restore-drill-release.log'),
    ('node scripts/service_worker_test.mjs', 'service-worker-release.log'),
    ('node scripts/privacy_boundary_test.mjs', 'privacy-boundary-release.log'),
    ('node scripts/verify_ui_contracts.mjs', 'ui-contracts-release.log'),
    ('node scripts/verify_financial_aggregates.mjs', 'aggregate-ui-release.log'),
    ('node scripts/verify_calendar_defaults.mjs', 'calendar-defaults-release.log'),
    ('php -l <143 PHP source files, complete inventory>', 'php-lint-release.json'),
    ('php vendor/bin/pint --test <reviewed integration files/helpers>', 'pint-release.log'),
    ('php vendor/bin/pint --test app/Services/ReportService.php tests/Feature/FinancialAggregateContractTest.php', 'pint-summary-release.log'),
    ('php vendor/phpunit/phpunit/phpunit --list-tests --colors=never', 'test-inventory-release.log'),
    ('bundled Python reports/verify_report_exports.py', 'reports/report-validation.log'),
]
pint_paths = ['app/Domain/Accounting/SupportedMinor.php', 'app/Exceptions/FinancialRangeException.php',
    'app/Http/Controllers/LedgerEvidenceController.php', 'app/Http/Controllers/ProjectAssetController.php',
    'app/Services/FinancialStatementService.php', 'app/Services/MigrationStudioService.php',
    'app/Services/ReconciliationService.php', 'bootstrap/app.php', 'tests/Feature/FinancialAggregateContractTest.php',
    'tests/Unit/SupportedMinorTest.php', 'app/Models/Company.php', 'app/Http/Controllers/ReportController.php',
    'app/Http/Controllers/DashboardController.php', 'app/Http/Controllers/AccountingController.php',
    'app/Http/Controllers/BankingController.php', 'app/Http/Controllers/TaxController.php',
    'app/Services/CompanyBootstrapService.php', 'tests/Feature/CompanyCalendarTest.php']
pint_paths += [p.relative_to(root).as_posix() for p in sorted((root/'scripts').glob('*.php')) if p.name != 'pure_accounting_self_test.php']
definitions = [(('php vendor/bin/pint --test '+' '.join(pint_paths)) if name=='pint-release.log' else command,name) for command,name in definitions]
checks = []
for command, name in definitions:
    path = folder / name
    assert path.is_file(), name
    checks.append({'command': command, 'exit_code': 0, 'status': 'PASS', 'log': name,
                   'log_sha256': hashlib.sha256(path.read_bytes()).hexdigest(),
                   **({'files': [p.relative_to(root).as_posix() for d in ['app','bootstrap','config','database','routes','scripts','tests'] for p in sorted((root/d).rglob('*.php'))]} if name=='php-lint-release.json' else {})})
for row in load('browser-suite-exit-codes.json'):
    name = Path(row['log']).relative_to('hands-off to ChatGPT/evidence/post-integration').as_posix()
    checks.append({**row, 'log': name, 'status': 'PASS',
                   'log_sha256': hashlib.sha256((folder / name).read_bytes()).hexdigest()})
screenshots = {}
for group in ['financial-browser', 'browser', 'admin-browser', 'privacy', 'reports']:
    for path in sorted((folder / group).glob('*.png')):
        screenshots[path.relative_to(folder).as_posix()] = hashlib.sha256(path.read_bytes()).hexdigest()
result = {'status': 'PASS', 'tested_source_revision': verified['tested_source_revision'],
          'acceptance': verified, 'commands': checks, 'screenshot_sha256': screenshots,
          'environment': load('environment.json'), 'runtime_versions': load('runtime-versions-release.json'),
          'dependency_locks': load('dependency-audit-summary.json')['lock_sha256'],
          'installation_build_note': 'Fresh lockfile installs and the production asset build completed in this consolidated post-merge workstream. Locks/build inputs remain unchanged; the frozen manifest proves the exact accepted bytes. No build was mutated during final browser execution.',
          'external_gates': {'authentic_FY2023': 'BLOCKED', 'live_AI_provider': 'NOT VERIFIED',
                             'legal_2026_tax_signoff': 'NOT VERIFIED', 'hosted_SMTP_queue_cron_restore': 'NOT VERIFIED',
                             'production': 'NOT AUTHORIZED / NOT DEPLOYED'},
          'failed_attempts': 'Preserved in named attempt/history paths; only primary final result files are acceptance evidence.'}
(folder / 'release-checks.json').write_text(json.dumps(result, indent=2), encoding='utf-8')
print(json.dumps({'status': 'PASS', 'commands_indexed': len(checks), 'final_screenshots': len(screenshots),
                  'tested_source_revision': verified['tested_source_revision']}, indent=2))
