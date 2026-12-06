import { useForm } from '@inertiajs/react';
import { ErrorSummary, Modal } from '@/Components/UI';
import { CatalogItem, Warehouse, quantityDecimal } from './Shared';

export function CatalogForm({ item, close }: { item?: CatalogItem; close: () => void }) {
  const form = useForm({
    sku: item?.sku || '', name: item?.name || '', type: item?.type || 'product', active: item?.active ?? true,
    track_stock: item?.track_stock ?? true, track_serials: item?.track_serials ?? false,
    reorder_level: item ? quantityDecimal(item.reorder_units) : '0',
  });
  return <Modal isOpen title={item ? 'Edit catalog item' : 'New catalog item'} onClose={() => !form.processing && close()}>
    <form className="workflow-form" onSubmit={event => {
      event.preventDefault();
      if (item) form.put('/inventory/products/' + item.id, { onSuccess: close });
      else form.post('/inventory/products', { onSuccess: close });
    }}>
      <ErrorSummary errors={form.errors} />
      <label>SKU<input required maxLength={60} value={form.data.sku} onChange={e => form.setData('sku', e.target.value)} /></label>
      <label>Item name<input required maxLength={180} value={form.data.name} onChange={e => form.setData('name', e.target.value)} /></label>
      <label>Item type<select value={form.data.type} onChange={e => {
        const type = e.target.value as CatalogItem['type'];
        form.setData(data => type === 'service' ? { ...data, type, track_stock: false, track_serials: false, reorder_level: '0' } : { ...data, type });
      }}><option value="product">Product</option><option value="service">Service</option></select></label>
      {form.data.type === 'product' && <label><input type="checkbox" checked={form.data.track_stock} onChange={e => {
        const checked = e.target.checked;
        form.setData(data => checked ? { ...data, track_stock: true } : { ...data, track_stock: false, track_serials: false, reorder_level: '0' });
      }} /> Track stock in warehouses</label>}
      {form.data.track_stock && <>
        <label><input type="checkbox" checked={form.data.track_serials} onChange={e => form.setData('track_serials', e.target.checked)} /> Track individual serial numbers</label>
        <label>Reorder level<input inputMode="decimal" required value={form.data.reorder_level} onChange={e => form.setData('reorder_level', e.target.value)} /></label>
      </>}
      {item && <label><input type="checkbox" checked={form.data.active} onChange={e => form.setData('active', e.target.checked)} /> Active catalog item</label>}
      <button type="submit" className="btn btn-primary" disabled={form.processing}>Save catalog item</button>
    </form>
  </Modal>;
}

export function WarehouseForm({ warehouse, close }: { warehouse?: Warehouse; close: () => void }) {
  const form = useForm({ name: warehouse?.name || '', active: warehouse?.active ?? true, repair_only: warehouse?.repair_only ?? false });
  return <Modal isOpen title={warehouse ? 'Edit warehouse' : 'New warehouse'} onClose={() => !form.processing && close()}>
    <form className="workflow-form" onSubmit={event => {
      event.preventDefault();
      if (warehouse) form.put('/inventory/warehouses/' + warehouse.id, { onSuccess: close });
      else form.post('/inventory/warehouses', { onSuccess: close });
    }}>
      <ErrorSummary errors={form.errors} />
      <label>Warehouse name<input required maxLength={120} value={form.data.name} onChange={e => form.setData('name', e.target.value)} /></label>
      {!warehouse && <label><input type="checkbox" checked={form.data.repair_only} onChange={e => form.setData('repair_only', e.target.checked)} />
        {' '}Repair location for serialised equipment</label>}
      {warehouse?.repair_only && <p>Repair location</p>}
      {warehouse && <label><input type="checkbox" checked={form.data.active} onChange={e => form.setData('active', e.target.checked)} /> Active warehouse</label>}
      <button type="submit" className="btn btn-primary" disabled={form.processing}>Save warehouse</button>
    </form>
  </Modal>;
}
