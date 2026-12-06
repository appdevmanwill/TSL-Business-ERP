import { Head, Link, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import { Minor, PageList, SharedProps } from '@/types';
import { OrderRef, Requisition, Terms, quantityLabel } from './Terms';
import ReceiptCorrections, { type ReceiptCorrection } from './ReceiptCorrections';
import '../../../css/business-workflows.css';

type ReceiptLine = {
  id: number;
  number: string;
  received_on: string;
  received_by: number | null;
  purchase_request_line_id: number;
  quantity_units: number;
  confirmed_units: number;
  available_units: number;
  correctable_units: number;
};

export default function PurchaseOrder({ order, receiptLines, receivedQuantities, receiptCorrections, supplierReturns, bills, today, actorId, canReceive, canMatch, canClose, canPrepareCorrection, canAmend, replacedOrder, amendments }: {
  order: { id: number; number: string; issued_on: string; closed_at: string | null; close_reason: string | null; requisition: Requisition };
  receiptLines: ReceiptLine[];
  receivedQuantities: Record<string, number | string>;
  receiptCorrections: ReceiptCorrection[];
  supplierReturns: Array<{ id: number; number: string; movement_date: string; completed_on: string | null; quantity_units: number }>;
  bills: Array<{ id: number; invoice_reference: string; supplier_invoice_date: string; bill: { id: number; number: string; status: string; total_minor: Minor } }>;
  today: string;
  actorId: number;
  canReceive: boolean;
  canMatch: boolean;
  canClose: boolean;
  canPrepareCorrection: boolean;
  canAmend: boolean;
  replacedOrder: OrderRef | null;
  amendments: PageList<{ id: number; number: string; requested_on: string; status: string; amendment_reference: string; order: OrderRef | null }>;
}) {
  const { company } = usePage<SharedProps>().props;
  const base = company?.base_currency || 'NGN';
  const terms = order.requisition;
  const path = `/procurement/orders/${order.id}`;
  const received = useForm({ received_on: today, reference: '', quantities: {} as Record<number, string>, confirmed: false, idempotency_key: generateUUID() });
  const matched = useForm({ supplier_invoice_date: today, posting_date: today, invoice_reference: '',
    exchange_rate: terms.currency === base ? '1' : '', invoice_total: '', invoice_tax: '',
    quantities: {} as Record<number, string>, prices: {} as Record<number, string>, confirmed: false, idempotency_key: generateUUID() });
  const closed = useForm({ reason: '', confirmed: false });
  const outstanding = terms.lines.filter(line => line.quantity_units > Number(receivedQuantities[line.id] || 0));
  const available = receiptLines.filter(line => line.available_units > 0 && line.received_by !== actorId);
  const selected = (quantities: Record<number, string>) => Object.entries(quantities).filter(([, quantity]) => quantity.trim() !== '');
  const names = Object.fromEntries(terms.lines.map(line => [line.id, line.description]));

  return <AppLayout>
    <Head title={order.number} />
    <Title title={order.number} sub={`Purchase order issued ${order.issued_on}`}
      actions={<div className="workflow-actions"><Link href={`/procurement/requests/${terms.id}`} className="btn btn-secondary">Open requisition {terms.number}</Link>
        {canAmend && <Link href={`/procurement?amend_order=${order.id}`} className="btn btn-secondary">Amend purchase order</Link>}</div>} />
    <Card title="Approved order terms">
      {replacedOrder && <p>Replacement for undelivered scope on <Link href={`/procurement/orders/${replacedOrder.id}`}>{replacedOrder.number}</Link></p>}
      <Terms requisition={terms} baseCurrency={base} received={receivedQuantities} />
      {order.closed_at && <p>Closed for further receipts. {order.close_reason}</p>}
    </Card>
    {amendments.data.length > 0 && <Card title="Order amendment history">
      {amendments.data.map(item => <div className="workflow-row" key={item.id}>
        <Link href={`/procurement/requests/${item.id}`}>{item.number}</Link> · {item.requested_on} · {item.amendment_reference}
        {item.order ? <p>Replacement order <Link href={`/procurement/orders/${item.order.id}`}>{item.order.number}</Link></p> : <StatusBadge value={item.status} />}
      </div>)}
      <Pagination p={amendments} />
    </Card>}
    <Card title="Delivery receipts">
      {receiptLines.length ? <div className="table-wrapper procurement-table"><table>
        <thead><tr><th>Receipt</th><th>Date</th><th>Item</th><th>Confirmed</th><th>Available to match</th></tr></thead>
        <tbody>{receiptLines.map(line => <tr key={line.id}>
          <td data-label="Receipt">{line.number}</td><td data-label="Date">{line.received_on}</td><td data-label="Item">{names[line.purchase_request_line_id]}</td>
          <td data-label="Confirmed">{quantityLabel(line.confirmed_units)}
            {line.confirmed_units !== line.quantity_units && <small> ({quantityLabel(line.quantity_units)} originally)</small>}
          </td><td data-label="Available to match">{quantityLabel(line.available_units)}</td>
        </tr>)}</tbody>
      </table></div> : <p>No deliveries have been recorded.</p>}
      {supplierReturns.length > 0 && <>
        <h3>Returns to supplier</h3>
        <ul>{supplierReturns.map(row => <li key={row.id}><Link href={`/inventory/movements/${row.id}`}>{row.number}</Link>
          {' · '}{row.completed_on ?? row.movement_date}{' · Returned '}{quantityLabel(row.quantity_units)}</li>)}</ul>
      </>}
      {canReceive && outstanding.length > 0 && <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        received.transform(({ quantities, ...data }) => ({ ...data, lines: selected(quantities).map(([line_id, quantity]) => ({ line_id, quantity })) }));
        received.post(path + '/receive', { preserveScroll: true, onSuccess: () => {
          received.reset();
          received.setData('idempotency_key', generateUUID());
        } });
      }}>
        <h3>Record delivery</h3>
        <ErrorSummary errors={received.errors} />
        <div className="grid grid-cols-2">
          <label>Delivery date<input type="date" min={order.issued_on} max={today} required value={received.data.received_on} onChange={e => received.setData('received_on', e.target.value)} /></label>
          <label>Delivery evidence reference<input required maxLength={160} value={received.data.reference} onChange={e => received.setData('reference', e.target.value)} /></label>
          {outstanding.map(line => <label key={line.id}>Received quantity for {line.description}
            <input inputMode="decimal" value={received.data.quantities[line.id] || ''} onChange={e => received.setData(data => ({
              ...data, quantities: { ...data.quantities, [line.id]: e.target.value }, confirmed: false,
            }))} />
            <small>{quantityLabel(line.quantity_units - Number(receivedQuantities[line.id] || 0))} remaining on order</small>
          </label>)}
        </div>
        <label className="inline-check"><input type="checkbox" checked={received.data.confirmed} onChange={e => received.setData('confirmed', e.target.checked)} /> I verified the delivered items or services.</label>
        <button type="submit" className="btn btn-primary" disabled={received.processing || !received.data.confirmed || !selected(received.data.quantities).length}>Record delivery receipt</button>
      </form>}
    </Card>
    <ReceiptCorrections path={path} canPrepare={canPrepareCorrection} history={receiptCorrections}
      lines={receiptLines.map(line => ({ id: line.id, label: `${line.number} · ${names[line.purchase_request_line_id]}`, available: line.correctable_units }))} />
    <Card title="Supplier invoice matching">
      {canMatch && <Link className="btn btn-secondary" href={path + '/match-invoice'}>Match invoice across orders</Link>}
      {bills.length > 0 && <ul>{bills.map(match => <li key={match.id}>
        <Link href={`/documents/view/${match.bill.id}`}>{match.bill.number}</Link> · {match.invoice_reference} · {match.supplier_invoice_date}
        {' '}<Money amount={match.bill.total_minor} currency={terms.currency} /> <StatusBadge value={match.bill.status} />
      </li>)}</ul>}
      {canMatch && available.length ? <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        matched.transform(({ quantities, prices, ...data }) => ({ ...data, lines: selected(quantities)
          .map(([receipt_line_id, quantity]) => ({ receipt_line_id, quantity, unit_price: prices[Number(receipt_line_id)] })) }));
        matched.post(path + '/match');
      }}>
        <ErrorSummary errors={matched.errors} />
        <p>Enter the supplier invoice amounts so they can be checked against the approved order and delivery records.</p>
        <div className="grid grid-cols-2">
          <label>Supplier invoice reference<input maxLength={160} required value={matched.data.invoice_reference} onChange={e => matched.setData('invoice_reference', e.target.value)} /></label>
          <label>Supplier invoice date<input type="date" max={today} required value={matched.data.supplier_invoice_date} onChange={e => matched.setData('supplier_invoice_date', e.target.value)} /></label>
          <label>Bill accounting date<input type="date" max={today} required value={matched.data.posting_date} onChange={e => matched.setData('posting_date', e.target.value)} /></label>
          <label>Supplier invoice total ({terms.currency})<input inputMode="decimal" required value={matched.data.invoice_total}
            onChange={e => matched.setData('invoice_total', e.target.value)} /></label>
          <label>Supplier invoice VAT ({terms.currency})<input inputMode="decimal" required value={matched.data.invoice_tax}
            onChange={e => matched.setData('invoice_tax', e.target.value)} /></label>
          {terms.currency !== base && <label>Bill exchange rate ({base} per {terms.currency})<input required inputMode="decimal"
            value={matched.data.exchange_rate} onChange={e => matched.setData('exchange_rate', e.target.value)} /></label>}
          {available.map(line => <fieldset className="workflow-section" key={line.id}>
            <legend>{line.number} · {names[line.purchase_request_line_id]}</legend>
            <label>Invoice quantity
              <input inputMode="decimal" value={matched.data.quantities[line.id] || ''} onChange={e => matched.setData(data => ({
                ...data, quantities: { ...data.quantities, [line.id]: e.target.value }, confirmed: false,
              }))} />
            </label>
            <small>{quantityLabel(line.available_units)} eligible</small>
            <label>Invoice unit price ({terms.currency})
              <input required={!!matched.data.quantities[line.id]} inputMode="decimal" value={matched.data.prices[line.id] || ''}
                onChange={e => matched.setData(data => ({ ...data, prices: { ...data.prices, [line.id]: e.target.value }, confirmed: false }))} />
            </label>
          </fieldset>)}
        </div>
        <label className="inline-check"><input type="checkbox" checked={matched.data.confirmed} onChange={e => matched.setData('confirmed', e.target.checked)} /> I checked the invoice against the order and delivery records.</label>
        <button type="submit" className="btn btn-primary" disabled={matched.processing || !matched.data.confirmed || !selected(matched.data.quantities).length}>Create matched bill draft</button>
      </form> : <p>{canMatch ? 'No unmatched receipt quantities are available for you to match.' : 'A user with matching and bill preparation access can record the supplier invoice.'}</p>}
    </Card>
    {canClose && <Card title="Close order for further deliveries">
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        closed.post(path + '/close');
      }}>
        <ErrorSummary errors={closed.errors} />
        <label>Reason for closing<textarea minLength={8} maxLength={500} required value={closed.data.reason} onChange={e => closed.setData('reason', e.target.value)} /></label>
        <label className="inline-check"><input type="checkbox" checked={closed.data.confirmed} onChange={e => closed.setData('confirmed', e.target.checked)} /> Close this order for further deliveries.</label>
        <button type="submit" className="btn btn-secondary" disabled={closed.processing || !closed.data.confirmed}>Close order</button>
      </form>
    </Card>}
  </AppLayout>;
}
