# Independent preview shell and local access review

Scope: source inspection of `AppLayout.tsx`, appended responsive CSS, Settings logo form, `preview_access.php`, `preview.ps1`, `prepare_preview_acceptance.php` and shell browser acceptance. This is source-review evidence; consolidated browser/framework results belong to the lead batch. No browser, build or test was run during this review.

## Concrete findings reported to the lead

1. **Logo replacement could keep the old decoded image.** The controlled URL was identical after replacing an existing logo, and a previous `failedLogo` value could suppress a corrected upload indefinitely on the preserved Settings component. With the lead's explicit approval, `Company::logoUrl()` now includes an opaque SHA-256-derived `v` query revision. The revision changes on replacement without exposing the private filename/path. The targeted feature test now verifies versioned image retrieval, differing replacement URLs and absent raw storage paths. This follow-up requires the lead's final framework/browser run; the earlier 7-test /129-assertion log predates it.

2. **Settings could not reselect an edited file with the same local filename.** `logoForm.reset()` clears React form data while the uncontrolled file input retains its selection. Selecting that same filename again may not fire `change`, leaving Save disabled. Reported to the lead for a native file-input reset after successful upload.

3. **Acceptance fixture preparation omitted the default database driver guard.** `prepare_preview_acceptance.php` checks MySQL host/port/schema configuration, but originally did not require `database.default === mysql`. Eloquent writes could otherwise use another default connection even when those unused MySQL configuration values match. Reported to the lead to mirror `preview_access.php`'s explicit driver guard and AI-off/paid-fallback policy.

The lead's already identified drawer close focus issue was confirmed: focus must be restored after the inert main content is released. The reviewed source now schedules restoration with `requestAnimationFrame` for explicit close and Escape.

## Reviewed boundaries

- One header account control; real Profile and permission-gated Settings links; server routes still authoritative. Escape restores account-button focus; pointer-outside and navigation close the dropdown; document listeners are removed on cleanup.
- Drawer makes the main content and mobile bottom navigation inert, confines Tab cycling to sidebar links/buttons, restores body overflow on cleanup, and closes when returning to desktop width. CSS retains readable navigation labels in the tablet/phone drawer.
- Brand links use actual Inertia dashboard GET navigation; same-dashboard activation requests fresh server props, and drawer navigation closes the drawer.
- Logo rendering accepts only the selected-company controlled relative URL and falls back to company text/initial on absence or image failure. No arbitrary remote logo URL or filesystem path is rendered.
- Preview access is limited to local candidate MySQL configuration and AI off; synthetic reserved identities are checked before reuse. Secrets travel through stdin/private ACL-protected files and are omitted from status output. The launcher verifies loopback listeners, executable paths and expected runtime command components before reuse/stop, and never initializes a replacement database.

No additional confirmed shell redesign issue, financial-rule issue or external-provider action was identified. These observations do not constitute hosted, production, accessibility-certification or load acceptance.
