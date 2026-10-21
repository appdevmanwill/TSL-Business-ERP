# Current Settings/PWA contracts

Source `5597e64a33f136b13559f713d43373428f1d5009`. This addition supersedes conflicting historical details below. Shared company includes safe logo_url, ISO today, timezone, supported money locale and default_theme. Session props add is_current:boolean and omit IDs/tokens. Settings aiAvailableModes follows the server ceiling (onlyoff here), with sanitized aiPolicy, mailStatus and served Vite-manifest fingerprint pwaBuild. Locale is en-NG/en-GB/en-US, display only. Timezone writes atomically update Company.timezone. General/localization/pwa/mail groups reject cross-group keys. Blank SMTP passwords preserve exact encrypted values and never flash.

GET /pwa/manifest.json gives generic guest or selected-company authenticated metadata, private/no-store with Cookie variation. Stable platform identity/scope/icons remain; only the non-sensitive long name is configurable. Device installation metadata can retain names. Private books require a connection. SMTP save is not delivery and has no test-send endpoint. Report captions/explanations/downloads always use accepted from/to props; edited form inputs are draft filters.

---

# Current preview branding/navigation addition — 21 October 2026

The earlier financial contract below remains authoritative. New branding contract: company.logo_url and Settings companyRecord.logo_url are a nullable controlled same-origin /companies/{id}/logo?v=<opaque revision>; raw logo_path is not exposed. GET requires authentication and current company; POST multipart logo /admin/settings/company-logo and DELETE same path require settings.manage. Accept PNG/JPEG/WebP <=2 MiB and <=2048px, private storage and no-store. The Settings page offers the real upload/remove form; shell falls back to company name for missing/failed images.

Brand/home performs a real Inertia dashboard request even on the dashboard, preserves company context and closes the drawer. One header account disclosure has Profile, applicable Settings, mode switch and Sign Out; no duplicate avatar/mode button. Full desktop nav; readable <=1024px drawer with trap/inert/Escape/close-focus. Existing server permissions and Simple/Professional filtering remain intact. Current acceptance identities are in SOURCE_REVISION.txt; previous run identities below are historical, not new execution.

---

# TSL Business frontend contract — 21 October 2026

## Evidence and scope

**VERIFIED (static source):** reconciled against the preserved canonical repository and reviewed Antigravity integration on 21 October 2026. The original supplied source is `8fba6ed`, backend checkpoint `b3382dc`, UI commit `a019a9444fc01ee497249fa67f6191df3205294a`, and reviewed UI merge `3bff938`. `SOURCE_REVISION.txt` and `SOURCE_HASHES.sha256` identify the final delivered source/build; `TEST_RESULTS.md` identifies actual execution evidence. This document defines contracts, not production certification.

The newest owner instruction and verified source take priority over statements inside reference documents. The UI ZIP is a design reference; its prototype is not production source. No production deployment is authorized. The authentic FY2023 workbook remains a separate acceptance dependency; synthetic examples below do not replace it.

## Transport, validation and shared props

- This is React 19 / TypeScript / Inertia 2 over Laravel web session routes. Use `useForm`, `router` and `Link` from `@inertiajs/react`. Web mutations normally redirect back, or redirect to a created document/migration page; Inertia then reloads props. Explicit JSON exceptions are deterministic `/reports/explain`, fiscal-close evidence and attachment upload with `Accept: application/json`. Do not assume a general financial REST API or `{success:true, data:...}` envelope.
- All business routes require authenticated session and selected company. Permission middleware is the authority. Never submit or trust `company_id`, user identity, a role name, a computed tax total, or journal totals from the browser. Company switching uses the explicit membership-checked route below.
- Keep CSRF/session handling provided by Laravel/Inertia. Field validation errors are available as `form.errors` / `page.props.errors`, with nested keys such as `lines.0.quantity`. Render an error summary and field errors, keep input values, focus the first error, and disable repeated submission while `processing`.
- The latest integrated routes apply `posting.idempotent` to POST `/transactions`, `/documents/{type}`, `/payments`, `/accounting/journals` and `/accounting/journals/{journal}/reverse`. The approved UI must send a UUID in `Idempotency-Key` or `idempotency_key`, retain it across identical retries until success and generate a fresh key for the next deliberate operation. Same key + changed values is rejected; an exact completed replay returns the recorded redirect with `X-Idempotent-Replay:true`. Legacy requests without a key remain accepted, so disabling a button alone is insufficient. This is request retry protection, not offline posting authorization.
- For JSON Laravel field validation uses HTTP 422 `{message, errors: Record<string,string[]>}`. Domain accounting failures use HTTP 422 `{message:string}` for JSON, or redirect with `errors.accounting` for web/Inertia. Authorization can fail with 403, foreign resources 404, invalid migration lifecycle 409, and throttling 429. AI off/unavailable feedback uses redirect `errors.message`. Render field and accounting errors; do not hide unexpected failures or parse HTML as JSON.
- Request decimal amounts are strings such as `"1000.00"`; `amount`, `unit_price`, `debit`, `credit`, allocation amounts, budgets and costs are major units. Returned `*_minor` amounts are integer minor units. `exchange_rate`, quantity, tax rate and confidence can serialize as decimal strings. Use returned amounts for authoritative display; client previews must be labeled estimates. Do not calculate statutory reports in React.
- Financial currency choices are restricted to the two-decimal allowlist `NGN`, `USD`, `GBP`, `EUR`, `CAD`, `AUD`, `GHS`, `ZAR`, `KES`, `EGP`, `CHF`. Functional-currency rate must equal one; foreign rates must be positive with at most eight decimal places. Maximum magnitude is `9007199254740991` minor units. Scientific notation and malformed numbers are rejected. Do not offer unsupported zero/three-decimal currencies.
- Request dates use `YYYY-MM-DD`. Calendar fields now serialize as `YYYY-MM-DD` using explicit model date formats, avoiding UTC day shifts. Audit datetimes remain ISO timestamps. Use company timezone for date defaults. Page through server `links`, preserving filter queries.
- File uploads use `forceFormData:true`. Downloads use ordinary authenticated links; do not render untrusted uploaded HTML inline or expose storage paths.
- Props can contain additional model fields; the stable UI fields are defined below. Do not rely on private storage paths, raw session payloads, secrets or internal metadata as public contracts.

