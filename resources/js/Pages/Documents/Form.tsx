import { companyToday } from '@/calendar';
import React, { useState, useMemo } from 'react';
import { Head, useForm, usePage, Link } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
  Title,
  Card,
  Money,
  ErrorSummary,
  FieldError,
  generateUUID,
  minorToDecimal,
} from '@/Components/UI';
import {
  Contact,
  Account,
  TaxCode,
  Project,
  BusinessDocument,
  DocType,
  SharedProps,
  ALLOWED_CURRENCIES,
  DocumentLine,
} from '@/types';
import { Plus, Trash2, ArrowLeft, AlertCircle } from 'lucide-react';

interface DocumentsFormProps {
  type: DocType;
  contacts: Contact[];
  projects: Project[];
  accounts: Account[];
  taxCodes: TaxCode[];
  sourceDocuments: SourceDocument[];
  preselectedSourceId: number | null;
}

type SourceDocument = Omit<BusinessDocument, 'lines'> & {
  lines?: (DocumentLine & { resolved_account_id?: number | null })[];
  credit_context?: {
    provenance_available: boolean;
    remaining_tax_minor: number;
    remaining_accounts: { account_id: number; account_name: string; active: boolean; remaining_subtotal_minor: number }[];
  };
};

export default function DocumentsForm({
  type,
  contacts = [],
  projects = [],
  accounts = [],
  taxCodes = [],
  sourceDocuments = [],
  preselectedSourceId,
}: DocumentsFormProps) {
  const { company, auth } = usePage<SharedProps>().props;
  const canCreate = auth.permissions.includes('documents.create');
  const baseCurrency = company?.base_currency || 'NGN';

  const initialSource = sourceDocuments.find(
    s => String(s.id) === String(preselectedSourceId)
  );

  const [idempotencyKey] = useState(() => generateUUID());

  const form = useForm({
    contact_id: initialSource?.contact_id ? String(initialSource.contact_id) : '',
    source_document_id: initialSource ? String(initialSource.id) : '',
    project_id: initialSource?.project_id ? String(initialSource.project_id) : '',
    issue_date: companyToday(company?.timezone),
    due_date: '',
    currency: initialSource?.currency || baseCurrency,
    exchange_rate: initialSource?.exchange_rate ? String(initialSource.exchange_rate) : '1.00000000',
    reference: '',
    notes: '',
    terms: '',
    idempotency_key: idempotencyKey,
    lines: [
      {
        description: '',
        account_id: '',
        quantity: '1',
        unit_price: '0.00',
        tax_code_id: '',
        discount_rate: '0',
        uom: '',
        brand: '',
      },
    ],
  });

  const handleSourceChange = (srcId: string) => {
    form.setData('source_document_id', srcId);
    if (!srcId) return;
    const doc = sourceDocuments.find(d => String(d.id) === String(srcId));
    if (doc) {
      form.setData('contact_id', doc.contact_id ? String(doc.contact_id) : '');
      if (doc.currency) form.setData('currency', doc.currency);
      if (doc.exchange_rate) form.setData('exchange_rate', String(doc.exchange_rate));
      form.setData('project_id', doc.project_id ? String(doc.project_id) : '');
      form.setData('lines', [{ description: '', account_id: '', quantity: '1', unit_price: '0.00', tax_code_id: '', discount_rate: '0', uom: '', brand: '' }]);
    }
  };

  const updateLine = (index: number, field: string, value: string) => {
    const updated = [...form.data.lines];
    updated[index] = { ...updated[index], [field]: value };
    form.setData('lines', updated);
  };

  const addLine = () => {
    form.setData('lines', [
      ...form.data.lines,
      {
        description: '',
        account_id: '',
        quantity: '1',
        unit_price: '0.00',
        tax_code_id: '',
        discount_rate: '0',
        uom: '',
        brand: '',
      },
    ]);
  };

  const removeLine = (index: number) => {
    if (form.data.lines.length <= 1) return;
    const updated = form.data.lines.filter((_, i) => i !== index);
    form.setData('lines', updated);
  };

  // Live client estimate calculation
  const clientEstimate = useMemo(() => {
    let subtotal = 0;
    let taxTotal = 0;

    form.data.lines.forEach(line => {
      const qty = parseFloat(line.quantity) || 0;
      const price = parseFloat(line.unit_price) || 0;
      const disc = parseFloat(line.discount_rate) || 0;
      const lineSub = qty * price * (1 - disc);
      subtotal += lineSub;

      if (line.tax_code_id) {
        const tc = taxCodes.find(t => String(t.id) === String(line.tax_code_id));
        if (tc) {
          const rate = parseFloat(String(tc.rate)) || 0;
          taxTotal += lineSub * rate;
        }
      }
    });

    return {
      subtotal,
      tax: taxTotal,
      total: subtotal + taxTotal,
    };
  }, [form.data.lines, taxCodes]);

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!canCreate) return;
    form.post(`/documents/${type}`, {
      headers: {
        'Idempotency-Key': idempotencyKey,
      },
    });
  };

  const titleNames: Record<DocType, string> = {
    invoice: 'Sales Invoice',
    bill: 'Purchase Bill',
    quote: 'Quotation',
    proforma: 'Proforma Invoice',
    sales_credit: 'Sales Credit Note',
    purchase_credit: 'Purchase Debit Note',
  };

  const isCredit = type === 'sales_credit' || type === 'purchase_credit';
  const selectedSource = sourceDocuments.find(source => String(source.id) === form.data.source_document_id);
  const allowedAccounts = accounts.filter(account => {
    if (isCredit) return selectedSource?.credit_context?.remaining_accounts.some(bucket => bucket.account_id === account.id && bucket.remaining_subtotal_minor > 0 && bucket.active);
    const sales = type === 'invoice' || type === 'quote' || type === 'proforma';
    return (sales ? ['income', 'other_income'] : ['expense', 'cost_of_sales', 'asset']).includes(account.type)
      && !['cash', 'bank', 'receivable', 'payable', 'tax'].includes(account.subtype || '');
  });
  const copySourceLine = (line: DocumentLine & { resolved_account_id?: number | null }) => {
    const copied = { description: `Credit: ${line.description}`, account_id: String(line.resolved_account_id || line.account_id || ''),
      quantity: String(line.quantity), unit_price: minorToDecimal(line.unit_price_minor), tax_code_id: line.tax_code_id ? String(line.tax_code_id) : '',
      discount_rate: String(line.discount_rate), uom: line.uom || '', brand: line.brand || '' };
    const existing = form.data.lines.filter(item => item.description || item.unit_price !== '0.00');
    form.setData('lines', [...existing, copied]);
  };

  return (
    <AppLayout>
      <Head title={`New ${titleNames[type]} — TSL Business`} />

      <Title
        title={`Create ${titleNames[type]}`}
        sub="Draft creation only; ledger posting requires explicit confirmation."
        actions={
          <Link href={`/documents/${type}`} className="btn btn-secondary">
            <ArrowLeft size={14} /> Back to List
          </Link>
        }
      />

      <ErrorSummary errors={form.errors} />

      <form onSubmit={handleSubmit} style={{ display: 'flex', flexDirection: 'column', gap: 20 }}>
        {/* Source Document for Credit Notes */}
        {isCredit && (
          <Card
            title="Originating Source Document"
            subtitle="Credit notes bind original contact, currency, and tax accounts"
          >
            <div className="form-group">
              <label htmlFor="source_document_id">Select Posted Source Document</label>
              <select
                id="source_document_id"
                value={form.data.source_document_id}
                onChange={e => handleSourceChange(e.target.value)}
                required
              >
                <option value="">Choose source document to credit</option>
                {sourceDocuments.map(src => (
                  <option key={src.id} value={src.id}>
                    {src.number} · {src.contact?.name || 'Walk-in'} (Balance:{' '}
                    {minorToDecimal(src.balance_minor)} {src.currency})
                  </option>
                ))}
              </select>
              <FieldError error={form.errors.source_document_id} />
              <div className="field-hint">
                Note: Credits may not exceed the outstanding source balance or original tax buckets.
              </div>
            </div>
            {selectedSource && <div style={{ marginTop: 12 }}>
              {!selectedSource.credit_context?.provenance_available && <p role="alert">Source accounting provenance requires review before this document can be credited.</p>}
              <p className="field-hint">Original source lines are shown below. Copy the required line, then reduce quantities or amounts for a partial credit. Account limits exclude previous credits; the outstanding balance also reflects payments. The server validates all limits.</p>
              <div className="table-wrapper"><table><thead><tr><th>Original Line</th><th>Account</th><th>Original Net</th><th>Original VAT</th><th>Action</th></tr></thead><tbody>
                {selectedSource.lines?.map(line => <tr key={line.id}><td>{line.description}</td><td>{accounts.find(account => account.id === (line.resolved_account_id || line.account_id))?.name || 'Unavailable'}</td>
                  <td><Money amount={line.subtotal_minor} currency={selectedSource.currency} /></td><td><Money amount={line.tax_minor} currency={selectedSource.currency} /></td>
                  <td><button type="button" className="btn btn-secondary btn-sm" disabled={!canCreate || !selectedSource.credit_context?.provenance_available}
                    onClick={() => copySourceLine(line)}>Copy Source Line</button></td></tr>)}
              </tbody></table></div>
              <ul>{selectedSource.credit_context?.remaining_accounts.map(bucket => <li key={bucket.account_id}>{bucket.account_name}: remaining creditable net <Money amount={bucket.remaining_subtotal_minor} currency={selectedSource.currency} /></li>)}</ul>
              <p>Remaining original VAT: <Money amount={selectedSource.credit_context?.remaining_tax_minor || 0} currency={selectedSource.currency} />. Outstanding source balance: <Money amount={selectedSource.balance_minor} currency={selectedSource.currency} />.</p>
            </div>}
          </Card>
        )}

        {/* General Details */}
        <Card title="Document Details">
          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="contact_id">Contact</label>
              <select
                id="contact_id"
                value={form.data.contact_id}
                onChange={e => form.setData('contact_id', e.target.value)}
                className={form.errors.contact_id ? 'is-invalid' : ''}
                disabled={isCredit}
              >
                <option value="">Select contact (customer / supplier)</option>
                {contacts.map(c => (
                  <option key={c.id} value={c.id}>
                    {c.name} {c.email ? `(${c.email})` : ''}
                  </option>
                ))}
              </select>
              <FieldError error={form.errors.contact_id} />
            </div>

            <div className="form-group">
              <label htmlFor="project_id">Project (Optional)</label>
              <select
                id="project_id"
                value={form.data.project_id}
                onChange={e => form.setData('project_id', e.target.value)}
                className={form.errors.project_id ? 'is-invalid' : ''}
              >
                <option value="">No Project</option>
                {projects.map(p => (
                  <option key={p.id} value={p.id}>
                    {p.code} · {p.name}
                  </option>
                ))}
              </select>
              <FieldError error={form.errors.project_id} />
            </div>
          </div>

          <div className="grid grid-cols-4">
            <div className="form-group">
              <label htmlFor="issue_date">Issue Date</label>
              <input
                id="issue_date"
                type="date"
                value={form.data.issue_date}
                onChange={e => form.setData('issue_date', e.target.value)}
                className={form.errors.issue_date ? 'is-invalid' : ''}
                required
              />
              <FieldError error={form.errors.issue_date} />
            </div>

            <div className="form-group">
              <label htmlFor="due_date">Due Date (Optional)</label>
              <input
                id="due_date"
                type="date"
                value={form.data.due_date}
                onChange={e => form.setData('due_date', e.target.value)}
                className={form.errors.due_date ? 'is-invalid' : ''}
              />
              <FieldError error={form.errors.due_date} />
            </div>

            <div className="form-group">
              <label htmlFor="currency">Currency</label>
              <select
                id="currency"
                value={form.data.currency}
                onChange={e => {
                  const c = e.target.value;
                  form.setData('currency', c);
                  if (c === baseCurrency) form.setData('exchange_rate', '1.00000000');
                }}
                className={form.errors.currency ? 'is-invalid' : ''}
                disabled={isCredit}
              >
                {ALLOWED_CURRENCIES.map(curr => (
                  <option key={curr} value={curr}>
                    {curr}
                  </option>
                ))}
              </select>
              <FieldError error={form.errors.currency} />
            </div>

            <div className="form-group">
              <label htmlFor="exchange_rate">Exchange Rate to {baseCurrency}</label>
              <input
                id="exchange_rate"
                type="number"
                step="0.00000001"
                min="0.00000001"
                value={form.data.exchange_rate}
                onChange={e => form.setData('exchange_rate', e.target.value)}
                className={form.errors.exchange_rate ? 'is-invalid' : ''}
                readOnly={isCredit || form.data.currency === baseCurrency}
                required
              />
              <FieldError error={form.errors.exchange_rate} />
            </div>
          </div>

          <div className="form-group">
            <label htmlFor="reference">Customer / Supplier Reference (Optional)</label>
            <input
              id="reference"
              type="text"
              value={form.data.reference}
              onChange={e => form.setData('reference', e.target.value)}
              className={form.errors.reference ? 'is-invalid' : ''}
              placeholder="e.g. PO-88392, Quotation Ref"
            />
            <FieldError error={form.errors.reference} />
          </div>
        </Card>

        {/* Line Items Table */}
        <Card
          title="Line Items"
          subtitle="Tax codes apply rule-based rates to determine ledger entries"
          actions={
            <button type="button" className="btn btn-secondary btn-sm" onClick={addLine}>
              <Plus size={14} /> Add Line
            </button>
          }
        >
          <p className="field-hint">On smaller screens, scroll the line items horizontally to reach every field.</p>
          <div className="table-wrapper table-responsive" role="region" aria-label="Document line items" tabIndex={0}>
            <table className="document-lines-table">
              <thead>
                <tr>
                  <th style={{ width: 220 }}>Description</th>
                  <th style={{ width: 220 }}>Account</th>
                  <th style={{ width: 110 }}>Qty</th>
                  <th style={{ width: 150 }}>Unit Price</th>
                  <th style={{ width: 200 }}>Tax Code</th>
                  <th style={{ width: 72 }}><span className="sr-only">Remove line</span></th>
                </tr>
              </thead>
              <tbody>
                {form.data.lines.map((line, idx) => (
                  <tr key={idx}>
                    <td>
                      <input
                        type="text"
                        value={line.description}
                        onChange={e => updateLine(idx, 'description', e.target.value)}
                        placeholder="Item or service description"
                        aria-label={`Line ${idx + 1} item description`}
                        required
                      />
                    </td>
                    <td>
                      <select
                        value={line.account_id}
                        required={isCredit}
                        onChange={e => updateLine(idx, 'account_id', e.target.value)}
                        aria-label={`Line ${idx + 1} general ledger account`}
                      >
                        <option value="">{isCredit ? 'Select original source account' : 'Default Account'}</option>
                        {allowedAccounts.map(acc => (
                          <option key={acc.id} value={acc.id}>
                            {acc.code} · {acc.name}
                          </option>
                        ))}
                      </select>
                    </td>
                    <td>
                      <input
                        type="number"
                        step="any"
                        min="0.0001"
                        value={line.quantity}
                        onChange={e => updateLine(idx, 'quantity', e.target.value)}
                        aria-label={`Line ${idx + 1} quantity`}
                        required
                      />
                    </td>
                    <td>
                      <input
                        type="number"
                        step="0.01"
                        min="0"
                        value={line.unit_price}
                        onChange={e => updateLine(idx, 'unit_price', e.target.value)}
                        aria-label={`Line ${idx + 1} unit price`}
                        required
                      />
                    </td>
                    <td>
                      <select
                        value={line.tax_code_id}
                        onChange={e => updateLine(idx, 'tax_code_id', e.target.value)}
                        aria-label={`Line ${idx + 1} tax rate`}
                      >
                        <option value="">No Tax (0%)</option>
                        {taxCodes.map(tc => (
                          <option key={tc.id} value={tc.id}>
                            {tc.name} ({((parseFloat(String(tc.rate)) || 0) * 100).toFixed(1)}%)
                          </option>
                        ))}
                      </select>
                    </td>
                    <td style={{ textAlign: 'center' }}>
                      {form.data.lines.length > 1 && (
                        <button
                          type="button"
                          className="btn-ghost"
                          onClick={() => removeLine(idx)}
                          title={`Remove line ${idx + 1}`}
                          aria-label={`Remove line ${idx + 1}`}
                          style={{ minWidth: 44, minHeight: 44, padding: 8, color: 'var(--tsl-danger)' }}
                        >
                          <Trash2 size={16} />
                        </button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>


          {/* Client Estimate Summary */}
          <div
            style={{
              display: 'flex',
              justifyContent: 'flex-end',
              marginTop: 16,
            }}
          >
            <div
              style={{
                width: 320,
                background: 'var(--tsl-surface-soft)',
                padding: 16,
                borderRadius: 'var(--tsl-radius-card)',
                border: '1px solid var(--tsl-border)',
                fontSize: 13,
              }}
            >
              <div className="text-muted" style={{ fontSize: 11, marginBottom: 8, fontStyle: 'italic' }}>
                Estimated totals. Saving the draft calculates and confirms the final amounts.
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
                <span>Subtotal:</span>
                <span className="font-semibold tabular">
                  <Money amount={clientEstimate.subtotal} currency={form.data.currency} isMinor={false} />
                </span>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
                <span>Estimated Tax:</span>
                <span className="font-semibold tabular text-muted">
                  <Money amount={clientEstimate.tax} currency={form.data.currency} isMinor={false} />
                </span>
              </div>
              <div
                style={{
                  display: 'flex',
                  justifyContent: 'space-between',
                  paddingTop: 8,
                  marginTop: 4,
                  borderTop: '2px solid var(--tsl-border)',
                  fontSize: 15,
                  fontWeight: 700,
                  color: 'var(--tsl-blue)',
                }}
              >
                <span>Estimated Total:</span>
                <span className="tabular">
                  <Money amount={clientEstimate.total} currency={form.data.currency} isMinor={false} />
                </span>
              </div>
            </div>
          </div>
        </Card>

        {/* Notes & Terms */}
        <Card title="Notes & Terms (Optional)">
          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="notes">Customer / Supplier Notes</label>
              <textarea
                id="notes"
                rows={3}
                value={form.data.notes}
                onChange={e => form.setData('notes', e.target.value)}
                placeholder="Notes visible to the contact on printed documents..."
              />
            </div>
            <div className="form-group">
              <label htmlFor="terms">Terms & Conditions</label>
              <textarea
                id="terms"
                rows={3}
                value={form.data.terms}
                onChange={e => form.setData('terms', e.target.value)}
                placeholder="Payment terms, bank details, delivery timeline..."
              />
            </div>
          </div>
        </Card>

        {/* Action Buttons */}
        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 12 }}>
          <Link href={`/documents/${type}`} className="btn btn-secondary">
            Cancel
          </Link>
          <button
            type="submit"
            className="btn btn-primary btn-lg"
            disabled={form.processing || !canCreate || (isCredit && !selectedSource?.credit_context?.provenance_available)}
          >
            {form.processing ? 'Saving Draft...' : 'Save Draft'}
          </button>
        </div>
      </form>
    </AppLayout>
  );
}
