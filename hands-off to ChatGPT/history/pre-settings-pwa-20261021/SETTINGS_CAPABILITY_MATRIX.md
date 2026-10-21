# TSL Business — Settings Capability & Permissions Matrix
**Document Version:** 1.0.0  
**Date:** October 21, 2026  
**Audited Baseline:** Git commit `49d9317` (`antigravity/settings-pwa-owner-review`) on top of `4fe8aab`  
**Target Audience:** Codex Sol Ultra, Product Owner, Engineering Team  

---

## 1. Capability Status Definitions

- **VERIFIED FUNCTIONAL**: The control submits to an active backend endpoint, passes server validation, updates the persistent store, and directly alters user or system behavior.
- **SAVE-ONLY / NOT APPLIED**: The control persists its value into the database or session, but downstream business logic or view formatting does not yet consume the stored value.
- **READ-ONLY / GUARDED**: The control displays system identity or financial invariants (such as functional currency or statutory slug) and deliberately prevents mutation to protect accounting integrity.
- **BACKEND CONTRACT REQUIRED**: The frontend interface, validation, and user feedback are complete, but activation depends on a dedicated backend endpoint or service contract detailed in `CODEX_BACKEND_CONTRACTS.md`.
- **ROADMAP**: The feature represents planned functionality; the UI displays non-editable status indicators and architectural requirements rather than deceptive form fields.

---

## 2. Settings Capability Matrix