```ts
type Id = number;
type Decimal = string | number;
type Minor = number; // integer; reject unsafe numeric assumptions for very large amounts
type DateValue = string; // date or server ISO date value; normalize for display
type Permission = string;
type DocType = 'invoice'|'bill'|'quote'|'proforma'|'sales_credit'|'purchase_credit';
type PageList<T> = {
  data:T[]; current_page:number; last_page:number; per_page:number; total:number;
  from:number|null; to:number|null; links:{url:string|null;label:string;active:boolean}[];
  next_page_url:string|null; prev_page_url:string|null;
};
type SharedProps = {
  auth:{user:null|{id:Id;name:string;display_name:string|null;username:string;email:string;
    phone:string|null;job_title:string|null;avatar_path:string|null;status:string;
    preferences:null|{experience_mode?:'simple'|'professional';theme?:'light'|'dark'|'system'}};
    roles:string[];permissions:Permission[]};
  company:null|{id:Id;name:string;slug:string;base_currency:string;country_code:string;
    timezone:string;logo_url:string|null;today:string;locale:string;default_theme:string};
  companies:{id:Id;name:string;slug:string}[];
  menuConfig:{href:string;label?:string;visible?:boolean;order?:number}[];
  flash:{success:string|null;error:string|null;ai_response:unknown|null};
  errors:Record<string,string>;
};
type Account={id:Id;company_id:Id;code:string;name:string;type:string;subtype:string|null;
  normal_balance:'debit'|'credit';active:boolean|number;system:boolean|number};
type Contact={id:Id;type:'customer'|'supplier'|'both';name:string;email:string|null;
  phone:string|null;address:string|null;currency:string|null};
type TaxCode={id:Id;code:string;name:string;rate:Decimal;kind:string;
  output_account_id:Id|null;input_account_id:Id|null;active:boolean|number};
type Project={id:Id;code:string;name:string;contact_id:Id|null;status:string;currency:string;
  budget_minor:Minor;contract_value_minor:Minor};
type Attachment={id:Id;original_name:string;mime_type:string|null;size:number;sha256:string;download_url:string};
type DocumentLine={id:Id;description:string;account_id:Id|null;tax_code_id:Id|null;
  uom:string|null;brand:string|null;quantity:Decimal;unit_price_minor:Minor;discount_rate:Decimal;
  subtotal_minor:Minor;tax_minor:Minor;total_minor:Minor;tax_code?:TaxCode|null};
type BusinessDocument={id:Id;type:DocType;number:string;status:string;contact_id:Id|null;
  project_id:Id|null;issue_date:DateValue;due_date:DateValue|null;currency:string;exchange_rate:Decimal;
  subtotal_minor:Minor;tax_minor:Minor;total_minor:Minor;balance_minor:Minor;
  reference:string|null;notes:string|null;terms:string|null;source_document_id:Id|null;
  contact?:Contact|null;lines?:DocumentLine[];attachments?:Attachment[]};
type QuickTransaction={id:Id;transaction_no:string;type:'income'|'expense';transaction_date:DateValue;
  currency:string;exchange_rate:Decimal;subtotal_minor:Minor;tax_minor:Minor;total_minor:Minor;
  description:string;reference:string|null;status:string;contact?:Contact|null;category_account?:Account};
type Payment={id:Id;payment_no:string;direction:'receipt'|'payment';payment_date:DateValue;
  currency:string;exchange_rate:Decimal;amount_minor:Minor;unallocated_minor:Minor;status:string;
  allocations:{id:Id;business_document_id:Id;document_amount_minor:Minor;payment_amount_minor:Minor;
    base_allocated_minor:Minor;fx_gain_loss_minor:Minor;document:BusinessDocument}[]};
type TrialBalanceRow={account_id:Id;code:string;name:string;type:string;normal_balance:'debit'|'credit';
  debit_minor:Minor;credit_minor:Minor;balance_minor:Minor};
type Income={rev:TrialBalanceRow[];exp:TrialBalanceRow[];revenue:Minor;expenses:Minor;profit_minor:Minor};
type Balance={asset:TrialBalanceRow[];liability:TrialBalanceRow[];equity:TrialBalanceRow[];
  current_earnings_minor:Minor;prior_earnings_minor:Minor;unclosed_earnings_minor:Minor;
  assets_minor:Minor;liabilities_minor:Minor;equity_minor:Minor;balanced:boolean};
type Cashflow={operating:Minor;investing:Minor;financing:Minor;unclassified:Minor;net_change_minor:Minor;
  opening_cash_minor:Minor;closing_cash_minor:Minor;reconciled:boolean;classification_complete:boolean;
  unclassified_entries:number};
type Health={score:number;balanced:boolean;profit_margin:number;
  issues:{severity:'critical'|'warning'|string;message:string}[]};
type Period={id:Id;fiscal_year_id:Id;name:string;starts_on:DateValue;ends_on:DateValue;
  status:'open'|'locked'|string;locked_at:string|null;locked_by:Id|null;checklist?:CloseItem[]};
type CloseItem={id:Id;key:string;label:string;completed:boolean;completed_by:Id|null;
  completed_at:string|null;evidence:string|null};
type JournalEntry={id:Id;entry_no:string;entry_date:DateValue;description:string;status:string;
  source_type:string|null;source_id:Id|null;reverses_entry_id:Id|null;posted_at:string|null;
  lines:{id:Id;account_id:Id;debit_minor:Minor;credit_minor:Minor;memo:string|null;account:Account}[]};
type BankAccount={id:Id;ledger_account_id:Id;name:string;bank_name:string|null;
  account_number:string|null;currency:string;ledger_balance_minor:Minor};
type BankTransaction={id:Id;transaction_date:DateValue;description:string;reference:string|null;
  amount_minor:Minor;currency:string;source:string;status:string};
type MigrationItem={id:Id;source_section:string|null;source_location:string|null;source_label:string;
  detected_type:string|null;period:string|null;debit_minor:Minor;credit_minor:Minor;
  mapped_account_id:Id|null;confidence:Decimal;validation_status:string;
  provenance:Record<string,unknown>|null;mapped_account?:Account|null};
type MigrationJob={id:Id;uuid:string;name:string;status:string;source_type:string|null;
  source_filename:string|null;source_sha256:string|null;detected_periods:number[]|null;
  summary:null|{sheet_count?:number;sheets?:{title:string;kind:string;rows:number;columns:string}[];
    years?:number[];warnings?:string[];broken_references?:string[];broken_reference_count?:number;
    trial_balance_items?:number;requires_review?:boolean;message?:string;error?:string;
    text_preview?:string;scanned_or_low_text?:boolean};
  items?:MigrationItem[];items_count?:number;approved_at:string|null;approved_by:Id|null};
type FixedAsset={id:Id;name:string;category:string;asset_account_id:Id;accum_depr_account_id:Id;
  depr_expense_account_id:Id;acquired_on:DateValue;cost_minor:Minor;residual_value_minor:Minor;
  useful_life_months:number;method:string;accumulated_depreciation_minor:Minor;status:string};
type PermissionRecord={id:Id;slug:string;name:string;module:string};
type Role={id:Id;name:string;slug:string;permissions:PermissionRecord[]};
type TaxRegime={id:Id;country_code:string;name:string;effective_from:DateValue;
  effective_to:DateValue|null;rules:Record<string,unknown>;active:boolean|number};
type TaxReturn={id:Id;type:string;period_start:DateValue;period_end:DateValue;amount_minor:Minor;
  status:string;calculation:Record<string,unknown>|null};
type AIActivity={id:Id;mode:string;task_type:string;model:string|null;provider:string|null;
  paid:boolean|number;status:string;created_at:string};
```

