# TSL Business — owner visual acceptance audit

21 October 2026, Africa/Lagos. **Owner acceptance: HOLD pending V01 and owner review. Production: NO-GO.** One P1 and seven P2 findings; no P0 reproduced. This is the requested read-only audit, executed by Codex in the existing session, **not** an Antigravity/Gemini execution. No application fixes or new application ZIP.

Baseline: `33e6d467c67281a35cfcdc3c616375691a733417`. Actual checkout `4fe8aab54f97bc3279ab2579a6ab18df3b1533c5`, `codex/master-integration`, contains subsequent handoff-only commits. All 282 source/build manifest hashes matched. The stopped existing PHP/MySQL preview was restarted against the preserved datadir without recreation or reseeding. AI is **off**, paid fallback false. Only synthetic companies 66/67 and the existing synthetic limited-role account were inspected. Authentication updates session/last-login metadata; financial, company, permissions and preferences were not edited.

## Satisfactory observations

The navy/blue visual language, card hierarchy, currency presentation and light/dark system rendering broadly match the structured design references. The desktop sidebar is readable; the selected private logo/natural fallback work; the brand returns to and refetches Dashboard. There is exactly one avatar. Its real Profile/Settings links, Escape/outside closure and focus restoration work. Tablet/phone drawers trap focus, close with Escape/backdrop and hide bottom navigation while open.

The Tax page clearly separates implemented VAT accounting, configurable records and unavailable WHT/CIT/PAYE/automated filing. AI Off has no chat entry and ledger explanations work without AI. Real date validation, confirmation previews, journal imbalance disabling, limited-role403, company switching and PDF/XLSX/CSV retrieval were observed. These are separate from appearance judgments and do not certify posting/import/hosted behavior.

## Coverage and limits

The [evidence index](evidence/visual-audit-2026-10-21/INDEX.md) contains **133 real-browser captures**, including94 inventory states and named interactions. Most implemented pages were captured at 1440/768/390px; specific states below show their actual viewport. No prototype screenshot is presented as running-app evidence.

| Area | Fresh observation / limitation |
|---|---|
| Login/registration/onboarding | Forms at all 3 sizes; empty-login native validation. New-account creation/onboarding completion not submitted. |
| Shell/company/logo/profile | Navigation/refetch, one dropdown, real profile, natural company fallback, keyboard/drawer and company switch. Preferences/password/logo files were not changed. |
| Dashboard/modes/themes | Professional dashboard, KPIs, filters, system light/dark. Persisted Simple-mode and explicit theme changes would PUT preferences, so not rerun; earlier 13-check preview evidence at this source remains historical. |
| Income/expense/documents | Lists and invoice/bill/quote/proforma forms; sales/purchase credits; existing draft detail; income/expense review dialogs. No save/post. Credit source list is empty because sample documents are drafts. |
| Payments/banking | Payment form/empty allocations and history; bank empty state/create dialog. No posted invoices, payments or configured banks in this tenant: partial/full allocations, bank import/reconciliation are not freshly executed. |
| Accounting/close | Trial balance, accounts, journals, fiscal periods, imbalance-disabled journal and reversal dialog. Close GET would create 108 absent checklist rows, so skipped; no locks/reopens/year-close. |
| Reports | All statement/health tabs, real Explain loading/provenance, date validation and export bytes. PDF print layout/XLSX numerical reconciliation were not re-audited. V01 is newly reproduced. |
| Migration | Actual upload/history/step UI. No source job exists in this tenant; provenance/mapping/import/duplicate/tamper screens not freshly executed. Earlier synthetic acceptance does not satisfy authentic FY2023 acceptance. |
| Contacts/projects/assets | Lists/empty states and real create dialogs; no save, acquisition or depreciation posting. |
| Tax/users/settings/AI | Limited Tax, users, settings tabs, profile/security and AI Off; existing limited user denied Settings 403. Roles and AI policy untouched. |
| States/accessibility/PWA | Empty, real GET validation, loading, confirmation, denial, keyboard and three sizes. Generic offline document viewed online; worker lifecycle/offline logout, physical devices, screen reader and full contrast certification not rerun. |

The earlier 106-test/1,083-assertion SQLite/MySQL suites and13/16/7 browser suites were **not rerun** in this no-source-change audit. Their earlier evidence remains intact and does not cover the newly discovered V01/V02/V03 states.

## Reproduced findings — owner approval required before fixes

### V01 — P1: Statement dates change before the data scope changes

