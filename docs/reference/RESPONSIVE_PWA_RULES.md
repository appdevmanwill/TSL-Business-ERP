# TSL Business - Responsive and PWA UX Rules

## Breakpoints
- Mobile: < 640px
- Tablet: 640-1023px
- Desktop: 1024-1599px
- Wide: 1600px+

## Mobile Priorities
1. Capture: invoice, expense, receipt, payment.
2. Review: alerts, approvals, balances, overdue items.
3. Find: global search and recent activity.
4. Communicate: send invoice/report, AI support.
5. Deep accounting remains available but may use horizontal drill-down patterns.

## Tables
- Desktop: full columns with column chooser.
- Tablet: priority columns + expandable row.
- Mobile: card/list transform with essential fields and "View details".
- Do not create unreadable horizontally squeezed tables.

## Offline
- clear offline indicator;
- local drafts may be queued;
- posted accounting changes require safe sync validation;
- conflict UI must show both local and server versions;
- no silent overwrites.

## PWA
- install prompt should be contextual, not intrusive;
- update banner when a new version is ready;
- camera capture optimized for receipts/documents;
- touch targets minimum 44x44px.
