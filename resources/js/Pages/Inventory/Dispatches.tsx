import { useState } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import { PageList } from '@/types';
import { CatalogItem, Warehouse, stockStatus } from './Shared';

type DispatchSummary = {
  id: number;
  number: string;
  status: string;
  destination: string;
  movement_date: string;
  item_count: number;
};

type DraftLine = { key: string; product_id: string; quantity: string; serials: string };

const newLine = (): DraftLine => ({ key: generateUUID(), product_id: '', quantity: '1', serials: '' });
const path = '/inventory/dispatches';

export default function Dispatches({ dispatches, products, warehouses, today, canPrepare }: {
  dispatches: PageList<DispatchSummary>;
  products: Pick<CatalogItem, 'id' | 'sku' | 'name' | 'track_serials'>[];
  warehouses: Pick<Warehouse, 'id' | 'name'>[];
  today: string;
  canPrepare: boolean;
}) {
  const [preparing, setPreparing] = useState(false);
  const form = useForm({
    warehouse_id: '', movement_date: today, destination: '', reference: '', reason: '', invoice_number: '',
    items: [newLine()], confirmed: false, idempotency_key: generateUUID(),
  });
  const data = form.data;
  const update = (changes: Partial<typeof data>) => form.setData(current => ({ ...current, ...changes, confirmed: false }));
  const changeLine = (key: string, patch: Partial<DraftLine>) => {
    update({ items: data.items.map(line => line.key === key ? { ...line, ...patch } : line) });
  };

  return <AppLayout>
    <Head title="Delivery dispatches" />
    <Title title="Delivery dispatches" actions={<div className="workflow-actions">
      <Link href="/inventory" className="btn btn-secondary">Inventory</Link>
      {canPrepare && !preparing && products.length > 0 && warehouses.length > 0 &&
        <button className="btn btn-primary" onClick={() => setPreparing(true)}>New delivery dispatch</button>}
    </div>} />
    {canPrepare && (!products.length || !warehouses.length) &&
      <p>Add an active warehouse and a stock-tracked item in Inventory to prepare a delivery.</p>}
    {preparing && <Card title="Prepare delivery dispatch">
      <form className="workflow-form workflow-section" onSubmit={event => {
        event.preventDefault();
        form.transform(payload => ({
          ...payload,
          items: payload.items.map(line => ({
            product_id: line.product_id, quantity: line.quantity,
            serial_entries: line.serials.split(/\r?\n/).map(value => value.trim()).filter(Boolean)
              .map(serial_number => ({ serial_number })),
          })),
        }));
        form.post(path);
      }}>
        <ErrorSummary errors={form.errors} />
        <div className="workflow-grid">
          <label>Warehouse<select required value={data.warehouse_id} onChange={event => update({ warehouse_id: event.target.value })}>
            <option value="">Choose a warehouse</option>
            {warehouses.map(warehouse => <option key={warehouse.id} value={warehouse.id}>{warehouse.name}</option>)}
          </select></label>
          <label>Dispatch date<input type="date" max={today} required value={data.movement_date}
            onChange={event => update({ movement_date: event.target.value })} /></label>
        </div>
        <label>Recipient and delivery address<textarea required maxLength={240} value={data.destination}
          onChange={event => update({ destination: event.target.value })} /></label>
        <div className="workflow-grid">
          <label>Delivery reference<input required maxLength={160} value={data.reference}
            onChange={event => update({ reference: event.target.value })} /></label>
          <label>Posted sales invoice number (optional)<input maxLength={50} value={data.invoice_number}
            onChange={event => update({ invoice_number: event.target.value })} /></label>
        </div>
        <label>Dispatch reason or evidence<textarea required minLength={8} maxLength={500} value={data.reason}
          onChange={event => update({ reason: event.target.value })} /></label>
        {data.items.map((line, index) => {
          const product = products.find(item => String(item.id) === line.product_id);
          return <fieldset key={line.key} className="workflow-section">
            <legend>Item {index + 1}</legend>
            <div className="workflow-grid">
              <label>Stock item<select required value={line.product_id}
                onChange={event => changeLine(line.key, { product_id: event.target.value, serials: '' })}>
                <option value="">Choose an item</option>
                {products.map(item => <option key={item.id} value={item.id}
                  disabled={data.items.some(other => other.key !== line.key && other.product_id === String(item.id))}>
                  {item.sku} · {item.name}</option>)}
              </select></label>
              <label>Quantity<input inputMode={product?.track_serials ? 'numeric' : 'decimal'} required value={line.quantity}
                onChange={event => changeLine(line.key, { quantity: event.target.value })} /></label>
            </div>
            {product?.track_serials && <label>Serial numbers (one per line)<textarea required value={line.serials}
              onChange={event => changeLine(line.key, { serials: event.target.value })} /></label>}
            {data.items.length > 1 && <button type="button" className="btn btn-secondary"
              onClick={() => update({ items: data.items.filter(item => item.key !== line.key) })}>Remove item {index + 1}</button>}
          </fieldset>;
        })}
        <div className="workflow-actions">
          <button type="button" className="btn btn-secondary" disabled={data.items.length >= Math.min(products.length, 50)}
            onClick={() => update({ items: [...data.items, newLine()] })}>Add item</button>
        </div>
        <label><input type="checkbox" checked={data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
          {' '}I checked every item, quantity and delivery address.</label>
        <div className="workflow-actions">
          <button type="submit" className="btn btn-primary" disabled={!data.confirmed || form.processing}>Submit dispatch for review</button>
          <button type="button" className="btn btn-secondary" disabled={form.processing} onClick={() => setPreparing(false)}>Close form</button>
        </div>
      </form>
    </Card>}
    <Card title="Recent dispatches">
      {dispatches.data.length ? <>
        {dispatches.data.map(dispatch => <div className="workflow-row" key={dispatch.id}>
          <div className="workflow-actions">
            <Link href={path + '/' + dispatch.id}>{dispatch.number}</Link>
            <StatusBadge value={stockStatus(dispatch.status)} />
          </div>
          <p>{dispatch.movement_date} · {dispatch.item_count} {dispatch.item_count === 1 ? 'item' : 'items'} · {dispatch.destination}</p>
        </div>)}
        <Pagination p={dispatches} />
      </> : <p>No delivery dispatches have been submitted.</p>}
    </Card>
  </AppLayout>;
}
