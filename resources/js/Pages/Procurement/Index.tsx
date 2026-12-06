import { useState } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { FinancialClassification, emptyClassification, type ClassificationOptions } from '@/Components/FinancialClassification';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Modal, Money, Pagination, StatusBadge, Title, generateUUID, minorToDecimal } from '@/Components/UI';
import { Minor, PageList, SharedProps } from '@/types';
import { Reference, Requisition, quantityLabel } from './Terms';
import '../../../css/business-workflows.css';
import '../../../css/stacked-tables.css';

type LineInput = { description: string; uom: string; quantity: string; unit_price: string; product_id: string; tax_code_id: string; account_id: string };
const emptyLine = (): LineInput => ({ description: '', uom: '', quantity: '1', unit_price: '', product_id: '', tax_code_id: '', account_id: '' });
type Amendment = { order: { id: number; number: string }; supplier: string; currency: string; exchange_rate: string; sha256: string;
  outstanding: { id: number; description: string; uom: string | null; unit_price: string; units: number; product_id: number | null;
    tax_code_id: number | null; account_id: number }[] };

export default function Procurement({ requests, suppliers, projects, products, accounts, taxCodes, currencies, matchingRequired, canConfigure, limits, dimensionOptions, amendment }: {
  dimensionOptions?: ClassificationOptions | null;
  amendment: Amendment | null;
  requests: PageList<Requisition>;
  suppliers: Reference[];
  projects: Reference[];
  products: Array<Reference & { sku: string; purchase_price_minor: Minor }>;
  accounts: Reference[];
  taxCodes: Reference[];
  currencies: string[];
  matchingRequired: boolean;
  canConfigure: boolean;
  limits: Array<Reference & { limit_minor: Minor | null }>;
}) {
  const { auth, company } = usePage<SharedProps>().props;
  const base = company?.base_currency || 'NGN';
  const canRequest = auth.permissions.includes('procurement.request');
  const canReview = auth.permissions.includes('procurement.approve');
  const [showRequest, setShowRequest] = useState(!!amendment);
  const [showSettings, setShowSettings] = useState(false);
  const prefilled = amendment?.outstanding.map(line => ({ description: line.description, uom: line.uom ?? '', quantity: quantityLabel(line.units),
    unit_price: line.unit_price, account_id: String(line.account_id), product_id: String(line.product_id ?? ''), tax_code_id: String(line.tax_code_id ?? '') })) ?? [];
  const request = useForm({ supplier_id: '', project_id: '', purpose: '', currency: amendment?.currency ?? base, exchange_rate: amendment?.exchange_rate ?? '1', ...emptyClassification,
    confirmed: false, lines: prefilled.length ? prefilled : [emptyLine()], idempotency_key: generateUUID(),
    amendment_reference: '', amendment_basis: amendment?.sha256 ?? '' });
  const policy = useForm({ required: matchingRequired, confirmed: false });
  const limit = useForm({ role_id: '', limit: '', confirmed: false });
  const updateLine = (index: number, values: Partial<LineInput>) => request.setData(data => ({
    ...data, confirmed: false, lines: data.lines.map((line, i) => i === index ? { ...line, ...values } : line),
  }));

  return <AppLayout>
    <Head title="Procurement" />
    <Title title="Procurement" sub="Submit requisitions, issue purchase orders, record deliveries and match supplier bills."
      actions={<div className="workflow-actions">
        {(canRequest || canReview) && <Link className="btn btn-secondary" href="/procurement/rfqs">Requests for quotation</Link>}
        <Link className="btn btn-secondary" href="/procurement/licenses">OEM licences</Link>
        {canConfigure && <button type="button" className="btn btn-secondary" onClick={() => {
          policy.setData({ required: matchingRequired, confirmed: false });
          setShowSettings(true);
        }}>Approval limits and policy</button>}
        {canRequest && <button type="button" className="btn btn-primary" onClick={() => setShowRequest(true)}>
          {amendment ? 'Open amendment form' : 'New requisition'}</button>}
        {amendment && <Link className="btn btn-secondary" href={`/procurement/orders/${amendment.order.id}`}>Back to original order</Link>}
      </div>} />
    <Card title="Purchase requisitions">
      <p>{matchingRequired ? 'Bills require a recorded purchase match before posting.' : 'The company-wide bill matching control is off.'}</p>
      {canReview && <p>Open a submitted requisition to review its supplier, items, charged accounts and gross value.</p>}
      {requests.data.length ? <>
        <div className="table-wrapper procurement-table"><table>
          <thead><tr><th>Requisition</th><th>Supplier</th><th>Date</th><th>Gross value</th><th>Status</th><th>Order</th></tr></thead>
          <tbody>{requests.data.map(row => <tr key={row.id}>
            <td data-label="Requisition"><Link href={`/procurement/requests/${row.id}`}>{row.number}</Link></td>
            <td data-label="Supplier">{row.supplier.name}</td><td data-label="Date">{row.requested_on}</td>
            <td data-label="Gross value"><Money amount={row.total_minor} currency={row.currency} /></td>
            <td data-label="Status"><StatusBadge value={row.status} /></td>
            <td data-label="Order">{row.order && <Link href={`/procurement/orders/${row.order.id}`}>{row.order.number}</Link>}</td>
          </tr>)}</tbody>
        </table></div>
        <Pagination p={requests} />
      </> : <p>No requisitions have been submitted.</p>}
    </Card>

    <Modal isOpen={showRequest} title={amendment ? `Amend purchase order ${amendment.order.number}` : 'New purchase requisition'}
      onClose={() => !request.processing && setShowRequest(false)}>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        request.post(amendment ? `/procurement/orders/${amendment.order.id}/amendments` : '/procurement/requests', { onSuccess: () => setShowRequest(false) });
      }}>
        <ErrorSummary errors={request.errors} />
        {amendment && <>
          <p>Supplier {amendment.supplier}. Include all quantities still to be delivered under the revised terms. Deliveries already recorded stay on {amendment.order.number}.</p>
          <label>Supplier amendment reference<input value={request.data.amendment_reference} required minLength={6} maxLength={160}
            onChange={e => request.setData(data => ({ ...data, amendment_reference: e.target.value, confirmed: false }))} /></label>
        </>}
        <div className="grid grid-cols-2">
          {!amendment && <>
          <label>Supplier<select value={request.data.supplier_id} onChange={e => request.setData('supplier_id', e.target.value)} required>
            <option value="">Choose a supplier</option>{suppliers.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select></label>
          <label>Project<select value={request.data.project_id} onChange={e => request.setData('project_id', e.target.value)}>
            <option value="">No project</option>{projects.map(p => <option key={p.id} value={p.id}>{p.code} · {p.name}</option>)}
          </select></label>
          </>}
          <label>Currency<select value={request.data.currency} onChange={e => request.setData(data => ({
            ...data, currency: e.target.value, exchange_rate: e.target.value === base ? '1' : '', confirmed: false,
            lines: data.lines.map(line => ({ ...line, unit_price: '' })),
          }))}>
            {[...new Set([request.data.currency, ...currencies])].map(currency => <option key={currency}>{currency}</option>)}
          </select></label>
          {request.data.currency !== base && <label>Quote exchange rate ({base} per {request.data.currency})
            <input inputMode="decimal" required value={request.data.exchange_rate} onChange={e => request.setData('exchange_rate', e.target.value)} />
          </label>}
        </div>
        <label>{amendment ? 'Reason for amendment' : 'Business purpose'}<textarea minLength={amendment ? 8 : undefined} maxLength={500} required
          value={request.data.purpose} onChange={e => request.setData('purpose', e.target.value)} /></label>
        {!amendment && <FinancialClassification options={dimensionOptions} value={request.data}
          select={(key, value) => request.setData(data => ({ ...data, [key]: value, confirmed: false }))} />}
        {request.data.lines.map((line, index) => <fieldset className="workflow-section" key={index}>
          <legend>Item {index + 1}</legend>
          {products.length > 0 && <label>Catalog item<select value={line.product_id} onChange={e => {
            const product = products.find(item => String(item.id) === e.target.value);
            updateLine(index, product ? { product_id: e.target.value, description: product.name,
              unit_price: request.data.currency === base ? minorToDecimal(product.purchase_price_minor) : '' }
              : { product_id: '' });
          }}><option value="">Enter a description</option>
            {!!line.product_id && !products.some(p => String(p.id) === line.product_id) && <option value={line.product_id}>Select an active catalog item</option>}
            {products.map(p => <option key={p.id} value={p.id}>{p.sku} · {p.name}</option>)}</select></label>}
          <label>Item or service description<input required maxLength={400} value={line.description} onChange={e => updateLine(index, { description: e.target.value })} /></label>
          <div className="grid grid-cols-2">
            <label>Quantity<input required inputMode="decimal" value={line.quantity} onChange={e => updateLine(index, { quantity: e.target.value })} /></label>
            <label>Unit of measure<input maxLength={24} value={line.uom} onChange={e => updateLine(index, { uom: e.target.value })} /></label>
            <label>Unit price ({request.data.currency})<input required inputMode="decimal" value={line.unit_price} onChange={e => updateLine(index, { unit_price: e.target.value })} /></label>
            <label>Purchase account<select required value={line.account_id} onChange={e => updateLine(index, { account_id: e.target.value })}>
              <option value="">Choose a detail account</option>
              {!!line.account_id && !accounts.some(a => String(a.id) === line.account_id) && <option value={line.account_id}>Select an active account</option>}
              {accounts.map(a => <option key={a.id} value={a.id}>{a.code} · {a.name}</option>)}
            </select></label>
            <label>Purchase tax code<select value={line.tax_code_id} onChange={e => updateLine(index, { tax_code_id: e.target.value })}>
              <option value="">No VAT</option>
              {!!line.tax_code_id && !taxCodes.some(t => String(t.id) === line.tax_code_id) && <option value={line.tax_code_id}>Select a current tax code</option>}
              {taxCodes.map(t => <option key={t.id} value={t.id}>{t.code} · {t.name}</option>)}
            </select></label>
          </div>
          {request.data.lines.length > 1 && <button className="btn btn-outline btn-sm" type="button" onClick={() =>
            request.setData(data => ({ ...data, lines: data.lines.filter((_, i) => index !== i), confirmed: false }))}>Remove item {index + 1}</button>}
        </fieldset>)}
        <button type="button" className="btn btn-secondary" disabled={request.data.lines.length >= 100}
          onClick={() => request.setData(data => ({ ...data, lines: [...data.lines, emptyLine()], confirmed: false }))}>Add item</button>
        <label className="inline-check"><input type="checkbox" checked={request.data.confirmed} onChange={e => request.setData('confirmed', e.target.checked)} />
          {amendment ? 'I checked the supplier reference and the full revised delivery scope.' : 'I checked the request against the supplier quote.'}</label>
        <div className="modal-footer">
          <button type="button" className="btn btn-secondary" onClick={() => setShowRequest(false)}>Close</button>
          <button type="submit" className="btn btn-primary" disabled={request.processing || !request.data.confirmed}>
            {amendment ? 'Submit amendment for approval' : 'Submit requisition'}</button>
        </div>
      </form>
    </Modal>
    <Modal isOpen={showSettings} title="Procurement settings" onClose={() => setShowSettings(false)}>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        policy.put('/procurement/policy', { onSuccess: () => policy.setData('confirmed', false) });
      }}>
        <ErrorSummary errors={policy.errors} />
        <label className="inline-check"><input type="checkbox" checked={policy.data.required} onChange={e => policy.setData(data => ({ ...data, required: e.target.checked, confirmed: false }))} /> Require three-way matching before posting unposted bills</label>
        <label className="inline-check"><input type="checkbox" checked={policy.data.confirmed} onChange={e => policy.setData('confirmed', e.target.checked)} /> Apply this policy to the company.</label>
        <button type="submit" className="btn btn-primary" disabled={policy.processing || !policy.data.confirmed}>Save matching policy</button>
      </form>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        if (limit.data.role_id) limit.put(`/procurement/limits/${limit.data.role_id}`, { onSuccess: () => limit.setData('confirmed', false) });
      }}>
        <ErrorSummary errors={limit.errors} />
        <label>Approval role<select required value={limit.data.role_id} onChange={e => {
          const row = limits.find(item => String(item.id) === e.target.value);
          limit.setData({ role_id: e.target.value, limit: row?.limit_minor == null ? '' : minorToDecimal(row.limit_minor), confirmed: false });
        }}><option value="">Choose a role</option>{limits.map(role => <option key={role.id} value={role.id}>{role.name}</option>)}</select></label>
        <label>Maximum gross value per requisition ({base})<input required inputMode="decimal" value={limit.data.limit} onChange={e => limit.setData(data => ({ ...data, limit: e.target.value, confirmed: false }))} /></label>
        <label className="inline-check"><input type="checkbox" checked={limit.data.confirmed} onChange={e => limit.setData('confirmed', e.target.checked)} /> I confirmed this role’s approval limit.</label>
        <button type="submit" className="btn btn-primary" disabled={limit.processing || !limit.data.confirmed}>Save approval limit</button>
      </form>
    </Modal>
  </AppLayout>;
}
