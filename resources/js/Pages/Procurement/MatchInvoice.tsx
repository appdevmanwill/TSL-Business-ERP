import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Title, generateUUID } from '@/Components/UI';
import { quantityLabel } from './Terms';
import '../../../css/business-workflows.css';

type Order = { id: number; number: string };
type Receipt = { id: number; receipt: string; received_on: string; description: string; available_units: number };
type Group = Order & { receipts: Receipt[] };
type Amounts = { quantity: string; unit_price: string };
type InvoiceField = 'posting_date' | 'supplier_invoice_date' | 'invoice_reference' | 'invoice_total' | 'invoice_tax' | 'exchange_rate';

export default function MatchInvoice({ anchor, supplier, currency, baseCurrency, today, groups, choices }: {
  anchor: Order; supplier: string; currency: string; baseCurrency: string; today: string; groups: Group[]; choices: Order[];
}) {
  const path = '/procurement/orders/' + anchor.id;
  const [selected, setSelected] = useState('');
  const [loadingOrders, setLoadingOrders] = useState(false);
  const form = useForm({
    posting_date: today, supplier_invoice_date: today, invoice_reference: '', invoice_total: '', invoice_tax: '',
    exchange_rate: currency === baseCurrency ? '1' : '', amounts: {} as Record<number, Amounts>,
    confirmed: false, idempotency_key: generateUUID(),
  });
  const added = groups.filter(group => group.id !== anchor.id).map(group => group.id);
  const selectedGroups = groups.filter(group => group.receipts.some(receipt => form.data.amounts[receipt.id]?.quantity.trim()));
  const canSubmit = selectedGroups.length > 1 && selectedGroups.some(group => group.id === anchor.id) && !loadingOrders;

  function selectOrders(ids: number[]) {
    router.get(path + '/match-invoice', { additional_order_ids: ids }, {
      preserveState: true, preserveScroll: true,
      onStart: () => { setLoadingOrders(true); form.setData('confirmed', false); },
      onSuccess: () => setSelected(''),
      onFinish: () => setLoadingOrders(false),
    });
  }

  function setAmount(receipt: Receipt, field: keyof Amounts, value: string) {
    form.setData(data => {
      const current = data.amounts[receipt.id] ?? { quantity: '', unit_price: '' };
      return { ...data, amounts: { ...data.amounts, [receipt.id]: { ...current, [field]: value } }, confirmed: false };
    });
  }

  function setInvoiceField(field: InvoiceField, value: string) {
    form.setData(data => ({ ...data, [field]: value, confirmed: false }));
  }

  return <AppLayout>
    <Head title="Match supplier invoice across orders" />
    <div className="workflow-section">
      <Title title="Match supplier invoice across orders" sub={supplier + ' · ' + currency}
        actions={<Link className="btn btn-secondary" href={path}>Back to {anchor.number}</Link>} />
      <Card title="Purchase orders">
        {choices.length > 0 && <div className="workflow-form">
          <label>Additional purchase order<select value={selected} onChange={event => setSelected(event.target.value)}>
            <option value="">Choose an order</option>
            {choices.map(order => <option value={order.id} key={order.id}>{order.number}</option>)}
          </select></label>
          <button type="button" className="btn btn-secondary" disabled={!selected || loadingOrders}
            onClick={() => selectOrders([...added, Number(selected)])}>Add purchase order</button>
        </div>}
        {choices.length === 0 && added.length === 0 && <p>No other orders for this supplier and currency have eligible delivery records.</p>}
        {groups.map(group => <div className="workflow-row workflow-actions" key={group.id}>
          <span>{group.number}</span>
          {group.id !== anchor.id && <button type="button" className="btn btn-secondary"
            aria-label={'Remove ' + group.number}
            disabled={loadingOrders} onClick={() => selectOrders(added.filter(id => id !== group.id))}>Remove</button>}
        </div>)}
      </Card>
      <Card title="Supplier invoice and receipts">
        <form className="workflow-form" onSubmit={event => {
          event.preventDefault();
          if (!canSubmit) return;
          form.transform(({ amounts, ...data }) => ({ ...data,
            additional_order_ids: selectedGroups.filter(group => group.id !== anchor.id).map(group => group.id),
            lines: selectedGroups.flatMap(group => group.receipts
              .filter(receipt => amounts[receipt.id]?.quantity.trim())
              .map(receipt => ({ receipt_line_id: receipt.id, ...amounts[receipt.id] }))),
          }));
          form.post(path + '/match');
        }}>
          <ErrorSummary errors={form.errors} />
          <div className="workflow-grid">
            <label>Supplier invoice reference<input required maxLength={160} value={form.data.invoice_reference}
              onChange={event => setInvoiceField('invoice_reference', event.target.value)} /></label>
            <label>Supplier invoice date<input type="date" required max={today} value={form.data.supplier_invoice_date}
              onChange={event => setInvoiceField('supplier_invoice_date', event.target.value)} /></label>
            <label>Bill accounting date<input type="date" required max={today} value={form.data.posting_date}
              onChange={event => setInvoiceField('posting_date', event.target.value)} /></label>
            <label>Invoice total ({currency})<input inputMode="decimal" required value={form.data.invoice_total}
              onChange={event => setInvoiceField('invoice_total', event.target.value)} /></label>
            <label>Invoice VAT ({currency})<input inputMode="decimal" required value={form.data.invoice_tax}
              onChange={event => setInvoiceField('invoice_tax', event.target.value)} /></label>
            {currency !== baseCurrency && <label>Exchange rate ({baseCurrency} per {currency})<input inputMode="decimal" required
              value={form.data.exchange_rate} onChange={event => setInvoiceField('exchange_rate', event.target.value)} /></label>}
          </div>
          {groups.map(group => <section key={group.id} className="workflow-section">
            <h3>{group.number}</h3>
            {group.receipts.length === 0 && <p>This order has no eligible receipt quantities.</p>}
            {group.receipts.map(receipt => <fieldset key={receipt.id} className="workflow-section">
              <legend>{receipt.receipt} · {receipt.description}</legend>
              <p>{receipt.received_on} · {quantityLabel(receipt.available_units)} available to match</p>
              <div className="workflow-grid">
                <label>Invoice quantity<input inputMode="decimal" value={form.data.amounts[receipt.id]?.quantity ?? ''}
                  onChange={event => setAmount(receipt, 'quantity', event.target.value)} /></label>
                <label>Invoice unit price ({currency})<input inputMode="decimal" value={form.data.amounts[receipt.id]?.unit_price ?? ''}
                  required={!!form.data.amounts[receipt.id]?.quantity.trim()} onChange={event => setAmount(receipt, 'unit_price', event.target.value)} /></label>
              </div>
            </fieldset>)}
          </section>)}
          {!canSubmit && <p>Enter quantities for a receipt from {anchor.number} and at least one additional order.</p>}
          <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
            I checked the invoice against the selected orders and delivery records.</label>
          <button className="btn btn-primary" disabled={!canSubmit || form.processing || !form.data.confirmed}>Create matched bill draft</button>
        </form>
      </Card>
    </div>
  </AppLayout>;
}
