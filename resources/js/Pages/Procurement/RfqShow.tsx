import { useState } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { RecordedClassification, type ClassificationLabels } from '@/Components/FinancialClassification';
import { AttachmentSection, Card, ErrorSummary, Modal, Money, Title, generateUUID } from '@/Components/UI';
import AppLayout from '@/Layouts/AppLayout';
import type { Attachment, Minor, SharedProps } from '@/types';
import type { Reference } from './Terms';
import { rfqStatus } from './RfqIndex';
import '../../../css/business-workflows.css';
import '../../../css/stacked-tables.css';

type ScopeLine = { id: number; description: string; quantity: string; uom: string | null };
type Quote = {
  id: number; supplier: Reference; reference: string; quoted_on: string; valid_until: string | null; delivery_on: string | null;
  currency: string; exchange_rate: string; total_minor: Minor; base_total_minor: Minor; terms: string | null;
  expired: boolean; superseded: boolean; canSelect: boolean; canAttach: boolean; attachments: Attachment[];
  lines: Array<{ procurement_rfq_line_id: number; unit_price_minor: Minor; tax_rate: string }>;
};

export default function RfqShow({ rfq, lines, quotes, classification, today, canRecord, canReopen, canSubmit, requisition, suppliers, taxCodes, currencies }: {
  rfq: { id: number; number: string; purpose: string; status: string; requested_on: string; responses_due_on: string | null;
    selected_quote_id: number | null; selected_at: string | null; selection_reason: string | null };
  lines: ScopeLine[]; quotes: Quote[]; classification?: ClassificationLabels;
  today: string; canRecord: boolean; canReopen: boolean; canSubmit: boolean; requisition: Reference & { number: string } | null;
  suppliers: Reference[]; taxCodes: Reference[]; currencies: string[];
}) {
  const baseCurrency = usePage<SharedProps>().props.company?.base_currency || 'NGN';
  const url = `/procurement/rfqs/${rfq.id}`;
  const [recording, setRecording] = useState(false);
  const [action, setAction] = useState<'selection' | 'reopen' | 'requisition' | null>(null);
  const [details, setDetails] = useState<number | null>(null);
  const newQuote = () => ({ supplier_id: '', reference: '', currency: baseCurrency, exchange_rate: '1', quoted_on: today, valid_until: '',
    delivery_on: '', terms: '', lines: lines.map(line => ({ line_id: line.id, unit_price: '', tax_code_id: '' })), idempotency_key: generateUUID() });
  const entry = useForm(newQuote());
  const decision = useForm({ quote_id: 0, reason: '', confirmed: false, idempotency_key: generateUUID() });
  const selected = quotes.find(quote => quote.id === rfq.selected_quote_id);
  const pending = quotes.find(quote => quote.id === decision.data.quote_id);
  const expanded = quotes.find(quote => quote.id === details);
  const prompt = (next: NonNullable<typeof action>, quoteId = 0) => {
    decision.clearErrors();
    decision.setData({ quote_id: quoteId, reason: '', confirmed: false, idempotency_key: generateUUID() });
    setAction(next);
  };

  return <AppLayout>
    <Head title={rfq.number} />
    <Title title={rfq.number} sub={rfqStatus[rfq.status]} actions={<div className="workflow-actions">
      <Link className="btn btn-secondary" href="/procurement/rfqs">Requests for quotation</Link>
      <a className="btn btn-secondary" href={url + '/scope'} target="_blank" rel="noopener noreferrer">Printable supplier scope</a>
      {canRecord && <button type="button" className="btn btn-primary" onClick={() => setRecording(true)}>Record supplier quote</button>}
    </div>} />
    <Card title="Purchase scope">
      <p>{rfq.purpose}</p>
      <p>Opened {rfq.requested_on}{rfq.responses_due_on && ` · Responses due ${rfq.responses_due_on}`}</p>
      <RecordedClassification labels={classification} />
      <div className="table-wrapper procurement-table"><table>
        <thead><tr><th>Item or service</th><th>Quantity</th></tr></thead>
        <tbody>{lines.map(line => <tr key={line.id}>
          <td data-label="Item or service">{line.description}</td><td data-label="Quantity">{trimQuantity(line.quantity)} {line.uom}</td>
        </tr>)}</tbody>
      </table></div>
    </Card>
    <Card title="Compare supplier quotes">
      {quotes.length ? <div className="table-wrapper procurement-table"><table>
        <thead><tr><th>Supplier quote</th><th>Quoted total</th><th>Total in {baseCurrency}</th><th>Valid until</th><th>Delivery</th><th>Actions</th></tr></thead>
        <tbody>{quotes.map(quote => <tr key={quote.id}>
          <td data-label="Supplier quote"><strong>{quote.supplier.name}</strong><br />{quote.reference}
            {quote.superseded && <div>Superseded</div>}{quote.expired && <div>Expired</div>}{quote.id === rfq.selected_quote_id && <div>Selected</div>}
          </td>
          <td data-label="Quoted total"><Money amount={quote.total_minor} currency={quote.currency} /></td>
          <td data-label={`Total in ${baseCurrency}`}><Money amount={quote.base_total_minor} currency={baseCurrency} /></td>
          <td data-label="Valid until">{quote.valid_until ?? 'Unspecified'}</td>
          <td data-label="Delivery">{quote.delivery_on ?? 'Unspecified'}</td>
          <td data-label="Actions"><div className="workflow-actions">
            <button type="button" className="btn btn-secondary btn-sm" onClick={() => setDetails(quote.id)} aria-label={`Details for ${quote.reference}`}>Details</button>
            {quote.canSelect && <button type="button" className="btn btn-primary btn-sm" onClick={() => prompt('selection', quote.id)}
              aria-label={`Select ${quote.reference}`}>Select</button>}
          </div></td>
        </tr>)}</tbody>
      </table></div> : <p>Record the prices and terms suppliers provide for this scope.</p>}
      {rfq.status === 'open' && quotes.length > 0 && !quotes.some(quote => quote.canSelect) && <p>A separate approver selects an eligible quote.</p>}
    </Card>
    {selected && <Card title="Supplier selection">
      <p><strong>{selected.supplier.name} · {selected.reference}</strong></p>
      <p>{rfq.selection_reason}</p>
      {rfq.selected_at && <p>Selected on {rfq.selected_at.slice(0, 10)}</p>}
      {rfq.status === 'selected' && selected.expired && <p>The selection has expired. Ask an approver to reopen the RFQ for updated terms.</p>}
      {requisition && <Link href={`/procurement/requests/${requisition.id}`}>View requisition {requisition.number}</Link>}
      <div className="workflow-actions">
        {canReopen && <button type="button" className="btn btn-secondary" onClick={() => prompt('reopen')}>Reopen RFQ</button>}
        {canSubmit && <button type="button" className="btn btn-primary" onClick={() => prompt('requisition')}>Submit purchase requisition</button>}
      </div>
    </Card>}

    <Modal title="Record supplier quote" isOpen={recording} onClose={() => !entry.processing && setRecording(false)}>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        entry.post(url + '/quotes', { preserveScroll: true, onSuccess: () => { entry.setData(newQuote()); setRecording(false); } });
      }}>
        <ErrorSummary errors={entry.errors} />
        <div className="workflow-grid">
          <label>Supplier<select value={entry.data.supplier_id} required onChange={e => entry.setData('supplier_id', e.target.value)}>
            <option value="">Choose a supplier</option>{suppliers.map(supplier => <option key={supplier.id} value={supplier.id}>{supplier.name}</option>)}
          </select></label>
          <label>Supplier quote reference<input required maxLength={160} value={entry.data.reference} onChange={e => entry.setData('reference', e.target.value)} /></label>
          <label>Quote date<input type="date" required max={today} value={entry.data.quoted_on} onChange={e => entry.setData('quoted_on', e.target.value)} /></label>
          <label>Valid until<input type="date" min={entry.data.quoted_on} value={entry.data.valid_until} onChange={e => entry.setData('valid_until', e.target.value)} /></label>
          <label>Expected delivery<input type="date" min={entry.data.quoted_on} value={entry.data.delivery_on} onChange={e => entry.setData('delivery_on', e.target.value)} /></label>
          <label>Currency<select value={entry.data.currency} onChange={e => {
            const currency = e.target.value;
            entry.setData(data => ({ ...data, currency, exchange_rate: currency === baseCurrency ? '1' : '',
              lines: data.lines.map(line => ({ ...line, unit_price: '' })) }));
          }}>
            {currencies.map(currency => <option key={currency}>{currency}</option>)}
          </select></label>
          {entry.data.currency !== baseCurrency && <label>Comparison rate ({baseCurrency} per {entry.data.currency})
            <input required inputMode="decimal" value={entry.data.exchange_rate} onChange={e => entry.setData('exchange_rate', e.target.value)} />
          </label>}
        </div>
        {lines.map((line, index) => <fieldset className="workflow-section" key={line.id}>
          <legend>{line.description} · {trimQuantity(line.quantity)} {line.uom}</legend>
          <div className="workflow-grid">
            <label>Unit price ({entry.data.currency})<input required inputMode="decimal" value={entry.data.lines[index]?.unit_price ?? ''}
              onChange={e => entry.setData('lines', entry.data.lines.map(rate => rate.line_id === line.id ? { ...rate, unit_price: e.target.value } : rate))} /></label>
            <label>Purchase tax code<select value={entry.data.lines[index]?.tax_code_id ?? ''}
              onChange={e => entry.setData('lines', entry.data.lines.map(rate => rate.line_id === line.id ? { ...rate, tax_code_id: e.target.value } : rate))}>
              <option value="">No tax</option>{taxCodes.map(tax => <option key={tax.id} value={tax.id}>{tax.code} · {tax.name}</option>)}
            </select></label>
          </div>
        </fieldset>)}
        <label>Supplier terms<textarea maxLength={1000} value={entry.data.terms} onChange={e => entry.setData('terms', e.target.value)} /></label>
        <button type="submit" className="btn btn-primary" disabled={entry.processing}>Save supplier quote</button>
      </form>
    </Modal>

    <Modal title={expanded ? `${expanded.supplier.name} · ${expanded.reference}` : 'Quote details'} isOpen={Boolean(expanded)} onClose={() => setDetails(null)}>
      {expanded && <>
        <p>Quoted on {expanded.quoted_on}</p>
        {expanded.currency !== baseCurrency && <p>Comparison rate {expanded.exchange_rate} {baseCurrency} per {expanded.currency}</p>}
        {expanded.terms && <p>{expanded.terms}</p>}
        <div className="table-wrapper procurement-table"><table>
          <thead><tr><th>Item or service</th><th>Unit price</th><th>Tax rate</th></tr></thead>
          <tbody>{expanded.lines.map(price => <tr key={price.procurement_rfq_line_id}>
            <td data-label="Item or service">{lines.find(line => line.id === price.procurement_rfq_line_id)?.description}</td>
            <td data-label="Unit price"><Money amount={price.unit_price_minor} currency={expanded.currency} /></td>
            <td data-label="Tax rate">{(Number(price.tax_rate) * 100).toLocaleString(undefined, { maximumFractionDigits: 4 })}%</td>
          </tr>)}</tbody>
        </table></div>
        <AttachmentSection key={expanded.id} type="procurement-quotes" id={expanded.id} canUpload={expanded.canAttach} attachments={expanded.attachments} />
      </>}
    </Modal>

    <Modal isOpen={Boolean(action)} title={action === 'selection' ? 'Select supplier quote' : action === 'reopen' ? 'Reopen RFQ' : 'Submit purchase requisition'}
      onClose={() => !decision.processing && setAction(null)}>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        if (action) decision.post(url + '/' + action, { preserveScroll: true, onSuccess: () => setAction(null) });
      }}>
        <ErrorSummary errors={decision.errors} />
        {action === 'selection' && pending && <p>{pending.supplier.name} · {pending.reference} · <Money amount={pending.base_total_minor} currency={baseCurrency} /></p>}
        {action === 'requisition' ? <p>The requisition will use the selected supplier’s terms and enter the independent approval queue.</p>
          : <label>{action === 'reopen' ? 'Reason for reopening' : 'Selection reason'}
            <textarea required minLength={8} maxLength={500} value={decision.data.reason} onChange={e => decision.setData('reason', e.target.value)} />
          </label>}
        <label className="inline-check"><input type="checkbox" checked={decision.data.confirmed} onChange={e => decision.setData('confirmed', e.target.checked)} />
          {action === 'selection' ? 'I reviewed this supplier’s scope, pricing and terms.' : action === 'reopen' ? 'I confirm reopening for supplier quotes.' : 'I confirm submission for approval.'}
        </label>
        <button type="submit" className="btn btn-primary" disabled={decision.processing || !decision.data.confirmed}>
          {action === 'selection' ? 'Confirm selection' : action === 'reopen' ? 'Confirm reopening' : 'Submit for approval'}
        </button>
      </form>
    </Modal>
  </AppLayout>;
}

function trimQuantity(quantity: string) {
  return quantity.replace(/(\.\d*?[1-9])0+$|\.0+$/, '$1');
}