**Page/steps:** `/reports` — Load Reports; change Report to date from 2026-10-21 to 2026-01-01; do not select Update Period. Also reproduce by submitting an inverted range. **Expected:** Statement dates, figures, explanations and exports describe the accepted server range until a valid filter succeeds. **Actual:** P&L says Jan 1-Jan 1 and balance sheet says As at Jan 1 while revenue remains NGN12,500 and cash NGN110,750 from Jan 1-Oct 21. No new report request occurred. The unapplied-filter warning does not correct the misdated statement captions.

**Evidence:** [P1-report-unapplied-date-labels-1440.png](evidence/visual-audit-2026-10-21/P1-report-unapplied-date-labels-1440.png); [P1-report-unapplied-date-labels-390.png](evidence/visual-audit-2026-10-21/P1-report-unapplied-date-labels-390.png); [server-date-validation.png](evidence/visual-audit-2026-10-21/server-date-validation.png). **Recommendation/retest:** Use accepted from/to props for every statement subtitle; retain edited dates only in filter inputs. Test edits, failed validation, successful filtering, explanations and all export URLs. Do not change the ledger/calculations.

### V02 — P2: Session table creates horizontal page overflow

**Page/steps:** `/profile` — Open Profile with recorded sessions at 390px or 768px. **Expected:** Contain the table in a scroll region or stack session cards; keep the document within the viewport. **Actual:** Document width is 790px at a 390px viewport and 798px at 768px. The 753px table parent has overflow-x:visible.

**Evidence:** [profile-390.png](evidence/visual-audit-2026-10-21/profile-390.png); [profile-768.png](evidence/visual-audit-2026-10-21/profile-768.png). **Recommendation/retest:** Use the shared controlled table region or responsive session cards; retest with long user-agent strings.

### V03 — P2: Another browser is labelled Current Session

**Page/steps:** `/profile` — Sign into two isolated synthetic-owner browser contexts; access Dashboard in the second, then Profile in the first. **Expected:** Mark only the requesting session current using a safe server boolean; never expose session IDs. **Actual:** The secondary context, identified by its synthetic audit user-agent, is labelled Current Session in the primary browser. UI uses idx===0 after sorting by last_activity.

**Evidence:** [profile-wrong-current-session.png](evidence/visual-audit-2026-10-21/profile-wrong-current-session.png). **Recommendation/retest:** Return an is_current boolean from the server and render it instead of relying on list order; verify two contexts.

### V04 — P2: Phone line-item entry is squeezed

**Page/steps:** `/documents/invoice/create` — Open a new invoice at 390px; inspect or tab through the first line. **Expected:** Readable description/account/amount controls and usable touch areas, following the approved mobile rules. **Actual:** Description is about 77px wide, account 56px and quantity 26px. Selected text is truncated and other columns require sideways panning.

**Evidence:** [invoice-form-390.png](evidence/visual-audit-2026-10-21/invoice-form-390.png). **Recommendation/retest:** Stack line-item controls on phones or preserve readable minimum widths with a clear horizontal-scroll affordance; keep server money rules.

### V05 — P2: Repeating financial fields lack explicit accessible names

**Page/steps:** `/documents/invoice/create and /accounting` — Inspect invoice line controls or open New Journal Entry and navigate the rows with keyboard/accessibility inspection. **Expected:** Each account, quantity, price, tax, debit and credit control has a persistent row-specific name. **Actual:** Invoice account/tax comboboxes and numeric fields have no associated label, aria-label or aria-labelledby. Accessibility snapshot exposes unnamed comboboxes/spinbuttons. Journal row inputs also lack explicit labels.

**Evidence:** [invoice-form-390.png](evidence/visual-audit-2026-10-21/invoice-form-390.png); [journal-imbalance-no-post.png](evidence/visual-audit-2026-10-21/journal-imbalance-no-post.png). **Recommendation/retest:** Add row/column-specific labels and stable IDs; retest keyboard and screen-reader names. Placeholders/table headings alone are insufficient for these field names.

### V06 — P2: Explain buttons miss the touch-target requirement

**Page/steps:** `/dashboard and /reports` — At 390px inspect any purple KPI Explain button. **Expected:** At least 44px usable touch height under the approved design rules. **Actual:** Four Dashboard Explain buttons measure about 66x17px with 10px text. Quantity width in V04 is also below 44px.

**Evidence:** [dashboard-390.png](evidence/visual-audit-2026-10-21/dashboard-390.png); [reports-390.png](evidence/visual-audit-2026-10-21/reports-390.png). **Recommendation/retest:** Expand the clickable target without obscuring adjacent numbers; retain a concise accessible name.

