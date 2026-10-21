# Supported monetary range

Posted amounts and financial aggregates transported as JSON integers support signed minor units with magnitude at most `9007199254740991` (`Money::MAX_MINOR`, JavaScript's maximum safe integer). Currency amounts still use integer minor units and exact decimal arithmetic. No value is clamped or rounded to fit this limit.

The limit applies separately to gross account and trial-balance debit/credit totals, signed statement rows and category totals, cash activity/opening/closing/net values, explanation totals, migration preview totals, and reconciliation balances/differences. A small net does not make an oversized numeric operand safe for JSON transport. `SupportedMinor` checks SQL aggregate strings before casting and checks additions before emitting an unsupported intermediate total.

An unavailable financial GET returns HTTP 422 with a clear error page (or a JSON message for JSON clients), private/no-store headers, and no partial figures. It does not redirect back to the unavailable report. Mutation failures retain normal accounting validation feedback and do not persist partial results. Reports and exports use the same guarded statement service.

Browser-only asset-register totals retain exact `BigInt` arithmetic and are passed to the formatter as integer strings, so totals beyond the numeric JSON limit remain exact without sending oversized JSON numbers. Each individual asset amount is checked before transport. This does not enlarge the posting limit or change the server report contract.

Income-statement rows use credit-minus-debit for income and debit-minus-credit for expenses, including contra accounts. Trial-balance rows retain the account's configured normal-balance sign.