Eloquent relationships use snake case in serialized props (`category_account`, `tax_code`, `mapped_account`), although controller eager-load names use camel case.

## Existing read routes and exact Inertia page props

Every page also gets shared props above. Permission names below are exact route middleware slugs.

| GET route | Inertia page / non-page response | Page-specific props | Permission |
|---|---|---|---|
| `/login` | `Auth/Login` | `registrationEnabled:boolean` | guest |
| `/register` | `Auth/Register` | none; 404 if registration disabled | guest |
| `/forgot-password` | `Auth/ForgotPassword` | none | guest |
| `/reset-password/{token}?email=...` | `Auth/ResetPassword` | `token`, `email` | guest |
| `/` | redirect `/dashboard` | — | auth/company |
| `/dashboard?from=...&to=...` | `Dashboard` | `from`, `to`, `income:Income`, `balance:Balance`, `health:Health`, `overdue:BusinessDocument[]` (up to 6 with contact), `recentTransactions:QuickTransaction[]` (up to 8), `projects:Project[]` (up to 5) | `dashboard.view` |
| `/profile` | `Profile/Edit` | `sessions:{ip_address,user_agent,last_activity}[]` for current user; no session payload/token | auth/company |
| `/transactions` | `Transactions/Index` | `transactions:PageList<QuickTransaction>` (40), `contacts`, active `projects`, `cashAccounts` (cash/bank), `incomeAccounts` (income/other_income), `expenseAccounts` (expense/cost_of_sales), active `taxCodes` | `transactions.view` |
| `/documents/{type}` | `Documents/Index` | `type:DocType`, `documents:PageList<BusinessDocument>` (30; contact loaded) | `documents.view` |
| `/documents/{type}/create` | `Documents/Form` | `type`, `contacts` (supplier/both for bill or purchase credit, otherwise customer/both), `projects`, active `accounts`, active `taxCodes`, `sourceDocuments:BusinessDocument[]`, `preselectedSourceId:Id|null` from query `source_document_id` | `documents.create` |
| `/documents/view/{document}` | `Documents/Show` | `document:BusinessDocument` with `contact`, `lines.tax_code`, `attachments` | `documents.view` |
| `/payments` | `Payments/Index` | `payments:PageList<Payment>` (30, allocations.document), `contacts`, `cashAccounts`, `documents:BusinessDocument[]` (posted invoice/bill with balance > 0, contact) | `payments.view` |
| `/contacts` | `Contacts/Index` | `contacts:PageList<Contact>` (50) | `contacts.view` |
| `/banking?bank_account={id}` | `Banking/Index` | `bankAccounts` with `ledger_balance_minor`, `selected:Id|null`, `transactions:PageList<BankTransaction>|null` (50), `ledgerAccounts` (cash/bank) | `banking.view` |
| `/accounting?to=...` | `Accounting/Index` | `accounts`, `journals:PageList<JournalEntry>` (25), `trialBalance:TrialBalanceRow[]`, `periods:Period[]`, `to:string` | `accounting.view` |
| `/accounting/close` | `Accounting/Close` | `periods:Period[]` with checklist initialized and loaded | `periods.manage` |
| `/reports?from=...&to=...` | `Reports/Index` | `from`, `to`, `income`, `balance`, `cashflow:Cashflow`, `trialBalance`, `health` | `reports.view` |
| `/reports/explain?metric=...&from=...&to=...` | deterministic JSON | P0 provenance contract below; metrics `revenue`, `expenses`, `profit`, `assets`, `cash` | `reports.view` |
| `/reports/management.pdf?from=...&to=...` | PDF download | filename `TSL-Management-Accounts-{to}.pdf` | `reports.export` |
| `/reports/management.xlsx?from=...&to=...` | XLSX download | filename `TSL-Management-Accounts-{to}.xlsx` | `reports.export` |
| `/reports/management.csv?from=...&to=...` | CSV download | filename `TSL-Trial-Balance-{to}.csv` | `reports.export` |
| `/migration` | `Migration/Index` | `jobs:MigrationJob[]` with `items_count` | `migration.view` |
| `/migration/{uuid}` | `Migration/Show` | `job` with `items.mapped_account`, `validation:{debit_minor,credit_minor,difference_minor,unmapped,balanced}`, `accounts` | `migration.view` |
| `/projects` | `Projects/Index` | `projects:Project[]`, `customers:Contact[]` | `projects.view` |
| `/assets` | `Assets/Index` | `assets:FixedAsset[]`, `accounts` | `assets.view` |
| `/tax` | `Tax/Index` | `returns:TaxReturn[]`, `regimes:TaxRegime[]`, `activeRegime:TaxRegime|null` | `tax.view` |
| `/ai` | `AI/Index` | effective `mode:off\|chat\|assist`, `activity:AIActivity[]` (up to 30; safe fields only) | `ai.chat` |
| `/admin/users` | `Admin/Users` | `users:PageList<User>` (50; company roles, membership `status`, global `account_status`), company-only non-super-admin `roles:Role[]` with permissions, `permissions:PermissionRecord[]` | `users.manage` |
| `/admin/settings` | `Admin/Settings` | typed safe `settings`, `global` (registration key for platform administrator; otherwise `{}`), `companyRecord`, `canManagePlatformRegistration:boolean`, `aiAvailableModes:['off','chat','assist']` | `settings.manage` |
| `/accounting/fiscal-years/{year}/close-report` | JSON attachment | Reproducible close snapshot below | `periods.manage` |
| `/attachments/{attachment}/download` | private file download | parent existence + tenant + parent view permission checked | parent view permission |
| `/api/v1/status` | JSON | `{"product":"TSL Business","api":"v1","status":"ok"}` | public status only |
| `/up` | Laravel health | infrastructure health, not accounting correctness | framework health |

