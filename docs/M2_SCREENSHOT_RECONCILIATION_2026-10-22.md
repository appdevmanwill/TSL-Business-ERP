# M2 screenshot requirements reconciliation

22 October 2026. Local candidate only. All 51 explicitly supplied screenshot functions are mapped below; this does not imply every M1 function received a new M2 browser run. M1 evidence is retained in `docs/evidence/2026-10-22-studio/`; fresh M2 evidence is in `docs/evidence/2026-10-22-m2/`. The brief attachment contained text, with no new screenshot image file; the earlier supplied video/PDF and these explicit requirements are the reference.

| # | Function | Register IDs | Verification / limits |
|---|---|---|---|
| 1 | Sales Invoice creation | D01 | M1 retained: DocumentStudio + full regression; M2 signed invoice browser flow. |
| 2 | Proforma creation | D01 | M1 retained: sales Studio and backend regression. |
| 3 | Quote creation | D01 | M1 retained; M2 contact → quote browser at four sizes. |
| 4 | Dedicated document title | D06 | M1 retained; M2 title search and signed output. |
| 5 | Existing client selection | D05 | M2 contact prefill browser + tenant/type tests. |
| 6 | Manual client entry | D03 | M1 retained; M2 synthetic invoice manual snapshot. |
| 7 | Address | D04 | M1 snapshot validation + M2 contact editing browser. |
| 8 | Contact person | D04 | M1 retained; M2 contact metadata merge and browser. |
| 9 | Email | D04 | M1 retained; M2 validated contact form browser. |
| 10 | Phone | D04 | M1 retained; M2 validated contact form browser. |
| 11 | Save manual customer as Contact | D03 | M1 retained permission/idempotent contact tests; M1 UI evidence. |
| 12 | Issue date | D07 | M1 retained; M2 searchable date filters. |
| 13 | Due date | D07 | M2 contact payment-days prefill and date filters. |
| 14 | Currency | D07/H05 | M1 retained; M2 contact currency and saved-rate exports. |
| 15 | Show/hide TIN/VAT identity | D09 | M1 retained layout snapshot and PDF tests. |
| 16 | Simple Apply VAT default | D10 | M2 checkbox applies configured TaxCode to all lines; authoritative server engine retained. |
| 17 | Client PO/reference | D08 | M2 independent visibility; hidden reference searchable; HTML/PDF output tests. |
| 18 | Advance/balance terms | D15 | M1 retained; exact M2 PDF regression. |
| 19 | 50/50,60/40,70/30 presets | D15 | M1 retained form/settings and backend tests. |
| 20 | Custom percentages | D15 | M1 retained validated exact basis points. |
| 21 | Exact monetary stages | D16 | M2 PDF: 541800/232200; exact money allocation tests. |
| 22 | Optional extra columns | D12 | M1 retained schema/tests and phone evidence. |
| 23 | UOM | D13 | M1 retained editor/output snapshot. |
| 24 | Brand | D13 | M1 retained editor/output snapshot. |
| 25 | Controlled custom text columns | D12 | M1 retained up to three safe columns. |
| 26 | Column position/order | D12/H03 | M1 retained constrained layout with required description/amount. |
| 27 | Add Item | D11 | M1 retained phone cards/browser evidence. |
| 28 | Remove Item | D11 | M1 retained phone cards/browser evidence. |
| 29 | Reorder/edit item | D11 | M1 retained revision guard/browser evidence. |
| 30 | Quantity | D11 | M1 exact server calculation/regression. |
| 31 | Unit price | D11 | M1 exact minor-unit calculation/regression. |
| 32 | Discounts | D11 | M1 retained line discounts and TaxCode tests. |
| 33 | Tax | D10 | M1 authoritative TaxCode calculation + M2 default toggle. |
| 34 | Subtotal | D10 | M2 sample PDF 720000. |
| 35 | VAT/tax amount | D10 | M2 sample PDF 54000. |
| 36 | Grand total | D10 | M2 sample PDF 774000. |
| 37 | Amount in words | D21 | M1 retained supported currencies; M2 rendered text. |
| 38 | Bank selection | D17 | M1 retained safe selected private snapshot. |
| 39 | Terms & Conditions | D14 | M1 retained escaped content/snapshot/PDF regression. |
| 40 | Notes | D14 | M1 retained document notes; payment internal notes separate. |
| 41 | Document search | D27 | M2 server search, filters, pages, reset; four-size browser. |
| 42 | Convert Quote/Proforma | D30 | M1 retained locked single linked invoice draft; full conversion/duplicate regression. |
| 43 | Record full/partial payment | D31/D32 | M2 real PaymentService allocation/journal and four-size browser. |
| 44 | Edit | D28 | M1 sales drafts retained; issued records immutable; bill/credit editing not claimed. |
| 45 | Duplicate | D29 | M1 sales copy-as-draft retained; no payments/journals/signing confirmation copied. |
| 46 | Sign | D22/D23 | M2 explicit authorised review, acknowledgement, actor/time/hash, audit, atomic finalisation. |
| 47 | PDF | D20 | M1 retained; M2 generated signed paid-invoice and pagination proof. |
| 48 | Print | D20 | M1 print view retained; native printer dialog NOT VERIFIED. |
| 49 | Share/download | D20 | M1 share/download fallback retained; M2 actual PDF/XLSX downloads. Native OS sharing NOT VERIFIED. |
| 50 | Professional status visibility | D33 | M2 derived facts and exact-topic status help; no fictional Sent/Void states. |
| 51 | Mobile-safe actions | H01/D20 | M2 wrapping actions, searchable phone cards, sign/payment review at390/320 and touch. |

Document Sign applies a facsimile presentation and finalises the existing approval/posting lifecycle. It is not a cryptographic signing provider. A quote/proforma is never paid directly. The existing source-credit/reversal routes remain the financial correction path; this milestone does not add draft deletion or a new Void status.
