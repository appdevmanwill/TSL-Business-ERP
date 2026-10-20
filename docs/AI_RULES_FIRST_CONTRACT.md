# TSL Business — Rules-First AI Contract

**Authoritative boundary:** PostgreSQL is not used here: **MySQL/MariaDB** holds authoritative company data and posted journal lines. Laravel domain services enforce business rules. React/Inertia displays and submits requests. The external NTK AI Engine is **not** a second ledger or a posting authority.

## Required AI-off guarantees

1. Company onboarding, ledger posting, reversals, period close, payments, report generation, migration review and tax calculations remain available with AI configured `off` or unreachable.
2. Money is integer minor units. Ledger lines must individually be single-sided and balance exactly by functional currency. Never accept an AI-supplied ledger journal that bypasses the rule engine.
3. Company isolation, explicit permissions and period locks are server-enforced. AI never grants access or changes accounting policies, tax rates, approval thresholds, company membership or ledger history.
4. AI Chat can retrieve only authorized, scoped, minimized context and return **untrusted explanations**. Show sources/provenance and distinguish computations from interpretations. Redact secret fields, national IDs, credentials and personal data.
5. AI Assist may return candidate mapping, anomaly, narrative, or recommendation proposals. They stay unposted until deterministic validation and required human review.
6. AI Agent mode is **disabled by default** and may only call a server-side allowlisted tool registry. Every state-changing tool checks tenant, role, action scope, approval, idempotency, amount thresholds and the active accounting period. Require explicit approval for financial posting, imports and payment execution. Keep immutable audit metadata.
7. Paid provider routing is opt-in. When providers time out, return a useful non-AI fallback/error without partially committing financial transactions or triggering surprise paid requests.
8. Guard prompt-injection in uploaded documents, imported comments and external AI responses. Treat them as untrusted inputs; no self-modifying rules, direct SQL, secret disclosure or executable tool-call interpretation.

## Explainable financial intelligence — planned competitive edge

- Every KPI resolves to filters and journal line provenance; drill-down is deterministic and can run AI-off.
- Produce a signed/reproducible close report: selected company, reporting period, open/locked status, journal counts, trial-balance checksum, source document references and verification timestamp.
- Migration Studio is evidence-first: source checksum, sheet/location, detected ambiguity, confidence, explicit mapping, balance validation, reviewer identity, anti-duplicate import, optional PDF/XLSX acceptance bundle.
- AI enhances plain-language descriptions, anomaly candidates and next steps, never the underlying accounting computation.

**Implementation status:** This is a binding design/acceptance contract. The current source has the foundational adapter and modes, **not** a completed tool registry, mature approval gates, signed-close certification or comprehensive real-provider testing. Codex must implement and test approved P0 portions before calling them complete.
