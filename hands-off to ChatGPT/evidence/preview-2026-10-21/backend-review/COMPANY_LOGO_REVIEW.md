# Company logo backend contract — preview batch

Status: IMPLEMENTED; targeted SQLite verification PASS. Full merged-suite and browser acceptance are owned by the lead integration batch.

No financial calculations, migrations, posting policies or AI behavior changed. No real database, runtime credentials, external service or Git history was changed by this subtask.

## Contract

- `company.logo_url` and Settings `companyRecord.logo_url` are a controlled same-origin relative URL, or `null` when no existing managed image is available. Raw `logo_path` is hidden from Company serialization and removed from shared props.
- `POST /admin/settings/company-logo`: multipart `logo`, existing `settings.manage` permission, current active company only. Accepted content: PNG, JPEG or WebP; maximum 2048 KiB, maximum 2048 × 2048 pixels. SVG, GIF, remote URLs, non-image content and out-of-bounds files are rejected server-side.
- `DELETE /admin/settings/company-logo`: same permission and company boundary; removes only the current application's managed branding file, and clears the company logo reference.
- `GET /companies/{company}/logo`: requires an authenticated active member of the currently selected active company, and the requested company must equal that selection. Returns MIME-checked raster bytes with `private, no-store`, `nosniff` and restrictive CSP. No public storage link or arbitrary path endpoint is added.
- Managed files are stored under private `companies/{id}/branding/{uuid}.{png|jpg|webp}` paths. Existing arbitrary/legacy paths are never converted into public URLs or deleted by the implementation.
- Replacement/removal lock the company record, preserve DB atomicity, audit only branding state/type/size, and remove only previous managed branding files. An unsuccessful DB change removes the newly stored image.

The shell should render a clean fallback for `null` or an image-load failure; a URL may become unavailable after company switching or logout by design.

## Files

`app/Http/Controllers/CompanyLogoController.php`, `app/Models/Company.php`, `app/Http/Middleware/HandleInertiaRequests.php`, `app/Http/Controllers/AdminController.php`, `routes/web.php`, `tests/Feature/CompanyLogoTest.php`.

## Verification

- `php vendor/bin/pint app/Http/Controllers/CompanyLogoController.php app/Models/Company.php app/Http/Middleware/HandleInertiaRequests.php app/Http/Controllers/AdminController.php routes/web.php tests/Feature/CompanyLogoTest.php --test`: PASS.
- `php vendor/bin/phpunit tests/Feature/CompanyLogoTest.php`: PASS, 7 tests / 129 assertions, isolated SQLite memory and fake local storage, `withoutVite()`.
- Tests exercise valid raster formats, replacement/removal, private response headers, hidden storage props, membership and settings permission boundaries, other selected-company/logout access, remote/SVG/GIF/spoofed/oversized/dimension rejection, legacy path protection and tampered file rejection.
- The initial targeted run's two failures came from changing authenticated test identities while retaining Laravel's password-hash session stamp. The fixture now starts a fresh session at account changes; the original failed log is preserved as `company-logo-tests-first.log` and is superseded by `company-logo-tests.log`.

No Composer dependency installation, production deployment, external AI request, application build or full-suite run was performed by this delegated subtask. The root batch owns those consolidated checks.
