import { useState } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import { FinancialClassification, emptyClassification, type ClassificationOptions } from '@/Components/FinancialClassification';
import { Card, ErrorSummary, Modal, Pagination, Title, generateUUID } from '@/Components/UI';
import AppLayout from '@/Layouts/AppLayout';
import type { PageList } from '@/types';
import type { Reference } from './Terms';
import '../../../css/business-workflows.css';
import '../../../css/stacked-tables.css';

export const rfqStatus: Record<string, string> = { open: 'Collecting quotes', selected: 'Quote selected', requisition: 'Requisition submitted' };

type ScopeInput = { description: string; quantity: string; uom: string; product_id: string; account_id: string };
const emptyLine = (): ScopeInput => ({ description: '', quantity: '1', uom: '', product_id: '', account_id: '' });

export default function RfqIndex({ rfqs, canRequest, today, products, projects, accounts, dimensionOptions }: {
  rfqs: PageList<{ id: number; number: string; purpose: string; status: string; quotes_count: number; responses_due_on: string | null }>;
  canRequest: boolean; today: string; products: Array<Reference & { sku: string }>; projects: Reference[]; accounts: Reference[];
  dimensionOptions?: ClassificationOptions | null;
}) {
  const [creating, setCreating] = useState(false);
  const form = useForm({ purpose: '', project_id: '', responses_due_on: '', ...emptyClassification,
    lines: [emptyLine()], idempotency_key: generateUUID() });
  const updateLine = (index: number, patch: Partial<ScopeInput>) => form.setData(data => ({
    ...data, lines: data.lines.map((line, i) => i === index ? { ...line, ...patch } : line),
  }));

  return <AppLayout>
    <Head title="Requests for quotation" />
    <Title title="Requests for quotation" sub="Collect supplier prices against a shared purchase scope."
      actions={<div className="workflow-actions">
        <Link className="btn btn-secondary" href="/procurement">Procurement</Link>
        {canRequest && <button type="button" className="btn btn-primary" onClick={() => setCreating(true)}>New RFQ</button>}
      </div>} />
    <Card>
      {rfqs.data.length ? <>
        <div className="table-wrapper procurement-table"><table>
          <thead><tr><th>RFQ</th><th>Purpose</th><th>Responses due</th><th>Quotes</th><th>Status</th></tr></thead>
          <tbody>{rfqs.data.map(row => <tr key={row.id}>
            <td data-label="RFQ"><Link href={`/procurement/rfqs/${row.id}`}>{row.number}</Link></td>
            <td data-label="Purpose">{row.purpose}</td>
            <td data-label="Responses due">{row.responses_due_on ?? 'Open deadline'}</td>
            <td data-label="Quotes">{row.quotes_count}</td>
            <td data-label="Status">{rfqStatus[row.status]}</td>
          </tr>)}</tbody>
        </table></div>
        <Pagination p={rfqs} />
      </> : <p>No requests for quotation yet.</p>}
    </Card>

    <Modal isOpen={creating} title="New request for quotation" onClose={() => !form.processing && setCreating(false)}>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        form.post('/procurement/rfqs');
      }}>
        <ErrorSummary errors={form.errors} />
        <label>Purchase purpose<textarea required maxLength={500} value={form.data.purpose} onChange={e => form.setData('purpose', e.target.value)} /></label>
        <div className="workflow-grid">
          <label>Responses due<input type="date" min={today} value={form.data.responses_due_on} onChange={e => form.setData('responses_due_on', e.target.value)} /></label>
          {projects.length > 0 && <label>Project<select value={form.data.project_id} onChange={e => form.setData('project_id', e.target.value)}>
            <option value="">No project</option>{projects.map(project => <option key={project.id} value={project.id}>{project.code} · {project.name}</option>)}
          </select></label>}
        </div>
        <FinancialClassification options={dimensionOptions} value={form.data} select={(key, value) => form.setData(key, value)} />
        {form.data.lines.map((line, i) => <fieldset className="workflow-section" key={i}>
          <legend>Item {i + 1}</legend>
          {products.length > 0 && <label>Catalog item<select value={line.product_id} onChange={e => {
            const product = products.find(entry => String(entry.id) === e.target.value);
            updateLine(i, { product_id: e.target.value, ...(product ? { description: product.name } : {}) });
          }}>
            <option value="">Enter a description</option>{products.map(product => <option key={product.id} value={product.id}>{product.sku} · {product.name}</option>)}
          </select></label>}
          <label>Item or service description<input value={line.description} maxLength={400} required onChange={e => updateLine(i, { description: e.target.value })} /></label>
          <div className="workflow-grid">
            <label>Quantity<input inputMode="decimal" required value={line.quantity} onChange={e => updateLine(i, { quantity: e.target.value })} /></label>
            <label>Unit of measure<input maxLength={24} value={line.uom} onChange={e => updateLine(i, { uom: e.target.value })} /></label>
            <label>Purchase account<select required value={line.account_id} onChange={e => updateLine(i, { account_id: e.target.value })}>
              <option value="">Choose a detail account</option>{accounts.map(account => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}
            </select></label>
          </div>
          {form.data.lines.length > 1 && <button type="button" className="btn btn-secondary btn-sm" onClick={() =>
            form.setData('lines', form.data.lines.filter((_, index) => index !== i))}>Remove item {i + 1}</button>}
        </fieldset>)}
        <div className="workflow-actions">
          <button type="button" className="btn btn-secondary" disabled={form.data.lines.length >= 100}
            onClick={() => form.setData('lines', [...form.data.lines, emptyLine()])}>Add item</button>
          <button type="submit" className="btn btn-primary" disabled={form.processing}>Open RFQ</button>
        </div>
      </form>
    </Modal>
  </AppLayout>;
}
