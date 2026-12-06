import { configuredRate, CurrencyConfiguration } from '@/currency-rates';
import { companyToday } from '@/calendar';
import React, { useState, useMemo } from 'react';
import { Head, useForm, usePage, Link } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
  Title,
  Card,
  Money,
  StatusBadge,
  Pagination,
  ErrorSummary,
  FieldError,
  generateUUID,
  EmptyState,
  ConfirmDialog,
  minorToDecimal,
  decimalToMinor,
} from '@/Components/UI';
import {
  Payment,
  Contact,
  Account,
  BusinessDocument,
  PageList,
  SharedProps,
  ALLOWED_CURRENCIES,
} from '@/types';
import {
  CreditCard,
  ArrowUpRight,
  ArrowDownLeft,
  Calendar,
  CheckCircle2,
  AlertCircle,
  FileText,
} from 'lucide-react';
import { WithholdingDraft, WithholdingFields, WithholdingRule, withholdingMinor } from './WithholdingFields';

type AllocationInput = {
  document_id: number;
  document_amount: string;
  payment_amount: string;
  withholding?: WithholdingDraft | null;
};

interface PaymentsIndexProps {
  payments: PageList<Payment>;
  reviewRequired: boolean;
  currencyConfiguration?: CurrencyConfiguration;
  contacts: Contact[];
  cashAccounts: Account[];
  documents: BusinessDocument[];
  withholdingRules?: WithholdingRule[];
}

