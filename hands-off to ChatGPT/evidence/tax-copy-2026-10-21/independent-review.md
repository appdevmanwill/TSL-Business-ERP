# Independent Tax wording review — 21 October 2026

**PASS — source-level capability wording review.** This verdict covers the two-file copy change only. It is not runtime/browser acceptance, legal tax signoff or production approval. No application source was edited and no tests were run by this reviewer; the lead handles build and real-browser verification.

Reviewed baseline HEAD: `582419f17277ed47d4bada34d42ac6f8de2715a9`, with the lead's working diff in:

| File | Reviewed SHA-256 |
|---|---|
| `resources/js/Pages/Tax/Index.tsx` | `5f542b2ee5da10e573055c74f3e58195800fda168a67df6b832c1efa784c126c` |
| `resources/js/Layouts/AppLayout.tsx` | `17e12eace7272d36a847d21ed852a3e9046cedd44ac59c9a3935a679dd351c40` |

The diff changes displayed copy, the informational icon and unused imports. It leaves routes, props, conditional rendering, amount formatting, server controls, accounting calculations and AI behavior intact.

Acceptance criteria satisfied:

- Implemented optional VAT accounting is distinguished from configurable company tax-code data and saved regime metadata.
- Posting account wording matches both real paths: quick entries use the selected code's account IDs, while documents use company account codes 1150/2100 (`QuickTransactionService.php:86–89`; `DocumentService.php:203–204`). The final text correctly says server posting rules determine VAT accounts.
- The null-regime view says no saved regime matches the date, with no seeded/default statutory regime or automatic legal treatment inferred. `CompanyBootstrapService.php:25` creates a `TaxCode`, not a `TaxRegime`.
- Saved regime parameters are explicitly informational, with no claim that they drive posting or historical tax calculations. `TaxService.php:2` resolves metadata for display; `TaxController.php:18` returns stored records.
- WHT, company income tax, PAYE and automatic statutory return calculation/filing are explicitly unavailable; the empty state no longer implies automatic compilation.
- Existing return rows say recorded amount/status and explicitly disclaim tax-authority acceptance, payment or refund entitlement. `/tax` remains a permission-protected GET-only view (`routes/web.php:78`).
- Page title and navigation say “Tax overview”, without compliance/certification promises. Qualified period-specific review remains required; AI cannot approve tax treatment or override accounting rules.

No newly reproduced ledger/tax arithmetic defect was found in this wording review. The external qualified-tax approval gate remains blocked; this source-level PASS does not close it. The earlier external-gate draft describes the previous frozen candidate and must be read with this dated correction and the lead's final verification evidence.
