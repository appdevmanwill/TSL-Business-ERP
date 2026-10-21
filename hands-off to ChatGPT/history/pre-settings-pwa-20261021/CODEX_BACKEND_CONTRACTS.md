# TSL Business — Codex Backend Architecture & Endpoint Contracts
**Document Version:** 1.0.0  
**Date:** October 21, 2026  
**Author:** Antigravity IDE (Gemini 3.8 Flash High)  
**Target Recipient:** Codex Sol Ultra (Independent Backend Auditor & Implementer)  
**Baseline Git Hash:** `4fe8aab` -> `49d9317` (`antigravity/settings-pwa-owner-review`)  

---

## 1. Executive Summary & Purpose

During the Settings and PWA visual overhaul, Antigravity reorganized settings into a clean 9-tab information architecture, eliminated fake controls, and removed prototype marketing jargon. Where frontend controls required server capability that does not yet exist in Laravel, Antigravity intentionally avoided building misleading client-side simulations. 

This document defines the exact, minimal backend API contracts, database attributes, and middleware enhancements required for Codex Sol Ultra to complete the settings lifecycle.

---

## 2. Priority Contract Specifications

### Contract 1: Dynamic Tenant PWA Manifest Route

- **Problem:** `public/manifest.json` is a static file on disk. When a company changes `settings.pwa_name`, the installed application name cannot update dynamically without a server-rendered manifest. Hardcoding tenant logos into static files also risks exposing tenant assets to unauthenticated visitors.
- **Proposed Route:** `GET /pwa/manifest.json`
- **Controller:** `App\Http\Controllers\PwaController@manifest`
- **Middleware:** `web`, `tenant.context` (optional fallback to global product defaults if unauthenticated)
- **Response Contract (JSON):**
```json
{
  "name": "TSL Business — Synthetic Owner Preview Business",
  "short_name": "TSL Business",
  "description": "Professional double-entry bookkeeping, invoicing, and financial management.",
  "start_url": "/?source=pwa",
  "scope": "/",
  "display": "standalone",
  "orientation": "any",
  "theme_color": "#0b1528",
  "background_color": "#0b1528",
  "categories": ["finance", "business", "productivity"],
  "icons": [
    {
      "src": "/icon-192.png",
      "sizes": "192x192",
      "type": "image/png",
      "purpose": "any"
    },
    {
      "src": "/icon-512.png",
      "sizes": "512x512",
      "type": "image/png",
      "purpose": "any"
    },
    {
      "src": "/icon-192-maskable.png",
      "sizes": "192x192",
      "type": "image/png",
      "purpose": "maskable"
    },
    {
      "src": "/icon-512-maskable.png",
      "sizes": "512x512",
      "type": "image/png",
      "purpose": "maskable"
    }
  ]
}
```
- **Blade Link Integration:**
```html
<link rel="manifest" href="{{ route('pwa.manifest') }}">
```

---

### Contract 2: Session Authenticity & Current Device Flag