`from`/`to` default to current year start/current date. Dashboard/reports echo filters and validate `YYYY-MM-DD` with `to >= from`. Accounting journals now include `lines.account`; `/reports/explain` supplies P0 KPI provenance. No complete general-ledger filter API, document PDF, reconciliation history, approval queue or audit timeline endpoint exists.

## Existing mutation payloads

`?` means optional/nullable. Use IDs from the current company's returned props, never fixed database IDs. Strings below are subject to backend validation; do not invent bounds from UI prototypes. New hardening may add constraints; always show returned errors. Mutations normally redirect back with `flash.success`; entries below note exceptions.

| Method / route | Exact request fields | Permission / result |
|---|---|---|
| POST `/login` | `login:string` (username or email), `password:string`, `remember?:boolean` | guest; dashboard/intended redirect; rate-limited |
| POST `/register` | `name`, `company_name`, unique `username:alpha_dash`, unique `email`, `password` (min 10), `password_confirmation` | guest; company+owner bootstrap then dashboard; disabled registration 404 |
| POST `/forgot-password` | `email` | guest; generic success regardless of address |
| POST `/reset-password` | `token`, `email`, `password` (min 10), `password_confirmation` | guest; login on success |
| POST `/logout` | none | session invalidation; login redirect |
| POST `/companies/{company}/switch` | none | auth/company membership; dashboard redirect |
| PUT `/profile` | `name`, `username`, `email`, `display_name?`, `phone?`, `job_title?`, `experience_mode?:simple\|professional`, `theme?:light\|dark\|system` | current user |
| PUT `/profile/password` | `current_password`, `password` (10–255), `password_confirmation` | current user; other device sessions revoked, current session regenerated |
| POST `/contacts` | `type:customer\|supplier\|both`, `name`, `email?`, `phone?`, `address?`, `currency?:3-char string` | `contacts.manage` |
| POST `/transactions` | `type:income\|expense`, `transaction_date`, `currency:3-char`, `exchange_rate:numeric>=0.00000001`, `cash_account_id:int`, `category_account_id:int`, `tax_code_id?:int`, `contact_id?:int`, `project_id?:int`, `amount:numeric>=.01`, `description`, `reference?` | `transactions.post`; posts immediately |
| POST `/documents/{type}` | `contact_id?:int`, `source_document_id?:int`, `project_id?:int`, `issue_date`, `due_date?`, `currency:3-char`, `exchange_rate>=0.00000001`, `reference?`, `notes?`, `terms?`, `lines:[{description,account_id?:int,tax_code_id?:int,quantity>=.0001,unit_price>=0,discount_rate?:0..1,uom?,brand?}]` (1–500) | `documents.create`; draft creation, redirect `/documents/view/{id}` |
| POST `/documents/view/{document}/post` | none | `documents.post`; explicit posting/quote approval |
| POST `/payments` | `direction:receipt\|payment`, `contact_id?:int`, `payment_date`, `currency:3-char`, `exchange_rate>=0.00000001`, `amount>=.01`, `cash_account_id:int`, `reference?`, `allocations?:[{document_id:int,document_amount>=.01,payment_amount?:decimal>=.01}]` (max200, distinct documents) | `payments.post`; posts immediately; both allocation amounts major units; same-currency allocated amounts must match |
| POST `/banking/accounts` | `ledger_account_id:int`, `name`, `bank_name?`, `account_number?`, `currency:3-char` | `banking.manage`; cash/bank account; currency must equal company functional currency |
| POST `/banking/{bank}/import` | multipart `file` (max 20 MB), CSV/QIF/OFX/QFX/QBO; 1–20,000 rows | `banking.import`; ISO dates; flash imported/duplicate counts |
| POST `/banking/{bank}/reconcile` | `period_end`, `statement_balance:numeric` (major units, signed) | `banking.reconcile`; functional currency only; compares statement vs ledger, does not match statement rows |
| POST `/accounting/accounts` | `code` (max32, unique within company), `name` (max255), `type:asset\|liability\|equity\|income\|other_income\|expense\|cost_of_sales`, `subtype?` (max64), `normal_balance:debit\|credit` | `accounting.manage` |
| POST `/accounting/journals` | `date:YYYY-MM-DD`, `description` (max255), `lines:[{account_id:int,debit?:decimal,credit?:decimal,memo?:string(max255)}]` (2–500); nonnegative amounts max2 decimal places | `journals.post`; active company accounts; immediately posts balanced journal |
| POST `/accounting/journals/{journal}/reverse` | `date`, `reason:string` (8–500 characters) | `journals.post`; creates reversing journal; no destructive edit |
| POST `/accounting/close/{period}/lock` | none | `periods.lock`; all checklist entries required |
| POST `/accounting/close/{period}/reopen` | none | `periods.lock`; explicit warning/confirmation required in UI |
| POST `/migration` | multipart `file` (max50 MB): XLSX/XLS/ODS/CSV/TSV/DOCX/PDF | `migration.create`; redirect `/migration/{uuid}` |
| PUT `/migration/items/{item}` | `mapped_account_id:int` (active company account) | `migration.map`; only while job is `review` |
| POST `/migration/{uuid}/import` | `date`, `confirmation:"IMPORT HISTORICAL BALANCES"` | `migration.post`; exact phrase required; all mapped and balanced; one import only |
| POST `/projects` | `code`, `name`, `contact_id?:int`, `currency:3-char`, `budget?:numeric`, `contract_value?:numeric` | `projects.manage` |
| POST `/assets` | `name`, `category`, `asset_account_id:int`, `accum_depr_account_id:int`, `depr_expense_account_id:int`, `acquired_on`, `cost:numeric`, `residual_value?:numeric`, `useful_life_months:int>=1` | `assets.manage` |
| POST `/assets/{a}/depreciate` | `date` | `assets.post`; deterministic posting, preview/confirm first |
| POST `/ai` | `message:string` (max 10,000) | `ai.chat`; untrusted response in `flash.ai_response`; no financial mutations |
| POST `/admin/users` | `name`, unique `username:alpha_dash`, unique `email`, `password` (10–255), required `role_id:int` | `users.manage`; role must belong to company, exclude super_admin, grant no permission actor lacks |
| PUT `/admin/users/{u}/status` | `status:active\|suspended\|banned\|inactive` | `users.manage`; company membership only; self/last-owner protections below |
| PUT `/admin/settings` | `group:general\|mail\|localization\|pwa`, `settings` safe typed allowlist below | `settings.manage`; arbitrary keys rejected |
| PUT `/admin/settings/ai` | `ai_mode:off\|chat\|assist`, `ai_chat_enabled?:boolean` | `ai.manage`; server ceiling enforced; Agent rejected |
| PUT `/admin/settings/registration` | required `registration_enabled:boolean` | `auth.manage` AND platform administrator; company owner alone cannot change global policy |