export default function PaymentsIndex({
  payments,
  reviewRequired,
  contacts = [],
  currencyConfiguration,
  cashAccounts = [],
  documents = [],
  withholdingRules = [],
}: PaymentsIndexProps) {
  const page = usePage<SharedProps>();
  const { company, auth } = page.props;
  const canPost = auth.permissions.includes('payments.post');
  const canPrepare = auth.permissions.includes('payments.prepare');
  const baseCurrency = company?.base_currency || 'NGN';
  const initialQuery = new URLSearchParams(page.url.split('?')[1] || '');
  const initialDocument = documents.find(doc => String(doc.id) === initialQuery.get('document_id'));
  const initialContact = initialDocument?.contact_id || contacts.find(contact => String(contact.id) === initialQuery.get('contact_id'))?.id;

  const [manualRate, setManualRate] = useState(false);
  const [idempotencyKey, setIdempotencyKey] = useState(() => generateUUID());
  const [showConfirm, setShowConfirm] = useState(false);

  const form = useForm({
    direction: (initialDocument?.type === 'bill' || initialQuery.get('direction') === 'payment' ? 'payment' : 'receipt') as 'receipt' | 'payment',
    contact_id: initialContact ? String(initialContact) : '',
    payment_date: companyToday(company?.timezone),
    currency: baseCurrency,
    exchange_rate: '1.00000000',
    amount: '0.00',
    cash_account_id: '',
    reference: '',
    idempotency_key: idempotencyKey,
    allocations: [] as AllocationInput[],
  });
  const hasWithholding = form.data.allocations.some(allocation => !!allocation.withholding);
  const prepareOnly = reviewRequired || hasWithholding || (canPrepare && !canPost);
  const canSubmit = prepareOnly ? canPrepare : canPost;
  const canEdit = canPrepare || (!reviewRequired && canPost);
  const usableRules = useMemo(() => withholdingRules.filter(rule => rule.direction === form.data.direction
    && rule.effective_from <= form.data.payment_date && (!rule.effective_to || rule.effective_to >= form.data.payment_date)),
  [withholdingRules, form.data.direction, form.data.payment_date]);

  const applyAllocation = (doc: BusinessDocument, allocation: AllocationInput) => {
    if (doc.currency === form.data.currency) {
      const gross = decimalToMinor(allocation.document_amount);
      const rule = usableRules.find(item => String(item.id) === allocation.withholding?.rule_id);
      const withheld = allocation.withholding ? withholdingMinor(rule, allocation.withholding.basis) : 0n;
      allocation.payment_amount = allocation.withholding
        ? (gross !== null && gross > withheld ? minorToDecimal((gross - withheld).toString()) : '')
        : allocation.document_amount;
    }
    const existing = form.data.allocations.filter(item => item.document_id !== doc.id);
    if (allocation.document_amount !== '' || allocation.payment_amount !== '') existing.push(allocation);
    form.setData('allocations', existing);
  };

  // Filter contacts by direction
  const eligibleContacts = useMemo(() => {
    if (form.data.direction === 'receipt') {
      return contacts.filter(c => c.type === 'customer' || c.type === 'both');
    }
    return contacts.filter(c => c.type === 'supplier' || c.type === 'both');
  }, [form.data.direction, contacts]);

  // Filter outstanding documents for selected direction and contact
  const eligibleDocuments = useMemo(() => {
    return documents.filter(doc => {
      if (form.data.direction === 'receipt') {
        if (doc.type !== 'invoice') return false;
      } else {
        if (doc.type !== 'bill') return false;
      }
      if (form.data.contact_id && String(doc.contact_id) !== String(form.data.contact_id)) {
        return false;
      }
      return doc.balance_minor > 0;
    });
  }, [documents, form.data.direction, form.data.contact_id]);

  // Update allocation for a document
  const handleAllocationChange = (doc: BusinessDocument, field: 'document_amount' | 'payment_amount', value: string) => {
    const previous = form.data.allocations.find(a => a.document_id === doc.id);
    applyAllocation(doc, { document_id: doc.id, document_amount: previous?.document_amount || '',
      payment_amount: previous?.payment_amount || '', withholding: previous?.withholding, [field]: value });
  };

  const allocateFull = (doc: BusinessDocument) => {
    handleAllocationChange(doc, 'document_amount', minorToDecimal(doc.balance_minor));
  };

  // Compute total allocated and unallocated amount
  const allocationSummary = useMemo(() => {
    const paymentTotal = decimalToMinor(form.data.amount);
    let totalAllocated = BigInt(0);
    let valid = paymentTotal !== null && paymentTotal > BigInt(0);
    for (const allocation of form.data.allocations) {
      const amount = decimalToMinor(allocation.payment_amount);
      const documentAmount = decimalToMinor(allocation.document_amount);
      if (amount === null || documentAmount === null || amount <= BigInt(0) || documentAmount <= BigInt(0)) valid = false;
      if (allocation.withholding) {
        const document = documents.find(item => item.id === allocation.document_id);
        const rule = usableRules.find(item => String(item.id) === allocation.withholding?.rule_id);
        const withheld = withholdingMinor(rule, allocation.withholding.basis);
        const basis = decimalToMinor(allocation.withholding.basis);
        if (!rule || !allocation.withholding.evidence_reference.trim() || !basis || basis > (documentAmount || 0n) || withheld <= 0n
          || withheld >= (documentAmount || 0n)
          || (document?.currency === form.data.currency && amount !== (documentAmount || 0n) - withheld)
          || (document?.currency !== form.data.currency && document?.currency !== baseCurrency && !allocation.withholding.exchange_rate)) valid = false;
      }
      totalAllocated += amount || BigInt(0);
    }
    const unallocated = (paymentTotal || BigInt(0)) - totalAllocated;
    return {
      paymentTotal: (paymentTotal || BigInt(0)).toString(),
      totalAllocated: totalAllocated.toString(),
      unallocated: unallocated.toString(),
      valid: valid && unallocated >= BigInt(0),
    };
  }, [form.data.amount, form.data.allocations, documents, usableRules, form.data.currency, baseCurrency]);

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!canSubmit || !allocationSummary.valid) return;
    setShowConfirm(true);
  };

  const postPayment = () => {
    if (!canSubmit || !allocationSummary.valid) return;
    form.transform(data => ({ ...data, request_review: prepareOnly }));
    form.post('/payments', {
      headers: {
        'Idempotency-Key': idempotencyKey,
      },
      onSuccess: () => {
        setShowConfirm(false);
        const nextKey = generateUUID();
        setIdempotencyKey(nextKey);
        form.reset('amount', 'reference', 'allocations');
        form.setData('idempotency_key', nextKey);
      },
    });
  };

  return (
    <AppLayout>
      <Head title="Payments & Settlements — TSL Business" />

      <Title
        title="Payments & Allocations"
        sub="Settle customer receivables and supplier payables with accurate partial allocations."
        actions={<div className="workflow-actions">
          <Link className="btn btn-secondary" href="/payments/review">Payment Review</Link>
          <Link className="btn btn-secondary" href="/payments/supplier-recoveries">Supplier recoveries</Link>
        </div>}
      />

      <ErrorSummary errors={form.errors} />

      <div className="grid grid-cols-2" style={{ alignItems: 'flex-start' }}>
        {/* Record Payment Form */}
        <Card
          title={prepareOnly ? 'Prepare Payment' : 'Record Payment'}
          subtitle={prepareOnly ? 'An authorised colleague reviews the payment before posting.' : 'Apply a receipt or supplier payment to its open balances.'}
        >
          <form onSubmit={handleSubmit} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
            <fieldset disabled={!canEdit || form.processing} style={{ border: 0, padding: 0, margin: 0, display: 'contents' }}>
            <div className="grid grid-cols-2">
              <div className="form-group">
                <label htmlFor="direction">Direction</label>
                <select
                  id="direction"
                  value={form.data.direction}
                  onChange={e => {
                    form.setData('direction', e.target.value as any);
                    form.setData('contact_id', '');
                    form.setData('allocations', []);
                  }}
                  required
                >
                  <option value="receipt">Customer Receipt (Money In)</option>
                  <option value="payment">Supplier Payment (Money Out)</option>
                </select>
                <FieldError error={form.errors.direction} />
              </div>

              <div className="form-group">
                <label htmlFor="contact_id">Contact</label>
                <select
                  id="contact_id"
                  value={form.data.contact_id}
                  onChange={e => {
                    form.setData('contact_id', e.target.value);
                    form.setData('allocations', []);
                  }}
                >
                  <option value="">Select contact (filters open invoices)</option>
                  {eligibleContacts.map(c => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
                <FieldError error={form.errors.contact_id} />
              </div>
            </div>

            <div className="grid grid-cols-2">
              <div className="form-group">
                <label htmlFor="payment_date">Payment Date</label>
                <input
                  id="payment_date"
                  type="date"
                  value={form.data.payment_date}
                  onChange={e => { form.setData('payment_date', e.target.value); if (!manualRate) form.setData('exchange_rate', configuredRate(currencyConfiguration, baseCurrency, form.data.currency, e.target.value)); }}
                  required
                />
                <FieldError error={form.errors.payment_date} />
              </div>

              <div className="form-group">
                <label htmlFor="amount">Payment Amount</label>
                <input
                  id="amount"
                  type="number"
                  step="0.01"
                  min="0.01"
                  value={form.data.amount}
                  onChange={e => form.setData('amount', e.target.value)}
                  placeholder="0.00"
                  required
                />
                <FieldError error={form.errors.amount} />
              </div>
            </div>

            <div className="grid grid-cols-2">
              <div className="form-group">
                <label htmlFor="currency">Currency</label>
                <select
                  id="currency"
                  value={form.data.currency}
                  onChange={e => {
                    const c = e.target.value;
                    form.setData('currency', c);
                    form.setData('allocations', []);
                    setManualRate(false);
                    form.setData('exchange_rate', configuredRate(currencyConfiguration, baseCurrency, c, form.data.payment_date));
                  }}
                >
                  {(currencyConfiguration?.enabledCurrencies || ALLOWED_CURRENCIES).map(curr => (
                    <option key={curr} value={curr}>
                      {curr}
                    </option>
                  ))}
                </select>
                <FieldError error={form.errors.currency} />
              </div>

              <div className="form-group">
                <label htmlFor="cash_account_id">Cash / Bank Account</label>
                <select
                  id="cash_account_id"
                  value={form.data.cash_account_id}
                  onChange={e => form.setData('cash_account_id', e.target.value)}
                  required
                >
                  <option value="">Select settlement account</option>
                  {cashAccounts.map(acc => (
                    <option key={acc.id} value={acc.id}>
                      {acc.code} · {acc.name}
                    </option>
                  ))}
                </select>
                <FieldError error={form.errors.cash_account_id} />
              </div>
            </div>

            <div className="form-group">
              <label htmlFor="exchange_rate">Exchange Rate: 1 {form.data.currency} in {baseCurrency}</label>
              <input id="exchange_rate" type="number" step="0.00000001" min="0.00000001" required
                readOnly={form.data.currency === baseCurrency} value={form.data.exchange_rate}
                onChange={e => { setManualRate(true); form.setData('exchange_rate', e.target.value); }} />
              <FieldError error={form.errors.exchange_rate} />
              <p className="field-hint">Review the actual settlement rate. Original document carrying values and realized FX are calculated by the server.</p>
            </div>

            <div className="form-group">
              <label htmlFor="reference">Reference / Cheque No / Transfer Ref</label>
              <input
                id="reference"
                type="text"
                value={form.data.reference}
                onChange={e => form.setData('reference', e.target.value)}
                placeholder="e.g. TRF-99482, Cheque 00123"
              />
              <FieldError error={form.errors.reference} />
            </div>

            {/* Document Allocation Table */}
            <div style={{ marginTop: 8 }}>
              <div style={{ fontWeight: 600, fontSize: 13, marginBottom: 6 }}>
                Allocate Against Open{' '}
                {form.data.direction === 'receipt' ? 'Customer Invoices' : 'Supplier Bills'}:
              </div>

              {eligibleDocuments.length === 0 ? (
                <div
                  style={{
                    padding: 14,
                    background: 'var(--tsl-surface-soft)',
                    border: '1px solid var(--tsl-border)',
                    borderRadius: 'var(--tsl-radius-input)',
                    fontSize: 12,
                    color: 'var(--tsl-text-muted)',
                  }}
                >
                  No open posted documents found for this contact. If unallocated, the full amount
                  will be posted as an advance deposit.
                </div>
              ) : (
                <div className="table-wrapper">
                  <table>
                    <thead>
                      <tr>
                        <th>Document</th>
                        <th>Date</th>
                        <th className="text-right">Balance</th>
                        <th style={{ width: 140 }}>Document Amount</th>
                        <th style={{ width: 140 }}>Payment Amount ({form.data.currency})</th>
                        <th></th>
                      </tr>
                    </thead>
                    <tbody>
                      {eligibleDocuments.map(doc => {
                        const alloc = form.data.allocations.find(a => a.document_id === doc.id);
                        const currentVal = alloc ? alloc.document_amount : '';

                        return (
                          <tr key={doc.id}>
                            <td>
                              <div className="font-semibold">{doc.number}</div>
                              {doc.contact && (
                                <div className="text-muted" style={{ fontSize: 11 }}>
                                  {doc.contact.name}
                                </div>
                              )}
                            </td>
                            <td>{doc.issue_date}</td>
                            <td className="text-right font-medium">
                              <Money amount={doc.balance_minor} currency={doc.currency} />
                            </td>
                            <td>
                              <input
                                type="number"
                                step="0.01"
                                min="0.01"
                                max={minorToDecimal(doc.balance_minor)}
                                value={currentVal}
                                onChange={e => handleAllocationChange(doc, 'document_amount', e.target.value)}
                                aria-label={`Amount settled on ${doc.number} in ${doc.currency}`}
                                placeholder="0.00"
                                style={{ minHeight: 32, padding: '4px 8px' }}
                              />
                              <small>{doc.currency}</small>
                            </td>
                            <td>
                              <input type="number" step="0.01" min="0.01" value={alloc?.payment_amount || ''}
                                readOnly={doc.currency === form.data.currency}
                                onChange={e => handleAllocationChange(doc, 'payment_amount', e.target.value)}
                                aria-label={`Payment amount for ${doc.number} in ${form.data.currency}`}
                                placeholder="0.00" style={{ minHeight: 32, padding: '4px 8px' }} />
                            </td>
                            <td>
                              <button
                                type="button"
                                className="btn btn-ghost btn-sm"
                                onClick={() => allocateFull(doc)}
                                title="Allocate full balance"
                              >
                                Max
                              </button>
                            </td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              )}
              {form.data.allocations.map((allocation, index) => {
                const doc = eligibleDocuments.find(item => item.id === allocation.document_id);
                if (!doc || (!usableRules.length && !allocation.withholding)) return null;
                return <WithholdingFields key={doc.id} documentNo={doc.number} currency={doc.currency} paymentCurrency={form.data.currency}
                  baseCurrency={baseCurrency} rules={usableRules} value={allocation.withholding ?? null}
                  change={withholding => applyAllocation(doc, { ...allocation, withholding })}
                  errors={Object.fromEntries(['rule_id', 'basis', 'evidence_reference', 'exchange_rate'].map(field => [
                    field, (form.errors as Record<string, string>)[`allocations.${index}.withholding.${field}`],
                  ]))} />;
              })}
              {hasWithholding && <p className="field-hint">A different authorized user reviews and posts settlements that include withholding.</p>}
            </div>

            {/* Allocation Summary */}
            <div
              style={{
                background: 'var(--tsl-surface-soft)',
                border: '1px solid var(--tsl-border)',
                borderRadius: 'var(--tsl-radius-card)',
                padding: '12px 16px',
                fontSize: 12,
              }}
            >
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
                <span>Payment Total:</span>
                <span className="font-semibold tabular">
                  <Money amount={allocationSummary.paymentTotal} currency={form.data.currency} />
                </span>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
                <span>Cash Allocated to Documents:</span>
                <span className="font-semibold tabular text-primary">
                  <Money amount={allocationSummary.totalAllocated} currency={form.data.currency} />
                </span>
              </div>
              <div
                style={{
                  display: 'flex',
                  justifyContent: 'space-between',
                  paddingTop: 6,
                  borderTop: '1px dashed var(--tsl-border)',
                  color: 'var(--tsl-text-muted)',
                }}
              >
                <span>Unallocated Balance (Deposit / Advance):</span>
                <span className="font-semibold tabular">
                  <Money amount={allocationSummary.unallocated} currency={form.data.currency} />
                </span>
              </div>
            </div>

            <button
              type="submit"
              className="btn btn-primary btn-lg"
              disabled={form.processing || !canSubmit || !allocationSummary.valid}
              style={{ width: '100%', marginTop: 6 }}
            >
              {form.processing ? 'Saving...' : prepareOnly ? 'Review Payment Details' : 'Review & Post Payment'}
            </button>
            {!canSubmit && <p role="status">{hasWithholding
              ? 'A user with payment preparation access must send this withholding settlement for review.'
              : 'Your role can view recorded payments and use Payment Review to see available actions.'}</p>}
            {!allocationSummary.valid && <p className="field-hint">Enter positive payment and allocation amounts. Allocations in payment currency cannot exceed the payment total.</p>}
            </fieldset>
          </form>
        </Card>

        {/* Recent Payments List */}
        <Card title="Payment History" subtitle="Settlement receipts and disbursements">
          {payments.data.length === 0 ? (
            <EmptyState
              title="No Payments Recorded"
              description="Record your first settlement to reduce customer or supplier balances."
              icon={CreditCard}
            />
          ) : (
            <>
              <div className="table-wrapper">
                <table>
                  <thead>
                    <tr>
                      <th>Payment No</th>
                      <th>Date</th>
                      <th>Direction</th>
                      <th className="text-right">Amount</th>
                      <th className="text-right">Unallocated</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    {payments.data.map(pmt => (
                      <tr key={pmt.id}>
                        <td>
                          <div className="font-semibold">{pmt.payment_no}</div>
                          {pmt.contact && (
                            <div className="text-muted" style={{ fontSize: 11 }}>
                              {pmt.contact.name}
                            </div>
                          )}
                          {pmt.allocations && pmt.allocations.length > 0 && (
                            <div className="text-muted" style={{ fontSize: 10 }}>
                              Settled {pmt.allocations.length} doc(s)
                            </div>
                          )}
                        </td>
                        <td>{pmt.payment_date}</td>
                        <td>
                          <span
                            className={`badge ${
                              pmt.direction === 'receipt' ? 'badge-success' : 'badge-danger'
                            }`}
                          >
                            {pmt.direction === 'receipt' ? 'Receipt (In)' : 'Payment (Out)'}
                          </span>
                        </td>
                        <td className="text-right font-bold">
                          <Money amount={pmt.amount_minor} currency={pmt.currency} />
                        </td>
                        <td className="text-right font-medium text-muted">
                          {pmt.unallocated_minor > 0 ? (
                            <Money amount={pmt.unallocated_minor} currency={pmt.currency} />
                          ) : (
                            '0.00'
                          )}
                        </td>
                        <td>
                          <StatusBadge value={pmt.status} />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <Pagination p={payments} />
            </>
          )}
        </Card>
      </div>
      <ConfirmDialog isOpen={showConfirm} onClose={() => !form.processing && setShowConfirm(false)} onConfirm={postPayment}
        title={prepareOnly ? 'Confirm Payment Details' : 'Confirm Payment Posting'} confirmLabel={prepareOnly ? 'Send Payment for Review' : 'Post Payment'} isLoading={form.processing}
        message={<div><ErrorSummary errors={form.errors} /><p>{prepareOnly ? 'Prepare' : 'Post'} <Money amount={allocationSummary.paymentTotal} currency={form.data.currency} /> on {form.data.payment_date} at rate {form.data.exchange_rate} {baseCurrency} per {form.data.currency}.</p>
          <ul>{form.data.allocations.map(allocation => {
            const document = documents.find(item => item.id === allocation.document_id);
            const rule = usableRules.find(item => String(item.id) === allocation.withholding?.rule_id);
            return <li key={allocation.document_id}>{document?.number || `Document #${allocation.document_id}`} settles <Money amount={allocation.document_amount} currency={document?.currency} isMinor={false} /> with <Money amount={allocation.payment_amount} currency={form.data.currency} isMinor={false} /> in cash
              {allocation.withholding && <> and <Money amount={withholdingMinor(rule, allocation.withholding.basis).toString()} currency={document?.currency} /> in withholding</>}.</li>;
          })}</ul>
          <p>Unallocated deposit or advance: <Money amount={allocationSummary.unallocated} currency={form.data.currency} />. {prepareOnly
            ? 'The ledger and outstanding balances update when an authorised colleague posts this payment.'
            : 'The server validates carrying values and realized FX before posting.'}</p></div>} />
    </AppLayout>
  );
}
