# Preview preservation and privacy review — 21 October 2026

Read-only inventory at baseline `2cddd436514f6cd1864f62444a4df8a9a4055744`, `codex/master-integration`. No application file, owner instruction, existing report, ZIP, database, worktree or Git reference was changed by this reviewer. Only this evidence directory was written. Another agent may be implementing the authorized preview change concurrently, so this is a baseline rather than a final source claim.

## Verified preservation

- Original release candidate: SHA-256 `811a5f5a80e7f336865b23083b5319ecc729343e9bf5166e0204999d103d3b96`, 87,869,831 bytes, 721 ZIP entries, full CRC PASS, no duplicate or unsafe entry names.
- Tax-copy release candidate: SHA-256 `f6b1e5f2232711b9bc12a0ab95f17ea88a707766a72c512d3b2ab18a1770ba82`, 89,136,951 bytes, 803 ZIP entries, full CRC PASS, no duplicate or unsafe entry names. Both original sidecar files are included in `inventory.json` with their own hashes.
- Current preview input ZIP: SHA-256 `9ed13e213408f79cd66dddd468cf146346293445fd0beb9418bc7afb464c39b4`, 7,558 bytes, two entries, full CRC PASS, unique safe names. The two extracted owner documents were read completely.
- All nine worktrees and ten branch references were inventoried. Original UI worktree remains at `a019a9444fc01ee497249fa67f6191df3205294a`; canonical baseline is `2cddd436...`. Recovery refs `codex/pre-tax-copy-20261021` and `codex/premerge-backend-20261020` remain present.
- Root `ui_worktree` is a junction to the original sibling UI checkout. Inventory recorded the junction and its target without enumerating that target for cleanup. Preserve it.

## Safe cleanup proposal

`proposed-moves.json` contains 21 exact source/destination pairs, bytes and pre-move hashes. It is a proposal; none was executed by this reviewer.

1. Archive six completed prior owner instruction documents/ZIPs from `files/` into `files/archive/2026-10-21-preview-inputs/`. Keep current preview ZIP, its two current extracted documents and `files/README.md` active. No financial fixtures were identified among the proposed inputs.
2. Once the new preview package has passed acceptance, archive eleven superseded external-gate/tax-copy reports plus both old ZIP/checksum pairs into `hands-off to ChatGPT/history/pre-preview-20261021/`. Preserve these exact bytes; never regenerate their sidecars or overwrite a ZIP. The new active index must point to the new package and the two rollback packages' archive paths.
3. Before replacing existing shared root reports such as `STATUS.md`, `CHANGES.md`, `TEST_RESULTS.md`, `SOURCE_REVISION.txt`, `SOURCE_HASHES.sha256` or `BLOCKERS.md`, preserve their current versions in the same dated history directory. This preserves evidence provenance without relabelling old tests as new execution.
4. Keep `FRONTEND_CONTRACT.md`, `SECURITY_REVIEW.md`, `FEATURE_PARITY.md`, `OWNER_INPUTS_REQUIRED.md` and `ROLLBACK_AND_RUNTIME.md` as retained reference material unless the lead explicitly replaces one. Keep original Antigravity handoffs, bundle and patch: these are unique historical integration inputs, not reproducible scratch. Keep all existing evidence/log/screenshot directories and approved UI references. Their exact paths are referenced by historical reports and scripts.
5. Do not delete anything in this batch. No unambiguous, necessary-to-remove scratch file was identified. Preserve ignored `.env`, runtime credentials, database datadir, private attachments, dumps, backups, fixture files, dependencies, all Git metadata and sibling worktrees. Do not sweep untracked paths.
6. For each actual move, resolve source and destination parent inside the canonical project, reject reparse-point traversal, require destination absent, compare the before hash with this proposal immediately before moving, then verify the destination hash after moving. Record actual moves and final paths in the lead's cleanup report. Preserve tracked-file moves through normal Git history.

Important packaging caveat: `scripts/package_review.py` still hardcodes `TSL_Business_RELEASE_CANDIDATE_2026-10-21.zip`. Running it unmodified would overwrite the original RC. Use a new preview-specific output/packager. Include source/build plus only current preview reports and their relevant evidence; do not recursively embed all previous ZIPs, instruction bundles, database files or historical screenshots.

## Read-only auth, tenant and PWA assessment

`AuthController` authenticates only active users, rate-limits failed login, regenerates login sessions and clears selected company/history. Logout invalidates the session, regenerates the CSRF token, and clears Inertia history after invalidation. `CompanyContext` requires active membership and active company; the switch controller clears history. `HandleInertiaRequests` encrypts financial history and applies private/no-store/no-cache response headers. `privacy.ts` propagates boundary nonces, clears history in other tabs and reloads for server re-authorization; offline Inertia navigation falls back to the public offline document. The worker only caches explicit public assets and versioned JS/CSS, never non-GET, HTML financial pages, Inertia payloads or cross-origin responses. This source review found no new confirmed backend/privacy defect; it is not fresh browser acceptance.

Baseline dropdown lacks outside-click/Escape/focus handling, closes on mouse leave, has no dedicated permission-aware Settings link and duplicates the mode toggle across sidebar/header/menu. Root's navigation implementation should fix these focused gaps and keep exactly one avatar control. `/profile` is a valid authenticated route. `/admin/settings` requires `settings.manage`; never expose it as an actionable link to a user lacking that permission.

Selected-company `logo_path` exists in shared props but no safe logo-serving/upload contract was present in this baseline. If the implementation adds one, require same-origin controlled image URL, active tenant authorization, permission-gated upload, content-verified PNG/JPEG/WebP only, strict size/dimension limits, no arbitrary remote URL or filesystem path, private storage and no-store image responses. Preserve private attachment storage separation. Do not accept SVG/script content as a company logo.

## Targeted post-change browser/security checks

- Login in a fresh isolated Chrome profile; show only synthetic company data. Check exactly one avatar, complete permitted desktop sidebar, keyboard brand link to dashboard from another page and actual dashboard refetch when already home.
- Dropdown: click/tap, Escape with focus returned to trigger, outside click, normal navigation, Profile and authorized Settings routes, Sign Out. Test focus order and no duplicate mode controls; keep a working mode switch.
- Test all three themes, company switching and desktop/tablet/mobile layouts. Mobile brand activation must close the drawer. Verify no horizontal overflow and readable navigation, not an icon rail on tablet.
- Re-run local service-worker policy and privacy-boundary tests. Browser: inspect Cache Storage after financial pages, logout and company switch; only public assets are allowed. Attempt offline financial submission, confirm no queued or replayed write after reconnect, public offline response contains no synthetic private marker. Back/history and another tab after logout must not recover private company props.
- For a controlled logo route, test same-tenant GET, other-company denial, revoked membership denial, forbidden upload, spoofed MIME/SVG denial and no-store headers. Ensure logo images bypass Cache Storage, including across company switch and logout; a missing/invalid image uses the fallback without broken-image text or local paths.
- Demo access: local preview command must fail closed outside the explicit local candidate schema/port. Use interactive hidden password entry or an ignored access-controlled local credential file. No fixed default password, original-user password reset, secret logging, ZIP inclusion or credential screenshot.

## Compact final upload target

The active `HANDOFF_TO_CHATGPT_INDEX.md` should name exactly the new preview review ZIP and its matching `.zip.sha256` as owner-upload files. Other current Markdown reports and screenshots remain locally clickable and should already be inside that ZIP. The owner should not have to upload old ZIPs, source manifests, databases or private runtime files separately. Historical artifacts remain available locally through the cleanup recovery map.