For bank CSV, supported headings are `date` or `transaction date`; `description` or `narration`; `reference`; either signed `amount` or `credit`/`debit` (absent side means zero). Dates must be valid ISO `YYYY-MM-DD`; QIF input also requires this date convention and incomplete trailing QIF records are rejected. Repeated identical rows retain occurrence identity; repeat imports skip known occurrences. Present date/sign requirements, import confirmation and actual imported/duplicate counts. Do not claim XLSX bank import, foreign-currency reconciliation, transaction matching or direct bank feeds.

## Implemented additive contracts

These routes/controllers/services exist in the integrated source inspected for this revision. This verifies their contracts, not final browser acceptance or production state.

| Method / route | Request | Rules / expected result |
|---|---|---|
| POST `/accounting/fiscal-years` | `{name:string (max100),starts_on:"YYYY-MM-DD",ends_on:"YYYY-MM-DD"}` | `periods.manage`; end >= start; max 371 days; no overlapping company FY; creates monthly open periods; redirect back |
| PUT `/accounting/close/{period}/checklist` | `{key:string,completed:boolean,evidence?:string (max5000)}` | `periods.manage`; open period; recognized key; nonblank evidence required when completing; server records actor/time; redirect back |
| POST `/accounting/fiscal-years/{year}/close` | `{confirmation:"CLOSE FISCAL YEAR"}` | `periods.lock`; open FY, every period locked, continuous full coverage, balanced TB; closes year and writes auditable snapshot; redirect back |
| GET `/accounting/fiscal-years/{year}/close-report` | none | `periods.manage`; existing closed-year snapshot JSON download; missing snapshot 404 |
| POST `/attachments/{type}/{id}` | multipart `file`; type `documents` or `transactions`; max10 MB, PDF/JPG/JPEG/PNG/WEBP/TXT/CSV/XLSX/DOCX | upload requires `documents.create` or `transactions.post`; tenant parent checked. Web redirects back; JSON returns HTTP201 `{attachment:Attachment}` |
| GET `/attachments/{attachment}/download` | none | `documents.view` or `transactions.view` for original parent; tenant/existing parent checked; private no-store forced attachment download; never direct `/storage/...` |

