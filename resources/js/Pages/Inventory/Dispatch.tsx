import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, StatusBadge, Title } from '@/Components/UI';
import { Movement, SerialEntry, quantity, stockStatus } from './Shared';

type Detail = {
  destination: string; reference: string; reason: string; status: string; movement_date: string;
  item_snapshot: Movement['item_snapshot'];
  preparer: { name: string } | null; reviewer: { name: string } | null; review_note: string | null;
};

export default function Dispatch({ dispatch, details, items, canReview, canApprove }: {
  dispatch: { id: number; number: string }; details: Detail;
  items: Array<Pick<Movement, 'id' | 'number' | 'item_snapshot' | 'quantity_units'> & { serial_entries: SerialEntry[] }>;
  canReview: boolean; canApprove: boolean;
}) {
  const form = useForm({ decision: canApprove ? 'approve' : 'decline', note: '', confirmed: false });
  const path = '/inventory/dispatches/' + dispatch.id;

  return <AppLayout>
    <Head title={dispatch.number} />
    <Title title={dispatch.number} sub={'Delivery dispatch · ' + details.movement_date}
      actions={<div className="workflow-actions">
        <Link className="btn btn-secondary" href="/inventory/dispatches">Delivery dispatches</Link>
        {details.status === 'posted' &&
          <a className="btn btn-primary" href={path + '/waybill'} target="_blank" rel="noopener noreferrer">Open delivery waybill</a>}
      </div>} />
    <Card title="Delivery details">
      <dl className="workflow-facts">
        <dt>Status</dt><dd><StatusBadge value={stockStatus(details.status)} /></dd>
        <dt>Warehouse</dt><dd>{details.item_snapshot.warehouse}</dd>
        <dt>Recipient and delivery address</dt><dd>{details.destination}</dd>
        <dt>Delivery reference</dt><dd>{details.reference}</dd>
        {details.item_snapshot.invoice_number && <><dt>Sales invoice</dt><dd>{details.item_snapshot.invoice_number}</dd></>}
        <dt>Reason or evidence</dt><dd>{details.reason}</dd>
        <dt>Prepared by</dt><dd>{details.preparer?.name || 'Unavailable'}</dd>
        {details.reviewer && <><dt>Reviewed by</dt><dd>{details.reviewer.name}</dd></>}
        {details.review_note && <><dt>Review note</dt><dd>{details.review_note}</dd></>}
      </dl>
    </Card>
    <Card title="Dispatched items">
      <div className="table-wrapper inventory-table"><table>
        <thead><tr><th>Item</th><th>Quantity</th><th>Serial numbers</th><th>Stock movement</th></tr></thead>
        <tbody>{items.map(item => <tr key={item.id}>
          <td data-label="Item">{item.item_snapshot.sku} · {item.item_snapshot.name}</td>
          <td data-label="Quantity">{quantity(item.quantity_units)}</td>
          <td data-label="Serial numbers">{item.serial_entries.length
            ? item.serial_entries.map(serial => serial.serial_number).join(', ') : '—'}</td>
          <td data-label="Stock movement"><Link href={'/inventory/movements/' + item.id}>{item.number}</Link></td>
        </tr>)}</tbody>
      </table></div>
    </Card>
    {canReview && <Card title="Independent dispatch review">
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        form.post(path + '/review', { onSuccess: () => form.reset() });
      }}>
        <ErrorSummary errors={form.errors} />
        {!canApprove && <p>A stock reviewer with Journal Posting permission must confirm a valued dispatch.</p>}
        <label>Decision<select value={form.data.decision}
          onChange={event => form.setData(data => ({ ...data, decision: event.target.value, confirmed: false }))}>
          {canApprove && <option value="approve">Confirm every item</option>}
          <option value="decline">Decline dispatch</option>
        </select></label>
        <label>Review note<textarea maxLength={500} required={form.data.decision === 'decline'} value={form.data.note}
          onChange={event => form.setData(data => ({ ...data, note: event.target.value, confirmed: false }))} /></label>
        <label><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
          {' '}I reviewed every item and the delivery evidence.</label>
        <button type="submit" className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Record dispatch decision</button>
      </form>
    </Card>}
  </AppLayout>;
}
