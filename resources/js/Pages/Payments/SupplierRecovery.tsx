import { useState } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Modal, Money, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import type { Minor, PageList, SharedProps } from '@/types';
import type { Recovery } from './SupplierRecoveries';
import '../../../css/business-workflows.css';
import '../../../css/stacked-tables.css';

type Destination = { id: number; name?: string; number?: string; currency: string; balance_minor?: Minor };
type Settlement = {
  id: number; kind: 'refund' | 'offset'; status: string; reference: string; settled_on: string;
  amount_minor: Minor; target_minor: Minor; base_amount_minor: Minor; target_base_minor: Minor;
  review_note: string | null; target: Destination; canReview: boolean;
};

export default function SupplierRecovery({ recovery, settlements, canPrepare, canSeeDocuments, banks, bills, today }: {
  recovery: Recovery; settlements: PageList<Settlement>; canPrepare: boolean; canSeeDocuments: boolean;
  banks: Destination[]; bills: Destination[]; today: string;
}) {
  const base = usePage<SharedProps>().props.company?.base_currency || 'NGN';
  const [reviewing, setReviewing] = useState<Settlement | null>(null);
  const path = '/payments/supplier-recoveries/' + recovery.id;
  const initial = { kind: banks.length ? 'refund' : 'offset', settled_on: today, reference: '', amount: '', target_amount: '', bank_account_id: '',
    target_bill_id: '', exchange_rate: '1', confirmed: false, idempotency_key: generateUUID() };
  const form = useForm(initial);
  const decision = useForm({ decision: 'approve', note: '', confirmed: false });
  const refund = form.data.kind === 'refund';
  const target = (refund ? banks : bills).find(row => String(row.id) === (refund ? form.data.bank_account_id : form.data.target_bill_id));
  const converted = target && target.currency !== recovery.currency;
  const update = (patch: Partial<typeof initial>) => form.setData(data => ({ ...data, ...patch, confirmed: false }));

  return <AppLayout>
    <Head title={`Recover ${recovery.credit.number}`} />
    <Title title={`Recovery for ${recovery.credit.number}`} sub={recovery.supplier.name}
      actions={<Link className="btn btn-secondary" href="/payments/supplier-recoveries">Supplier recoveries</Link>} />
    <Card title="Current balance">
      <dl className="workflow-facts">
        <dt>Original amount</dt><dd><Money amount={recovery.amount_minor} currency={recovery.currency} /></dd>
        <dt>Outstanding</dt><dd><Money amount={recovery.remaining_minor} currency={recovery.currency} /></dd>
        <dt>Carrying value</dt><dd><Money amount={recovery.base_remaining_minor} currency={base} /></dd>
      </dl>
      {canSeeDocuments && <Link href={`/documents/view/${recovery.credit.id}`}>View source credit</Link>}
    </Card>
    {canPrepare && <Card title="Prepare settlement">
      {(banks.length > 0 || bills.length > 0) ? <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        form.transform(data => ({ ...data, target_amount: converted ? data.target_amount : data.amount }));
        form.post(path + '/settlements', { onSuccess: () => form.setData({ ...initial, idempotency_key: generateUUID() }) });
      }}>
        <ErrorSummary errors={form.errors} />
        <label>Settlement method<select value={form.data.kind} onChange={e => update({
          kind: e.target.value, bank_account_id: '', target_bill_id: '', exchange_rate: '1', target_amount: '',
        })}>
          {banks.length > 0 && <option value="refund">Bank refund received</option>}
          {bills.length > 0 && <option value="offset">Apply credit to a later bill</option>}
        </select></label>
        {refund ? <label>Receiving bank<select required value={form.data.bank_account_id} onChange={e => {
          const bank = banks.find(row => String(row.id) === e.target.value);
          update({ bank_account_id: e.target.value, exchange_rate: bank?.currency === base ? '1' : '', target_amount: '' });
        }}><option value="">Choose a dedicated bank</option>{banks.map(bank => <option key={bank.id} value={bank.id}>{bank.name} · {bank.currency}</option>)}</select></label>
          : <label>Later supplier bill<select required value={form.data.target_bill_id} onChange={e => update({ target_bill_id: e.target.value, target_amount: '' })}>
            <option value="">Choose an outstanding bill</option>{bills.map(bill => <option key={bill.id} value={bill.id}>{bill.number} · {bill.currency}</option>)}
          </select></label>}
        <label>Settlement date<input type="date" min={recovery.credit.issue_date} max={today} required value={form.data.settled_on}
          onChange={e => update({ settled_on: e.target.value })} /></label>
        <label>{refund ? 'Bank receipt reference' : 'Supplier credit application reference'}<input required maxLength={160} value={form.data.reference}
          onChange={e => update({ reference: e.target.value })} /></label>
        <label>Recovery amount in {recovery.currency}<input required inputMode="decimal" value={form.data.amount} onChange={e => update({ amount: e.target.value })} /></label>
        {converted && <label>{refund ? 'Bank received' : 'Apply to bill'} in {target.currency}<input required inputMode="decimal" value={form.data.target_amount}
          onChange={e => update({ target_amount: e.target.value })} /></label>}
        {refund && target && target.currency !== base && <label>Bank rate in {base} per {target.currency}
          <input required inputMode="decimal" value={form.data.exchange_rate} onChange={e => update({ exchange_rate: e.target.value })} />
        </label>}
        <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={e => form.setData('confirmed', e.target.checked)} />
          {refund ? 'I checked the amount already received against the bank evidence.' : 'I checked the supplier’s written application against the selected bill.'}</label>
        <button type="submit" className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Submit settlement for review</button>
      </form> : <p>Settlement requires a dedicated receiving bank or an outstanding later bill for this supplier.</p>}
    </Card>}
    <Card title="Settlement history">
      {settlements.data.length ? <>
        <div className="table-wrapper procurement-table"><table>
          <thead><tr><th>Reference</th><th>Destination</th><th>Recovery amount</th><th>Destination amount</th><th>Status</th></tr></thead>
          <tbody>{settlements.data.map(row => <tr key={row.id}>
            <td data-label="Reference">{row.reference}<br />{row.settled_on}</td>
            <td data-label="Destination">{row.target?.name || row.target?.number}</td>
            <td data-label="Recovery amount"><Money amount={row.amount_minor} currency={recovery.currency} /></td>
            <td data-label="Destination amount"><Money amount={row.target_minor} currency={row.target.currency} /></td>
            <td data-label="Status"><StatusBadge value={row.status} />
              {row.review_note && <div>{row.review_note}</div>}
              {row.canReview && <button type="button" className="btn btn-secondary" onClick={() => {
                decision.reset();
                decision.clearErrors();
                setReviewing(row);
              }}>Review settlement</button>}
            </td>
          </tr>)}</tbody>
        </table></div>
        <Pagination p={settlements} />
      </> : <p>No settlements recorded.</p>}
    </Card>
    <Modal title="Review supplier settlement" isOpen={reviewing !== null} onClose={() => !decision.processing && setReviewing(null)}>
      {reviewing && <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        decision.post(`${path}/settlements/${reviewing.id}/review`, { onSuccess: () => setReviewing(null) });
      }}>
        <ErrorSummary errors={decision.errors} />
        <p>{reviewing.reference} · {reviewing.target?.name || reviewing.target?.number}</p>
        <dl className="workflow-facts">
          <dt>Recovery carrying amount cleared</dt><dd><Money amount={reviewing.base_amount_minor} currency={base} /></dd>
          <dt>{reviewing.kind === 'refund' ? 'Bank amount booked' : 'Payable carrying amount cleared'}</dt>
          <dd><Money amount={reviewing.target_base_minor} currency={base} /></dd>
        </dl>
        <label>Decision<select value={decision.data.decision} onChange={e => decision.setData(data => ({
          ...data, decision: e.target.value, confirmed: false,
        }))}><option value="approve">Approve and post</option><option value="decline">Decline</option></select></label>
        <label>Review note<textarea maxLength={500} minLength={8} required={decision.data.decision === 'decline'}
          value={decision.data.note} onChange={e => decision.setData('note', e.target.value)} /></label>
        <label className="inline-check"><input type="checkbox" checked={decision.data.confirmed}
          onChange={e => decision.setData('confirmed', e.target.checked)} /> I reviewed the settlement evidence and amounts.</label>
        <button type="submit" className="btn btn-primary" disabled={!decision.data.confirmed || decision.processing}>Record settlement decision</button>
      </form>}
    </Modal>
  </AppLayout>;
}