Fiscal-close report JSON is `{company_id,fiscal_year_id,starts_on,ends_on,period_count,journal_count,trial_balance:TrialBalanceRow[],trial_balance_sha256,closed_by,closed_at,notice}`. The notice identifies reproducible local evidence, not signed professional certification. Closing does not manufacture retained-earnings ledger entries. A closed FY has no reopen endpoint; period reopen is only permitted while its FY remains open. Both accounting pages supply tenant-scoped `fiscalYears` with id, name, starts_on, ends_on and status. Closed-year controls are disabled; report links are shown only after a year is closed.

AI deployment `AI_MODE=off` is the default hard ceiling. `AI/Index.mode` is the effective mode after company policy and `ai_chat_enabled`; company settings cannot enable a mode above the ceiling. Agent is unsupported and rejected. POST `/ai` redirects with `errors.message` when off/missing configuration/timeout. Success places `{answer:string,model:string,provider:string,paid:boolean,untrusted:true,notice:string}` in `flash.ai_response`; render safe text, not HTML. No automatic retries or provider error body/secret exposure; no financial mutation. Hide/disable send while off and keep accounting available. Settings `aiAvailableModes` lists supported choices, not a guarantee server policy enables them; show server validation if a requested mode is disabled.

User status updates now change only `company_user.status`. In admin props, `user.status` is that membership status, `user.account_status` is global account status; `auth.user.status` remains global status. Changing one's own membership is rejected; the last active owner cannot be suspended. Company choices only include active memberships/companies. Role options are company-scoped and exclude super_admin; delegated administrators cannot grant permissions they lack. No role CRUD endpoint exists. Platform registration requires both route permission and `isPlatformAdministrator()`; only show its form if `canManagePlatformRegistration` is true.

Settings accepts only `default_theme`, `pwa_name`, `menu_configuration`, `locale`, `timezone`, `smtp_host`, `smtp_port`, `smtp_username`, `smtp_password`, `from_email`, `from_name`. Theme is light/dark/system; PWA name max100; menu max50 objects `{href,label,visible?,order?}` with local `/` href max150, label max60, boolean visible and order0–100; locale max20; timezone valid; SMTP host/username max255, port1–65535; password max1000; from email max255/from name max100. Empty/null SMTP password preserves the current secret. It is never returned; props expose `smtp_password_configured:boolean`. Do not submit that indicator as a settings key or put secrets in local storage/evidence. Mail runtime delivery acceptance remains separate from saving configuration.

### Deterministic Explain This Number

Fetch `/reports/explain` as same-origin authenticated JSON, preserving selected dates and supplying `metric:revenue|expenses|profit|assets|cash` plus optional valid `from`/`to` (`to >= from`). Response:

```ts
type ExplainResponse={metric:'revenue'|'expenses'|'profit'|'assets'|'cash';currency:string;
  from:string|null;to:string;total_minor:Minor;calculation:string;ai_used:false;
  lines:PageList<{id:Id;journal_id:Id;entry_no:string;entry_date:DateValue;description:string;
    source_type:string|null;source_id:Id|null;account_id:Id;code:string;account_name:string;
    debit_minor:Minor;credit_minor:Minor;memo:string|null}>};
```

`lines` paginates at50 and preserves query filters. `revenue` sums income/other-income credits minus debits; `expenses` sums expense/cost-of-sales debits minus credits; `profit` sums credits minus debits across both categories. `assets` and `cash` are cumulative through `to`, ignore `from` and return `from:null`; cash restricts asset subtype cash/bank. Display calculation, date scope, total and source/account rows. Source references provide provenance; only link to an existing authorized document page when appropriate. This works with AI off. No unsupported KPI, journal-detail route or fabricated financial narrative should be invented.

Cash-flow props separately disclose `unclassified`, `unclassified_entries`, `classification_complete` and `reconciled`, plus opening/closing cash. Mixed or unknown category entries remain unclassified. Show an investigation/partial-classification state when false; never label a reconciled net movement as fully classified statutory cash flow.

## Approval and confirmation flows

The `approvals` table/model is a scaffold. No approval request/decision/queue routes exist in the baseline. Do not fabricate approved state, imply four-eyes review is enforced, or turn a UI dialog into an approval engine. A user with posting permission currently performs the authoritative post.

