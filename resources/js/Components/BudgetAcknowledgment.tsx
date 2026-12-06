export const initialBudgetAcknowledgment = { budget_acknowledged: false, budget_reason: '' };

type Acknowledgment = typeof initialBudgetAcknowledgment;

export default function BudgetAcknowledgment({ value, update, action = 'purchase' }: {
  value: Acknowledgment;
  update: (patch: Partial<Acknowledgment>) => void;
  action?: string;
}) {
  return <fieldset className="workflow-section">
    <legend>Budget overrun</legend>
    <label>Reason for proceeding<textarea minLength={8} maxLength={500} value={value.budget_reason}
      onChange={event => update({ budget_reason: event.target.value, budget_acknowledged: false })} /></label>
    <label><input type="checkbox" checked={value.budget_acknowledged} onChange={event => update({ budget_acknowledged: event.target.checked })} />
      I reviewed the projected budget overrun and authorize this {action}.</label>
  </fieldset>;
}
