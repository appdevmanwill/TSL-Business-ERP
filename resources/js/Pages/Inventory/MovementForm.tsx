import { useForm } from '@inertiajs/react';
import { ErrorSummary, Modal, generateUUID } from '@/Components/UI';
import { CatalogItem, Kinds, RepairSource, SerialEntry, SourceOption, Warehouse, quantity } from './Shared';

const blankSerial = (): SerialEntry => ({ serial_number: '', warranty_until: null, license_reference: null });

export function MovementForm({ product, warehouses, receipts, issues, returnSources, billedReturnSources, repairs, today, kinds, stockAccounting, close }: {
  product: CatalogItem; warehouses: Warehouse[]; receipts: SourceOption[]; issues: SourceOption[]; returnSources: SourceOption[];
  billedReturnSources: Array<Pick<SourceOption, 'id' | 'number' | 'movement_date'>>;
  repairs: RepairSource[];
  today: string; kinds: Kinds;
  stockAccounting: boolean; close: () => void;
}) {
  const form = useForm({
    kind: 'opening', movement_date: today, quantity: '1', warehouse_id: '', destination_warehouse_id: '',
    purchase_receipt_line_id: '', original_issue_id: '', original_repair_id: '', source_receipt_operation_id: '', supplier_bill_number: '', invoice_number: '', destination: '', reference: '', reason: '',
    receipt_exchange_rate: '', adjustment_value: '',
    serial_entries: product.track_serials ? [blankSerial()] : [] as SerialEntry[], confirmed: false, idempotency_key: generateUUID(),
  });
  const data = form.data;
  const billedReturn = data.kind === 'billed_supplier_return';
  const sendingForRepair = data.kind === 'repair_send';
  const returningFromRepair = data.kind === 'repair_return';
  const transfer = data.kind === 'transfer' || sendingForRepair || returningFromRepair;
  const canDescribeSerials = ['receipt', 'opening', 'adjust_in'].includes(data.kind);
  const availableWarehouses = warehouses.filter(warehouse => warehouse.active);
  const canRepair = product.track_serials && availableWarehouses.some(warehouse => warehouse.repair_only);
  const movementKinds = Object.entries(kinds).filter(([kind]) => canRepair || !['repair_send', 'repair_return'].includes(kind));
  const update = (patch: Partial<typeof data>) => form.setData(current => ({ ...current, ...patch, confirmed: false }));
  const updateSerial = (index: number, patch: Partial<SerialEntry>) =>
    update({ serial_entries: data.serial_entries.map((serial, i) => i === index ? { ...serial, ...patch } : serial) });

  return <Modal isOpen title="Prepare stock movement" onClose={() => !form.processing && close()}>
    <form className="workflow-form workflow-section" onSubmit={event => {
      event.preventDefault();
      form.post('/inventory/products/' + product.id + '/movements', { onSuccess: close });
    }}>
      <ErrorSummary errors={form.errors} />
      <p>{product.sku} · {product.name}</p>
      <label>Movement type<select value={data.kind} onChange={e => update({
        kind: e.target.value, warehouse_id: '', purchase_receipt_line_id: '', original_issue_id: '', original_repair_id: '',
        source_receipt_operation_id: '', supplier_bill_number: '', destination_warehouse_id: '',
      })}>{movementKinds.map(([value, name]) => <option key={value} value={value}>{name}</option>)}</select></label>
      {data.kind === 'receipt' && <label>Confirmed purchase receipt<select required value={data.purchase_receipt_line_id}
        onChange={e => update({ purchase_receipt_line_id: e.target.value })}>
        <option value="">Choose a receipt</option>
        {receipts.map(source => <option key={source.id} value={source.id}>{source.number} · {source.received_on} · {quantity(source.available_units)} available</option>)}
      </select>{receipts.length === 0 && <span>No eligible receipts found. Search by receipt number on the item page.</span>}</label>}
      {data.kind === 'return' && <label>Original dispatch<select required value={data.original_issue_id} onChange={e => update({ original_issue_id: e.target.value })}>
        <option value="">Choose a dispatch</option>
        {issues.map(source => <option key={source.id} value={source.id}>{source.number} · {source.movement_date} · {quantity(source.available_units)} available</option>)}
      </select>{issues.length === 0 && <span>No eligible dispatches found. Search by movement number on the item page.</span>}</label>}
      {returningFromRepair && <label>Original repair movement<select required value={data.original_repair_id} onChange={e => {
        const original = repairs.find(repair => String(repair.id) === e.target.value);
        update({ original_repair_id: e.target.value, warehouse_id: original ? String(original.destination_warehouse_id) : '' });
      }}>
        <option value="">Choose a confirmed repair movement</option>
        {repairs.map(repair => <option key={repair.id} value={repair.id}>
          {repair.number} · {repair.reference} · {quantity(repair.available_units)} in repair</option>)}
      </select>{repairs.length === 0 && <span>No open repairs found. Search by movement number on the item page.</span>}</label>}
      {data.kind === 'supplier_return' && <label>Original warehouse receipt<select required value={data.source_receipt_operation_id}
        onChange={e => update({ source_receipt_operation_id: e.target.value })}>
        <option value="">Choose a warehouse receipt</option>
        {returnSources.map(source => <option key={source.id} value={source.id}>{source.number} · {source.movement_date} · up to {quantity(source.available_units)} unbilled</option>)}
      </select>{returnSources.length === 0 && <span>No unbilled warehouse receipts found. Search by movement number on the item page.</span>}</label>}
      {billedReturn && <>
        <label>Original billed warehouse receipt<select required value={data.source_receipt_operation_id}
          onChange={e => update({ source_receipt_operation_id: e.target.value })}>
          <option value="">Choose the warehouse receipt</option>
          {billedReturnSources.map(source => <option key={source.id} value={source.id}>{source.number} · {source.movement_date}</option>)}
        </select>{billedReturnSources.length === 0 && <span>No warehouse receipts with a posted matched bill found.</span>}</label>
        <label>Purchase bill number<input required maxLength={50} value={data.supplier_bill_number} onChange={e => update({ supplier_bill_number: e.target.value })} /></label>
      </>}
      <div className="workflow-grid">
        <label>{returningFromRepair ? 'Original repair location' : transfer ? 'Source warehouse' : 'Warehouse'}
          <select required disabled={returningFromRepair} value={data.warehouse_id}
          onChange={e => update({ warehouse_id: e.target.value, destination_warehouse_id: '' })}>
          <option value="">Choose a warehouse</option>
          {availableWarehouses.filter(warehouse => warehouse.repair_only === returningFromRepair)
            .map(warehouse => <option key={warehouse.id} value={warehouse.id}>{warehouse.name}</option>)}
        </select></label>
        {transfer && <label>{sendingForRepair ? 'Repair location' : 'Destination warehouse'}<select required value={data.destination_warehouse_id}
          onChange={e => update({ destination_warehouse_id: e.target.value })}>
          <option value="">Choose a warehouse</option>
          {availableWarehouses.filter(warehouse => warehouse.repair_only === sendingForRepair && String(warehouse.id) !== data.warehouse_id)
            .map(warehouse => <option key={warehouse.id} value={warehouse.id}>{warehouse.name}</option>)}
        </select></label>}
        <label>Movement date<input type="date" required max={today} value={data.movement_date} onChange={e => update({ movement_date: e.target.value })} /></label>
        <label>Quantity<input inputMode={product.track_serials ? 'numeric' : 'decimal'} required value={data.quantity} onChange={e => update({ quantity: e.target.value })} /></label>
      </div>
      {stockAccounting && data.kind === 'receipt' && <label>Receipt-date exchange rate
        <input inputMode="decimal" value={data.receipt_exchange_rate} onChange={e => update({ receipt_exchange_rate: e.target.value })} />
        <span>Enter the functional currency amount per supplier currency unit. Leave blank for a purchase in the functional currency.</span>
      </label>}
      {stockAccounting && data.kind === 'adjust_in' && <label>Approved stock value in functional currency
        <input inputMode="decimal" required value={data.adjustment_value} onChange={e => update({ adjustment_value: e.target.value })} />
      </label>}
      <label>{data.kind === 'supplier_return' || billedReturn ? 'Supplier return reference'
        : sendingForRepair || returningFromRepair ? 'Repair ticket or reference' : 'Reference'}
        <input required maxLength={160} value={data.reference} onChange={e => update({ reference: e.target.value })} />
      </label>
      {data.kind === 'issue' && <>
        <label>Recipient and delivery address<textarea required maxLength={240} value={data.destination} onChange={e => update({ destination: e.target.value })} /></label>
        <label>Posted sales invoice number (optional)<input maxLength={50} value={data.invoice_number} onChange={e => update({ invoice_number: e.target.value })} /></label>
      </>}
      <label>Movement reason or count evidence<textarea required minLength={8} maxLength={500} value={data.reason} onChange={e => update({ reason: e.target.value })} /></label>
      {product.track_serials && <section className="workflow-section" aria-label="Serial numbers">
        <p>Enter one serial number for each whole unit.</p>
        {data.serial_entries.map((serial, index) => <fieldset key={index} className="workflow-section">
          <legend>Serial {index + 1}</legend>
          <label>Serial number<input required maxLength={120} value={serial.serial_number} onChange={e => updateSerial(index, { serial_number: e.target.value })} /></label>
          {canDescribeSerials && <>
            <label>Warranty expiry (optional)<input type="date" value={serial.warranty_until || ''} onChange={e => updateSerial(index, { warranty_until: e.target.value || null })} /></label>
            <label>License entitlement reference (optional)<input maxLength={160} value={serial.license_reference || ''}
              onChange={e => updateSerial(index, { license_reference: e.target.value || null })} /></label>
            <p>Enter the purchase or entitlement reference only. Keep activation keys in your licensed software account.</p>
          </>}
          <button type="button" className="btn btn-secondary" onClick={() => update({ serial_entries: data.serial_entries.filter((_, i) => i !== index) })}
            aria-label={'Remove serial ' + (index + 1)}>Remove serial</button>
        </fieldset>)}
        <button type="button" className="btn btn-secondary" disabled={data.serial_entries.length >= 100}
          onClick={() => update({ serial_entries: [...data.serial_entries, blankSerial()] })}>Add serial</button>
      </section>}
      <label><input type="checkbox" checked={data.confirmed} onChange={e => form.setData('confirmed', e.target.checked)} />
        {data.kind === 'supplier_return' ? ' I checked the supplier evidence and confirmed these units are unbilled.'
          : ' I checked the quantity, warehouse and source evidence.'}
      </label>
      <button type="submit" className="btn btn-primary" disabled={!data.confirmed || form.processing}>Submit for stock review</button>
    </form>
  </Modal>;
}
