# Security and financial integrity review

Scope: the canonical local backend batch. Independent Codex workers audited accounting and security on separate branches; the lead reviewed/integrated the changes and ran the combined checks. This is not cross-model certification or a penetration test of a hosted deployment.

## Verified controls

- Every application financial route requires authentication, active company membership and its explicit permission. Membership suspension is tenant scoped and blocks existing sessions; platform registration changes require separately provisioned platform administration.
- Role assignment cannot reference a foreign/global role or grant permissions the actor lacks. The last active owner and self-status controls are protected.
- Settings use typed allowlists. Generic writes cannot bypass AI/platform policy. Password changes/reset rotate persistent login state and revoke other stored sessions; profile responses omit session IDs/payloads. Secrets are excluded from Inertia props.
- Posted ledger models reject update/delete/appending. The journal service validates tenant-owned active accounts, exact single-sided integer lines, exact balance, source uniqueness and explicit period/fiscal status. Direct reversal cannot detach source documents/payments from their balances.
- Source-credit account/VAT buckets and FX carrying values are deterministic. Document/payment/migration operations are atomic. Import source bytes are rehashed, mappings require human review, and duplicate imported checksums are company scoped.
- Private attachments require parent/tenant/permission checks and allowed content formats. Downloads use attachment disposition, no-store/nosniff/sandbox headers; local generic disk serving is disabled. User export labels are safe strings/CSV values.
- AI is globally hard-off by default, agent mode is unavailable, provider secrets stay server side, context is minimized, responses are untrusted/whitelisted and timeout failures cannot post financial state. Provider tests are mocks; real envelope compatibility is unverified.
- Request-key receipts scope tenant, actor, operation and UUID. Rendered error responses roll back the receipt; correction can reuse the key. The actual MySQL lock-upgrade deadlock was reproduced and corrected through exclusive duplicate-key upserts. Final independent-process probes verify replay, unique request numbers, one document posting and one imported source.
- Destructive test setup fails closed outside the two explicitly isolated database configurations. Local helper scripts have environment guards and nonzero failure exits.

## Remaining limits

The legacy UI does not yet send UUIDs on all financial creation forms or present every validation/approval flow. The committed Antigravity UI must satisfy these contracts before full acceptance. No HTTP load/DoS test, exhaustive accessibility review, real provider/SMTP acceptance, MariaDB/Hostinger audit or production verification is claimed. A generated-secret/control-token scan checks the outgoing review files; it is not a universal secret-detection guarantee.

Local dumps, credentials and generated logins remain ignored and outside the ZIP. Production is untouched. See `BLOCKERS.md` and the exact test/restore/concurrency logs for practical boundaries.
