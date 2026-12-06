import { useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, Title } from '@/Components/UI';
import { Minor, PageList, SharedProps } from '@/types';
import { quantity, quantityDecimal } from './Shared';

const accountFields = {
  inventory_account_id: 'Inventory control',
  receipts_account_id: 'Goods received and not invoiced',
  dispatched_account_id: 'Goods awaiting sale',
  cost_of_sales_account_id: 'Cost of sales',
  variance_account_id: 'Stock adjustments and supplier variances',
};
type AccountKey = keyof typeof accountFields;
type Account = { id: number; code: string; name: string; type: string; subtype: string };
type StockRow = { id: number; sku: string; name: string; quantity_units: number; value_minor: Minor; gross_minor: Minor; allowance_minor: Minor; specific_costing: boolean };
type Opening = { product_id: number; quantity: string; amount: string; received_on: string; serial_number: string };
type OpeningItem = Pick<StockRow, 'id' | 'sku' | 'name' | 'quantity_units'> & { track_serials: boolean; serials: string[] };
type Reconciliation = { label: string; account_id: number; expected_minor: Minor; ledger_minor: Minor; difference_minor: Minor };

const eligibility: Record<AccountKey, (account: Account) => boolean> = {
  inventory_account_id: account => account.type === 'asset' && account.subtype === 'inventory',
  receipts_account_id: account => account.type === 'liability' && !['payable', 'tax', 'deposit'].includes(account.subtype),
  dispatched_account_id: account => account.type === 'asset' && !['inventory', 'receivable', 'tax', 'cash', 'bank', 'fixed_asset'].includes(account.subtype),
  cost_of_sales_account_id: account => account.type === 'cost_of_sales',
  variance_account_id: account => ['cost_of_sales', 'expense'].includes(account.type),
};

