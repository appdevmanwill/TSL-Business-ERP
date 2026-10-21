# Exactly what to upload to ChatGPT

Upload these **two files only** from this directory:

1. `TSL_Business_PREVIEW_REVIEW_2026-10-21.zip`
2. `TSL_Business_PREVIEW_REVIEW_2026-10-21.zip.sha256`

The compact ZIP contains current source/build, current reports, exact final test logs and selected synthetic browser screenshots/evidence. Start inside it at `hands-off to ChatGPT/STATUS.md`, `PREVIEW_ACCESS.md`, `CHANGES.md`, `TEST_RESULTS.md`, `VISUAL_REVIEW_INDEX.md`, `BLOCKERS.md` and `CLEANUP_REPORT.md`. Source revision/hashes and machine-readable acceptance are included.

Do not upload `.env`, private demo access JSON, database dumps, actual workbook/private attachments, dependency directories or browser profiles. Prior release ZIPs/checksums and old handoffs are preserved under `history/pre-preview-20261021/`; they are rollback/reference, not extra uploads. Original broader evidence remains local with historical provenance and is not duplicated massively in the compact package.

Owner preview: http://127.0.0.1:8017/login on this Windows computer. Username synthetic-preview-owner; choose/retrieve its password privately using PREVIEW_ACCESS. No password is in this ZIP. Source/code review does not confer production permission.
