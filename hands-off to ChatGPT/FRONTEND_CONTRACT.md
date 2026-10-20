# TSL Business frontend contract — 20 October 2026

## Evidence and scope

**VERIFIED (static source):** the route, controller, model, service and React inventory below was read from commit `8fba6ed17def1f69203ab21cead7d6b1d13eb65d` on isolated branch `codex/contracts`. This document is an interface inventory, not a claim that the application or browser flows passed. Codex is repairing the backend concurrently on separate branches. Additions explicitly marked **INTEGRATION PENDING** must be checked against the final integrated route list and tests before UI acceptance. Final runtime/test status belongs in `TEST_RESULTS.md` and `BLOCKERS.md`.

The newest owner instruction and verified source take priority over statements inside reference documents. The UI ZIP is a design reference; its prototype is not production source. No production deployment is authorized. The authentic FY2023 workbook remains a separate acceptance dependency; synthetic examples below do not replace it.

## Transport, validation and shared props

- This is React 19 / TypeScript / Inertia 2 over Laravel web session routes. Use `useForm`, `router` and `Link` from `@inertiajs/react`. There is no financial JSON REST API. Web mutations normally redirect back, or redirect to a created document/migration page; Inertia then reloads props. Do not expect `{success:true, data:...}`.
- All business routes require authenticated session and selected company. Permission middleware is the authority. Never submit or trust `company_id`, user identity, a role name, a computed tax total, or journal totals from the browser. Company switching uses the explicit membership-checked route below.
- Keep CSRF/session handling provided by Laravel/Inertia. Field validation errors are available as `form.errors` / `page.props.errors`, with nested keys such as `lines.0.quantity`. Render an error summary and field errors, keep input values, focus the first error, and disable repeated submission while `processing`.
- For a JSON request Laravel validation uses the usual HTTP 422 `{message, errors: Record<string,string[]>}` envelope. Inertia requests receive redirect/session validation. Authorization failures can be 403, foreign resources 404, invalid lifecycle transitions 409 or validation errors. **Baseline defect:** unhandled `DomainException`/AI `RuntimeException` can become 500; Codex owns conversion into controlled validation/fallback. Do not hide an unexpected failure or parse HTML as JSON.
- Request decimal amounts are strings such as `"1000.00"`; `amount`, `unit_price`, `debit`, `credit`, allocation amounts, budgets and costs are major units. Returned `*_minor` amounts are integer minor units. `exchange_rate`, quantity, tax rate and confidence can serialize as decimal strings. Use returned amounts for authoritative display; client previews must be labeled estimates. Do not calculate statutory reports in React.
- Request dates use `YYYY-MM-DD`. Eloquent cast dates may serialize as ISO timestamps; format the date component without unintended browser-timezone shifts. Use company timezone for date defaults. Page through server `links`, preserving filter queries.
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
    timezone:string;logo_path:string|null};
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
type Attachment={id:Id;original_name:string;mime_type:string|null;size:number;sha256:string};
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
type TrialBalanceRow={account_id:Id;code:string;name:string;type:string;
  debit_minor:Minor;credit_minor:Minor;balance_minor:Minor};
type Income={rev:TrialBalanceRow[];exp:TrialBalanceRow[];revenue:Minor;expenses:Minor;profit_minor:Minor};
type Balance={asset:TrialBalanceRow[];liability:TrialBalanceRow[];equity:TrialBalanceRow[];
  current_earnings_minor:Minor;assets_minor:Minor;liabilities_minor:Minor;equity_minor:Minor;balanced:boolean};
type Health={score:number;balanced:boolean;profit_margin:number;
  issues:{severity:'critical'|'warning'|string;message:string}[]};
type Period={id:Id;fiscal_year_id:Id;name:string;starts_on:DateValue;ends_on:DateValue;
  status:'open'|'locked'|string;locked_at:string|null;locked_by:Id|null;checklist?:CloseItem[]};
