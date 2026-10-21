# External acceptance gates — 21 October 2026

Scope: existing tested source `a542a233d5186ffa507724044686e674cb559045`, source-equivalent HEAD `582419f17277ed47d4bada34d42ac6f8de2715a9`. This is the final engineering gate matrix for the bounded external-gate pass. **Production NO-GO.** PASS means demonstrated within its stated local scope; it never means an unavailable hosted or professional approval passed.

| Gate | Verdict | Current evidence | Exact unmet condition |
|---|---|---|---|
| A — authentic FY2023 migration | **BLOCKED OWNER INPUT** | `approved-input-inventory.json`; workbook checker exit 2 | Original owner-authenticated workbook, provenance, approved expected balances and reviewer approval |
| B — Nigerian tax acceptance | **BLOCKED OWNER INPUT** | Country/period implementation matrix and official reference/retrieval record under `tax-review/` | Qualified reviewer decisions and signed business/period-specific scope |
| C — real NTK AI | **BLOCKED OWNER INPUT**; optional feature deferred | Runtime configuration probe: off, no endpoint/token, paid fallback false; 3 fake-transport tests PASS | Approved endpoint/credential and explicit synthetic-data, maximum-request and hard cost permission |
| D — hosted staging acceptance | **BLOCKED OWNER INPUT**; execution NOT VERIFIED | Exact-lock/runtime review and local platform checks under `staging-review/` | Named non-production target, plan/access/authorization and staging operations approval |

Evidence paths in this report are under `evidence/external-gates-2026-10-21/` unless stated otherwise.

## A — authentic input and migration acceptance

Searched only owner-approved `files/` and documented `tests/Fixtures/`, including entry names of the two supplied instruction ZIPs. They contain instructions/reviews, not `MANAGEMENT ACCT 2023.xlsx`. No other locations, personal directories or financial stores were searched. Existing synthetic browser/test inputs are not authentic FY2023 evidence. The filename/provenance search cannot certify an unrelated renamed file; the approved-input inventory contains no workbook at all.

No authentic SHA-256, sheet count, broken-reference count, mapping, financial result or approval is available. Earlier alleged 48 sheets/two broken references/eight values remain unverified. The existing fixture checker deliberately exits 2 and no migration was attempted.

Once the owner supplies the original and explicitly permits disposable migration acceptance:

1. Preserve original bytes privately; record SHA-256, origin/custodian and permission reference. Do not commit or include workbook contents in generic handoff.
2. Analyse in a separately approved disposable company/database with AI off. Record the actual sheet classifications, detected years, `#REF!` locations, parser warnings and trial-balance extraction. Detection is heuristic and requires human review.
3. Review mixed periods and formula errors. Current `MigrationStudioService` refuses multiple trial sheets/ambiguous debit-credit headers and broken-reference warnings. Do not clear warnings or convert errors into zero to force import. Any approved single-period derivative needs its own hash and lineage; retain the original untouched.
4. Obtain explicit account mapping and accountant-approved expected totals per period, currency and statement. Confirm every nonzero row is represented once, balanced, tenant scoped and mapped to an active account. Do not accept a balanced but wrongly classified import.
5. Only after human review, submit explicit `IMPORT HISTORICAL BALANCES`, verify import date/open period and original checksum, reconcile ledger-derived trial balance/P&L/balance sheet/cash flow and relevant source-credit/FX opening balances to approved values.
6. Prove duplicate-source, source-tamper, foreign-account and invalid-period refusals leave no partial journal; preserve private evidence and sanitized decision references. Restore the disposable DB/private-file pair and reconcile again. This sequence is **NOT EXECUTED for authentic FY2023**.

## B — country/effective-date tax acceptance

The detailed engineering matrix is `tax-review/TAX_ACCEPTANCE_MATRIX_2026-10-21.md`; `official-sources.json` records primary references and retrieval limitations. It covers NG 2026, pre-2026/FY2023 transition, all other jurisdictions and effective-date policy. No rate was changed and no legal approval was inferred from official-source browsing.

