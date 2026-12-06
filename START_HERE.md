> **24 October 2026 — current document-system correction candidate:** [Current review](HANDOFF_TO_CHATGPT/CURRENT/DEPLOYMENT_READINESS.md) and [deployment manifest](DEPLOY_MANUAL/DEPLOYMENT_MANIFEST.md). Candidate 2026.10.24-documents.2 corrects mandatory signature-section visibility. See current reports for its fresh verification and package hashes. Source is an uncommitted working tree; no new hosted deployment has been performed. Earlier handoffs below are dated history.

> **22 October 2026 â€” M3 local candidate:** [M3 handoff](hands-off%20to%20ChatGPT/M3_HANDOFF.md) covers secure business portability and non-destructive inspection. E08 execution and full parity remain partial. Nothing committed or deployed. Earlier dated handoffs remain below.

> **22 October 2026 â€” M2 local candidate:** [M2 handoff](hands-off%20to%20ChatGPT/M2_HANDOFF.md) covers verified daily sales, contacts and transaction exports. Full parity remains partial; nothing deployed. Prior M1 and owner hosting documentation remain below.

# TSL Business â€” start here

For the current local Document Studio review candidate, start with `hands-off to ChatGPT/DOCUMENT_STUDIO_HANDOFF.md`. This milestone has not been deployed. Earlier hosting information below is historical context.

This folder is the current Laravel application. The temporary HTTPS website is
https://playfutures.eu.org. Begin with `hands-off to ChatGPT/HOSTINGER_FINAL_HANDOFF.md`
for the current package, checks, account-document paths and hosting state.

## Where to work

| Location | Purpose |
| --- | --- |
| `app`, `routes`, `config`, `database` | Laravel backend, business rules and schema |
| `resources/js`, `resources/css` | React screens and styling |
| `public/build` | Current compiled browser assets |
| `tests`, `scripts` | Verification and maintenance tools |
| `deployment/hostinger` | Protected Hostinger entrypoint and routing |
| `docs` | Architecture, financial rules and design references |
| `files` | Private Hostinger input; do not publish or commit |
| `hands-off to ChatGPT` | Current handoff and the single current deployment ZIP |
| `vendor`, `node_modules` | Installed dependencies; keep these for local work |
| `storage`, local `.env`, `database` | Existing local runtime/data; preserve these |

Older packages, dated instructions and historical QA material are preserved outside
this project at `C:\Users\NTK\Projects\TSL-Nsikan\TSL_Business_Archive\2026-10-22`.
`FILE_MANIFEST.json` there records original paths and SHA-256 hashes for recovery.
The cleanup receipt is `hands-off to ChatGPT/WORKSPACE_CLEANUP.json`.

Private, unencrypted account PDFs remain outside this repository in
`C:\Users\NTK\Documents\TSL Business Private Demo\2026-10-22`.
Open `TSL_Business_OWNER_CREDENTIALS.pdf` privately. Share only
`TSL_Business_CLIENT_LOGIN_GUIDE.pdf` through a trusted private recipient-specific channel.

Do not restore an old ZIP over this source tree or run database reset/seed commands
to start the existing application. Git history and all external Git worktrees are
preserved. The redundant `ui_worktree` shortcut was removed; its actual checkout remains.
