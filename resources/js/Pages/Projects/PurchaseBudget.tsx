import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Card, ErrorSummary, Modal, Money } from '@/Components/UI';

export type BudgetPosition = {
  mode: string; ceiling_minor: number | null; posted_spend_minor: number;
  reserved_minor: number; open_order_minor: number; used_minor: number; available_minor: number | null;
};

export default function PurchaseBudget({ projectId, position, currency, modes, reference, canConfigure }: {
  projectId: number; position: BudgetPosition; currency: string; modes: Record<string, string>; reference?: string | null; canConfigure: boolean;
}) {
  const [configure, setConfigure] = useState(false);
  const form = useForm({ mode: position.mode, reference: reference || '', confirmed: false });
  return <Card title="Project purchasing budget">
    <p>Net supplier bills and posted expenses count as spending. Approved requisitions and unbilled orders reserve budget at their approved rates.</p>
    <dl className="workflow-facts">
      <dt>Control mode</dt><dd>{modes[position.mode]}</dd>
      <dt>Posted purchasing spend</dt><dd><Money amount={position.posted_spend_minor} currency={currency} /></dd>
      <dt>Approved requisitions awaiting an order</dt><dd><Money amount={position.reserved_minor} currency={currency} /></dd>
      <dt>Unbilled purchase orders</dt><dd><Money amount={position.open_order_minor} currency={currency} /></dd>
      <dt>Total budget use</dt><dd><Money amount={position.used_minor} currency={currency} /></dd>
      <dt>{(position.available_minor ?? 0) < 0 ? 'Over budget' : 'Available after commitments'}</dt>
      <dd>{position.available_minor === null ? 'Planning rate required' : <Money amount={Math.abs(position.available_minor)} currency={currency} />}</dd>
    </dl>
    {reference && <p>Finance decision reference {reference}</p>}
    {canConfigure && <button type="button" className="btn btn-secondary" onClick={() => {
      form.setData({ mode: position.mode, reference: reference || '', confirmed: false });
      setConfigure(true);
    }}>Configure purchase budget</button>}
    <Modal isOpen={configure} title="Project purchase budget control" onClose={() => !form.processing && setConfigure(false)}>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        form.put('/projects/' + projectId + '/purchase-budget', { onSuccess: () => setConfigure(false) });
      }}>
        <ErrorSummary errors={form.errors} />
        <label>Budget control mode<select value={form.data.mode} onChange={e => form.setData(data => ({ ...data, mode: e.target.value, confirmed: false }))}>
          {Object.entries(modes).map(([value, title]) => <option key={value} value={value}>{title}</option>)}
        </select></label>
        <label>Finance decision reference<input required minLength={8} maxLength={240} value={form.data.reference}
          onChange={e => form.setData(data => ({ ...data, reference: e.target.value, confirmed: false }))} /></label>
        <label><input type="checkbox" checked={form.data.confirmed} onChange={e => form.setData('confirmed', e.target.checked)} />
          Apply this rule to project requisition approvals and purchase orders.</label>
        <button type="submit" className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Save purchase budget control</button>
      </form>
    </Modal>
  </Card>;
}
