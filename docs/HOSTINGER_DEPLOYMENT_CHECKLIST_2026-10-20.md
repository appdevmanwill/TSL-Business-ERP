# Hostinger Deploy/Restore Checklist — TSL Business

**Deployment target:** Laravel 13+ (requires PHP 8.3+), MySQL/MariaDB, server-side Inertia, built Vite assets, external NTK AI Engine. Official Laravel docs: https://laravel.com/framework/docs/deployment ; scheduler: https://laravel.com/framework/docs/13.x/scheduling . Check specific Hostinger plan before any promise of compatibility.

## Before staging

1. Confirm PHP version/extensions (ctype, curl, DOM, fileinfo, filter, hash, mbstring, openssl, PDO MySQL, session, tokenizer, XML, zip), SSH Composer, Node build procedure, SSL and disk quotas.
2. Make real lockfiles in trusted development environment; install using pinned versions. Avoid building `node_modules` or Composer packages under publicly accessible directory. Do not overwrite `.env` accidentally.
3. Configure separate least-privilege MySQL credentials, `APP_KEY` (secure random), `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://...`, mail transport, server timezone, HTTPS cookies. The NTK AI API is separate HTTPS; keep token secret and default paid fallback false.
4. Set web **document root to `/public`**. Laravel `storage/` and `.env` must not be accessible over HTTP. `storage/app/private` protected. Ensure `storage`, `bootstrap/cache` writable for app user.
5. Use a staging host/database and a disposable dataset. Verify DB + attachment restore before migration. Take verified backups before upgrades.

## Build/deploy (on staging; adapt to plan)

```bash
composer validate
composer install --no-dev --prefer-dist --optimize-autoloader
npm ci
npm run build
php artisan migrate --force
php artisan storage:link
php artisan optimize
php artisan route:list
```

Do not seed demo users or test financial data on production. `php artisan migrate --seed` is for new isolated environments where permission seeding is intended. Scheduler one-minute cron if the Hostinger plan supports it:

```cron
* * * * * cd /absolute/path/to/tsl && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Queue workers need a supported persistent process or a cron-driven bounded `queue:work --stop-when-empty`. For live traffic, verify concurrency, idempotency, retries, timeouts, failed jobs and safe rollbacks. Scheduled jobs must not assume a permanent worker on shared hosting.

## Verification and rollback

- `GET /up`, registration/login company context and permission tests, all P0 financial end-to-end workflows and AI OFF/timeout.
- HTTPS/CSRF/SameSite/session, attachment response policies, storage quota, real PDF/Excel output, external AI endpoint reachability, mail sending.
- Monitoring: error logs, failed jobs, backup checksum + documented restore test, archive retention, alert recipient.
- If errors: stop mutating writes safely, restore last verified code and DB/attachment snapshot; never roll DB backward without an owner-approved data reconciliation plan.

**No production deploy or customer-data import without explicit owner authorization.**