| Tab | Setting / Control | Scope | Required Role | Backend Endpoint / Storage | Status | Notes & Behavior |
| :--- | :--- | :--- | :--- | :--- | :--- | :--- |
| **Branding** | Company Logo Upload | Company | Owner, Admin | `POST /admin/company/logo` (`companies.logo_path`) | **VERIFIED FUNCTIONAL** | Validates PNG, JPEG, WEBP, SVG <= 2MB. Stored in `storage/app/public/company_logos`. Reflected on top navbar and documents. |
| **Branding** | Company Name | Company | Owner, Admin | `companies.name` | **READ-ONLY / GUARDED** | Displays active legal entity name. Mutation guarded to maintain document consistency. |
| **Branding** | Entity Code (Slug) | Company | Owner, Admin | `companies.slug` | **READ-ONLY / GUARDED** | System-generated tenant identifier. |
| **Branding** | Base Operating Currency | Company | Owner, Admin | `companies.base_currency` | **READ-ONLY / GUARDED** | Fixed to `NGN` (Nigerian Naira). Modifying functional currency on a posted ledger corrupts trial balances. |
| **Appearance** | Interface Theme | User | All Users | LocalStorage / Session cookie | **VERIFIED FUNCTIONAL** | Instant switching between Dark, Light, and System modes via CSS class tokens. |
| **Appearance** | User Experience Mode | User | All Users | `PUT /profile` (`users.preferences.mode`) | **VERIFIED FUNCTIONAL** | Switches between Simple Mode and Professional (Full Double-Entry) Mode. |
| **Appearance** | High Contrast Mode | User | All Users | LocalStorage | **ROADMAP** | Planned CSS token inversion for WCAG AAA accessibility. |
| **Appearance** | Reduced Motion | User | All Users | Local CSS Media Query | **VERIFIED FUNCTIONAL** | Respects `prefers-reduced-motion` at OS level automatically. |
| **Region** | Company Timezone | Company | Owner, Admin | `POST /admin/company/settings` (`company_settings.timezone`) | **SAVE-ONLY / NOT APPLIED** | Dropdown with vetted IANA timezones (Africa/Lagos, UTC, Europe/London, America/New_York). Stored in settings table; application currently relies on `config('app.timezone')`. |
| **Region** | Display Locale | Company | Owner, Admin | `POST /admin/company/settings` (`company_settings.locale`) | **SAVE-ONLY / NOT APPLIED** | Dropdown with vetted BCP 47 locales (en-NG, en-GB, en-US, fr-FR). Stored in settings table; translation strings pending. |
| **Region** | Fiscal Year Start | Company | Owner, Admin | `company_settings.fiscal_year_start` | **SAVE-ONLY / NOT APPLIED** | Default: January 1. Used for annual financial close calculations. |
| **PWA** | App Manifest Readiness | Platform | All Users | `public/manifest.json` | **VERIFIED FUNCTIONAL** | Validates presence of 192px/512px standard and maskable PNG icons, theme colors, and scope. |
| **PWA** | Security Context Check | Client | All Users | `window.isSecureContext` | **VERIFIED FUNCTIONAL** | Confirms HTTPS or localhost origin required for service worker and installation. |
| **PWA** | Service Worker Status | Client | All Users | `navigator.serviceWorker` | **VERIFIED FUNCTIONAL** | Reports controlling worker and cache version (`tsl-business-public-v3`). |
| **PWA** | Install App Prompt | Client | All Users | `beforeinstallprompt` event | **VERIFIED FUNCTIONAL** | Triggers native browser install prompt when available; shows OS-specific guidance on iOS/Safari. |
| **PWA** | Update Detection | Client | All Users | Service Worker `update()` | **VERIFIED FUNCTIONAL** | Checks server for updated service worker scripts and prompts user for safe reload. |
| **PWA** | Public Cache Cleanup | Client | All Users | Cache Storage API | **VERIFIED FUNCTIONAL** | Cleans public static assets from cache; strictly isolates and protects session tokens and private records. |
| **PWA** | Company Application Label | Company | Owner, Admin | `company_settings.pwa_name` | **SAVE-ONLY / BACKEND CONTRACT REQUIRED** | Stored in company settings. Dynamic injection into tenant-scoped manifest requires Codex backend route contract. |
| **Email (SMTP)** | SMTP Host & Port | Company | Owner, Admin | `POST /admin/company/settings` (`company_settings.smtp_host`, `smtp_port`) | **SAVE-ONLY / NOT APPLIED** | Validates hostname and numerical port. Stored in settings table; mail transport currently driven by `.env`. |
| **Email (SMTP)** | SMTP Username | Company | Owner, Admin | `POST /admin/company/settings` (`company_settings.smtp_username`) | **SAVE-ONLY / NOT APPLIED** | Persisted safely. |
| **Email (SMTP)** | SMTP Password | Company | Owner, Admin | `POST /admin/company/settings` (`company_settings.smtp_password`) | **SAVE-ONLY / NOT APPLIED** | Masked placeholder displayed. Submitting empty string preserves existing secret on server. |
| **Email (SMTP)** | Sender Email & Name | Company | Owner, Admin | `POST /admin/company/settings` (`company_settings.smtp_from_email`, `smtp_from_name`) | **SAVE-ONLY / NOT APPLIED** | Validates email address format and company display string. |
| **Email (SMTP)** | Send Test Email | Company | Owner, Admin | N/A | **BACKEND CONTRACT REQUIRED** | Requires backend queue worker, credentials decryptor, and rate-limited test delivery endpoint. |
| **AI Policy** | Workspace AI Mode | Company | Owner | `POST /admin/company/settings` (`company_settings.ai_mode`) | **VERIFIED FUNCTIONAL (ENFORCED OFF)** | Options: Off, Chat, Assist. Current server environment hard-clamps execution to Off (`AI_MODE=off`). |
| **AI Policy** | Chat Bar Visibility | Company | Owner | `company_settings.ai_chat_enabled` | **VERIFIED FUNCTIONAL** | Disabled automatically when server AI ceiling is set to Off. |
| **AI Policy** | AI Privacy Panel | Company | All Users | Read-only UI | **VERIFIED FUNCTIONAL** | Truthfully displays zero external API calls and strict posting boundary (AI cannot post or alter ledger). |
| **Team** | User Directory & Roles | Company | Owner, Admin | `GET /admin/users` | **VERIFIED FUNCTIONAL** | Direct link to verified user administration module. |
| **Security** | Personal Profile Update | User | All Users | `PUT /profile` | **VERIFIED FUNCTIONAL** | Updates legal name, display name, username, email, phone number, and job title. |
| **Security** | Password Modification | User | All Users | `PUT /password` | **VERIFIED FUNCTIONAL** | Verifies current password; enforces 10-character minimum; terminates other active sessions. |
| **Security** | Active Session List | User | All Users | `GET /profile` (`sessions` prop) | **VERIFIED FUNCTIONAL** | Displays active client devices, IP addresses, and timestamps. Renders responsive card list on mobile (<640px). |
| **Security** | Current Device Indicator | User | All Users | Session matching | **BACKEND CONTRACT REQUIRED** | Displays truthful "Active Session" badge. Requires backend `is_current` boolean to identify exact calling session safely. |
| **Integrations** | Ledger Auditability Status | Company | All Users | Read-only UI | **VERIFIED FUNCTIONAL** | Discloses double-entry immutability, audit logging, and period lock protection. |
| **Integrations** | Bank Feeds (Open Banking) | Company | Owner, Admin | N/A | **ROADMAP** | Future direct bank synchronization requiring secure OAuth2 banking provider contracts. |
| **Integrations** | Cloud Automated Backups | Company | Owner, Admin | N/A | **ROADMAP** | Future S3/B2 database dump replication. |
| **Integrations** | Webhook Notifications | Company | Owner, Admin | N/A | **ROADMAP** | Future transactional event subscriptions for billing and external ERPs. |