type CloseItem={id:Id;key:string;label:string;completed:boolean;completed_by:Id|null;
  completed_at:string|null;evidence:string|null};
type JournalEntry={id:Id;entry_no:string;entry_date:DateValue;description:string;status:string;
  source_type:string|null;source_id:Id|null;reverses_entry_id:Id|null;posted_at:string|null};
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
    years?:number[];broken_references?:string[];broken_reference_count?:number;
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
| `/dashboard?from=...&to=...` | `Dashboard` | `income:Income`, `balance:Balance`, `health:Health`, `overdue:BusinessDocument[]` (up to 6 with contact), `recentTransactions:QuickTransaction[]` (up to 8), `projects:Project[]` (up to 5) | `dashboard.view` |
| `/profile` | `Profile/Edit` | `sessions:[]` for current user; only display safe session metadata | auth/company |
| `/transactions` | `Transactions/Index` | `transactions:PageList<QuickTransaction>` (40), `contacts`, active `projects`, `cashAccounts` (cash/bank), `incomeAccounts` (income/other_income), `expenseAccounts` (expense/cost_of_sales), active `taxCodes` | `transactions.view` |
| `/documents/{type}` | `Documents/Index` | `type:DocType`, `documents:PageList<BusinessDocument>` (30; contact loaded) | `documents.view` |
| `/documents/{type}/create` | `Documents/Form` | `type`, `contacts` (supplier/both for bill or purchase credit, otherwise customer/both), `projects`, active `accounts`, active `taxCodes`, `sourceDocuments:BusinessDocument[]`, `preselectedSourceId:Id|null` from query `source_document_id` | `documents.create` |
| `/documents/view/{document}` | `Documents/Show` | `document:BusinessDocument` with `contact`, `lines.tax_code`, `attachments` | `documents.view` |
| `/payments` | `Payments/Index` | `payments:PageList<Payment>` (30, allocations.document), `contacts`, `cashAccounts`, `documents:BusinessDocument[]` (posted invoice/bill with balance > 0, contact) | `payments.view` |
| `/contacts` | `Contacts/Index` | `contacts:PageList<Contact>` (50) | `contacts.view` |
| `/banking?bank_account={id}` | `Banking/Index` | `bankAccounts` with `ledger_balance_minor`, `selected:Id|null`, `transactions:PageList<BankTransaction>|null` (50), `ledgerAccounts` (cash/bank) | `banking.view` |
| `/accounting?to=...` | `Accounting/Index` | `accounts`, `journals:PageList<JournalEntry>` (25), `trialBalance:TrialBalanceRow[]`, `periods:Period[]`, `to:string` | `accounting.view` |
| `/accounting/close` | `Accounting/Close` | `periods:Period[]` with checklist initialized and loaded | `periods.manage` |
| `/reports?from=...&to=...` | `Reports/Index` | `from`, `to`, `income`, `balance`, `cashflow:{operating,investing,financing,net_change_minor}` (minor units), `trialBalance`, `health` | `reports.view` |
| `/reports/management.pdf?from=...&to=...` | PDF download | filename `TSL-Management-Accounts-{to}.pdf` | `reports.export` |
| `/reports/management.xlsx?from=...&to=...` | XLSX download | filename `TSL-Management-Accounts-{to}.xlsx` | `reports.export` |
| `/reports/management.csv?from=...&to=...` | CSV download | filename `TSL-Trial-Balance-{to}.csv` | `reports.export` |
| `/migration` | `Migration/Index` | `jobs:MigrationJob[]` with `items_count` | `migration.view` |
| `/migration/{uuid}` | `Migration/Show` | `job` with `items.mapped_account`, `validation:{debit_minor,credit_minor,difference_minor,unmapped,balanced}`, `accounts` | `migration.view` |
| `/projects` | `Projects/Index` | `projects:Project[]`, `customers:Contact[]` | `projects.view` |
| `/assets` | `Assets/Index` | `assets:FixedAsset[]`, `accounts` | `assets.view` |
| `/tax` | `Tax/Index` | `returns:TaxReturn[]`, `regimes:TaxRegime[]`, `activeRegime:TaxRegime|null` | `tax.view` |
| `/ai` | `AI/Index` | baseline `mode:string`, `activity:AIActivity[]` (up to 30); see hard-off integration requirement below | `ai.chat` |
| `/admin/users` | `Admin/Users` | `users:PageList<User>` (50, company-scoped roles), `roles:Role[]` with permissions, `permissions:Permission[]` | `users.manage` |
| `/admin/settings` | `Admin/Settings` | `settings:Record<string,unknown>`, `global:Record<string,unknown>`, `companyRecord:Company` | `settings.manage` |
| `/api/v1/status` | JSON | `{"product":"TSL Business","api":"v1","status":"ok"}` | public status only |
| `/up` | Laravel health | infrastructure health, not accounting correctness | framework health |

