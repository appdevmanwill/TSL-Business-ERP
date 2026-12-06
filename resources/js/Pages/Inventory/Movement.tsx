import { Head, Link, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, StatusBadge, Title, generateUUID } from '@/Components/UI';
import { Minor, SharedProps } from '@/types';
import { Movement as MovementRecord, SerialEntry, quantity, stockStatus } from './Shared';

type Detail = MovementRecord & {
  product_id: number; reference: string; destination: string | null; reason: string; serial_entries: SerialEntry[];
  reviewed_at: string | null; review_note: string | null; original_issue_id: number | null;
  preparer: { name: string } | null; reviewer: { name: string } | null;
  receipt_exchange_rate: string | null; adjustment_cost_minor: Minor | null;
  completed_on: string | null;
  inventory_dispatch_id: number | null;
};

export default function Movement({ operation, receiptNumber, originalNumber, originalRepair, supplierSource, sourceBill, supplierCredit, canDraftCredit, today, kindLabel, canReview, canConfirm, canRecognize, valuation, recognized }: {
  operation: Detail; receiptNumber: string | null; originalNumber: string | null; supplierSource: { id: number; number: string } | null;
  originalRepair: { id: number; number: string; reference: string } | null;
  sourceBill: { id: number; number: string } | null; supplierCredit: { id: number; number: string; status: string } | null;
  canDraftCredit: boolean; today: string;
  kindLabel: string; canReview: boolean;
  canConfirm: boolean; canRecognize: boolean;
  valuation: { value_minor: Minor; allowance_minor: Minor; carrying_minor: Minor; receipt_relief_minor: Minor | null } | null;
  recognized: { number: string; cost_minor: Minor; entry_date: string } | null;
}) {
  const { company } = usePage<SharedProps>().props;
  const currency = company?.base_currency || 'NGN';
  const form = useForm({ decision: canConfirm ? 'approve' : 'decline', note: '', confirmed: false });
  const credit = useForm({ issue_date: today, reference: '', confirmed: false, idempotency_key: generateUUID() });
  const release = useForm({ invoice_number: operation.item_snapshot.invoice_number || '', confirmed: false, idempotency_key: generateUUID() });
  const path = '/inventory/movements/' + operation.id;
  const item = operation.item_snapshot;
  return <AppLayout>
    <Head title={operation.number} />
    <Title title={operation.number} sub={kindLabel + ' · ' + operation.movement_date}
      actions={<div className="workflow-actions">
        <Link href="/inventory" className="btn btn-secondary">Inventory</Link>
        <Link href={'/inventory/products/' + operation.product_id} className="btn btn-secondary">Open item</Link>
        {operation.inventory_dispatch_id &&
          <Link href={'/inventory/dispatches/' + operation.inventory_dispatch_id} className="btn btn-secondary">Open delivery dispatch</Link>}
        {operation.kind === 'issue' && operation.status === 'posted' &&
          <a className="btn btn-primary" href={path + '/waybill'} target="_blank" rel="noopener noreferrer">Open delivery waybill</a>}
      </div>} />
    <Card title="Movement details">
      <dl className="workflow-facts">
        <dt>Status</dt><dd><StatusBadge value={stockStatus(operation.status)} /></dd>
        <dt>Item</dt><dd>{item.sku} · {item.name}</dd>
        <dt>Warehouse</dt><dd>{item.warehouse}</dd>
        {item.destination_warehouse && <><dt>Destination warehouse</dt><dd>{item.destination_warehouse}</dd></>}
        <dt>Quantity</dt><dd>{quantity(operation.quantity_units)}</dd>
        <dt>Reference</dt><dd>{operation.reference}</dd>
        {receiptNumber && <><dt>Confirmed purchase receipt</dt><dd>{receiptNumber}</dd></>}
        {originalNumber && <><dt>Original dispatch</dt><dd><Link href={'/inventory/movements/' + operation.original_issue_id}>{originalNumber}</Link></dd></>}
        {originalRepair && <><dt>Original repair movement</dt><dd><Link href={'/inventory/movements/' + originalRepair.id}>{originalRepair.number}</Link> · {originalRepair.reference}</dd></>}
        {supplierSource && <><dt>Original warehouse receipt</dt><dd><Link href={'/inventory/movements/' + supplierSource.id}>{supplierSource.number}</Link></dd></>}
        {sourceBill && <><dt>Source bill</dt><dd><Link href={'/documents/view/' + sourceBill.id}>{sourceBill.number}</Link></dd></>}
        {supplierCredit && <><dt>Supplier credit</dt><dd><Link href={'/documents/view/' + supplierCredit.id}>{supplierCredit.number}</Link> · {supplierCredit.status}</dd></>}
        {operation.completed_on && <><dt>Stock posted on</dt><dd>{operation.completed_on}</dd></>}
        {valuation?.receipt_relief_minor != null && <><dt>Receipt accrual reversed</dt>
          <dd><Money amount={valuation.receipt_relief_minor} currency={currency} /></dd></>}
        {item.invoice_number && <><dt>Sales invoice</dt><dd>{item.invoice_number}</dd></>}
        {operation.destination && <><dt>Recipient and delivery address</dt><dd>{operation.destination}</dd></>}
        <dt>Reason or evidence</dt><dd>{operation.reason}</dd>
        <dt>Prepared by</dt><dd>{operation.preparer?.name || 'Unavailable'}</dd>
        {operation.reviewed_at && <><dt>Reviewed by</dt><dd>{operation.reviewer?.name || 'Unavailable'}</dd></>}
        {operation.review_note && <><dt>Review note</dt><dd>{operation.review_note}</dd></>}
        {operation.receipt_exchange_rate && <><dt>Receipt-date exchange rate</dt><dd>{operation.receipt_exchange_rate}</dd></>}
        {operation.adjustment_cost_minor !== null && <><dt>Proposed carrying value</dt><dd><Money amount={operation.adjustment_cost_minor} currency={currency} /></dd></>}
        {valuation && <>
          <dt>Stock carrying value change</dt><dd><Money amount={valuation.carrying_minor} currency={currency} /></dd>
          {Number(valuation.allowance_minor) !== 0 && <>
            <dt>Gross stock value change</dt><dd><Money amount={valuation.value_minor} currency={currency} /></dd>
            <dt>Stock allowance change</dt><dd><Money amount={valuation.allowance_minor} currency={currency} /></dd>
          </>}
        </>}
        {recognized && <>
          <dt>Posted sales invoice</dt><dd>{recognized.number}</dd>
          <dt>Recognized cost</dt><dd><Money amount={recognized.cost_minor} currency={currency} /> · {recognized.entry_date}</dd>
        </>}
      </dl>
    </Card>
    {operation.status === 'awaiting_credit' && <Card title="Supplier credit">
      <p>The stock is reserved. Posting the approved credit records the supplier return and updates the ledger.</p>
      {canDraftCredit && <form className="workflow-form" onSubmit={event => { event.preventDefault(); credit.post(path + '/supplier-credit'); }}>
        <ErrorSummary errors={credit.errors} />
        <label>Supplier credit date<input type="date" min={operation.movement_date} max={today} required value={credit.data.issue_date}
          onChange={e => credit.setData(data => ({ ...data, issue_date: e.target.value, confirmed: false }))} /></label>
        <label>Supplier credit reference<input maxLength={160} required value={credit.data.reference}
          onChange={e => credit.setData(data => ({ ...data, reference: e.target.value, confirmed: false }))} /></label>
        <label><input type="checkbox" checked={credit.data.confirmed} onChange={e => credit.setData('confirmed', e.target.checked)} />
          I checked the supplier credit against the approved return.</label>
        <button type="submit" className="btn btn-primary" disabled={!credit.data.confirmed || credit.processing}>Prepare supplier credit</button>
      </form>}
    </Card>}
    {operation.serial_entries.length > 0 && <Card title="Serial numbers">
      <ul>{operation.serial_entries.map(serial => <li key={serial.serial_number}>
        {serial.serial_number}{serial.warranty_until && ' · Warranty to ' + serial.warranty_until}
        {serial.license_reference && ' · Entitlement ' + serial.license_reference}
      </li>)}</ul>
    </Card>}
    {canReview && <Card title="Independent stock review">
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        form.post(path + '/review', { onSuccess: () => form.reset() });
      }}>
        <ErrorSummary errors={form.errors} />
        {!canConfirm && operation.status === 'pending' && <p>A stock reviewer with Journal Posting permission must confirm this movement.</p>}
        <label>Decision<select value={form.data.decision} onChange={e => form.setData(data => ({ ...data, decision: e.target.value, confirmed: false }))}>
          {canConfirm && <option value="approve">{operation.kind === 'billed_supplier_return' ? 'Reserve stock for supplier credit' : 'Confirm movement'}</option>}
          <option value="decline">{operation.status === 'awaiting_credit' ? 'Release reserved stock' : 'Decline movement'}</option>
        </select></label>
        <label>Review note<textarea maxLength={500} required={form.data.decision === 'decline'} value={form.data.note} onChange={e => form.setData('note', e.target.value)} /></label>
        <label><input type="checkbox" checked={form.data.confirmed} onChange={e => form.setData('confirmed', e.target.checked)} /> I reviewed the quantity, location and source evidence.</label>
        <button type="submit" className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Record stock decision</button>
      </form>
    </Card>}
    {canRecognize && <Card title="Recognize the cost of the sale">
      <form className="workflow-form" onSubmit={event => { event.preventDefault(); release.post(path + '/recognize-cost'); }}>
        <ErrorSummary errors={release.errors} />
        <label>Posted sales invoice number<input required maxLength={50} value={release.data.invoice_number}
          onChange={event => release.setData(data => ({ ...data, invoice_number: event.target.value, confirmed: false }))} /></label>
        <label><input type="checkbox" checked={release.data.confirmed} onChange={event => release.setData('confirmed', event.target.checked)} />
          I checked that this dispatch belongs to the posted invoice.</label>
        <button type="submit" className="btn btn-primary" disabled={release.processing || !release.data.confirmed}>Recognize dispatch cost</button>
      </form>
    </Card>}
  </AppLayout>;
}
