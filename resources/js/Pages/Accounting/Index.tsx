import { companyToday } from '@/calendar';
import React, { useState, useMemo } from 'react';
import { Head, useForm, router, usePage, Link } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
  Title,
  Card,
  Money,
  StatusBadge,
  Modal,
  ConfirmDialog,
  Pagination,
  ErrorSummary,
  FieldError,
  generateUUID,
  decimalToMinor,
  minorToDecimal,
  EmptyState,
} from '@/Components/UI';
import {
  Account,
  JournalEntry,
  TrialBalanceRow,
  Period,
  PageList,
  SharedProps,
} from '@/types';
import {
  BookOpen,
  Plus,
  Scale,
  Calendar,
  RotateCcw,
  CheckCircle2,
  AlertCircle,
  FileCheck2,
  Trash2,
  Lock,
  ChevronDown,
  ChevronRight,
} from 'lucide-react';

interface AccountingIndexProps {
  dimensionOptions?: ClassificationOptions;
  accounts: Account[];
  journals: PageList<JournalEntry>;
  trialBalance: TrialBalanceRow[];
  periods: Period[];
  to: string;
  actionReviewRequired?: boolean;
}

export default function AccountingIndex({
  dimensionOptions,
  accounts = [],
  journals,
  trialBalance = [],
  periods = [],
  to,
  actionReviewRequired = false,
}: AccountingIndexProps) {
  const { company, auth } = usePage<SharedProps>().props;
  const can = (permission: string) => auth.permissions.includes(permission);
  const baseCurrency = company?.base_currency || 'NGN';

  const [activeTab, setActiveTab] = useState<'trial' | 'journals' | 'accounts' | 'periods'>('trial');
  const [expandedJournal, setExpandedJournal] = useState<number | null>(null);

  // Modals state
  const [showCreateAccount, setShowCreateAccount] = useState(false);
  const [showCreateJournal, setShowCreateJournal] = useState(false);
  const [showCreateFY, setShowCreateFY] = useState(false);
  const [reversingJournal, setReversingJournal] = useState<JournalEntry | null>(null);

  // Retained idempotency key
  const [journalIdempotencyKey, setJournalIdempotencyKey] = useState(() => generateUUID());
  const [reversalIdempotencyKey, setReversalIdempotencyKey] = useState(() => generateUUID());

  // 1. Create Account Form
  const accountForm = useForm({
    code: '',
    name: '',
    type: 'expense' as 'asset' | 'liability' | 'equity' | 'income' | 'other_income' | 'expense' | 'cost_of_sales',
    subtype: '',
    normal_balance: 'debit' as 'debit' | 'credit',
  });

  const handleCreateAccount = (e: React.FormEvent) => {
    e.preventDefault();
    if (!can('accounting.manage')) return;
    accountForm.post('/accounting/accounts', {
      onSuccess: () => {
        setShowCreateAccount(false);
        accountForm.reset();
      },
    });
  };

  // 2. Create Manual Journal Form
  const journalForm = useForm({
    date: companyToday(company?.timezone),
    description: '',
    idempotency_key: journalIdempotencyKey,
    lines: [
      { account_id: '', debit: '0.00', credit: '0.00', memo: '', ...emptyClassification },
      { account_id: '', debit: '0.00', credit: '0.00', memo: '', ...emptyClassification },
    ],
  });

  const updateJournalLine = (index: number, field: string, val: string) => {
    const updated = [...journalForm.data.lines];
    updated[index] = { ...updated[index], [field]: val };
    journalForm.setData('lines', updated);
  };

  const addJournalLine = () => {
    journalForm.setData('lines', [
      ...journalForm.data.lines,
      { account_id: '', debit: '0.00', credit: '0.00', memo: '', ...emptyClassification },
    ]);
  };

  const removeJournalLine = (index: number) => {
    if (journalForm.data.lines.length <= 2) return;
    journalForm.setData(
      'lines',
      journalForm.data.lines.filter((_, i) => i !== index)
    );
  };

  // Live balancing check
  const journalTotals = useMemo(() => {
    let debits = BigInt(0);
    let credits = BigInt(0);
    let valid = true;
    journalForm.data.lines.forEach(l => {
      const debit = decimalToMinor(l.debit || '0');
      const credit = decimalToMinor(l.credit || '0');
      if (debit === null || credit === null || debit < BigInt(0) || credit < BigInt(0)
        || (debit > BigInt(0)) === (credit > BigInt(0))) valid = false;
      debits += debit || BigInt(0);
      credits += credit || BigInt(0);
    });
    const diff = debits >= credits ? debits - credits : credits - debits;
    return {
      debits: debits.toString(),
      credits: credits.toString(),
      diff: diff.toString(),
      isBalanced: valid && diff === BigInt(0) && debits > BigInt(0),
    };
  }, [journalForm.data.lines]);

  const handleCreateJournal = (e: React.FormEvent) => {
    e.preventDefault();
    if (!journalTotals.isBalanced || !can('journals.post')) return;

    journalForm.post('/accounting/journals', {
      headers: {
        'Idempotency-Key': journalIdempotencyKey,
      },
      onSuccess: () => {
        setShowCreateJournal(false);
        const nextKey = generateUUID();
        setJournalIdempotencyKey(nextKey);
        journalForm.reset('description');
        journalForm.setData('idempotency_key', nextKey);
      },
    });
  };

  // 3. Reversal Journal Form
  const reverseForm = useForm({
    date: companyToday(company?.timezone),
    reason: '',
    idempotency_key: reversalIdempotencyKey,
  });

  const handleReverseJournal = (e: React.FormEvent) => {
    e.preventDefault();
    if (!reversingJournal || !can('journals.post')) return;

    reverseForm.transform(data => ({ ...data, request_review: actionReviewRequired }));
    reverseForm.post(`/accounting/journals/${reversingJournal.id}/reverse`, {
      headers: {
        'Idempotency-Key': reversalIdempotencyKey,
      },
      onSuccess: () => {
        setReversingJournal(null);
        const nextKey = generateUUID();
        setReversalIdempotencyKey(nextKey);
        reverseForm.reset('reason');
        reverseForm.setData('idempotency_key', nextKey);
      },
    });
  };

  // 4. Create Fiscal Year Form
  const fyForm = useForm({
    name: '',
    starts_on: `${new Date().getFullYear()}-01-01`,
    ends_on: `${new Date().getFullYear()}-12-31`,
  });

  const handleCreateFY = (e: React.FormEvent) => {
    e.preventDefault();
    if (!can('periods.manage')) return;
    fyForm.post('/accounting/fiscal-years', {
      onSuccess: () => {
        setShowCreateFY(false);
        fyForm.reset();
      },
    });
  };

  // Trial Balance Balance Verification
  const tbSummary = useMemo(() => {
    let totalDebit = 0;
    let totalCredit = 0;
    trialBalance.forEach(row => {
      totalDebit += row.debit_minor;
      totalCredit += row.credit_minor;
    });
    return {
      totalDebit,
      totalCredit,
      isBalanced: totalDebit === totalCredit,
    };
  }, [trialBalance]);

  return (
    <AppLayout>
      <Head title="Accounting Core — TSL Business" />

      <Title
        title="Double-Entry Accounting Core"
        sub="Review the trial balance, accounts, posted journals and supporting ledger entries."
        actions={
          <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
            <Link className="btn btn-secondary" href="/accounting/budgets">Annual budgets</Link>
            {can('journals.post') && (
              <Link className="btn btn-secondary" href="/accounting/action-review">Accounting Action Review</Link>
            )}
            <button
              type="button"
              className="btn btn-primary"
              disabled={!can('journals.post')} onClick={() => setShowCreateJournal(true)}
            >
              <Plus size={14} /> New Journal Entry
            </button>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={!can('accounting.manage')} onClick={() => setShowCreateAccount(true)}
            >
              <Plus size={14} /> Add Account
            </button>
            {can('periods.manage') && <Link href="/accounting/close" className="btn btn-outline">
              <FileCheck2 size={14} /> Close Workspace
            </Link>}
          </div>
        }
      />

      {/* Tabs */}
      <div className="tabs-header">
        <button
          type="button"
          className={`tab-btn ${activeTab === 'trial' ? 'active' : ''}`}
          onClick={() => setActiveTab('trial')}
        >
          Trial Balance
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === 'journals' ? 'active' : ''}`}
          onClick={() => setActiveTab('journals')}
        >
          Journal Entries ({journals.total || 0})
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === 'accounts' ? 'active' : ''}`}
          onClick={() => setActiveTab('accounts')}
        >
          Chart of Accounts ({accounts.length})
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === 'periods' ? 'active' : ''}`}
          onClick={() => setActiveTab('periods')}
        >
          Fiscal Periods ({periods.length})
        </button>
      </div>

      {/* 1. Trial Balance Tab */}
      {activeTab === 'trial' && (
        <Card
          title="Trial Balance"
          subtitle={`As at ${to || 'Current Date'}`}
          actions={
            <span
              className={`badge ${
                tbSummary.isBalanced ? 'badge-success' : 'badge-danger'
              }`}
            >
              {tbSummary.isBalanced ? '✓ Balanced' : '⚠ Out of Balance'}
            </span>
          }
        >
          <div className="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th>Code</th>
                  <th>Account Name</th>
                  <th>Type</th>
                  <th className="text-right">Debit ({baseCurrency})</th>
                  <th className="text-right">Credit ({baseCurrency})</th>
                  <th className="text-right">Net Balance</th>
                </tr>
              </thead>
              <tbody>
                {trialBalance.length === 0 ? (
                  <tr>
                    <td colSpan={6} style={{ textAlign: 'center', padding: 24 }} className="text-muted">
                      No balances recorded in this period.
                    </td>
                  </tr>
                ) : (
                  trialBalance.map(row => (
                    <tr key={row.account_id}>
                      <td className="font-semibold">{row.code}</td>
                      <td>{row.name}</td>
                      <td>
                        <span className="badge badge-neutral uppercase">{row.type}</span>
                      </td>
                      <td className="text-right font-medium tabular">
                        {row.debit_minor > 0 ? (
                          <Money amount={row.debit_minor} currency={baseCurrency} />
                        ) : (
                          '—'
                        )}
                      </td>
                      <td className="text-right font-medium tabular">
                        {row.credit_minor > 0 ? (
                          <Money amount={row.credit_minor} currency={baseCurrency} />
                        ) : (
                          '—'
                        )}
                      </td>
                      <td className="text-right font-bold tabular">
                        <Money amount={row.balance_minor} currency={baseCurrency} />
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
              <tfoot>
                <tr style={{ fontSize: 14 }}>
                  <td colSpan={3} style={{ textAlign: 'right', fontWeight: 800 }}>
                    Total Trial Balance:
                  </td>
                  <td className="text-right font-bold">
                    <Money amount={tbSummary.totalDebit} currency={baseCurrency} />
                  </td>
                  <td className="text-right font-bold">
                    <Money amount={tbSummary.totalCredit} currency={baseCurrency} />
                  </td>
                  <td className="text-right font-bold text-success">
                    {tbSummary.isBalanced ? 'Balanced' : 'Imbalance Detected'}
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>
        </Card>
      )}

      {/* 2. Journal Entries Tab */}
      {activeTab === 'journals' && (
        <Card
          title="General Journal Entries"
          subtitle="Showing recent posted ledger entries with audit lines"
          actions={
            <button
              type="button"
              className="btn btn-primary btn-sm"
              disabled={!can('journals.post')} onClick={() => setShowCreateJournal(true)}
            >
              <Plus size={13} /> New Journal Entry
            </button>
          }
        >
          {journals.data.length === 0 ? (
            <EmptyState
              title="No Journal Entries Found"
              description="Record a manual journal entry or post a document to view double-entry history."
              icon={BookOpen}
            />
          ) : (
            <>
              <div className="table-wrapper">
                <table>
                  <thead>
                    <tr>
                      <th style={{ width: 40 }}></th>
                      <th>Entry No</th>
                      <th>Date</th>
                      <th>Description</th>
                      <th>Source Type</th>
                      <th>Status</th>
                      <th>Action</th>
                    </tr>
                  </thead>
                  <tbody>
                    {journals.data.map(j => {
                      const isExpanded = expandedJournal === j.id;
                      const canReverse = can('journals.post') && j.status === 'posted' && (!j.source_type || ['manual_journal', 'bank_transfer'].includes(j.source_type)) && !j.reverses_entry_id;

                      return (
                        <React.Fragment key={j.id}>
                          <tr>
                            <td>
                              <button
                                type="button"
                                className="btn-ghost"
                                onClick={() => setExpandedJournal(isExpanded ? null : j.id)}
                                style={{ padding: 4 }}
                                aria-label="Expand lines"
                              >
                                {isExpanded ? <ChevronDown size={14} /> : <ChevronRight size={14} />}
                              </button>
                            </td>
                            <td className="font-semibold">{j.entry_no}</td>
                            <td>{j.entry_date}</td>
                            <td>
                              <div className="font-medium">{j.description}</div>
                              {j.reverses_entry_id && (
                                <div className="text-danger" style={{ fontSize: 11 }}>
                                  Reverses Entry #{j.reverses_entry_id}
                                </div>
                              )}
                            </td>
                            <td>
                              <span className="badge badge-neutral uppercase">
                                {j.source_type || 'Manual Entry'}
                              </span>
                            </td>
                            <td>
                              <StatusBadge value={j.status} />
                            </td>
                            <td>
                              {canReverse && (
                                <button
                                  type="button"
                                  className="btn btn-secondary btn-sm"
                                  onClick={() => setReversingJournal(j)}
                                  title="Post a reversing entry"
                                >
                                  <RotateCcw size={12} /> Reverse
                                </button>
                              )}
                            </td>
                          </tr>

                          {/* Expanded Journal Lines */}
                          {isExpanded && j.lines && (
                            <tr>
                              <td colSpan={7} style={{ background: 'var(--tsl-surface-soft)', padding: 16 }}>
                                <div style={{ fontWeight: 600, fontSize: 12, marginBottom: 8 }}>
                                  Contributing Double-Entry Lines:
                                </div>
                                <table style={{ background: 'var(--tsl-surface)' }}>
                                  <thead>
                                    <tr>
                                      <th>Account</th>
                                      <th>Memo</th>
                                      <th className="text-right">Debit</th>
                                      <th className="text-right">Credit</th>
                                    </tr>
                                  </thead>
                                  <tbody>
                                    {j.lines.map(line => (
                                      <tr key={line.id}>
                                        <td>
                                          <span className="font-semibold">{line.account?.code}</span> ·{' '}
                                          {line.account?.name}
                                        </td>
                                        <td className="text-muted">{line.memo || '—'}</td>
                                        <td className="text-right font-medium tabular">
                                          {line.debit_minor > 0 ? (
                                            <Money amount={line.debit_minor} currency={baseCurrency} />
                                          ) : (
                                            '—'
                                          )}
                                        </td>
                                        <td className="text-right font-medium tabular">
                                          {line.credit_minor > 0 ? (
                                            <Money amount={line.credit_minor} currency={baseCurrency} />
                                          ) : (
                                            '—'
                                          )}
                                        </td>
                                      </tr>
                                    ))}
                                  </tbody>
                                </table>
                              </td>
                            </tr>
                          )}
                        </React.Fragment>
                      );
                    })}
                  </tbody>
                </table>
              </div>
              <Pagination p={journals} />
            </>
          )}
        </Card>
      )}

      {/* 3. Chart of Accounts Tab */}
      {activeTab === 'accounts' && (
        <Card
          title="Chart of Accounts"
          subtitle="Configured general ledger accounts"
          actions={
            <button
              type="button"
              className="btn btn-primary btn-sm"
              disabled={!can('accounting.manage')} onClick={() => setShowCreateAccount(true)}
            >
              <Plus size={13} /> Add Account
            </button>
          }
        >
          <div className="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th>Code</th>
                  <th>Account Name</th>
                  <th>Category</th>
                  <th>Subtype</th>
                  <th>Normal Balance</th>
                  <th>System</th>
                </tr>
              </thead>
              <tbody>
                {accounts.map(acc => (
                  <tr key={acc.id}>
                    <td className="font-semibold">{acc.code}</td>
                    <td className="font-medium">{acc.name}</td>
                    <td>
                      <span className="badge badge-neutral uppercase">{acc.type}</span>
                    </td>
                    <td>{acc.subtype || '—'}</td>
                    <td className="capitalize">{acc.normal_balance}</td>
                    <td>
                      {acc.system ? (
                        <span className="badge badge-info">System</span>
                      ) : (
                        <span className="badge badge-neutral">Custom</span>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      {/* 4. Fiscal Periods Tab */}
      {activeTab === 'periods' && (
        <Card
          title="Accounting Fiscal Periods"
          subtitle="Monthly periods and period lock controls"
          actions={
            <button
              type="button"
              className="btn btn-secondary btn-sm"
              disabled={!can('periods.manage')} onClick={() => setShowCreateFY(true)}
            >
              <Plus size={13} /> Create Fiscal Year
            </button>
          }
        >
          {periods.length === 0 ? (
            <EmptyState
              title="No Accounting Periods Found"
              description="Create a new fiscal year to generate standard monthly accounting periods."
              action={
                <button
                  type="button"
                  className="btn btn-primary btn-sm"
                  disabled={!can('periods.manage')} onClick={() => setShowCreateFY(true)}
                >
                  Create Fiscal Year
                </button>
              }
              icon={Calendar}
            />
          ) : (
            <div className="table-wrapper">
              <table>
                <thead>
                  <tr>
                    <th>Period Name</th>
                    <th>Start Date</th>
                    <th>End Date</th>
                    <th>Status</th>
                    <th>Lock Timestamp</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  {periods.map(p => (
                    <tr key={p.id}>
                      <td className="font-semibold">{p.name}</td>
                      <td>{p.starts_on}</td>
                      <td>{p.ends_on}</td>
                      <td>
                        <StatusBadge value={p.status} />
                      </td>
                      <td className="text-muted" style={{ fontSize: 11 }}>
                        {p.locked_at ? p.locked_at.slice(0, 19).replace('T', ' ') : '—'}
                      </td>
                      <td>
                        <Link href="/accounting/close" className="btn btn-outline btn-sm">
                          Close Checklist
                        </Link>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Card>
      )}

      {/* Create Account Modal */}
      <Modal
        isOpen={showCreateAccount}
        onClose={() => setShowCreateAccount(false)}
        title="Add General Ledger Account"
      >
        <ErrorSummary errors={accountForm.errors} />
        <form onSubmit={handleCreateAccount} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="code">Account Code (Unique)</label>
              <input
                id="code"
                type="text"
                value={accountForm.data.code}
                onChange={e => accountForm.setData('code', e.target.value)}
                placeholder="e.g. 6250"
                required
              />
              <FieldError error={accountForm.errors.code} />
            </div>

            <div className="form-group">
              <label htmlFor="normal_balance">Normal Balance</label>
              <select
                id="normal_balance"
                value={accountForm.data.normal_balance}
                onChange={e => accountForm.setData('normal_balance', e.target.value as any)}
                required
              >
                <option value="debit">Debit (Assets, Expenses)</option>
                <option value="credit">Credit (Liabilities, Equity, Income)</option>
              </select>
            </div>
          </div>

          <div className="form-group">
            <label htmlFor="acc_name">Account Name</label>
            <input
              id="acc_name"
              type="text"
              value={accountForm.data.name}
              onChange={e => accountForm.setData('name', e.target.value)}
              placeholder="e.g. Software & Subscriptions"
              required
            />
            <FieldError error={accountForm.errors.name} />
          </div>

          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="type">Account Category (Type)</label>
              <select
                id="type"
                value={accountForm.data.type}
                onChange={e => accountForm.setData('type', e.target.value as any)}
                required
              >
                <option value="asset">Asset</option>
                <option value="liability">Liability</option>
                <option value="equity">Equity</option>
                <option value="income">Income</option>
                <option value="other_income">Other Income</option>
                <option value="expense">Expense</option>
                <option value="cost_of_sales">Cost of Sales</option>
              </select>
            </div>

            <div className="form-group">
              <label htmlFor="subtype">Subtype (Optional)</label>
              <input
                id="subtype"
                type="text"
                list="account-subtypes"
                value={accountForm.data.subtype}
                onChange={e => accountForm.setData('subtype', e.target.value)}
                placeholder="e.g. current_asset, operating"
              />
              <datalist id="account-subtypes">
                {accountForm.data.type === "expense" && <option value="current_tax_expense">Current tax expense</option>}
                {accountForm.data.type === "asset" && <option value="deferred_tax_asset">Deferred tax asset</option>}
                {accountForm.data.type === "expense" && <option value="deferred_tax_expense">Deferred tax expense</option>}
                {accountForm.data.type === "equity" && <>
                  <option value="deferred_tax_oci">Deferred tax recognised in OCI</option>
                  <option value="deferred_tax_equity">Deferred tax recognised directly in equity</option>
                </>}
                {accountForm.data.type === "liability" && <>
                  <option value="current_cit_payable">Company income tax payable</option>
                  <option value="development_levy_payable">Development levy payable</option>
                  <option value="effective_tax_payable">Effective tax top-up payable</option>
                  <option value="deferred_tax_liability">Deferred tax liability</option>
                </>}
              </datalist>
            </div>
          </div>

          <div className="modal-footer">
            <button
              type="button"
              className="btn btn-secondary"
              onClick={() => setShowCreateAccount(false)}
            >
              Cancel
            </button>
            <button
              type="submit"
              className="btn btn-primary"
              disabled={accountForm.processing || !can('accounting.manage')}
            >
              {accountForm.processing ? 'Saving...' : 'Add Account'}
            </button>
          </div>
        </form>
      </Modal>

      {/* Create Manual Journal Modal */}
      <Modal
        isOpen={showCreateJournal}
        onClose={() => setShowCreateJournal(false)}
        title="Record Manual Journal Entry"
        size="large"
      >
        <ErrorSummary errors={journalForm.errors} />
        <form onSubmit={handleCreateJournal} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="journal_date">Journal Date</label>
              <input
                id="journal_date"
                type="date"
                value={journalForm.data.date}
                onChange={e => journalForm.setData('date', e.target.value)}
                required
              />
              <FieldError error={journalForm.errors.date} />
            </div>

            <div className="form-group">
              <label htmlFor="journal_desc">Description / Reference</label>
              <input
                id="journal_desc"
                type="text"
                value={journalForm.data.description}
                onChange={e => journalForm.setData('description', e.target.value)}
                placeholder="e.g. Accrual adjustment, Capital introduction"
                required
              />
              <FieldError error={journalForm.errors.description} />
            </div>
          </div>

          {/* Lines Table */}
          <p className="field-hint">On smaller screens, scroll the journal lines horizontally to reach every field.</p>
          <div className="table-wrapper" role="region" aria-label="Journal lines" tabIndex={0}>
            <table className="journal-lines-table">
              <thead>
                <tr>
                  <th style={{ width: '40%' }}>Account</th>
                  <th style={{ width: '20%' }}>Debit ({baseCurrency})</th>
                  <th style={{ width: '20%' }}>Credit ({baseCurrency})</th>
                  <th style={{ width: '20%' }}>Line Memo</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                {journalForm.data.lines.map((line, idx) => (
                  <tr key={idx}>
                    <td>
                      <select
                        value={line.account_id}
                        onChange={e => updateJournalLine(idx, 'account_id', e.target.value)}
                        aria-label={`Journal line ${idx + 1} account`}
                        required
                      >
                        <option value="">Select general ledger account</option>
                        {accounts.map(acc => (
                          <option key={acc.id} value={acc.id}>
                            {acc.code} · {acc.name} ({acc.type})
                          </option>
                        ))}
                      </select>
                    </td>
                    <td>
                      <input
                        type="number"
                        step="0.01"
                        min="0"
                        value={line.debit}
                        onChange={e => updateJournalLine(idx, 'debit', e.target.value)}
                        placeholder="0.00"
                        className="money"
                        aria-label={`Journal line ${idx + 1} debit amount`}
                      />
                    </td>
                    <td>
                      <input
                        type="number"
                        step="0.01"
                        min="0"
                        value={line.credit}
                        onChange={e => updateJournalLine(idx, 'credit', e.target.value)}
                        placeholder="0.00"
                        className="money"
                        aria-label={`Journal line ${idx + 1} credit amount`}
                      />
                    </td>
                    <td>
                      <input
                        type="text"
                        value={line.memo}
                        onChange={e => updateJournalLine(idx, 'memo', e.target.value)}
                        placeholder="Memo..."
                        aria-label={`Journal line ${idx + 1} memo`}
                      />
                      <FinancialClassification options={dimensionOptions} value={line}
                        select={(field, value) => updateJournalLine(idx, field, value)} />
                    </td>
                    <td style={{ textAlign: 'center' }}>
                      {journalForm.data.lines.length > 2 && (
                        <button
                          type="button"
                          className="btn-ghost"
                          onClick={() => removeJournalLine(idx)}
                          aria-label={`Remove journal line ${idx + 1}`}
                          style={{ color: 'var(--tsl-danger)', minWidth: 44, minHeight: 44, padding: 8 }}
                        >
                          <Trash2 size={15} />
                        </button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
              <tfoot>
                <tr>
                  <td style={{ textAlign: 'right', fontWeight: 700 }}>Totals:</td>
                  <td className="text-right font-bold tabular">
                    <Money amount={journalTotals.debits} currency={baseCurrency} />
                  </td>
                  <td className="text-right font-bold tabular">
                    <Money amount={journalTotals.credits} currency={baseCurrency} />
                  </td>
                  <td colSpan={2}>
                    <span
                      className={`badge ${
                        journalTotals.isBalanced ? 'badge-success' : 'badge-danger'
                      }`}
                    >
                      {journalTotals.isBalanced
                        ? '✓ Balanced'
                        : `Difference: ${minorToDecimal(journalTotals.diff)}; use one positive debit or credit per line.`}
                    </span>
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>

          <button
            type="button"
            className="btn btn-secondary btn-sm"
            onClick={addJournalLine}
            style={{ alignSelf: 'flex-start' }}
          >
            <Plus size={14} /> Add Line
          </button>

          <div className="modal-footer">
            <button
              type="button"
              className="btn btn-secondary"
              onClick={() => setShowCreateJournal(false)}
            >
              Cancel
            </button>
            <button
              type="submit"
              className="btn btn-primary"
              disabled={journalForm.processing || !journalTotals.isBalanced || !can('journals.post')}
            >
              {journalForm.processing ? 'Posting...' : 'Post Balanced Journal'}
            </button>
          </div>
        </form>
      </Modal>

      {/* Reverse Journal Modal */}
      <Modal
        isOpen={reversingJournal !== null}
        onClose={() => setReversingJournal(null)}
        title={`Reverse Journal Entry: ${reversingJournal?.entry_no || ''}`}
      >
        <ErrorSummary errors={reverseForm.errors} />
        <form onSubmit={handleReverseJournal} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          <div
            style={{
              padding: 12,
              background: 'var(--tsl-warning-soft)',
              borderRadius: 'var(--tsl-radius-input)',
              fontSize: 12,
              color: 'var(--tsl-warning-dark)',
            }}
          >
            {actionReviewRequired
              ? 'An authorised colleague reviews this request before the reversal can post.'
              : 'A reversal creates an opposite debit/credit journal entry on the specified date. The original entry remains in the audit trail.'}
          </div>

          <div className="form-group">
            <label htmlFor="rev_date">Reversal Date</label>
            <input
              id="rev_date"
              type="date"
              value={reverseForm.data.date}
              onChange={e => reverseForm.setData('date', e.target.value)}
              required
            />
            <FieldError error={reverseForm.errors.date} />
          </div>

          <div className="form-group">
            <label htmlFor="reason">Mandatory Audit Reason (8 to 500 characters)</label>
            <textarea
              id="reason"
              rows={3}
              value={reverseForm.data.reason}
              onChange={e => reverseForm.setData('reason', e.target.value)}
              placeholder="Explain why this entry is being reversed (e.g. Duplicate posting, correction of account code)..."
              required
              minLength={8}
              maxLength={500}
            />
            <FieldError error={reverseForm.errors.reason} />
          </div>

          <div className="modal-footer">
            <button
              type="button"
              className="btn btn-secondary"
              onClick={() => setReversingJournal(null)}
            >
              Cancel
            </button>
            <button
              type="submit"
              className="btn btn-danger"
              disabled={reverseForm.processing || reverseForm.data.reason.trim().length < 8 || !can('journals.post')}
            >
              {reverseForm.processing ? 'Saving...' : actionReviewRequired ? 'Request Journal Reversal' : 'Post Reversing Journal'}
            </button>
          </div>
        </form>
      </Modal>

      {/* Create Fiscal Year Modal */}
      <Modal
        isOpen={showCreateFY}
        onClose={() => setShowCreateFY(false)}
        title="Create Fiscal Year"
      >
        <ErrorSummary errors={fyForm.errors} />
        <form onSubmit={handleCreateFY} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          <div className="form-group">
            <label htmlFor="fy_name">Fiscal Year Name</label>
            <input
              id="fy_name"
              type="text"
              value={fyForm.data.name}
              onChange={e => fyForm.setData('name', e.target.value)}
              placeholder="e.g. FY 2026, Financial Year 2026/2027"
              required
            />
            <FieldError error={fyForm.errors.name} />
          </div>

          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="starts_on">Starts On</label>
              <input
                id="starts_on"
                type="date"
                value={fyForm.data.starts_on}
                onChange={e => fyForm.setData('starts_on', e.target.value)}
                required
              />
              <FieldError error={fyForm.errors.starts_on} />
            </div>

            <div className="form-group">
              <label htmlFor="ends_on">Ends On</label>
              <input
                id="ends_on"
                type="date"
                value={fyForm.data.ends_on}
                onChange={e => fyForm.setData('ends_on', e.target.value)}
                required
              />
              <FieldError error={fyForm.errors.ends_on} />
            </div>
          </div>

          <span className="field-hint">
            Maximum 371 days. Standard monthly accounting periods will be generated automatically.
          </span>

          <div className="modal-footer">
            <button
              type="button"
              className="btn btn-secondary"
              onClick={() => setShowCreateFY(false)}
            >
              Cancel
            </button>
            <button
              type="submit"
              className="btn btn-primary"
              disabled={fyForm.processing || !can('periods.manage')}
            >
              {fyForm.processing ? 'Creating...' : 'Create Fiscal Year'}
            </button>
          </div>
        </form>
      </Modal>
    </AppLayout>
  );
}
import { FinancialClassification, emptyClassification, type ClassificationOptions } from '@/Components/FinancialClassification';
