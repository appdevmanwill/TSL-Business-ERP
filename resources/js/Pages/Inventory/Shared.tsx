import { Link } from '@inertiajs/react';
import { Pagination, StatusBadge } from '@/Components/UI';
import { Decimal, Minor, PageList } from '@/types';
import '../../../css/business-workflows.css';
import '../../../css/stacked-tables.css';

export type CatalogItem = {
  id: number; sku: string; name: string; type: 'product' | 'service'; active: boolean;
  track_stock: boolean; track_serials: boolean; reorder_units: number; on_hand?: Decimal; in_repair?: Decimal; legacy_unreconciled?: number | null;
};
export type Warehouse = { id: number; name: string; active: boolean; repair_only: boolean };
export type SerialEntry = { serial_number: string; license_reference: string | null; warranty_until: string | null };
export type StockSerial = SerialEntry & { id: number; warehouse_id: number | null; last_operation_id: number; carrying_minor?: Minor | null };
export type Movement = {
  id: number; number: string; kind: string; status: string; quantity_units: number; movement_date: string;
  item_snapshot: { sku: string; name: string; warehouse: string; destination_warehouse: string | null; invoice_number: string | null };
};
export type SourceOption = { id: number; number: string; received_on?: string; movement_date?: string; available_units: Decimal };
export type RepairSource = SourceOption & { destination_warehouse_id: number; reference: string };
export type Kinds = Record<string, string>;

const wholeUnits = new Intl.NumberFormat('en-NG', { maximumFractionDigits: 0 });

export function quantityDecimal(units: Decimal) {
  const raw = String(units).replace(/^-/, '').padStart(5, '0');
  const fraction = raw.slice(-4).replace(/0+$/, '');
  return (String(units).startsWith('-') ? '-' : '') + raw.slice(0, -4) + (fraction ? '.' + fraction : '');
}

export function quantity(units: Decimal) {
  const [whole, fraction] = quantityDecimal(units).split('.');
  return wholeUnits.format(Number(whole)) + (fraction ? '.' + fraction : '');
}
export const stockStatus = (status: string) => status === 'posted' ? 'confirmed' : status === 'awaiting_credit' ? 'awaiting supplier credit' : status;

export function MovementList({ movements, kinds }: { movements: PageList<Movement>; kinds: Kinds }) {
  if (!movements.data.length) return <p>No stock movements.</p>;
  return <>
    <div className="table-wrapper inventory-table"><table>
      <thead><tr><th>Movement</th><th>Item</th><th>Type</th><th>Date</th><th>Quantity</th><th>Status</th></tr></thead>
      <tbody>{movements.data.map(row => <tr key={row.id}>
        <td data-label="Movement"><Link href={'/inventory/movements/' + row.id}>{row.number}</Link></td>
        <td data-label="Item">{row.item_snapshot.sku} · {row.item_snapshot.name}</td>
        <td data-label="Type">{kinds[row.kind]}</td><td data-label="Date">{row.movement_date}</td>
        <td data-label="Quantity">{quantity(row.quantity_units)}</td><td data-label="Status"><StatusBadge value={stockStatus(row.status)} /></td>
      </tr>)}</tbody>
    </table></div>
    <Pagination p={movements} />
  </>;
}
