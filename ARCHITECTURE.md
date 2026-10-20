# TSL Business Architecture

## 1. Authoritative layers

`React/PWA -> Laravel application/domain services -> MySQL/MariaDB`

AI is external:

`TSL Business -> secure adapter -> NTK AI Engine`

The NTK AI Engine never becomes the system of record.

## 2. Financial source of truth

Every authoritative financial statement comes from **posted journal lines**. Operational documents do not maintain a second statutory accounting calculator.

Core business-event flow:

`Draft business event -> validation -> approval where configured -> journal posting -> reports`

Posted records are corrected through reversals / credit notes rather than destructive edits.

## 3. Money and currency

- Monetary values are stored as integer minor units.
- Documents preserve transaction currency and exchange rate.
- The ledger stores functional-currency amounts.
- FX settlement differences are explicitly posted rather than mixing currencies numerically.

## 4. Migration

Historical migration is staged:

`Upload -> Detect -> Analyse -> Map -> Validate -> Review -> Explicit import`

No inferred historical transaction is invented from a summary financial statement.

## 5. Security boundary

- UI visibility is convenience, not authorization.
- Permissions are checked on Laravel routes/services.
- Provider/API secrets stay server-side.
- Attachments live outside the public web root unless intentionally published.

## 6. Hostinger posture

Use PHP OPcache, Laravel config/route/view caches, indexed SQL queries, pagination and database queue/cron processes. AI and large exports should move to queues as the production implementation matures.
