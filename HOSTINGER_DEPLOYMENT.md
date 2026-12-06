# Current Hostinger deployment

The authorized temporary preview https://playfutures.eu.org now runs `2026.12.05-erp.1` (hosted release `erp1-20261205T143117Z`). Database ledger: 75 migrations (+54 additive ERP migrations applied over the 21-migration `documents.3` baseline; 71 → 156 tables; all 1,167 original rows and 5 durable files preserved; repeat migration no-op; MariaDB audit-immutability triggers installed and verified); maintenance off, debug off, AI off. See [docs/handoff/ANTIGRAVITY_COMPLETION_REPORT.md](docs/handoff/ANTIGRAVITY_COMPLETION_REPORT.md) and `WORKING/releases/erp.1/live-acceptance.json` for evidence, limits and rollback.

Current deployment package: `DEPLOY_MANUAL/READY_TO_UPLOAD/TSL_Business_ERP_CLIENT_TEST_2026-12-05_erp.1.zip` (SHA-256 `7fe6132a9990e90deb3b71e432ef9cc3ec0b2b4dab727ce5acaba9e25976c3e1`). Earlier `documents.3` and October reports/ZIPs remain preserved untouched as historical baselines.
