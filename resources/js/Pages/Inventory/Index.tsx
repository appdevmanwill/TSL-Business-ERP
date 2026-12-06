import { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, Pagination, Title } from '@/Components/UI';
import { PageList, SharedProps } from '@/types';
import { CatalogForm, WarehouseForm } from './CatalogForm';
import { CatalogItem, Kinds, Movement, MovementList, Warehouse, quantity } from './Shared';

export default function Inventory({ products, operations, search, warehouses, kinds }: {
  products: PageList<CatalogItem>; operations: PageList<Movement>; search: string; warehouses: Warehouse[]; kinds: Kinds;
}) {
  const { auth } = usePage<SharedProps>().props;
  const canManage = auth.permissions.includes('inventory.manage');
  const canViewAccounting = auth.permissions.includes('accounting.view');
  const [query, setQuery] = useState(search);
  const [showCatalog, setShowCatalog] = useState(false);
  const [warehouseForm, setWarehouseForm] = useState<Warehouse | 'new' | null>(null);

  return <AppLayout>
    <Head title="Inventory" />
    <Title title="Inventory" sub="Find items, check stock by warehouse, and review stock movements."
      actions={<div className="workflow-actions">
        <Link href="/inventory/dispatches" className="btn btn-secondary">Delivery dispatches</Link>
        {auth.permissions.includes('procurement.view') && <Link href="/procurement/licenses" className="btn btn-secondary">OEM licences</Link>}
        {canViewAccounting && <Link href="/inventory/accounting" className="btn btn-secondary">Stock accounting</Link>}
        {canManage && <>
          <button type="button" className="btn btn-secondary" onClick={() => setWarehouseForm('new')}>New warehouse</button>
          <button type="button" className="btn btn-primary" onClick={() => setShowCatalog(true)}>New catalog item</button>
        </>}
      </div>} />
    <Card title="Catalog">
      <form className="workflow-form workflow-section" onSubmit={event => {
        event.preventDefault();
        router.get('/inventory', query.trim() ? { q: query.trim() } : {}, { preserveState: true, preserveScroll: true });
      }}>
        <label>Search by SKU or item name<input type="search" maxLength={80} value={query} onChange={e => setQuery(e.target.value)} /></label>
        <div className="workflow-actions">
          <button className="btn btn-secondary" type="submit">Search catalog</button>
          {search && <Link href="/inventory" className="btn btn-secondary">Clear search</Link>}
        </div>
      </form>
      {products.data.length ? <>
        <div className="table-wrapper inventory-table"><table>
          <thead><tr><th>Item</th><th>SKU</th><th>Warehouse stock</th><th>Reorder level</th><th>Status</th></tr></thead>
          <tbody>{products.data.map(item => <tr key={item.id}>
            <td data-label="Item"><Link href={'/inventory/products/' + item.id}>{item.name}</Link></td>
            <td data-label="SKU">{item.sku}</td>
            <td data-label="Warehouse stock">{item.legacy_unreconciled ? 'Opening count needed' : item.track_stock ? quantity(item.on_hand || 0) : '—'}
              {Number(item.in_repair || 0) > 0 && <div>{quantity(item.in_repair || 0)} in repair</div>}</td>
            <td data-label="Reorder level">{item.track_stock ? quantity(item.reorder_units) : '—'}</td>
            <td data-label="Status">{!item.active ? 'Archived' : item.legacy_unreconciled ? 'Legacy stock' : !item.track_stock ? 'Stock tracking off' :
              item.reorder_units > 0 && Number(item.on_hand || 0) <= item.reorder_units ? 'Reorder needed' : 'Active'}</td>
          </tr>)}</tbody>
        </table></div>
        <Pagination p={products} />
      </> : <p>{search ? 'No catalog items match this search.' : 'No catalog items are available.'}</p>}
    </Card>
    <div className="workflow-grid">
      <Card title="Warehouses">
        {warehouses.length ? warehouses.map(warehouse => <div className="workflow-row" key={warehouse.id}>
          <div className="workflow-actions">
            <strong>{warehouse.name}</strong><span>{warehouse.active ? 'Active' : 'Archived'}</span>
            {warehouse.repair_only && <span>Repair location</span>}
            {canManage && <button type="button" className="btn btn-secondary" onClick={() => setWarehouseForm(warehouse)}>Edit {warehouse.name}</button>}
          </div>
        </div>) : <p>No warehouses are available.</p>}
      </Card>
      <Card title="Stock movements">
        <MovementList movements={operations} kinds={kinds} />
      </Card>
    </div>
    {showCatalog && <CatalogForm close={() => setShowCatalog(false)} />}
    {warehouseForm && <WarehouseForm warehouse={warehouseForm === 'new' ? undefined : warehouseForm} close={() => setWarehouseForm(null)} />}
  </AppLayout>;
}