`from`/`to` default to current year start/current date in baseline controllers. Dashboard baseline does not echo filters as props, so preserve URL state. No read route currently provides full journal lines, a general-ledger drill-down, a KPI provenance API, document PDF, reconciliation history, approval queue or audit timeline.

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
| PUT `/profile/password` | `current_password`, `password` (min 10), `password_confirmation` | current user |
| POST `/contacts` | `type:customer\|supplier\|both`, `name`, `email?`, `phone?`, `address?`, `currency?:3-char string` | `contacts.manage` |
| POST `/transactions` | `type:income\|expense`, `transaction_date`, `currency:3-char`, `exchange_rate:numeric>=0.00000001`, `cash_account_id:int`, `category_account_id:int`, `tax_code_id?:int`, `contact_id?:int`, `project_id?:int`, `amount:numeric>=.01`, `description`, `reference?` | `transactions.post`; posts immediately |
| POST `/documents/{type}` | `contact_id?:int`, `source_document_id?:int`, `project_id?:int`, `issue_date`, `due_date?`, `currency:3-char`, `exchange_rate>=0.00000001`, `reference?`, `notes?`, `terms?`, `lines:[{description,account_id?:int,tax_code_id?:int,quantity>=.0001,unit_price>=0,discount_rate?:0..1,uom?,brand?}]` (min 1) | `documents.create`; draft creation, redirect `/documents/view/{id}` |
| POST `/documents/view/{document}/post` | none | `documents.post`; explicit posting/quote approval |
| POST `/payments` | `direction:receipt\|payment`, `contact_id?:int`, `payment_date`, `currency:3-char`, `exchange_rate>=0.00000001`, `amount>=.01`, `cash_account_id:int`, `reference?`, `allocations?:[{document_id:int,document_amount:decimal,payment_amount?:decimal}]` | `payments.post`; posts immediately; both allocation amounts are major units |
| POST `/banking/accounts` | `ledger_account_id:int`, `name`, `bank_name?`, `account_number?`, `currency:3-char` | `banking.manage`; cash/bank ledger account only |
| POST `/banking/{bank}/import` | multipart `file` (baseline max 20 MB), supported CSV/QIF/OFX/QFX/QBO | `banking.import`; flash imported/duplicate counts |
| POST `/banking/{bank}/reconcile` | `period_end`, `statement_balance:numeric` (major units, signed) | `banking.reconcile`; compares statement vs ledger; does not match statement rows |
| POST `/accounting/accounts` | `code`, `name`, `type`, `subtype?`, `normal_balance:debit\|credit` | `accounting.manage` |
| POST `/accounting/journals` | `date`, `description`, `lines:[{account_id:int,debit?:decimal,credit?:decimal}]` (min 2) | `journals.post`; immediately posts a balanced journal |
| POST `/accounting/journals/{journal}/reverse` | `date`, `reason:string` (8–500 characters) | `journals.post`; creates reversing journal; no destructive edit |
| POST `/accounting/close/{period}/lock` | none | `periods.lock`; all checklist entries required |
| POST `/accounting/close/{period}/reopen` | none | `periods.lock`; explicit warning/confirmation required in UI |
| POST `/migration` | multipart `file` (baseline max 50 MB) | `migration.create`; redirect `/migration/{uuid}` |
| PUT `/migration/items/{item}` | `mapped_account_id:int` (active company account) | `migration.map`; only while job is `review` |
| POST `/migration/{uuid}/import` | `date`, `confirmation:"IMPORT HISTORICAL BALANCES"` | `migration.post`; exact phrase required; all mapped and balanced; one import only |
| POST `/projects` | `code`, `name`, `contact_id?:int`, `currency:3-char`, `budget?:numeric`, `contract_value?:numeric` | `projects.manage` |
| POST `/assets` | `name`, `category`, `asset_account_id:int`, `accum_depr_account_id:int`, `depr_expense_account_id:int`, `acquired_on`, `cost:numeric`, `residual_value?:numeric`, `useful_life_months:int>=1` | `assets.manage` |
| POST `/assets/{a}/depreciate` | `date` | `assets.post`; deterministic posting, preview/confirm first |
| POST `/ai` | `message:string` (max 10,000) | `ai.chat`; untrusted response in `flash.ai_response`; no financial mutations |
| POST `/admin/users` | `name`, unique `username:alpha_dash`, unique `email`, `password` (min 10), `role_id?:int` | `users.manage`; new company member |
| PUT `/admin/users/{u}/status` | `status:active\|suspended\|banned\|inactive` | `users.manage`; **security behavior under repair**, see below |
| PUT `/admin/settings` | `group:string`, `settings:Record<string,unknown>` | `settings.manage`; allowed keys are backend-owned; never provide arbitrary secret editor |
| PUT `/admin/settings/ai` | baseline `ai_mode:off\|chat\|assist\|agent`, `ai_chat_enabled?:boolean`, `agent_require_confirmation?:boolean`, `agent_amount_threshold?:numeric` | `ai.manage`; final deployment hard ceiling and disabled agent apply |
| PUT `/admin/settings/registration` | `registration_enabled:boolean` | `auth.manage`; global control, not ordinary tenant authority; security repair must be verified |

