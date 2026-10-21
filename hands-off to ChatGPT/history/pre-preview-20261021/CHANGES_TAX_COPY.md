# Narrow prelaunch correction — 21 October 2026

Source commit: `3799fc4847a26f4173c98856434c6a4a13dab151`, parent `582419f17277ed47d4bada34d42ac6f8de2715a9`. Recovery reference `codex/pre-tax-copy-20261021` preserves the prior checkpoint. Original UI merge/history were retained; no branch reset, merge, push or tag occurred.

- `resources/js/Pages/Tax/Index.tsx`: replace statutory-compliance claims with explicit implemented/configurable/unavailable scope; remove invented default/seeded regime and automatic return compilation; label country/date/rules as saved informational metadata; label return amounts/statuses as saved records without authority acceptance/refund claims; retain qualified review and AI/non-authority boundary. Use informational alert icon; remove unused imports.
- `resources/js/Layouts/AppLayout.tsx`: change only the `/tax` navigation label to “Tax overview”.

Financial services/calculations, tax rates, rules, controllers, route permissions, props, record conditions, money formatting, stored data semantics, dependencies and runtime configuration are unchanged. No jurisdiction rules or new product scope were introduced. Independent review corrected an initial wording assumption about VAT accounts: quick entries use configured account IDs while documents use server account rules; the final copy accurately says server posting rules determine VAT accounts.

Added bounded real-browser/metadata fixture helpers and immutable check logs/screenshots under `evidence/tax-copy-2026-10-21/`. They are review tools, not application workflows. Full SQLite/MySQL suites and affected build/browser checks pass. First browser wait failure is retained as harness history. Disposable metadata was removed with no journal writes.

`OWNER_INPUTS_REQUIRED.md` consolidates all remaining external owner inputs. TAX-SCOPE-01 is resolved; qualified tax signoff and unavailable tax workflows are not silently marked complete. `TAX_COPY_HANDOFF.md` and current STATUS identify the corrected candidate. Older top-level status/source manifests are preserved in `history/pre-tax-copy-20261021/`; all prior release evidence and original ZIP remain intact.

Replacement archive has a distinct `RELEASE_CANDIDATE_TAX_COPY` name and matching checksum. Packaging verifies accepted source/build/evidence bytes before publishing the local artifact. No deployment, paid service, live AI/SMTP request, production data mutation, infrastructure or durable-memory change occurred. Production remains NO-GO pending external acceptance and explicit owner authorization.