1. **Quick income/expense:** input → deterministic preview (currency/rate, net, VAT, gross, category/cash, date/period) → explicit Record & Post. No draft endpoint exists. Refresh props on success; errors preserve input.
2. **Invoice/bill:** create draft → inspect persisted totals and line tax → explicit Post to Ledger confirmation. Draft creation does not authorize ledger posting. Quotes/proformas use the same post endpoint but become `approved` without a ledger posting; label the action appropriately.
3. **Source credits:** choose outstanding posted invoice for `sales_credit` or bill for `purchase_credit`; service binds original contact/currency/rate. Source choices contain only outstanding posted invoices/bills and explicit original-line/account/VAT context. Review source date/outstanding balance and original account buckets → save draft → explicit post. Credits may not exceed source subtotal/VAT/account buckets; functional carrying/tax/detail rounding follows original posted amounts with audited metadata. Credit dates cannot precede source dates. Fully paid/overbalance refunds and credit on account have no endpoint. Add both sales and purchase credit entry points.
4. **Payments:** select receipt/invoice or payment/bill; select matching contact; choose document allocations and show amount in each document currency and payment currency; show unallocated deposit/advance. Review payment date, FX, allocations, residual balances → explicit Post Payment. Never silently allocate all outstanding documents. Do not submit `*_minor` values in allocation request fields.
5. **Manual journals:** show company functional currency and open date; each line has exactly one debit/credit; preview equal totals; post confirmation. Server balance/period/account checks remain authoritative. No draft/manual edit endpoint exists. Posted entries/lines are immutable.
6. **Reversal:** only manual/source-null posted journals can use direct reversal; source documents/payments/other workflow journals are rejected to protect operational balances. Choose date and mandatory 8–500 character reason → show reversing effect → confirm. Original remains; no delete/overwrite/repeated reversal.
7. **Close:** nine checklist tasks with nonblank evidence → mark complete → inspect all complete → Lock Period confirmation showing name/dates. Locked periods prevent ordinary financial posting. Reopen requires explicit confirmation and an open FY; it resets all checklist completion attestations, preserving audit evidence. To close the FY, every period must be locked and coverage continuous; require exact `CLOSE FISCAL YEAR`, then offer the reproducible JSON close report. Do not auto-reopen on posting errors or imply year close can be undone via a period button.
8. **Historical migration:** upload → inspect original source checksum, sheets, years/broken references/warnings → explicitly confirm every mapping (suggestions remain `pending`, even with an account prefilled) → review debit/credit difference/provenance → choose open historical period (create FY if authorized) → exact `IMPORT HISTORICAL BALANCES` → import once. CSV/TSV now stage actual DR/CR rows. Multiple TB tabs or multiple debit/credit periods, broken references, nonzero unlabeled rows and invalid amounts block safe import; obtain a corrected single-period source. Import rechecks retained original checksum and rejects that checksum already imported anywhere in this company, including a separate job. Disable mapping/import for imported jobs; no automatic AI import or summary-inferred transactions.
9. **Bank import/reconciliation:** file format/date/sign preview and Import confirmation; show duplicate counts. Reconciliation compares specified statement balance at period end against ledger and exposes difference. It does not currently match individual bank rows.
10. **Depreciation:** choose date and show asset/cost/life/current accumulated balance → confirm posting. Server validates posting accounts, acquisition date, straight-line life, period locks, month duplicate identity and cumulative rounding; do not show arbitrary repeated one-click posting.
11. **User/role/settings changes:** display affected company, person and permission change; explicit confirmation for access suspension, role choice and global controls. No role/permission editor write routes exist. UI visibility uses current `auth.permissions`, never grants access. Clear permissions and cached props after company switch.
12. **AI:** Off is always available; Chat/Assist are optional and subject to effective deployment policy. Responses/suggestions are untrusted explanations, never authoritative numbers. No agent execution, financial action, approval queue or hidden automatic submission exists.

Exact close keys (labels are server props): `bank_reconciled`, `receivables_reviewed`, `payables_reviewed`, `accruals_reviewed`, `depreciation_posted`, `tax_reviewed`, `trial_balance_reviewed`, `management_review`, `reporting_complete`.

## Synthetic company and request examples

**SYNTHETIC / NOT A FIXTURE CLAIM:** names and values here are invented QA inputs. Seeded chart **codes** below are read from `CompanyBootstrapService`; IDs must be resolved from the signed-in test company's props. Do not insert assumed IDs or create shared credentials. The database seeder only seeds permissions. Registration bootstraps the chart, VAT code, sequences, current fiscal year/months and an owner role; it does not seed users or real balances.

Use a disposable company named `TSL Synthetic QA 2026`, country `NG`, functional currency `NGN`, timezone `Africa/Lagos`. Create a test owner using a generated private local password; do not write it into the handoff or screenshots. Synthetic contacts may be `Synthetic Customer A` (`customer.qa@example.test`) and `Synthetic Supplier A` (`supplier.qa@example.test`). No tax-law acceptance is implied by the supplied 7.5% seeded code.

| Seeded code | Name / type / subtype |
|---|---|
| 1000 | Cash & Bank / asset / cash |
| 1100 | Accounts Receivable / asset / receivable |
| 1150 | Input VAT / asset / tax |
| 1200 | Inventory / asset / inventory |
| 1250 | Supplier Advances / asset / prepayment |
| 1500 | Fixed Assets / asset / fixed_asset |
| 1510 | Accumulated Depreciation / asset / accumulated_depreciation |
| 2000 | Accounts Payable / liability / payable |
| 2100 | Output VAT / liability / tax |
| 2200 | Customer Deposits / liability / deposit |
| 3000 | Share Capital / equity / capital |
| 3100 | Retained Earnings / equity / retained |
| 4000 | Sales Revenue / income / sales |
| 4100 | Other Income / other_income / other |
| 5000 | Cost of Sales / cost_of_sales / direct |
| 6000 | Operating Expenses / expense / operating |
| 6100 | Depreciation Expense / expense / depreciation |
| 6900 | FX Gain / Loss / expense / fx |

Tax code `VAT7.5` has rate `0.075`, output account `2100` and input account `1150`. Resolve it by code in returned tax codes.

```ts
// Illustrative payload construction, not runnable without current company props.
const cash = props.cashAccounts.find(a => a.code === '1000')!.id;
const sales = props.incomeAccounts.find(a => a.code === '4000')!.id;
const vat = props.taxCodes.find(t => t.code === 'VAT7.5')!.id;
const quickIncome = {
  type:'income', transaction_date:'2026-10-20', currency:'NGN', exchange_rate:'1.00000000',
  cash_account_id:cash, category_account_id:sales, tax_code_id:vat,
  amount:'1000.00', description:'SYNTHETIC QA sale', reference:'SYN-QA-INCOME-001',
}; // expected deterministic preview: net 100000, VAT 7500, gross 107500 minor

// Resolve customerId/salesId/vatId from this company's contacts/accounts/taxCodes.
const invoice = {
  contact_id:customerId, issue_date:'2026-10-20', due_date:'2026-10-30', currency:'NGN',
  exchange_rate:'1.00000000', reference:'SYN-QA-INV-001',
  lines:[{description:'SYNTHETIC service',account_id:salesId,tax_code_id:vatId,
    quantity:'2.0000',unit_price:'1000.00',discount_rate:'0'}],
}; // draft expected net 200000, VAT 15000, total/balance 215000 minor

const partialReceipt = {
  direction:'receipt', contact_id:customerId, payment_date:'2026-10-20',currency:'NGN',
  exchange_rate:'1.00000000', amount:'1000.00', cash_account_id:cashId, reference:'SYN-QA-RCT-001',
  allocations:[{document_id:postedInvoiceId,document_amount:'1000.00',payment_amount:'1000.00'}],
}; // invoice from example: expected balance 115000 minor; no revenue reposting

const sourceCredit = {
  source_document_id:postedInvoiceId,issue_date:'2026-10-20',currency:'NGN',exchange_rate:'1',
  lines:[{description:'SYNTHETIC source credit',account_id:salesId,tax_code_id:vatId,
    quantity:'1',unit_price:'100.00',discount_rate:'0'}],
}; // expected gross credit 10750 minor; within remaining source balance

const capitalJournal = {
  date:'2026-10-20',description:'SYNTHETIC QA capital introduction',
  lines:[{account_id:cashId,debit:'5000.00',credit:'0.00'},
         {account_id:capitalId,debit:'0.00',credit:'5000.00'}],
}; // balanced 500000 minor each side, no AI dependency
```

