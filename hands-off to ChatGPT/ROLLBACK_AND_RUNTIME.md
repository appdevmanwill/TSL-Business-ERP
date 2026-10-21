# Local preview runtime and recovery

Use PREVIEW_ACCESS.md and scripts/preview.ps1 for Status/Start/Stop/SetPassword. Local PHP is 127.0.0.1:8017; isolated MySQL is 127.0.0.1:33316 with existing candidate/test schemas. No new initialization or real-data reseed is needed. Stop closes only the verified PHP web listener; MySQL/data remain intact. Runtime JSON/.env and passwords stay ignored and access controlled.

Source recovery ref: codex/pre-preview-20261021. Old candidates/checksums and prior reports are hash-preserved in history/pre-preview-20261021/. Original UI Git ancestry and other worktrees remain untouched. Use a separate worktree for comparisons; do not reset this checkout or extract old ZIPs over working source.

No production rollback or deployment is authorized. A real hosted upgrade needs verified DB/private-file backups, key custody and an owner-approved data reconciliation/rollback plan. Never restore an older ledger silently. Existing local restore/concurrency evidence remains historical; this preview adds current logo/private-serving and auth/browser checks, not hosted proof.
