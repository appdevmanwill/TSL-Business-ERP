# Reproducible local verification commands

Run in the canonical checkout on Windows PowerShell. All financial/browser fixtures are disposable synthetic data. The private `.env` must select `127.0.0.1:33316 / tsl_business_candidate`; `test_mysql.php` and `verify_mysql_schema.php` select only the separate guarded `tsl_business_tests`. Never transplant these runtime settings to production.

```powershell
composer install --no-interaction --prefer-dist
composer validate --strict
composer check-platform-reqs
composer audit --format=json
npm ci
npm audit --json
npm run typecheck
npm run build
php scripts/verify_mysql_schema.php
php artisan test --compact
php scripts/test_mysql.php
php scripts/pure_accounting_self_test.php
php scripts/concurrency_probe.php
node scripts/service_worker_test.mjs
node scripts/privacy_boundary_test.mjs
node scripts/verify_ui_contracts.mjs
node scripts/verify_financial_aggregates.mjs
node scripts/verify_calendar_defaults.mjs
php scripts/prepare_browser_acceptance.php
$env:TSL_PRIVACY_ACCEPTANCE_READY='1'
node scripts/pwa_privacy_acceptance.mjs
node scripts/browser_financial_acceptance.mjs
node scripts/browser_acceptance.mjs
$env:TSL_ADMIN_BROWSER_READY='1'
node scripts/browser_admin_acceptance.mjs
php scripts/local_restore_drill.php
python scripts/verify_management_fixture.py
python scripts/package_review.py
```

Browser suites must run sequentially against one frozen source/build and the running real Laravel server. `prepare_browser_acceptance.php` creates a fresh synthetic migration input and must run before, never during, acceptance. No personal browser profile is used. Browser outputs disclose direct HTTP assertions and server-assisted fixture prerequisites. `verify_management_fixture.py` intentionally exits 2 while the authentic workbook is absent; that is a BLOCKED input gate, not a passing migration certification.

The direct local server uses `php -S 127.0.0.1:8017 -t <checkout>/public <checkout>/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php` with working directory `<checkout>/public`; it is a development-only server. Start hidden on Windows, keep logs private, and retain the existing isolated MySQL datadir rather than reinitializing it.

Every final command's log/exit code and exact tested revision is indexed in `release-checks.json` and TEST_RESULTS.md. Earlier failed logs are retained separately. The final archive verifier rechecks source/build bytes, CRC, known local secrets and excluded runtime paths. Archive checksum verification is independent of Git ancestry.
