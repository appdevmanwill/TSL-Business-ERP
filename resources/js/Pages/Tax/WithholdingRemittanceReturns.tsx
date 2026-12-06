import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, generateUUID } from '@/Components/UI';
import WorkflowDecision from '@/Components/WorkflowDecision';
import type { Minor, PageList } from '@/types';

export type Remittance = {
  id: number;
  cash_account_id: number;
  evidence_reference: string;
  remittance_date: string;
  authority: string;
  currency: string;
  amount_minor: Minor;
  cash: { currency: string; minor: Minor } | null;
  min_return_date: string;
  items: Array<{ id: number; document_number: string; remaining_minor: Minor }>;
  canPrepareReturn: boolean;
  return: { id: number; status: string; cash_currency: string; cash_minor: Minor; returned_on: string; evidence_reference: string;
    reason: string; review_note: string | null; journal_number: string | null; canReview: boolean;
    items: Array<{ id: number; document_number: string; amount_minor: Minor }> } | null;
};
type CashAccount = { id: number; name: string; code: string };

function PrepareReturn({ remittance, today, banks }: { remittance: Remittance; today: string; banks: CashAccount[] }) {
  const [partial, setPartial] = useState(false);
  const form = useForm({ returned_on: today, cash_account_id: String(remittance.cash_account_id), cash_amount: '', evidence_reference: '',
    reason: '', confirmed: false, idempotency_key: generateUUID(), amounts: {} as Record<number, string> });
  const change = (patch: Partial<typeof form.data>) => form.setData(data => ({ ...data, ...patch, confirmed: false }));
  const allocations = remittance.items.filter(item => form.data.amounts[item.id]?.trim()).map(item => ({ item_id: item.id, amount: form.data.amounts[item.id] }));

  return <details className="workflow-section" open={Object.keys(form.errors).length ? true : undefined}>
    <summary>Prepare remittance return</summary>
    <form className="workflow-form workflow-section" onSubmit={event => {
      event.preventDefault();
      form.transform(({ amounts, ...data }) => partial ? { ...data, allocations } : data);
      form.post(`/tax/withholding/remittances/${remittance.id}/returns`, { preserveScroll: true, onSuccess: () => {
        form.reset();
        form.setData('idempotency_key', generateUUID());
        setPartial(false);
      } });
    }}>
      <ErrorSummary errors={form.errors} />
      {remittance.cash && <p>Original cash recorded <strong><Money amount={remittance.cash.minor} currency={remittance.cash.currency} /></strong></p>}
      <label>Return allocation<select value={partial ? 'partial' : 'full'} onChange={event => {
        setPartial(event.target.value === 'partial');
        change({ amounts: {}, cash_amount: '' });
      }}><option value="full">Return the remaining balance of this receipt</option><option value="partial">Allocate specific returned amounts</option></select></label>
      {partial && <fieldset>
        <legend>Returned deductions ({remittance.currency})</legend>
        <div className="workflow-grid">
          {remittance.items.map(item => <label key={item.id}>
            <span>{item.document_number} · <Money amount={item.remaining_minor} currency={remittance.currency} /> available</span>
            <input aria-label={`Returned amount for ${item.document_number}`} inputMode="decimal" pattern="[0-9]{1,14}([.][0-9]{1,2})?" placeholder="Leave blank to skip"
              value={form.data.amounts[item.id] || ''} onChange={event => change({ amounts: { ...form.data.amounts, [item.id]: event.target.value } })} />
          </label>)}
        </div>
      </fieldset>}
      <div className="workflow-grid">
        <label>Cash received back on<input type="date" required min={remittance.min_return_date} max={today} value={form.data.returned_on}
          onChange={event => change({ returned_on: event.target.value })} /></label>
        <label>Receiving cash or bank account<select required value={form.data.cash_account_id}
          onChange={event => change({ cash_account_id: event.target.value })}>
          <option value="">Choose receiving account</option>
          {banks.map(bank => <option key={bank.id} value={bank.id}>{bank.code} · {bank.name}</option>)}
        </select></label>
        <label>Confirmed cash returned ({remittance.cash?.currency})<input required inputMode="decimal" pattern="[0-9]{1,14}([.][0-9]{1,2})?"
          value={form.data.cash_amount} onChange={event => change({ cash_amount: event.target.value })} /></label>
        <label>Bank or authority return reference<input required minLength={3} maxLength={160} value={form.data.evidence_reference}
          onChange={event => change({ evidence_reference: event.target.value })} /></label>
      </div>
      <label>Reason and evidence<textarea required minLength={8} maxLength={500} value={form.data.reason}
        onChange={event => change({ reason: event.target.value })} /></label>
      <label className="inline-check"><input type="checkbox" checked={form.data.confirmed}
        onChange={event => form.setData('confirmed', event.target.checked)} /> I checked the cash received and the deductions covered by the return.</label>
      <button type="submit" className="btn btn-primary" disabled={!form.data.confirmed || form.processing || (partial && allocations.length === 0)}>Submit return for review</button>
    </form>
  </details>;
}

export default function WithholdingRemittanceReturns({ remittances, today, banks }: {
  remittances: PageList<Remittance>; today: string; banks: CashAccount[];
}) {
  if (!remittances.data.length) return null;

  return <Card title="Authority remittance receipts">
    {remittances.data.map(row => <section className="workflow-row" key={row.id}>
      <h3>{row.evidence_reference}</h3>
      <p>{row.remittance_date} · {row.authority} · <Money amount={row.amount_minor} currency={row.currency} /></p>
      {row.return && <div className="workflow-section">
        <div className="workflow-actions"><strong>Remittance return</strong> <StatusBadge value={row.return.status} /></div>
        <p>{row.return.returned_on} · <Money amount={row.return.cash_minor} currency={row.return.cash_currency} /> · {row.return.evidence_reference}</p>
        {row.return.items.length > 0 && <ul>{row.return.items.map(item => <li key={item.id}>
          {item.document_number} · <Money amount={item.amount_minor} currency={row.currency} />
        </li>)}</ul>}
        <p>{row.return.reason}</p>
        {row.return.journal_number && <p>Correction journal {row.return.journal_number}</p>}
        {row.return.review_note && <p>{row.return.review_note}</p>}
        {row.return.canReview && <WorkflowDecision url={`/tax/withholding/remittance-returns/${row.return.id}/review`}
          label="Record return decision" approveLabel="Approve return and reopen deductions" />}
      </div>}
      {row.canPrepareReturn && <PrepareReturn remittance={row} today={today} banks={banks} />}
    </section>)}
    <Pagination p={remittances} />
  </Card>;
}
