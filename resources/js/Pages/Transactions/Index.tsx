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
} from '@/Components/UI';
import {
  QuickTransaction,
  Account,
  Contact,
  Project,
  TaxCode,
  PageList,
  SharedProps,
  ALLOWED_CURRENCIES,
} from '@/types';
import {
  WalletCards,
  ArrowUpRight,
  ArrowDownLeft,
  FileText,
  Calendar,
  CheckCircle2,
  Paperclip,
} from 'lucide-react';

interface TransactionsPageProps {
  transactions: PageList<QuickTransaction>;
  contacts: Contact[];
  projects: Project[];
  cashAccounts: Account[];
  incomeAccounts: Account[];
  expenseAccounts: Account[];
  taxCodes: TaxCode[];
}

export default function TransactionsIndex({
  transactions,
  contacts = [],
  projects = [],
  cashAccounts = [],
  incomeAccounts = [],
  expenseAccounts = [],
  taxCodes = [],
}: TransactionsPageProps) {
  const { company, auth } = usePage<SharedProps>().props;
  const canPost = auth.permissions.includes('transactions.post');
  const [reviewOpen, setReviewOpen] = useState(false);
  const baseCurrency = company?.base_currency || 'NGN';

  // Retain idempotency key per operation
  const [idempotencyKey, setIdempotencyKey] = useState(() => generateUUID());

  const form = useForm({
    type: 'income',
    transaction_date: companyToday(company?.timezone),
    currency: baseCurrency,
    exchange_rate: '1.00000000',
    amount: '',
    cash_account_id: '',
    category_account_id: '',
    tax_code_id: '',
    contact_id: '',
    project_id: '',
    description: '',
    reference: '',
    idempotency_key: idempotencyKey,
  });

  const categories = form.data.type === 'income' ? incomeAccounts : expenseAccounts;

  // Selected tax code calculation for live preview
  const selectedTax = useMemo(() => {
    if (!form.data.tax_code_id) return null;
    return taxCodes.find(t => String(t.id) === String(form.data.tax_code_id)) || null;
  }, [form.data.tax_code_id, taxCodes]);

  const preview = useMemo(() => {
    const rawAmount = parseFloat(form.data.amount) || 0;
    const rate = selectedTax ? parseFloat(String(selectedTax.rate)) || 0 : 0;
    const taxAmount = rawAmount * rate;
    const gross = rawAmount + taxAmount;
    return {
      net: rawAmount,
      tax: taxAmount,
      gross,
    };
  }, [form.data.amount, selectedTax]);

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (canPost) setReviewOpen(true);
  };
  const postTransaction = () => {
    if (!canPost || form.processing) return;
    form.post('/transactions', {
      headers: {
        'Idempotency-Key': idempotencyKey,
      },
      onSuccess: () => {
        setReviewOpen(false);
        // Reset form and generate fresh idempotency key
        const nextKey = generateUUID();
        setIdempotencyKey(nextKey);
        form.reset('amount', 'description', 'reference');
        form.setData('idempotency_key', nextKey);
      },
    });
  };

  return (
    <AppLayout>
      <Head title="Quick Income & Expenses — TSL Business" />

      <Title
        title="Quick Income & Expenses"
        sub="One-click bank & cash transactions with immediate double-entry ledger impact."
      />

      <ErrorSummary errors={form.errors} />

      <div className="grid grid-cols-2" style={{ alignItems: 'flex-start' }}>
        {/* Record Transaction Form */}
        {canPost && <Card
          title="Record Transaction"
          subtitle="Direct posting to cash/bank and category accounts"
        >
          <form onSubmit={handleSubmit} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
            <div className="grid grid-cols-2">
              <div className="form-group">
                <label htmlFor="type">Type</label>
                <select
                  id="type"
                  value={form.data.type}
                  onChange={e => {
                    form.setData('type', e.target.value);
                    form.setData('category_account_id', '');
                  }}
                  className={form.errors.type ? 'is-invalid' : ''}
                  required
                >
                  <option value="income">Income (Money In)</option>
                  <option value="expense">Expense (Money Out)</option>
                </select>
                <FieldError error={form.errors.type} />
              </div>

              <div className="form-group">
                <label htmlFor="transaction_date">Date</label>
                <input
                  id="transaction_date"
                  type="date"
                  value={form.data.transaction_date}
                  onChange={e => form.setData('transaction_date', e.target.value)}
                  className={form.errors.transaction_date ? 'is-invalid' : ''}
                  required
                />
                <FieldError error={form.errors.transaction_date} />
              </div>
            </div>

            <div className="grid grid-cols-2">
              <div className="form-group">
                <label htmlFor="amount">Amount</label>
                <input
                  id="amount"
                  type="number"
                  step="0.01"
                  min="0.01"
                  value={form.data.amount}
                  onChange={e => form.setData('amount', e.target.value)}
                  className={form.errors.amount ? 'is-invalid' : ''}
                  placeholder="0.00"
                  required
                />
                <FieldError error={form.errors.amount} />
              </div>

              <div className="form-group">
                <label htmlFor="currency">Currency</label>
                <select
                  id="currency"
                  value={form.data.currency}
                  onChange={e => {
                    const nextCurr = e.target.value;
                    form.setData('currency', nextCurr);
                    if (nextCurr === baseCurrency) {
                      form.setData('exchange_rate', '1.00000000');
                    }
                  }}
                  className={form.errors.currency ? 'is-invalid' : ''}
                >
                  {ALLOWED_CURRENCIES.map(curr => (
                    <option key={curr} value={curr}>
                      {curr}
                    </option>
                  ))}
                </select>
                <FieldError error={form.errors.currency} />
              </div>
            </div>

            {form.data.currency !== baseCurrency && (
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
                  required
                />
                <FieldError error={form.errors.exchange_rate} />
              </div>
            )}

            <div className="grid grid-cols-2">
              <div className="form-group">
                <label htmlFor="cash_account_id">Cash/Bank Account</label>
                <select
                  id="cash_account_id"
                  value={form.data.cash_account_id}
                  onChange={e => form.setData('cash_account_id', e.target.value)}
                  className={form.errors.cash_account_id ? 'is-invalid' : ''}
                  required
                >
                  <option value="">Select cash/bank account</option>
                  {cashAccounts.map(a => (
                    <option key={a.id} value={a.id}>
                      {a.code} · {a.name}
                    </option>
                  ))}
                </select>
                <FieldError error={form.errors.cash_account_id} />
              </div>

              <div className="form-group">
                <label htmlFor="category_account_id">Category Account</label>
                <select
                  id="category_account_id"
                  value={form.data.category_account_id}
                  onChange={e => form.setData('category_account_id', e.target.value)}
                  className={form.errors.category_account_id ? 'is-invalid' : ''}
                  required
                >
                  <option value="">Select category account</option>
                  {categories.map(a => (
                    <option key={a.id} value={a.id}>
                      {a.code} · {a.name}
                    </option>
                  ))}
                </select>
                <FieldError error={form.errors.category_account_id} />
              </div>
            </div>

            <div className="grid grid-cols-2">
              <div className="form-group">
                <label htmlFor="tax_code_id">Tax Code (VAT)</label>
                <select
                  id="tax_code_id"
                  value={form.data.tax_code_id}
                  onChange={e => form.setData('tax_code_id', e.target.value)}
                  className={form.errors.tax_code_id ? 'is-invalid' : ''}
                >
                  <option value="">No Tax (0%)</option>
                  {taxCodes.map(t => (
                    <option key={t.id} value={t.id}>
                      {t.name} ({((parseFloat(String(t.rate)) || 0) * 100).toFixed(1)}%)
                    </option>
                  ))}
                </select>
                <FieldError error={form.errors.tax_code_id} />
              </div>

              <div className="form-group">
                <label htmlFor="contact_id">Contact (Optional)</label>
                <select
                  id="contact_id"
                  value={form.data.contact_id}
                  onChange={e => form.setData('contact_id', e.target.value)}
                  className={form.errors.contact_id ? 'is-invalid' : ''}
                >
                  <option value="">None / Walk-in</option>
                  {contacts.map(c => (
                    <option key={c.id} value={c.id}>
                      {c.name} ({c.type})
                    </option>
                  ))}
                </select>
                <FieldError error={form.errors.contact_id} />
              </div>
            </div>

            <div className="form-group">
              <label htmlFor="description">Description</label>
              <input
                id="description"
                type="text"
                value={form.data.description}
                onChange={e => form.setData('description', e.target.value)}
                className={form.errors.description ? 'is-invalid' : ''}
                placeholder="e.g. Office stationery, Client consulting fee"
                required
              />
              <FieldError error={form.errors.description} />
            </div>

            <div className="grid grid-cols-2">
              <div className="form-group">
                <label htmlFor="reference">Reference / Receipt No (Optional)</label>
                <input
                  id="reference"
                  type="text"
                  value={form.data.reference}
                  onChange={e => form.setData('reference', e.target.value)}
                  className={form.errors.reference ? 'is-invalid' : ''}
                  placeholder="e.g. REC-2026-001"
                />
                <FieldError error={form.errors.reference} />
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

            {/* Deterministic Posting Preview */}
            <div
              style={{
                background: 'var(--tsl-surface-soft)',
                border: '1px solid var(--tsl-border)',
                borderRadius: 'var(--tsl-radius-card)',
                padding: '12px 16px',
                fontSize: 12,
              }}
            >
              <div style={{ fontWeight: 600, color: 'var(--tsl-text-muted)', marginBottom: 6 }}>
                Client estimate — server amounts are authoritative:
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
                <span>Subtotal (Net):</span>
                <span className="font-semibold tabular">
                  <Money amount={preview.net} currency={form.data.currency} isMinor={false} />
                </span>
              </div>
              {selectedTax && (
                <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
                  <span>Tax ({selectedTax.name}):</span>
                  <span className="font-semibold tabular text-muted">
                    <Money amount={preview.tax} currency={form.data.currency} isMinor={false} />
                  </span>
                </div>
              )}
              <div
                style={{
                  display: 'flex',
                  justifyContent: 'space-between',
                  paddingTop: 6,
                  borderTop: '1px dashed var(--tsl-border)',
                  fontSize: 13,
                  fontWeight: 700,
                  color: form.data.type === 'income' ? 'var(--tsl-success)' : 'var(--tsl-danger)',
                }}
              >
                <span>Total Posting:</span>
                <span className="tabular">
                  <Money amount={preview.gross} currency={form.data.currency} isMinor={false} />
                </span>
              </div>
            </div>

            <button
              type="submit"
              className="btn btn-primary btn-lg"
              disabled={form.processing}
              style={{ width: '100%', marginTop: 6 }}
            >
              {form.processing ? 'Posting to Ledger...' : 'Record & Post'}
            </button>
          </form>
        </Card>}

        {/* Recent Transactions List */}
        <Card
          title="Recent Transactions"
          subtitle="Showing recent quick income and expenses"
        >
          {transactions.data.length === 0 ? (
            <EmptyState
              title="No Transactions Recorded"
              description="Use the form on the left to record immediate income or expenses."
              icon={WalletCards}
            />
          ) : (
            <>
              <div className="table-wrapper">
                <table>
                  <thead>
                    <tr>
                      <th>Date</th>
                      <th>Ref / No</th>
                      <th>Description</th>
                      <th>Type</th>
                      <th className="text-right">Total</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    {transactions.data.map(tx => (
                      <tr key={tx.id}>
                        <td>{tx.transaction_date}</td>
                        <td>
                          <div className="font-semibold">{tx.transaction_no}</div>
                          {tx.reference && (
                            <div className="text-muted" style={{ fontSize: 11 }}>
                              {tx.reference}
                            </div>
                          )}
                        </td>
                        <td>
                          <div className="font-medium">{tx.description}</div>
                          {tx.contact && (
                            <div className="text-muted" style={{ fontSize: 11 }}>
                              {tx.contact.name}
                            </div>
                          )}
                        </td>
                        <td>
                          <span
                            className={`badge ${
                              tx.type === 'income' ? 'badge-success' : 'badge-danger'
                            }`}
                          >
                            {tx.type === 'income' ? '+ Income' : '- Expense'}
                          </span>
                        </td>
                        <td className="text-right font-semibold">
                          <Money
                            amount={tx.type === 'expense' ? -tx.total_minor : tx.total_minor}
                            currency={tx.currency}
                          />
                        </td>
                        <td>
                          <StatusBadge value={tx.status} />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <Pagination p={transactions} />
            </>
          )}
        </Card>
      </div>
      <ConfirmDialog isOpen={reviewOpen} onClose={() => setReviewOpen(false)} onConfirm={postTransaction}
        title="Review transaction before posting" confirmLabel="Confirm & Post Transaction" isLoading={form.processing}
        message={<div><p>{form.data.description}</p><p>{form.data.type === 'income' ? 'Income' : 'Expense'} on {form.data.transaction_date} · {form.data.currency} · exchange rate {form.data.exchange_rate}</p><p>Estimated total: <Money amount={preview.gross} currency={form.data.currency} isMinor={false}/></p><p>Cash/bank: {cashAccounts.find(a => String(a.id) === form.data.cash_account_id)?.name}. Category: {categories.find(a => String(a.id) === form.data.category_account_id)?.name}.</p><p>This posts an immutable journal. Review the amount, VAT and selected accounts before confirming.</p></div>}/>
    </AppLayout>
  );
}