For a supplier bill use the invoice payload shape with supplier contact, expense account `6000`, same VAT code and route `/documents/bill`. A net `500.00` bill should preview VAT `37.50`, gross `537.50`; payment allocates to the posted bill using `direction:'payment'`. FX test values are synthetic test inputs, not market rates: keep original document and payment rates visible; assert the deterministic journal effect in backend tests.

## UI gaps versus supplied source

**PARTIAL against the full prototype inventory:** Antigravity's committed UI batch is integrated, and supported workflows are mapped below and in `FEATURE_PARITY.md`. The design reference describes 185 interfaces/states; several advanced workflows remain explicitly deferred. Named execution evidence determines acceptance. A schema table, route or screenshot alone does not establish end-to-end completion.

| Area | Implemented contract and explicit limits |
|---|---|
| Shell/auth/profile | Permission-filtered navigation includes payments, active company switching and persisted light/dark/system preferences. Global search, avatar upload and standalone session revoke remain unavailable. |
| Quick transactions | Real contact/project/currency/rate/reference inputs, estimates, server errors, explicit posting confirmation and UUID retry protection. No offline posting; transaction evidence has a private backend endpoint, while the dedicated upload UI is on document detail. |
| Documents | Persisted draft totals, explicit posting confirmation, source-credit original account/VAT context and private attachments. Paid-source refunds, draft editing/deletion, email delivery, invoice PDF and conversion routes remain unavailable. |
| Payments | Separate document/payment currency amounts, functional FX rate, exact-cent allocation sums, partial/full allocations and explicit confirmation. Earlier unapplied-payment allocation and refunds remain unavailable. |
| Accounting/close | Account/manual journal forms, permitted reversing journals, evidence checklist, period lock/reopen, fiscal-year create/close and snapshot download. Closed-year reopen remains prohibited. General-ledger filtering is limited to supplied lists/evidence. |
| Banking | Statement import/deduplication and explicit date-specific ledger balance before reconciliation; saved authoritative difference displayed. Native foreign-currency bank reconciliation and transaction matching/live feeds remain deferred. |
| Reports | Server-derived statements, applied date filters, paginated ledger provenance and PDF/XLSX/CSV. Unclassified cash movement is disclosed. No signed professional certificate or complete Report Studio. |
| Migration | Explicit mapping confirmation, original SHA/provenance, warnings, confirmed synthetic trial-balance import and duplicate/tamper refusal. DOCX/PDF retain narrative evidence; authentic FY2023 and OCR acceptance are separate gates. |
| Projects/assets/tax | Real registration/depreciation forms and currency-aware totals. Asset registration does not post acquisition. Asset disposal, full project profitability and tax submission routes remain deferred; legal tax signoff is external. |
| Administration | Scoped membership changes and role assignment, typed settings and secret-preserving SMTP configuration. Role CRUD, webhook/API management and hosted backup automation remain deferred. Saved SMTP settings do not prove delivery. |
| AI | Effective Off/Chat/Assist ceiling and safe plain-text advisory answers; no Agent execution, posting, approval bypass or automatic financial action. Live provider behavior requires actual provider acceptance. |
| PWA/accessibility | Only explicit public offline/icon/versioned assets may enter Cache Storage. Authenticated HTML, JSON, exports, attachments and writes are network-only. Encrypted history is invalidated on authentication/company boundaries, including cooperating tabs. |
| Deferred foundations | Inventory, payroll, portals, approval inbox, comments/mentions, MFA/email verification, live feeds, external APIs/webhooks and advanced forecasting remain outside the supported candidate. |

## Integration acceptance handback

Antigravity delivered the committed UI branch, which was integrated with reviewed Git ancestry. The final candidate reconciles these contracts and records actual named interaction outcomes in TEST_RESULTS.md and FEATURE_PARITY.md. This document is an interface specification; the test evidence determines acceptance.


### Final integration additions

`Accounting/Index` and `Accounting/Close` now include tenant-scoped `fiscalYears: FiscalYear[]` with id, name, starts_on, ends_on and status for the fiscal-year close selector. Zero-functional-value source credits finish through an audited no-op when no journal amount remains; their metadata records `ledger_effect=zero_functional_value`. All financial periods are still enforced. PDF and XLSX now include income statement, balance sheet, cash flow and trial balance; XLSX monetary cells are exact decimal strings. CSV is a trial-balance export. Refer to the final named interaction results; design counts and baseline GET checks are not acceptance proof.


Aggregate monetary JSON is checked against the explicit supported range before transport; unsupported views return a private 422 FinancialRange page/message. They must never silently round totals or redirect repeatedly. Asset/project summaries use exact BigInt aggregation of individually safe minor-unit operands; see docs/FINANCIAL_RANGE_POLICY.md.
