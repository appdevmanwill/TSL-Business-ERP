# Hostinger Deployment Guide

## Recommended topology

- Hostinger PHP application: TSL Business Laravel
- Hostinger MySQL/MariaDB: authoritative database
- Cron: Laravel scheduler every minute
- Queue: database queue worker using Hostinger-supported persistent process or cron-driven `queue:work --stop-when-empty`
- NTK AI Engine: external HTTPS API, never deployed inside this application

## Production steps

```bash
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan migrate --force
php artisan storage:link
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Set document root to `/public`.

Configure `.env` for production MySQL, SMTP and NTK AI Engine credentials. Keep `APP_DEBUG=false`.

Cron example:

```text
* * * * * cd /home/USER/APP && php artisan schedule:run >> /dev/null 2>&1
```

Backups must include database + private attachments and should be restored/tested periodically rather than merely downloaded.
