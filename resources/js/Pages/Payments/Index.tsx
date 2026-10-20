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

interface PaymentsIndexProps {
  payments: PageList<Payment>;
  contacts: Contact[];
  cashAccounts: Account[];
  documents: BusinessDocument[];
}

export default function PaymentsIndex({
  payments,
  contacts = [],
  cashAccounts = [],
  documents = [],
}: PaymentsIndexProps) {
  const { company } = usePage<SharedProps>().props;
  const baseCurrency = company?.base_currency || 'NGN';

  const [idempotencyKey, setIdempotencyKey] = useState(() => generateUUID());

  const form = useForm({
    direction: 'receipt' as 'receipt' | 'payment',
    contact_id: '',
    payment_date: new Date().toISOString().slice(0, 10),
    currency: baseCurrency,
    exchange_rate: '1.00000000',
    amount: '0.00',
    cash_account_id: '',
    reference: '',
    idempotency_key: idempotencyKey,
    allocations: [] as {
      document_id: number;
      document_amount: string;
      payment_amount: string;
    }[],
  });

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
  const handleAllocationChange = (docId: number, docAmount: string) => {
    const existing = form.data.allocations.filter(a => a.document_id !== docId);
    const num = parseFloat(docAmount);
    if (!isNaN(num) && num > 0) {
      existing.push({
        document_id: docId,
        document_amount: docAmount,
        payment_amount: docAmount,
      });
    }
    form.setData('allocations', existing);
  };

  const allocateFull = (doc: BusinessDocument) => {
    const fullBal = (doc.balance_minor / 100).toFixed(2);
    handleAllocationChange(doc.id, fullBal);
  };

  // Compute total allocated and unallocated amount
  const allocationSummary = useMemo(() => {
    const paymentTotal = parseFloat(form.data.amount) || 0;
    let totalAllocated = 0;
    form.data.allocations.forEach(a => {
      totalAllocated += parseFloat(a.document_amount) || 0;
    });
    const unallocated = paymentTotal - totalAllocated;
    return {
      paymentTotal,
      totalAllocated,
      unallocated: Math.max(0, unallocated),
    };
  }, [form.data.amount, form.data.allocations]);

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    form.post('/payments', {
      headers: {
        'Idempotency-Key': idempotencyKey,
      },
      onSuccess: () => {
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
      />

      <ErrorSummary errors={form.errors} />

      <div className="grid grid-cols-2" style={{ alignItems: 'flex-start' }}>
        {/* Record Payment Form */}
        <Card
          title="Record Payment"
          subtitle="Settlement without revenue reposting or ledger duplication"
        >
          <form onSubmit={handleSubmit} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
            <div className="grid grid-cols-2">
              <div className="form-group">
                <label htmlFor="direction">Direction</label>
                <select
                  id="direction"
                  value={form.data.direction}
                  onChange={e => {
                    form.setData('direction', e.target.value as any);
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
                  onChange={e => form.setData('payment_date', e.target.value)}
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
                    if (c === baseCurrency) form.setData('exchange_rate', '1.00000000');
                  }}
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
                        <th style={{ width: 140 }}>Allocate ({form.data.currency})</th>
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
                                max={(doc.balance_minor / 100).toFixed(2)}
                                value={currentVal}
                                onChange={e => handleAllocationChange(doc.id, e.target.value)}
                                placeholder="0.00"
                                style={{ minHeight: 32, padding: '4px 8px' }}
                              />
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
                  <Money amount={allocationSummary.paymentTotal} currency={form.data.currency} isMinor={false} />
                </span>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
                <span>Total Allocated to Documents:</span>
                <span className="font-semibold tabular text-primary">
                  <Money amount={allocationSummary.totalAllocated} currency={form.data.currency} isMinor={false} />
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
                  <Money amount={allocationSummary.unallocated} currency={form.data.currency} isMinor={false} />
                </span>
              </div>
            </div>

            <button
              type="submit"
              className="btn btn-primary btn-lg"
              disabled={form.processing}
              style={{ width: '100%', marginTop: 6 }}
            >
              {form.processing ? 'Posting Payment...' : 'Post Payment'}
            </button>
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
    </AppLayout>
  );
}