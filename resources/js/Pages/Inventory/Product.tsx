import { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, Money, Pagination, Title } from '@/Components/UI';
import { Decimal, PageList, SharedProps } from '@/types';
import { CatalogForm } from './CatalogForm';
import { MovementForm } from './MovementForm';
import { CatalogItem, Kinds, Movement, MovementList, RepairSource, SourceOption, StockSerial, Warehouse, quantity } from './Shared';

export default function Product({ product, warehouses, balances, legacy, operations, serials, showSerialCosts, receipts, issues, returnSources, billedReturnSources, repairs, canPrepare, search, source, today, kinds, stockAccounting }: {
  product: CatalogItem; warehouses: Warehouse[]; balances: Record<string, Decimal>; legacy: number[]; operations: PageList<Movement>;
  serials: PageList<StockSerial>; receipts: SourceOption[]; issues: SourceOption[]; returnSources: SourceOption[];
  billedReturnSources: Array<Pick<SourceOption, 'id' | 'number' | 'movement_date'>>;
  repairs: RepairSource[];
  showSerialCosts: boolean;
  canPrepare: boolean; search: string; source: string; today: string; kinds: Kinds;
  stockAccounting: boolean;
}) {
  const { auth, company } = usePage<SharedProps>().props;
  const [edit, setEdit] = useState(false);
  const [prepare, setPrepare] = useState(false);
  const [serialSearch, setSerialSearch] = useState(search);
  const [sourceSearch, setSourceSearch] = useState(source);
  const path = '/inventory/products/' + product.id;
  const activeWarehouses = warehouses.filter(row => row.active || Object.hasOwn(balances, row.id) || legacy.includes(row.id));
  const searchItem = (serial: string, source: string) => router.get(path, { ...(serial && { serial }), ...(source && { source }) },
    { preserveScroll: true, preserveState: true });

  return <AppLayout>
    <Head title={product.sku + ' · ' + product.name} />
    <Title title={product.name} sub={product.sku +
      (!product.active ? ' · Archived' : product.track_serials ? ' · Serial tracking' : product.track_stock ? ' · Stock tracking' : ' · Stock tracking off')}
      actions={<div className="workflow-actions">
        <Link href="/inventory" className="btn btn-secondary">Inventory</Link>
        {auth.permissions.includes('inventory.manage') && <button type="button" className="btn btn-secondary" onClick={() => setEdit(true)}>Edit item</button>}
        {canPrepare && <button type="button" className="btn btn-primary" disabled={!warehouses.some(row => row.active)}
          onClick={() => setPrepare(true)}>Prepare movement</button>}
      </div>} />
    {(product.track_stock || legacy.length > 0) && <Card title="Stock by warehouse">
      {!product.track_stock && <p>Enable stock tracking on the item to record and review a reconciled opening count.</p>}
      {activeWarehouses.length ? activeWarehouses.map(warehouse => <div className="workflow-row" key={warehouse.id}>
        <div className="workflow-actions"><strong>{warehouse.name}</strong><span>{legacy.includes(warehouse.id)
          ? 'Opening count required for legacy stock' : quantity(balances[warehouse.id] ?? 0) + (warehouse.repair_only ? ' in repair' : ' on hand')}</span></div>
      </div>) : <p>Add an active warehouse to record stock.</p>}
      <p>Reorder level across warehouses: {quantity(product.reorder_units)}</p>
      {canPrepare && <form className="workflow-form workflow-section" onSubmit={event => {
        event.preventDefault();
        searchItem(serialSearch.trim(), sourceSearch.trim());
      }}>
        <label>Find a receipt, dispatch or repair number<input type="search" value={sourceSearch} maxLength={40} onChange={e => setSourceSearch(e.target.value)} /></label>
        <div className="workflow-actions">
          <button type="submit" className="btn btn-secondary">Filter movement sources</button>
          {source && <button type="button" className="btn btn-secondary" onClick={() => { setSourceSearch(''); searchItem(serialSearch.trim(), ''); }}>Clear source filter</button>}
        </div>
        {source && <p>Sources matching {source} include {receipts.length} receipts, {issues.length} dispatches and {repairs.length} open repairs.</p>}
      </form>}
    </Card>}
    {product.track_serials && <Card title="Serials, warranties and licences">
      <form className="workflow-form workflow-section" onSubmit={event => {
        event.preventDefault();
        searchItem(serialSearch.trim(), sourceSearch.trim());
      }}>
        <label>Search by serial or entitlement reference<input type="search" value={serialSearch} maxLength={100} onChange={e => setSerialSearch(e.target.value)} /></label>
        <div className="workflow-actions">
          <button type="submit" className="btn btn-secondary">Search serials</button>
          {search && <button type="button" className="btn btn-secondary" onClick={() => { setSerialSearch(''); searchItem('', sourceSearch.trim()); }}>Clear serial filter</button>}
        </div>
      </form>
      {serials.data.length ? <>
        <div className="table-wrapper inventory-table"><table>
          <thead><tr><th>Serial number</th><th>Warehouse</th><th>Warranty expiry</th><th>Entitlement reference</th>
            {showSerialCosts && <th>Current carrying value</th>}<th>Last movement</th></tr></thead>
          <tbody>{serials.data.map(row => {
            const location = warehouses.find(warehouse => warehouse.id === row.warehouse_id);
            return <tr key={row.id}>
            <td data-label="Serial number">{row.serial_number}</td>
            <td data-label="Warehouse">{location ? (location.repair_only ? 'In repair · ' : '') + location.name : 'Out of stock'}</td>
            <td data-label="Warranty expiry">{row.warranty_until || '—'}</td><td data-label="Entitlement reference">{row.license_reference || '—'}</td>
            {showSerialCosts && <td data-label="Current carrying value">{row.carrying_minor == null ? '—'
              : <Money amount={row.carrying_minor} currency={company?.base_currency || 'NGN'} />}</td>}
            <td data-label="Last movement"><Link href={'/inventory/movements/' + row.last_operation_id}>View movement</Link></td>
          </tr>;
          })}</tbody>
        </table></div>
        <Pagination p={serials} />
      </> : <p>{search ? 'No serials match this search.' : 'No serials have been confirmed.'}</p>}
    </Card>}
    <Card title="Item movement history"><MovementList movements={operations} kinds={kinds} /></Card>
    {edit && <CatalogForm item={product} close={() => setEdit(false)} />}
    {prepare && <MovementForm product={product} warehouses={warehouses} receipts={receipts} issues={issues} returnSources={returnSources} billedReturnSources={billedReturnSources} repairs={repairs}
      today={today} kinds={kinds} stockAccounting={stockAccounting} close={() => setPrepare(false)} />}
  </AppLayout>;
}