export default function InventoryAccounting({ policy, canActivate, canIdentify, methods, accounts, opening, today, asOf, valuation, reconciliation }: {
  policy: { method: string; effective_on: string; reference: string } | null; canActivate: boolean; canIdentify: boolean; methods: Record<string, string>;
  accounts: Account[]; opening: OpeningItem[]; today: string; asOf: string;
  valuation: PageList<StockRow> | []; reconciliation: Reconciliation[];
}) {
  const { company } = usePage<SharedProps>().props;
  const currency = company?.base_currency || 'NGN';
  const [date, setDate] = useState(asOf);
  const form = useForm({
    method: '', inventory_account_id: String(accounts.find(account => account.code === '1200')?.id || ''),
    receipts_account_id: '', dispatched_account_id: '',
    cost_of_sales_account_id: String(accounts.find(account => account.code === '5000')?.id || ''),
    variance_account_id: '', reference: '', confirmed: false,
    identified_products: [] as number[],
    opening_lines: opening.map(item => ({ product_id: item.id, quantity: quantityDecimal(item.quantity_units), amount: '', received_on: '', serial_number: '' })),
  });
  const identification = useForm({ sku: '', reference: '', confirmed: false });
  const changeLine = (index: number, patch: Partial<Opening>) => form.setData(data => ({
    ...data, confirmed: false, opening_lines: data.opening_lines.map((row, i) => index === i ? { ...row, ...patch } : row),
  }));
  const identifyOpening = (item: OpeningItem, checked: boolean) => {
    const rows = checked ? item.serials.map(serial => ({
      product_id: item.id, quantity: '1', amount: '', received_on: '', serial_number: serial,
    })) : [{ product_id: item.id, quantity: quantityDecimal(item.quantity_units), amount: '', received_on: '', serial_number: '' }];
    form.setData(data => ({
      ...data, confirmed: false,
      identified_products: checked ? [...data.identified_products, item.id] : data.identified_products.filter(id => id !== item.id),
      opening_lines: [...data.opening_lines.filter(line => line.product_id !== item.id), ...rows],
    }));
  };

  return <AppLayout>
    <Head title="Stock accounting" />
    <Title title="Stock accounting" sub={policy ? (methods[policy.method] + ' · Active from ' + policy.effective_on) : 'Physical stock tracking is active independently of accounting setup.'}
      actions={<div className="workflow-actions"><Link href="/inventory" className="btn btn-secondary">Inventory</Link>
        {policy && <Link href="/inventory/accounting/nrv" className="btn btn-secondary">Net realisable value</Link>}</div>} />
    {canActivate && <Card title="Reconcile and activate opening stock">
      <p>Enter the Finance-approved opening values. Confirm older receipts are fully counted and billed.</p>
      <form className="workflow-form workflow-section" onSubmit={event => { event.preventDefault(); form.post('/inventory/accounting'); }}>
        <ErrorSummary errors={form.errors} />
        <label>Cost formula<select required value={form.data.method} onChange={e => form.setData(data => ({ ...data, method: e.target.value, confirmed: false }))}>
          <option value="">Choose the approved formula</option>
          {Object.entries(methods).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
        </select></label>
        <div className="workflow-grid">
          {Object.entries(accountFields).map(([key, label]) => {
            const field = key as AccountKey;
            return <label key={key}>{label}<select required value={form.data[field]} onChange={e => form.setData(data => ({ ...data, [field]: e.target.value, confirmed: false }))}>
              <option value="">Choose account</option>
              {accounts.filter(eligibility[field]).map(account => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}
            </select></label>;
          })}
        </div>
        {opening.map(item => {
          const individuallyCosted = form.data.identified_products.includes(item.id);
          return <fieldset className="workflow-section" key={item.id}>
          <legend>{item.sku} · {item.name}</legend>
          <p>{quantity(item.quantity_units)} confirmed units across warehouses</p>
          {item.track_serials && item.serials.length > 0 && <label>
            <input type="checkbox" checked={individuallyCosted} onChange={event => identifyOpening(item, event.target.checked)} />
            {' '}Use individual costs for this SKU</label>}
          {form.data.opening_lines.map((row, index) => row.product_id === item.id && <div className="workflow-row" key={index}>
            {individuallyCosted && <strong>{row.serial_number}</strong>}
            <div className="workflow-grid">
              {!individuallyCosted && <label>Lot quantity<input inputMode="decimal" required value={row.quantity} onChange={e => changeLine(index, { quantity: e.target.value })} /></label>}
              <label>{individuallyCosted ? 'Individual cost' : 'Lot value'} in {currency}<input inputMode="decimal" required value={row.amount} onChange={e => changeLine(index, { amount: e.target.value })} /></label>
              <label>Acquired on<input type="date" max={today} required value={row.received_on} onChange={e => changeLine(index, { received_on: e.target.value })} /></label>
            </div>
            {!individuallyCosted && form.data.opening_lines.filter(other => other.product_id === item.id).length > 1 &&
              <button type="button" className="btn btn-secondary" onClick={() => form.setData(data => ({ ...data, confirmed: false,
                opening_lines: data.opening_lines.filter((_, rowIndex) => index !== rowIndex),
              }))}>Remove lot</button>}
          </div>)}
          {!individuallyCosted && <button className="btn btn-secondary" type="button" onClick={() => form.setData(data => ({ ...data, confirmed: false,
            opening_lines: [...data.opening_lines, { product_id: item.id, quantity: '', amount: '', received_on: '', serial_number: '' }],
          }))}>Add opening lot</button>}
        </fieldset>;
        })}
        {!opening.length && <p>The inventory control account must have a zero balance when there is no opening stock.</p>}
        <label>Finance approval and stock-count reference<input required minLength={8} maxLength={240} value={form.data.reference}
          onChange={e => form.setData(data => ({ ...data, reference: e.target.value, confirmed: false }))} /></label>
        <label><input type="checkbox" checked={form.data.confirmed} onChange={e => form.setData('confirmed', e.target.checked)} />
          I approve the formula for interchangeable SKUs, any individual costs, the account mappings and the reconciled opening stock. Apply this policy from today.</label>
        <button className="btn btn-primary" type="submit" disabled={!form.data.confirmed || form.processing}>Activate stock accounting</button>
      </form>
    </Card>}
    {!policy && !canActivate && <Card title="Accounting setup"><p>An authorized Finance owner can reconcile and activate this company’s opening balance.</p></Card>}
    {canIdentify && <Card title="Individual costing for a new SKU">
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        identification.post('/inventory/accounting/identified-products', { onSuccess: () => identification.reset() });
      }}>
        <ErrorSummary errors={identification.errors} />
        <label>Serial-tracked SKU<input required maxLength={80} value={identification.data.sku}
          onChange={event => identification.setData(data => ({ ...data, sku: event.target.value, confirmed: false }))} /></label>
        <label>Finance approval reference<input required minLength={8} maxLength={240} value={identification.data.reference}
          onChange={event => identification.setData(data => ({ ...data, reference: event.target.value, confirmed: false }))} /></label>
        <label><input type="checkbox" checked={identification.data.confirmed} onChange={event => identification.setData('confirmed', event.target.checked)} />
          {' '}Use individual costs before the first valuation of this SKU.</label>
        <button className="btn btn-primary" disabled={identification.processing || !identification.data.confirmed}>Enable individual costing</button>
      </form>
    </Card>}
    {policy && <>
      <Card title="Inventory reconciliation">
        <p>Finance approval reference {policy.reference}</p>
        <form className="workflow-form workflow-section" onSubmit={event => { event.preventDefault(); router.get('/inventory/accounting', { as_of: date }); }}>
          <label>As of<input type="date" required min={policy.effective_on} max={today} value={date} onChange={e => setDate(e.target.value)} /></label>
          <div className="workflow-actions"><button className="btn btn-secondary" type="submit">View reconciliation</button></div>
        </form>
        <div className="table-wrapper inventory-table"><table>
          <thead><tr><th>Control account</th><th>Stock records</th><th>Posted ledger</th><th>Difference</th></tr></thead>
          <tbody>{reconciliation.map(row => <tr key={row.account_id}>
            <td data-label="Control account">{row.label}</td>
            <td data-label="Stock records"><Money currency={currency} amount={row.expected_minor} /></td>
            <td data-label="Posted ledger"><Money currency={currency} amount={row.ledger_minor} /></td>
            <td data-label="Difference"><Money currency={currency} amount={row.difference_minor} /></td>
          </tr>)}</tbody>
        </table></div>
      </Card>
      {!Array.isArray(valuation) && <Card title="Inventory valuation by SKU">
        {valuation.data.length ? <>
          <div className="table-wrapper inventory-table"><table>
            <thead><tr><th>SKU and item</th><th>Valued quantity</th><th>Gross cost</th><th>Write-down</th><th>Carrying value</th></tr></thead>
            <tbody>{valuation.data.map(row => <tr key={row.id}>
              <td data-label="SKU and item"><Link href={'/inventory/products/' + row.id}>{row.sku} · {row.name}</Link>
                {row.specific_costing && <div>Individual costs</div>}
                {row.quantity_units > 0 && <div><Link href={'/inventory/accounting/nrv?product=' + row.id}>NRV assessment</Link></div>}</td>
              <td data-label="Valued quantity">{quantity(row.quantity_units)}</td>
              <td data-label="Gross cost"><Money currency={currency} amount={row.gross_minor} /></td>
              <td data-label="Write-down"><Money currency={currency} amount={row.allowance_minor} /></td>
              <td data-label="Carrying value"><Money currency={currency} amount={row.value_minor} /></td>
            </tr>)}</tbody>
          </table></div>
          <Pagination p={valuation} />
        </> : <p>No valued stock is on hand for this date.</p>}
      </Card>}
    </>}
  </AppLayout>;
}
