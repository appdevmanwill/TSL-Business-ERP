# AI external gate review — 21 October 2026

**Local safeguards: PASS. Live AI: BLOCKED OWNER INPUT / DEFERRED.** No application source or configuration was changed, no provider was contacted, and no paid request was authorized or made.

Reviewed repository HEAD: `582419f17277ed47d4bada34d42ac6f8de2715a9`. The inherited tested application revision is `a542a233d5186ffa507724044686e674cb559045`; this targeted check is additional evidence, not a replacement claim for the prior full financial/browser suites.

## Verified local configuration and boundaries

`configuration-probe.php` boots Laravel locally and emits only non-secret mode/presence booleans. It performs no outbound request. `configuration-probe.json` records effective runtime `AI_MODE=off`, paid fallback false, free-first true, endpoint absent and token absent. Requested chat, assist and agent all resolve to off under the current server ceiling. No private endpoint, token, user message, financial record or exception diagnostic was copied into this evidence.

- `config/services.php` and `.env.example` default AI to off and paid fallback false. PHPUnit independently forces both values off/false.
- `AIEngineClient::effectiveMode()` accepts only off/chat/assist within the server ceiling; agent is unavailable. The adapter does not expose tools, interpret tool calls, call journal/payment/import services, execute SQL or authorize posting. Its application callers are the advisory controller and settings controller.
- Authenticated company-scoped `ai.chat` permission is required; advisory POST is throttled to 10/minute. Company settings require `ai.manage` and cannot raise the server ceiling. Existing accounting and ledger services remain authoritative.
- Outbound context is an allowlist of the user's submitted message, current company ID and functional currency. The adapter does not automatically send ledger lines, attachments, workbook data, account numbers, usernames or credentials. User-entered free text is not a general-purpose personal-data/secret redactor: a future live launch needs an approved prompt/data policy and synthetic-only acceptance.
- The adapter validates HTTPS except explicit local/testing loopback HTTP, uses a 5-second connection timeout and bounded 1–30-second overall timeout, and performs no automatic retry. Provider failures become a generic optional-service error; activity metadata omits upstream exception text, bodies, URLs and credentials.
- Responses expose only bounded answer/model/provider strings, paid flag, `untrusted=true` and a human-verification notice. Tool calls and private metadata are discarded. React renders the answer as ordinary text, not injected HTML. Advisory activity metadata is separate from the ledger.
- `free_first` and `allow_paid_fallback=false` are provider routing instructions, not proof that an unknown provider is free and not an application-enforced monetary budget. A future live gate must establish gateway-side quota/cost controls and explicit owner permission before any dispatch. No local claim of real-provider envelope, pricing, redaction or reliability acceptance is made.

## Executed checks

Both commands exited 0; exact commands, timestamps and HEAD are in `execution.json`.

1. Read-only runtime configuration probe: PASS.
2. `php vendor/bin/phpunit --filter 'SecurityControlsTest::test_ai_' --colors=never`: **PASS — 3 tests, 13 assertions**, PHP 8.4.24 / PHPUnit 12.5.40. The framework database guard restricts this execution to SQLite `:memory:`. No real database or provider was used.

The three existing tests prove: hard-off sends no provider request and reports remain available; a simulated timeout attempts once, leaves the ledger empty and avoids private exception text in activity metadata; and a simulated response discards tool calls/private metadata while preserving untrusted output and false paid-fallback routing. These are **HTTP fakes**, not real-provider acceptance.

## Exact live gate blockers

1. No effective configured NTK AI endpoint.
2. No effective configured NTK AI credential.
3. No explicit owner authorization defining a live test target, approved data scope, maximum requests and approved monetary budget. The latest instruction expressly prohibits paid API costs without authorization.

Keep AI off. No repeated provider attempts or credential request is required in this batch. Optional AI may remain deferred at launch; this review does not grant production release permission.

## Bounded future acceptance checklist — unexecuted

- Obtain explicit owner approval for the staging gateway, synthetic-only data, request count and hard budget; confirm gateway-side no-paid-fallback/quota enforcement before sending anything. Do not infer zero cost from a routing label.
- Verify a valid synthetic advisory response and exact request-envelope allowlist. Confirm no prompt/token/body is persisted in application logs, browser props, activity records or generic handoff artifacts.
- Exercise unreachable service, connection/overall timeout, 401/403, 429, 5xx, malformed/oversized answer and denied budget/provider routing; assert one attempt, useful manual fallback and unchanged journal/payment/import state.
- Submit synthetic prompt injection and response HTML/tool-call instructions; confirm inert plain-text display, no tool execution, no policy elevation and no cross-company retrieval. Check permission denial and company switching with separate disposable identities.
- Recheck server hard-off plus company off, disabled agent requests and continued posting/reports without provider availability. Retain only redacted metadata and exact counts; never certify provider or production acceptance from fakes.
