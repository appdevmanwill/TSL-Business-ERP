import { Money, StatusBadge } from '@/Components/UI';
import { RecordedClassification, type ClassificationLabels } from '@/Components/FinancialClassification';
import { Minor } from '@/types';
import '../../../css/stacked-tables.css';

export type Reference = { id: number; name: string; code?: string };
export type OrderRef = { id: number; number: string };
export type RequestLine = {
  id: number;
  description: string;
  uom: string | null;
  quantity_units: number;
  unit_price_minor: Minor;
  tax_rate: string;
  account: Reference | null;
};
export type Requisition = {
  classification?: ClassificationLabels;
  id: number;
  number: string;
  requested_on: string;
  purpose: string;
  supplier: Reference;
  currency: string;
  exchange_rate: string;
  total_minor: Minor;
  base_total_minor: Minor;
  status: string;
  amendment_reference?: string | null;
  reviewed_at: string | null;
  review_note: string | null;
  withdrawal_reason: string | null;
  review_limit_minor: Minor | null;
  lines: RequestLine[];
  order: OrderRef | null;
};

export function quantityLabel(units: number | string): string {
  const digits = String(units).padStart(5, '0');
  return `${digits.slice(0, -4)}.${digits.slice(-4)}`.replace(/\.?0+$/, '');
}

export function Terms({ requisition, baseCurrency, received }: {
  requisition: Requisition;
  baseCurrency: string;
  received?: Record<string, number | string>;
}) {
  return <>
    <p>{requisition.supplier.name} · {requisition.requested_on} <StatusBadge value={requisition.status} /></p>
    <p>{requisition.purpose}</p>
    <RecordedClassification labels={requisition.classification} />
    <div className="table-wrapper procurement-table"><table>
      <thead><tr><th>Item or service</th><th>Ordered quantity</th>{received && <th>Received</th>}
        <th>Unit price</th><th>VAT rate</th><th>Detail account</th></tr></thead>
      <tbody>{requisition.lines.map(line => <tr key={line.id}>
        <td data-label="Item or service">{line.description}</td><td data-label="Ordered quantity">{quantityLabel(line.quantity_units)} {line.uom}</td>
        {received && <td data-label="Received">{quantityLabel(received[line.id] || 0)}</td>}
        <td data-label="Unit price"><Money amount={line.unit_price_minor} currency={requisition.currency} /></td>
        <td data-label="VAT rate">{Number(line.tax_rate) * 100}%</td><td data-label="Detail account">{line.account?.code} {line.account?.name}</td>
      </tr>)}</tbody>
    </table></div>
    <p>Gross value <Money amount={requisition.total_minor} currency={requisition.currency} />.
      {' '}Functional value at request <Money amount={requisition.base_total_minor} currency={baseCurrency} />.</p>
    {requisition.review_limit_minor !== null && <p>Approved against limit <Money amount={requisition.review_limit_minor} currency={baseCurrency} />.</p>}
    {requisition.review_note && <p>Review note {requisition.review_note}</p>}
    {requisition.withdrawal_reason && <p>Withdrawal reason {requisition.withdrawal_reason}</p>}
  </>;
}
