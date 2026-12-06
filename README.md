> **24 October 2026 — current document-system correction candidate:** [Current review](HANDOFF_TO_CHATGPT/CURRENT/DEPLOYMENT_READINESS.md) and [deployment manifest](DEPLOY_MANUAL/DEPLOYMENT_MANIFEST.md). Candidate 2026.10.24-documents.2 corrects mandatory signature-section visibility. See current reports for its fresh verification and package hashes. Source is an uncommitted working tree; no new hosted deployment has been performed. Earlier handoffs below are dated history.

> **22 October 2026 â€” M3 local candidate:** [M3 handoff](hands-off%20to%20ChatGPT/M3_HANDOFF.md) covers secure business portability and non-destructive inspection. E08 execution and full parity remain partial. Nothing committed or deployed. Earlier dated handoffs remain below.

> **22 October 2026 â€” M2 local candidate:** [M2 handoff](hands-off%20to%20ChatGPT/M2_HANDOFF.md) covers verified daily sales, contacts and transaction exports. Full parity remains partial; nothing deployed. Prior M1 and owner hosting documentation remain below.

# TSL Business

Latest local review: [Document Studio milestone](hands-off%20to%20ChatGPT/DOCUMENT_STUDIO_HANDOFF.md). This candidate has not been deployed; hosted notes below describe the earlier application state.

Laravel 13, React 19, TypeScript and Inertia accounting application. Financial
posting and reporting use deterministic ledger rules. Optional AI is currently off.

**Start with [START_HERE.md](START_HERE.md).** The current package and hosted status
are in [the current handoff](hands-off%20to%20ChatGPT/HOSTINGER_FINAL_HANDOFF.md).
Temporary website: https://playfutures.eu.org.

## Existing local project

PHP 8.4.1 or later is required. Installed dependencies, the local environment,
storage and database have been preserved. Do not reset or reseed existing data
just to start the application.

Start locally:

    php artisan serve --host=127.0.0.1 --port=8000

Compile browser changes and verify the application:

    npm run build
    php artisan test --compact

## Where to work

- Backend: app, routes, config, database.
- Interface: resources/js and resources/css; compiled assets: public/build.
- Architecture and rules: docs/ARCHITECTURE.md, docs/FEATURE_MATRIX.md,
  docs/AI_RULES_FIRST_CONTRACT.md and docs/FINANCIAL_RANGE_POLICY.md.
- Hosting entrypoint/routing: deployment/hostinger.
- Current package, checks and report: hands-off to ChatGPT.
- Historical packages/instructions: external archive described in START_HERE.md.

Private hosting inputs and account PDFs must stay outside Git and release archives.
The temporary site was updated under the owner's authorization. Production go-live
remains a separate authorization.