For bank CSV, supported baseline headings are `date` or `transaction date`; `description` or `narration`; `reference`; either signed `amount` or `credit` and `debit`. Present a preview of dates/sign conventions and import result. Do not claim XLSX bank import, transaction matching or direct bank feeds.

## Additive contracts — integration pending

These exact interfaces were selected by the Codex integrator. They were absent at the inventory commit above; do not mark them runtime-verified until the integrated source/tests prove them.

| Method / route | Request | Rules / expected result |
|---|---|---|
| POST `/accounting/fiscal-years` | `{name:string (max100),starts_on:"YYYY-MM-DD",ends_on:"YYYY-MM-DD"}` | `periods.manage`; end >= start; max 371 days; no overlapping company FY; creates monthly open periods; redirect back |
| PUT `/accounting/close/{period}/checklist` | `{key:string,completed:boolean,evidence?:string (max5000)}` | `periods.manage`; allowlisted checklist key; company-scoped open period; completion identity/time server-owned; redirect back |
| POST `/attachments/{type}/{id}` | multipart `file`; type is `documents` or `transactions` | parent permission and tenant checked; private storage; actual final MIME/size allowlist must be read from integrated controller before setting `accept`/help text; redirect back |
| GET `/attachments/{attachment}/download` | none | parent view permission and tenant checked; authenticated download; never direct `/storage/...` |

