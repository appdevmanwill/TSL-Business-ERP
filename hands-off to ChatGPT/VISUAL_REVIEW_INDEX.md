# Owner visual review index — 21 October 2026

Open http://127.0.0.1:8017/login and use `PREVIEW_ACCESS.md`. The page is a real local application, not a screenshot prototype or remotely accessible deployment. All sample company/customer/supplier/ledger content is synthetic.

| Requested interaction | Implemented evidence |
|---|---|
| Selected-company logo/fallback and clickable home | browser/desktop-dashboard.png; browser/company-branding-settings.png; real dashboard refresh and versioned replacement checks |
| Full desktop sidebar and one account control | browser/desktop-dashboard.png; browser/desktop-account-dropdown.png; browser/account-1440.png |
| Profile/edit/settings, single mode switch and themes | browser/profile.png; real profile/theme/settings/mode actions in browser/results.json |
| Readable tablet/phone drawer and focus behavior | browser/drawer-768.png; browser/drawer-390.png; browser/account-768.png; browser/account-390.png |
| AI-off real financial operations | financial-browser/*.png and results.json; ledger assertions and actual posted documents/allocations |
| Offline/logout/account/company privacy | privacy/*.png and privacy-results.json; cache-inventory.json |

All paths are under `evidence/preview-2026-10-21/`. Screenshot byte hashes and named checks are in the respective JSONs. Screenshots are evidence of executed local states, not hosted certification. The live owner browser may have a different viewport/theme.

One outstanding design-decision list: **none required to complete this bounded request.** The owner may choose their actual logo/branding after inspection. Deferred product features remain labelled; no general redesign, extra avatar or simulated financial action was added. Physical-device/Safari and comprehensive accessibility certification remain outside local Chrome scope. Optional later review: Antigravity IDE, Gemini 3.8 Flash with High thinking if available, one read-only complete UI walkthrough against this frozen candidate; return with named findings/screenshots. No reimplementation or autonomous source changes are requested.