| Area | Implemented scope | Required qualified decision |
|---|---|---|
| VAT rate, taxable base, tax point and source credits | Optional company code at 7.5%; exact selected-rate arithmetic and original VAT/FX credit provenance | Entity registration, supply classification, effective dates, net/gross pricing, tax point, currency/rounding, credits and transition |
| Zero-rated/exempt/input VAT | Zero tax is possible; ordinary input/output VAT ledger accounts | Classification evidence, input eligibility/apportionment, refunds/carryforward and filing reconciliation; not automated legal adjudication |
| Country/date regimes | Date-filtered display model; posting uses selected `TaxCode`, without a jurisdiction/effective-date rule resolver | Period-specific code usage and approved scope; no foreign-country compliance claim |
| WHT/company tax/levies/PAYE | Dedicated calculations, remittance/certificates and payroll are unsupported/deferred | Current business/sector/authority/rates, taxable adjustments, residence, obligations and explicit implementation/deferral decision |
| Assets | Accounting straight-line depreciation | Capital allowances, qualifying costs/disposals and book-to-tax reconciliation |
| Statutory returns/invoicing/retention | Read-only stored tax rows; no generator/submission or fiscalisation connector | Filing/calendar/Tax ID/invoice requirements, electronic fiscalisation applicability, retention, named preparer and approver |

Confirmed separate software presentation gap: `resources/js/Pages/Tax/Index.tsx:54–57,113–116,169–170` overstates WHT/company-tax/return capabilities and labels a fallback tax code as a seeded regime. This is **DEFECT FOUND, source-only presentation scope**; no new financial arithmetic failure was reproduced. Preserve the frozen RC in this bounded pass; require an explicit launch restriction or a separately verified copy correction before offering those capabilities. Qualified tax approval alone does not create missing workflows.

Approval record needed: qualified reviewer identity/capacity, business/entities/registrations/industry, country and effective periods, authoritative versions, signed per-area decisions, approved examples/amounts, exceptions and filing responsibility. Store sensitive approvals privately and expose only decision identifiers in review evidence. AI cannot supply this approval.

## C — live AI acceptance

Local hard-off and optional-service safeguards PASS. `ai-review/AI_GATE_REVIEW.md` records effective off mode, empty endpoint/token presence, disabled agent and paid fallback false. HTTP fakes cover no request when off, one simulated timeout without ledger mutation/private diagnostics, and untrusted allowlisted response output with inert text rendering. The authoritative ledger is deterministic Laravel/MySQL; there is no AI posting tool.

No live endpoint, credential or test-budget permission was supplied. Routing labels/free-first/paid-fallback flags are not monetary enforcement. User-entered free text is not a general secret/PII redactor. No provider request was sent. Keep AI off; it may remain deferred for launch without reducing supported accounting functionality.

Future live acceptance requires explicit target/data/request-count/budget approval plus gateway quota controls, synthetic prompts only, safe failure/timeout/401/429/5xx/malformed/oversize cases, one-attempt behavior, no prompt/token/body logging, inert hostile output, tenant/permission checks and unchanged journals/imports/payments. Detailed unexecuted checks are in the AI report. Do not infer zero cost from a provider name or retry without budget.

## D — staging access and hosted acceptance

`staging-review/HOSTINGER_STAGING_READINESS.md` is the operational checklist for this exact RC and takes precedence over older generic PHP minimum guidance. Locked Symfony packages require PHP >=8.4.1 within all pinned version constraints; use a compatible 64-bit runtime and run both web/CLI platform checks. Local PHP 8.4.24 PASS is not hosted PHP/MariaDB acceptance. No actual plan or compatibility is presumed.

Require a named non-production URL/path/schema, actual plan/runtime/limits, private least-privilege deployment and DB access, explicit target-specific permission, synthetic dataset policy, separate APP_KEY/cookie/storage/queue boundaries, approved backup destination and SMTP recipient/operations owner. No such target was supplied, so no remote connection or deployment was attempted.

The checklist covers private `/public` web root, pinned dependency installation/verified assets, web/CLI extensions and quotas, actual MariaDB transactional/concurrency behavior, HTTPS/cookies/CSRF/no-store, cross-tenant private attachments, named P0 browser flows, harmless bounded queue/cron tests, explicitly authorized SMTP delivery, second-target DB+private-file restore and data-preserving rollback. Current source defines no scheduled business task or dispatched autonomous job; checking platform capability must not be sold as a delivered business automation.

All hosted checks are **NOT VERIFIED**. Local restores and browser screenshots are retained local evidence. DNS, billing, production files/databases and live users remain outside authorization. A separate explicit production decision is required after mandatory gates and scope restrictions are cleared.