AI settings are constrained by deployment `AI_MODE=off` by default. Company settings cannot activate AI above that ceiling; `agent` remains disabled because no approved tool registry exists. POST `/ai` must produce controlled unavailable/validation feedback with AI off, missing configuration or timeout and must not leak provider error bodies/tokens. Final effective mode/availability prop names need reconciliation with integrated `AIController`; do not invent them. Hide/disable send while off, keep all accounting navigation/forms working, and make fallback actionable.

Baseline user status changes mutate the global `users.status` field even when invoked by a company manager; this is **DEFECT FOUND**, not a safe tenant suspension contract. Codex is enforcing scoped member status security. Confirm final returned member status and action rules before wiring status selectors. Prevent self-lockout and loss of last company owner as server rules require. Global registration settings must similarly remain platform controlled.

## Approval and confirmation flows

The `approvals` table/model is a scaffold. No approval request/decision/queue routes exist in the baseline. Do not fabricate approved state, imply four-eyes review is enforced, or turn a UI dialog into an approval engine. A user with posting permission currently performs the authoritative post.

1. **Quick income/expense:** input → deterministic preview (currency/rate, net, VAT, gross, category/cash, date/period) → explicit Record & Post. No draft endpoint exists. Refresh props on success; errors preserve input.
2. **Invoice/bill:** create draft → inspect persisted totals and line tax → explicit Post to Ledger confirmation. Draft creation does not authorize ledger posting. Quotes/proformas use the same post endpoint but become `approved` without a ledger posting; label the action appropriately.
3. **Source credits:** choose posted invoice for `sales_credit` or posted bill for `purchase_credit`; service binds original contact/currency/rate. Review credit amount and source outstanding balance → save draft → explicit post. Credits above outstanding source balance are rejected; a paid source with zero balance cannot be refunded by this flow. Refunds/credit on account have no endpoint. Add both sales and purchase credit entry points.
4. **Payments:** select receipt/invoice or payment/bill; select matching contact; choose document allocations and show amount in each document currency and payment currency; show unallocated deposit/advance. Review payment date, FX, allocations, residual balances → explicit Post Payment. Never silently allocate all outstanding documents. Do not submit `*_minor` values in allocation request fields.
5. **Manual journals:** show company functional currency and open date; each line has exactly one debit/credit; preview equal totals; post confirmation. Server balance/period/account checks remain authoritative. No draft/manual edit endpoint exists.
6. **Reversal:** open posted journal action → choose reversal date and mandatory 8–500 character reason → show reversing effect → confirm. Original journal remains; show the new reference if supplied. No delete or overwrite.
7. **Close:** nine checklist tasks with evidence → mark complete via additive route → inspect all complete → Lock Period confirmation showing period name/dates. Locked periods cannot accept ordinary financial posting. Reopen requires a separate clear confirmation; do not auto-reopen after a posting error.
8. **Historical migration:** upload → inspect source checksum, sheets, mixed years/broken references → map every item → review debit/credit difference and provenance → choose an existing open historical period (create FY through additive endpoint if authorized) → exact phrase `IMPORT HISTORICAL BALANCES` → import once. No automatic import from analysis or AI suggestions. Disable mapping/import for imported jobs and render duplicate rejection visibly.
9. **Bank import/reconciliation:** file format/date/sign preview and Import confirmation; show duplicate counts. Reconciliation compares specified statement balance at period end against ledger and exposes difference. It does not currently match individual bank rows.
10. **Depreciation:** choose date and show asset/cost/life/current accumulated balance → confirm posting. Root is validating duplicate-period rules; do not show arbitrary repeated one-click posting.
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

**PARTIAL:** existing React pages render basic lists/forms. They do not implement the complete approved UI batch. The ZIP describes 185 interfaces/states; release gates explicitly defer full parity and several backend foundations. Record one parity map with `VERIFIED`, `PARTIAL`, `MISSING`, `BLOCKED` or `DEFERRED` per workflow. Never equate a schema table, route or screenshot with end-to-end completion.

