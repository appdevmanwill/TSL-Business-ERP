# Frontend integration review — 21 October 2026

Reviewed the actual 19-file diff `4fe8aab..49d9317`, the original V01–V08 visual audit, authoritative frontend contract, Antigravity handoff, capability matrix and proposed backend contracts. The handoff prose is not execution evidence: several routes, copy excerpts and implementation claims differ from the committed files. The canonical integration retains the Git merge and repairs the real source.

| Reviewed files | Result / bounded correction |
|---|---|
| Four public PNG icons | PNG headers verify 192×192 and 512×512, standard and maskable. Actual 512px assets visually inspected: readable TSL mark; maskable lettering fits the central safe area. |
| `public/manifest.json`, `public/sw.js`, `resources/views/app.blade.php` | Root integrator owns public asset policy, private dynamic manifest, worker diagnostics and version semantics. Tenant identity must never enter Cache Storage. Static fallback remains public platform identity. No private HTML/JSON/logo/financial cache or offline write queue. |
| `resources/css/app.css` | Removed duplicate Explain override and blanket 580px table expansion. Targeted readable document/journal grids, 44px controls, controlled session-table overflow and mobile session cards. |
| `resources/js/Pages/Reports/Index.tsx` | Every statement caption, download and explanation uses accepted server dates. Edited inputs remain drafts. Removed remaining statutory-health assertion; describes actual balance-sheet-equation and operating-loss checks. |
| `resources/js/Pages/Dashboard.tsx` | Additional V01 defect: Explain previously used edited filter inputs while figures used accepted props. Corrected to accepted dates. Presets use server company date. Health badge now accurately names the balance-sheet check. |
| `resources/js/Pages/Profile/Edit.tsx` | Safe server `is_current` flag; contained 768px table and 390px cards. Activity presentation uses saved company locale/timezone. Backend compares session IDs privately. |
| `resources/js/Pages/Documents/Form.tsx` | Row-specific accessible names retained. Readable 972px fixed line grid, 44px entry controls and remove targets, explicit horizontal scroll affordance. Estimate text uses plain wording; persisted server totals stay authoritative. |
| `resources/js/Pages/Accounting/Index.tsx` | Accessible repeating row names retained; readable 860px journal grid and 44px removal. No posting, money or period-rule change. |
| `resources/js/Pages/AI/Index.tsx` | Advisory-only language. Assist does not claim inline category/tax suggestions. Activity is recent recorded requests, without false immutable/all-request, free-tier or unknown-local-provider guarantees. |
| `resources/js/Pages/Migration/Index.tsx` | Explicit reviewed single-period trial balance and deliberate import; does not promise complete multi-year books. |
| `resources/js/Pages/Projects/Index.tsx` | Project/customer/budget/contract register only; removed revenue, time and profitability claims. |
| `resources/js/Layouts/AuthLayout.tsx`, `resources/js/Pages/Auth/Register.tsx` | Plain bookkeeping and onboarding descriptions; source-bound trial-balance import language. |
| `resources/js/Pages/Admin/Settings.tsx` | Root integrator owns repairs. Identified SVG/logo-scope mismatch, false SMTP effect, `/users` dead link, unsupported roles/deletion/subscriptions/invites, blanket WCAG/contrast claims, unconsumed localization claims and hardcoded PWA readiness/version/update copy. |

Related integration effects: exact BigInt monetary formatting now accepts the saved locale without changing financial operands; shared Money reads company locale. AppLayout falls back to the company default theme when personal preference is absent. Profile timestamps use locale/timezone; browser-native date input formatting is not promised.

Intermediate checks: `npm run typecheck` passed; `node scripts/verify_ui_contracts.mjs` passed **53 assertions**, including all three supported locales, three currencies, positive/negative/zero values and exact maximum-range minor-unit formatting. These intermediate results do not replace final frozen-source framework/build/browser runs. New real-browser harness `scripts/browser_settings_acceptance.mjs` is explicitly gated and writes separate timestamped attempts under `settings-browser/`; it never exports credentials.