- **Problem:** `ProfileController::edit` passes an array of active sessions from the database `sessions` table. However, it does not flag which session belongs to the current HTTP request. The UI previously guessed that index `0` was current, causing misidentification when sessions were sorted by creation date or IP.
- **Affected File:** `app/Http/Controllers/ProfileController.php` (or relevant session service)
- **Required Contract Update:**
When transforming sessions for Inertia:
```php
$currentSessionId = request()->session()->getId();

$sessions = collect($rawSessions)->map(function ($sess) use ($currentSessionId) {
    return [
        'id' => substr(hash('sha256', $sess->id), 0, 12), // Masked opaque handle
        'ip_address' => $sess->ip_address,
        'user_agent' => $sess->user_agent,
        'last_active' => Carbon::createFromTimestamp($sess->last_activity)->toIso8601String(),
        'is_current' => ($sess->id === $currentSessionId), // Boolean flag
    ];
});
```
- **Frontend Readiness:** [resources/js/Pages/Profile/Edit.tsx](file:///c:/Users/NTK/Projects/TSL-Nsikan/TSL_Business_Laravel/ui_worktree/resources/js/Pages/Profile/Edit.tsx) is already written to inspect `session.is_current === true` and display the "Active Device" badge accordingly.

---

### Contract 3: SMTP Verification & Test Email Dispatch

- **Problem:** Company settings allow owners to store SMTP credentials (`smtp_host`, `smtp_port`, `smtp_username`, `smtp_password`, `smtp_from_email`, `smtp_from_name`). However, owners cannot verify whether their credentials authenticate successfully without sending a live invoice.
- **Proposed Route:** `POST /admin/company/settings/smtp/test`
- **Controller:** `App\Http\Controllers\Admin\CompanySettingsController@testSmtp`
- **Middleware:** `auth`, `verified`, `role:owner,admin`
- **Request Payload:**
```json
{
  "recipient_email": "accounting@preview-business.ng"
}
```
- **Backend Implementation Logic:**
  1. Decrypt company SMTP credentials from `company_settings`.
  2. Dynamically configure a short-lived `Symfony\Component\Mailer\Transport\Dsn` instance.
  3. Dispatch a signed, branded test email with a 5-second connection timeout.
  4. Return structured JSON with specific error messages for DNS failure, TLS negotiation failure, or authentication rejection.
- **Success Response (200 OK):**
```json
{
  "status": "success",
  "message": "Test message dispatched successfully to accounting@preview-business.ng."
}
```
- **Failure Response (422 Unprocessable Entity):**
```json
{
  "status": "error",
  "message": "SMTP Authentication failed: 535 5.7.8 Error: authentication failed."
}
```

---

### Contract 4: Timezone & Fiscal Calendar Middleware Binding

- **Problem:** The company settings table persists `company_settings.timezone` (e.g. `Africa/Lagos`), but Laravel controllers and SQL queries currently run against the server's default timezone (UTC). This can cause financial period reports (such as Month-to-Date or Year-to-Date) to slice transactions incorrectly across midnight boundaries.
- **Proposed Enhancement:**
  - Create or update `App\Http\Middleware\ApplyCompanyTimezone`:
```php
public function handle(Request $request, Closure $next)
{
    $company = $request->user()?->currentCompany;
    if ($company && !empty($company->settings['timezone'])) {
        $tz = $company->settings['timezone'];
        if (in_array($tz, timezone_identifiers_list())) {
            config(['app.timezone' => $tz]);
            date_default_timezone_set($tz);
        }
    }
    return $next($request);
}
```

---

### Contract 5: Safe Session Revocation Endpoint

- **Problem:** The profile security section displays other active devices, but users currently lack an endpoint to terminate specific remote sessions or revoke all other sessions when credentials are compromised.
- **Proposed Route:** `POST /profile/sessions/revoke-others`
- **Controller:** `App\Http\Controllers\ProfileController@destroyOtherSessions`
- **Middleware:** `auth`, `password.confirm`
- **Logic:** Calls `Auth::logoutOtherDevices($currentPassword)` using Laravel's native session manager, pruning records from the `sessions` table.

---

## 3. Summary of Antigravity Accommodations in Frontend

| Feature Area | Antigravity UI Implementation | Codex Action Required |
| :--- | :--- | :--- |
| **PWA Manifest** | Fully standards-compliant static fallback manifest with 192px/512px PNG and maskable icons. | Implement dynamic `GET /pwa/manifest.json` route to inject tenant-specific `pwa_name`. |
| **Profile Sessions** | Responsive mobile card list; truthful "Active Session" badge without guessing row 0. | Add `is_current` boolean check in `ProfileController::edit`. |
| **Email Delivery** | Two-column clean form; masked secret placeholder; preserves server secret if left empty. | Add `POST /admin/company/settings/smtp/test` endpoint and queue driver integration. |
| **AI Governance** | Read-only status disclosure; hardcoded strict rule badges; disabled controls when ceiling is Off. | Maintain `AI_MODE=off` ceiling until dedicated billing, audit logging, and sandbox contracts are approved. |