| Area | Source gap and bounded UI action |
|---|---|
| Shell/auth/profile | Search is decorative; no notifications/global search endpoints. Payments/admin users and several document types are not directly navigable. Add permitted navigation, logout/profile menu, approved split-screen auth, responsive bottom navigation, labels and real field/error/loading/denied states. Profile has no avatar upload or session revoke endpoint. Theme preferences and system theme need consistent application. |
| Quick transactions | Backend accepts contact/project/currency/rate/reference; form omits those controls and all field-error output. Add explicit posting preview/confirmation, attachments after record ID is known and server-error recovery. |
| Documents | Form omits project/rate/reference/notes/terms/discount/UOM/brand controls; source selection does not fully synchronize all source fields. No safe preview/confirmation or attachments UI. Detail lacks source-credit balance explanation and purchase-credit entry point. No draft edit/delete, invoice PDF, send email, recurring or conversion endpoint. |
| Payments | `allocations` is always submitted empty; contact/documents/rate/currency/reference inputs are absent. Add actual partial/full allocation editor and residual display. No standalone refund or post-payment allocation endpoint. |
| Accounting/close | Lists only; journal/account create and reversal routes have no UI. Close checklist is read-only in source; wire additive update and FY routes only after integration. No journal-line detail or ledger-drilldown endpoint: log dependency for true Explain This Number. |
| Banking | Import/list only; add bank create and reconciliation forms. Do not represent imported unmatched rows as reconciled. No match/transfer/history endpoints. |
| Reports/dashboard | Existing reports show income rows and basic KPIs; add existing balance/cashflow/TB props, filters and downloads. Explain This Number is descriptive text, not drill-down. No report builder, comparative data, notes/equity statement or signed certificate endpoint. Baseline cash-flow classification is heuristic; integrator owns accounting correction and final label. |
| Migration | Add source SHA, detected years/sheets/broken refs/confidence/provenance, failed-job errors and post-import immutable state. CSV/TSV baseline only stages evidence, not TB rows; scanned/OCR and authentic workbook acceptance remain unfinished. No certificate or multi-file job endpoint. |
| Projects/assets/tax | Project and asset creation forms absent; depreciation is immediate one-click with no date review. Use existing endpoints and supplied accounts. No asset disposal/project profitability detail or tax submission/calculation write routes. Tax regime display is a foundation, not legal certification. |
| Admin | User create exists; status security is being corrected. Permission matrix is read-only data; role CRUD/write routes absent. General settings UI only exposes default theme/PWA name. SMTP, backup, menu manager, security, integrations are not completed by architecture text; request exact safe keys/endpoint contracts before activation. |
| AI | Baseline prints raw response JSON, offers Agent as if supported, has no graceful fallback. Render effective Off/Chat/Assist honestly, safe text and activity provenance. No agent execution controls or auto-posting. |
| PWA/accessibility | Verify actual manifest/SW/update/offline behavior and keyboard/contrast/focus across widths. Do not cache private financial pages or replay ledger writes without a separately implemented safe protocol. Offline financial posting and background jobs/progress are not supplied contracts. |
| Deferred foundations | Inventory, payroll, portals, approval inbox, comments/mentions, MFA/email verification, live feeds, external APIs/webhooks, forecast/scenario/benchmark, complete Report Studio and autonomous Agent have no complete baseline flows. Mark unavailable/deferred. |

## Integration acceptance handback

Antigravity returns one isolated frontend branch, actual commit IDs, feature-parity map, build/typecheck outputs, desktop/tablet/mobile screenshots, keyboard/errors/offline checks and named browser workflow results under `hands-off to ChatGPT/`. Missing contracts become one consolidated dependency list; no invented endpoints or backend financial edits. Codex then reviews changes, reconciles this document against integrated routes/props, runs final cross-stack/accounting/security tests and records the release verdict. A ready UI branch has not been verified at this contract's baseline.
