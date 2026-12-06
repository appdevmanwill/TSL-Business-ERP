import { Money } from '@/Components/UI';

export type Statement = { id: number; bank_account_id: number; transaction_date: string; reference: string | null; amount_minor: number };
export type BankEvidence = { settled_on: string; bank_reference: string; evidence_reference: string; statement_id: string };

export default function PayrollBankEvidence({ value, today, statements, onChange }: {
  value: BankEvidence; today: string; statements: Statement[]; onChange: (changes: Partial<BankEvidence>) => void;
}) {
  return <div className="workflow-grid">
    {statements.length > 0 && <label>Imported statement movement (optional)<select value={value.statement_id} onChange={event => {
      const selected = statements.find(row => String(row.id) === event.target.value);
      onChange(selected ? { statement_id: String(selected.id), settled_on: selected.transaction_date,
        bank_reference: selected.reference || value.bank_reference } : { statement_id: '' });
    }}><option value="">Enter bank proof manually</option>{statements.map(row => <option key={row.id} value={row.id}>{row.transaction_date} · {row.reference || `Statement #${row.id}`}
      {' · '}{(Math.abs(Number(row.amount_minor)) / 100).toLocaleString('en-NG', { style: 'currency', currency: 'NGN' })}</option>)}</select></label>}
    <label>Bank movement date<input type="date" required max={today} value={value.settled_on} onChange={event => onChange({ settled_on: event.target.value })} /></label>
    <label>Bank transfer reference<input required minLength={3} maxLength={160} value={value.bank_reference}
      onChange={event => onChange({ bank_reference: event.target.value })} /></label>
    <label>Receipt or payment evidence reference<input required minLength={6} maxLength={200} value={value.evidence_reference}
      onChange={event => onChange({ evidence_reference: event.target.value })} /></label>
    {value.statement_id && <p>The approved journal will match the selected movement for <Money
      amount={Math.abs(Number(statements.find(row => String(row.id) === value.statement_id)?.amount_minor ?? 0))} currency="NGN" />.</p>}
  </div>;
}
