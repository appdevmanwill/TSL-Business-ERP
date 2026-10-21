# TSL Business integration release candidate

Date: 21 October 2026, Africa/Lagos. Canonical checkout: `C:/Users/NTK/Projects/TSL-Nsikan/TSL_Business_Laravel`, branch `codex/master-integration`.

**Release verdict: local release CANDIDATE; production NO-GO pending the external gates in BLOCKERS.md.** The supported accounting workflows run against the existing Laravel 13 application with AI disabled. This is neither production certification nor a claim that every prototype screen is implemented.

Verified local acceptance: 99 tests / 947 assertions on each SQLite and isolated MySQL; all four real-browser suites passed (16 financial, 16 general/responsive, 24 admin/close, 7 privacy). The separate-process concurrency probe passed. The restore drill verified 59 tables, matching ledger totals and 138 private-file hashes. The frozen source/build and 56 final screenshots are indexed in `evidence/post-integration/release-checks.json`.

The actual Antigravity branch `antigravity/ui` at `a019a9444fc01ee497249fa67f6191df3205294a` was reviewed and integrated once using Git merge `3bff9381c60a6bea7eb5c1be721e7986e11156c6`. Its common ancestry was verified in the existing repository. The UTF-16 patch was not force-applied. The supplied source, existing backend/security implementation and Git history were preserved. See CHANGES.md for conflict decisions and repairs.

The original UI handoff is retained as `ANTIGRAVITY_UI_HANDOFF.md`. Its baseline browser checks do not establish post-merge acceptance. The new named interaction suites and screenshots under `evidence/post-integration/` supersede those claims. `TEST_RESULTS.md` records actual commands, counts, failures and final outcomes. `FEATURE_PARITY.md` distinguishes supported workflows, disclosed server-assisted setup and deferred foundations.

`SOURCE_REVISION.txt` identifies the tested source revision. `SOURCE_HASHES.sha256` identifies the exact source and compiled assets. The canonical `TSL_Business_RELEASE_CANDIDATE_2026-10-21.zip` and matching `.zip.sha256` supersede the premerge `REVIEW_CANDIDATE` archive, which remains preserved separately. Runtime credentials, databases, private evidence, dependency directories and personal browser data are excluded.

No production deployment, remote push, tag, billing change or external-service mutation was performed. The authentic FY2023 workbook, real AI provider, legal tax signoff and hosted operational acceptance remain explicitly unverified or blocked. Financial posting and reporting remain deterministic: RULES FIRST, AI SECOND.
