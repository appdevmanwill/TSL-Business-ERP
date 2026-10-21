# Runtime and rollback

Canonical source `5597e64a33f136b13559f713d43373428f1d5009` runs at http://127.0.0.1:8017/login through PHP24480 and existing isolated MySQL12276. Use scripts/preview.ps1 Status/Start; the Windows PowerShell5 path was executed. No production runtime changed.

Recovery reference codex/pre-settings-pwa-20261021 preserves baseline4fe8aab. Previous verified preview ZIP/checksum are retained under history/superseded-root-output-20261021/ with original SHA25671b39abb06f064e69dcfde8a311b365f9ad945a4c143b3ff631f158f754bbe86. Do not restore old financial data or overwrite the active checkout blindly. Inspect old source separately; source rollback and database recovery are distinct decisions.

Private .env, databases, access JSON, logs/backups and the vendor junction target remain local. Redundant UI .env cleanup is partial because automatic review rejected deletion. No production release, push, tag or deployment was authorized.