### V07 — P2: Compliance language exceeds the health checks

**Page/steps:** `/dashboard; /reports > Integrity & Health Check` — Open Dashboard or the Reports health tab for the synthetic sample. **Expected:** Describe only the executed balance/profitability checks and qualified-review limits. **Actual:** Dashboard shows 100/100 Strong Integrity & Compliance; Reports calls these rule-first statutory checks. FinancialHealthService checks balance-sheet equality and loss-making status, not legal/tax/close certification.

**Evidence:** [dashboard-1440.png](evidence/visual-audit-2026-10-21/dashboard-1440.png); [report-health.png](evidence/visual-audit-2026-10-21/report-health.png). **Recommendation/retest:** Replace compliance/statutory assurances with bounded ledger-health wording. Preserve the current limited Tax page.

### V08 — P2: Capability copy needs narrower scope

**Page/steps:** `/migration; /projects; /admin/settings > AI Policy` — Read the subtitles on Migration/Projects and the AI Policy safeguard banner. **Expected:** State the implemented import/reporting scope; AI remains advisory and never authorizes/posts. **Actual:** Migration promises complete multi-year books although accepted imports require reviewed single-period mapping; Projects promises profitability while the supported page reports contract/budget/register data; AI Policy says AI cannot post without verified human approval, implying a supported approval-to-AI-post path.

**Evidence:** [migration-390.png](evidence/visual-audit-2026-10-21/migration-390.png); [projects-390.png](evidence/visual-audit-2026-10-21/projects-390.png); [settings-ai-policy.png](evidence/visual-audit-2026-10-21/settings-ai-policy.png). **Recommendation/retest:** Use reviewed-source/single-period and actual project-summary wording; state that people post through server rules and AI cannot post or authorize. No new workflows or rule changes.

## Design differences and next decision

Controlled horizontal tables replace the approved mobile card/priority-column pattern; V04 identifies the problematic entry grid specifically. The disabled global-search area is honest about being unavailable but occupies prominent desktop space. Empty credit-source selection would benefit from a clear “post an eligible invoice/bill first” next step. Technical phrases such as “bootstrap ledger” and “authoritative on persist” could be simplified. These are bounded presentation recommendations, not permission to add deferred search, portals, payroll, inventory, Agent posting or 185-screen parity.

**Prioritize:** approve V01's date-label correction first; then V02/V03 profile behavior, V04–V06 mobile/accessibility, and V07/V08 copy. Retest each reproduction against fresh screenshots and the existing financial contracts. No broad rebuild or Gemini 4 escalation is indicated. No changes were made in anticipation of approval.

## Owner inspection and feedback

1. Open [the local application](http://127.0.0.1:8017/login) on this Windows computer. Use **synthetic-preview-owner** and the private method in [PREVIEW_ACCESS.md](PREVIEW_ACCESS.md); never send the password in feedback. Select **Synthetic Owner Preview Business**.
2. Review `/dashboard`, `/reports`, `/transactions`, document tabs, `/accounting`, `/tax`, `/admin/settings` and `/profile`. Use the avatar for Profile/Settings and the drawer/More on a narrow screen. Read V01 before interpreting report date captions; reload Reports after reproducing it.
3. Stop before Post/Save/Import/Lock/Password changes for a read-only walkthrough. Do not open Financial Close if preserving its absent checklist metadata is required. Company67 is the empty synthetic comparison company.
4. Reply with `V01 approved`, selected other IDs, or `page + viewport + expected appearance + screenshot`. Distinguish visual preference from a broken workflow. Owner signoff has **not** been inferred from this audit.

## Preservation and handoff

See [final preservation verification](evidence/visual-audit-2026-10-21/FINAL_VERIFICATION.json) and [evidence hashes](evidence/visual-audit-2026-10-21/AUDIT_HASHES.sha256). All 44 scoped business/identity/preference table snapshots match; sessions/last-login/cache bookkeeping is excluded. Credential/configuration files, source/build, Git HEAD/refs and prior ZIP bytes are preserved. Eight exact duplicate audit captures were archived with before/after hashes; initial observer failures are retained and classified in the index. No prior signed-off evidence was overwritten. No deployment, provider call, paid service, tax/accounting change, permission change or new application ZIP.

Authentic FY2023 workbook, qualified tax acceptance and authorized Hostinger staging/operations remain external gates; optional live AI may stay off. See [the consolidated owner-input list](OWNER_INPUTS_REQUIRED.md). The prior local-preview GO is not a new visual-acceptance signoff; this audit's V01 hold is the newer finding.
