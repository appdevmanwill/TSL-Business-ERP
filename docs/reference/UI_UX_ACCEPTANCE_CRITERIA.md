# TSL Business - UI/UX Implementation Acceptance Criteria

## Global
- Approved visual language is used consistently.
- No module invents its own spacing, color or button system.
- Light and dark themes are complete.
- Keyboard and screen-size testing passes.
- All money fields are currency-aware and use tabular numerals.
- Loading, empty, error, denied and offline states exist.

## Accounting Safety
- Draft / Review / Approve / Post states are visually distinct.
- Posted records cannot present ordinary destructive Edit/Delete controls.
- Reversal/correction UX explains accounting effect before confirmation.
- Debit/credit imbalance cannot reach Post state.
- Locked periods visibly prevent posting.
- Source/provenance is accessible for migrated data.

## AI Safety
- AI mode/status is always discoverable.
- Suggestions are visually distinct from deterministic accounting results.
- Agent actions preview intended changes before execution where configured.
- Approval-required actions cannot be hidden or silently bypassed.
- All AI actions expose audit/activity history.

## Responsive
- Core operations work on mobile PWA.
- No critical desktop-only path for invoice, expense, payment, scan, approval or reports.
- Tables transform appropriately rather than becoming unreadable.

## Performance UX
- Skeleton/loading state appears for operations over ~250ms.
- Large exports/imports are background jobs with progress.
- AI calls do not block ordinary accounting navigation.
