import React, { useState } from 'react';
import { Head, useForm, router, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
  Title,
  Card,
  Money,
  StatusBadge,
  Modal,
  Pagination,
  ErrorSummary,
  FieldError,
  EmptyState,
  decimalToMinor,
  minorToDecimal,
} from '@/Components/UI';
import {
  BankAccount,
  BankTransaction,
  Account,
  PageList,
  SharedProps,
} from '@/types';
import {
  Landmark,
  Upload,
  Scale,
  Plus,
  FileText,
  AlertCircle,
  CheckCircle2,
  Calendar,
} from 'lucide-react';

interface BankingIndexProps {
  bankAccounts: BankAccount[];
  selected: number | null;
  transactions: PageList<BankTransaction> | null;
  ledgerAccounts: Account[];
  balanceDate: string;
  selectedReconciliation: null | { period_end: string; statement_balance_minor: number; ledger_balance_minor: number; difference_minor: number; status: string };
}

export default function BankingIndex({
  bankAccounts = [],
  selected,
  transactions,
  ledgerAccounts = [],
  balanceDate,
  selectedReconciliation,
}: BankingIndexProps) {
  const { company, auth } = usePage<SharedProps>().props;
  const can = (permission: string) => auth.permissions.includes(permission);
  const baseCurrency = company?.base_currency || 'NGN';

  const selectedBank = bankAccounts.find(b => String(b.id) === String(selected)) || bankAccounts[0] || null;

  // Modals state
  const [showCreateAccount, setShowCreateAccount] = useState(false);
  const [showImportModal, setShowImportModal] = useState(false);
  const [showReconcileModal, setShowReconcileModal] = useState(false);

  // Create Bank Account Form
  const createForm = useForm({
    ledger_account_id: '',
    name: '',
    bank_name: '',
    account_number: '',
    currency: baseCurrency,
  });

  const handleCreateAccount = (e: React.FormEvent) => {
    e.preventDefault();
    if (!can('banking.manage')) return;
    createForm.post('/banking/accounts', {
      onSuccess: () => {
        setShowCreateAccount(false);
        createForm.reset();
      },
    });
  };

  // Statement Import Form
  const importForm = useForm<{ file: File | null }>({
    file: null,
  });

  const handleImport = (e: React.FormEvent) => {
    e.preventDefault();
    if (!selectedBank || !can('banking.import')) return;
    importForm.post(`/banking/${selectedBank.id}/import`, {
      forceFormData: true,
      onSuccess: () => {
        setShowImportModal(false);
        importForm.reset();
      },
    });
  };

  // Reconciliation Form
  const reconcileForm = useForm({
    period_end: balanceDate,
    statement_balance: '',
  });

  const handleReconcile = (e: React.FormEvent) => {
    e.preventDefault();
    if (!selectedBank || !can('banking.reconcile')) return;
    reconcileForm.post(`/banking/${selectedBank.id}/reconcile`, {
      onSuccess: () => {
        setShowReconcileModal(false);
      },
    });
  };

  // Live reconciliation difference calculation
  const statementAmount = decimalToMinor(reconcileForm.data.statement_balance);
  const balanceLoaded = balanceDate === reconcileForm.data.period_end;
  const reconcileDiff = statementAmount !== null && selectedBank && balanceLoaded
    ? statementAmount - BigInt(selectedBank.ledger_balance_minor) : null;
  const loadPeriodBalance = () => {
    if (!selectedBank || !reconcileForm.data.period_end) return;
    router.get('/banking', { bank_account: selectedBank.id, period_end: reconcileForm.data.period_end },
      { preserveState: true, preserveScroll: true });
  };

  return (
    <AppLayout>
      <Head title="Banking & Reconciliation — TSL Business" />

      <Title
        title="Banking & Cash Management"
        sub="Monitor bank balances, import statements, and perform functional-currency reconciliation."
        actions={
          <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
            <button
              type="button"
              className="btn btn-primary"
              disabled={!can('banking.manage')} onClick={() => setShowCreateAccount(true)}
            >
              <Plus size={14} /> New Bank Account
            </button>
            {selectedBank && (
              <>
                <button
                  type="button"
                  className="btn btn-secondary"
                  disabled={!can('banking.import')} onClick={() => setShowImportModal(true)}
                >
                  <Upload size={14} /> Import Statement
                </button>
                <button
                  type="button"
                  className="btn btn-outline"
                  disabled={!can('banking.reconcile')} onClick={() => setShowReconcileModal(true)}
                >
                  <Scale size={14} /> Reconcile Account
                </button>
              </>
            )}
          </div>
        }
      />

      {selectedReconciliation && <Card title={`Saved Reconciliation · ${selectedBank?.name || ''} · ${balanceDate}`}>
        <StatusBadge value={selectedReconciliation.status} />
        <p>Statement: <Money amount={selectedReconciliation.statement_balance_minor} currency={baseCurrency} /> · Ledger at period end: <Money amount={selectedReconciliation.ledger_balance_minor} currency={baseCurrency} /> · Difference: <Money amount={selectedReconciliation.difference_minor} currency={baseCurrency} />.</p>
        <p className="field-hint">This is the server-calculated saved result. Imported statement rows remain unmatched unless a separate matching workflow is completed.</p>
      </Card>}

      {/* Bank Account Overview Cards */}
      <div className="grid grid-cols-3" style={{ marginBottom: 20 }}>
        {bankAccounts.length === 0 ? (
          <div className="wide">
            <Card>
              <EmptyState
                title="No Bank Accounts Configured"
                description="Link your company cash or bank general-ledger account to start tracking transactions."
                action={
                  <button
                    type="button"
                    className="btn btn-primary btn-sm"
                    disabled={!can('banking.manage')} onClick={() => setShowCreateAccount(true)}
                  >
                    Add Bank Account
                  </button>
                }
                icon={Landmark}
              />
            </Card>
          </div>
        ) : (
          bankAccounts.map(b => {
            const isSelected = selectedBank?.id === b.id;
            return (
              <div
                key={b.id}
                className={`stat-card ${isSelected ? 'clickable' : ''}`}
                style={{
                  borderWidth: isSelected ? 2 : 1,
                  borderColor: isSelected ? 'var(--tsl-blue)' : 'var(--tsl-border)',
                }}
                onClick={() => router.get('/banking', { bank_account: b.id, period_end: balanceDate })}
              >
                <div className="stat-card-label">
                  <span>{b.bank_name || 'Bank Account'}</span>
                  {isSelected && <span className="badge badge-info">Active Selection</span>}
                </div>
                <div style={{ fontSize: 16, fontWeight: 700, margin: '2px 0' }}>{b.name}</div>
                {b.account_number && (
                  <div className="text-muted" style={{ fontSize: 12 }}>
                    Acc: {b.account_number}
                  </div>
                )}
                <div style={{ marginTop: 8, paddingTop: 8, borderTop: '1px solid var(--tsl-border)' }}>
                  <span className="text-muted" style={{ fontSize: 11 }}>
                    General Ledger Balance at {balanceDate}:
                  </span>
                  <div style={{ fontSize: 20, fontWeight: 800 }}>
                    <Money amount={b.ledger_balance_minor} currency={b.currency} />
                  </div>
                </div>
              </div>
            );
          })
        )}
      </div>

      {/* Transactions Section */}
      {selectedBank && (
        <Card
          title={`Transactions: ${selectedBank.name}`}
          subtitle={`Ledger balance at ${balanceDate}: ${minorToDecimal(selectedBank.ledger_balance_minor)} ${selectedBank.currency}`}
          actions={
            <div style={{ display: 'flex', gap: 8 }}>
              <button
                type="button"
                className="btn btn-secondary btn-sm"
                disabled={!can('banking.import')} onClick={() => setShowImportModal(true)}
              >
                <Upload size={13} /> Import File
              </button>
              <button
                type="button"
                className="btn btn-primary btn-sm"
                disabled={!can('banking.reconcile')} onClick={() => setShowReconcileModal(true)}
              >
                <Scale size={13} /> Reconcile
              </button>
            </div>
          }
        >
          {!transactions || transactions.data.length === 0 ? (
            <EmptyState
              title="No Bank Transactions Found"
              description="Import a CSV, QIF, OFX, QFX or QBO bank statement to populate transaction activity."
              action={
                <button
                  type="button"
                  className="btn btn-primary btn-sm"
                  disabled={!can('banking.import')} onClick={() => setShowImportModal(true)}
                >
                  <Upload size={14} /> Import Statement
                </button>
              }
              icon={Landmark}
            />
          ) : (
            <>
              <div className="table-wrapper">
                <table>
                  <thead>
                    <tr>
                      <th>Date</th>
                      <th>Reference</th>
                      <th>Description</th>
                      <th>Source</th>
                      <th className="text-right">Amount</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    {transactions.data.map(tx => (
                      <tr key={tx.id}>
                        <td>{tx.transaction_date}</td>
                        <td className="font-semibold">{tx.reference || '—'}</td>
                        <td>{tx.description}</td>
                        <td>
                          <span className="badge badge-neutral uppercase">{tx.source}</span>
                        </td>
                        <td
                          className={`text-right font-bold tabular ${
                            tx.amount_minor >= 0 ? 'text-success' : 'text-danger'
                          }`}
                        >
                          <Money amount={tx.amount_minor} currency={tx.currency} />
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
      )}

      {/* Create Bank Account Modal */}
      <Modal
        isOpen={showCreateAccount}
        onClose={() => setShowCreateAccount(false)}
        title="Add Bank Account"
      >
        <ErrorSummary errors={createForm.errors} />
        <form onSubmit={handleCreateAccount} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          <div className="form-group">
            <label htmlFor="ledger_account_id">Associated Chart Account (Cash/Bank)</label>
            <select
              id="ledger_account_id"
              value={createForm.data.ledger_account_id}
              onChange={e => createForm.setData('ledger_account_id', e.target.value)}
              required
            >
              <option value="">Select general ledger cash/bank account</option>
              {ledgerAccounts.map(acc => (
                <option key={acc.id} value={acc.id}>
                  {acc.code} · {acc.name}
                </option>
              ))}
            </select>
            <FieldError error={createForm.errors.ledger_account_id} />
          </div>

          <div className="form-group">
            <label htmlFor="name">Display Account Name</label>
            <input
              id="name"
              type="text"
              value={createForm.data.name}
              onChange={e => createForm.setData('name', e.target.value)}
              placeholder="e.g. Zenith Corporate Naira Account"
              required
            />
            <FieldError error={createForm.errors.name} />
          </div>

          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="bank_name">Institution / Bank Name</label>
              <input
                id="bank_name"
                type="text"
                value={createForm.data.bank_name}
                onChange={e => createForm.setData('bank_name', e.target.value)}
                placeholder="e.g. Zenith Bank, GTBank, FirstBank"
              />
              <FieldError error={createForm.errors.bank_name} />
            </div>

            <div className="form-group">
              <label htmlFor="account_number">Account Number / IBAN</label>
              <input
                id="account_number"
                type="text"
                value={createForm.data.account_number}
                onChange={e => createForm.setData('account_number', e.target.value)}
                placeholder="e.g. 1012938475"
              />
              <FieldError error={createForm.errors.account_number} />
            </div>
          </div>

          <div className="form-group">
            <label htmlFor="currency">Currency</label>
            <input
              id="currency"
              type="text"
              value={createForm.data.currency}
              readOnly
              style={{ background: 'var(--tsl-surface-soft)' }}
            />
            <span className="field-hint">
              Bank accounts must match company functional currency ({baseCurrency}).
            </span>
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
              disabled={createForm.processing || !can('banking.manage')}
            >
              {createForm.processing ? 'Creating...' : 'Create Account'}
            </button>
          </div>
        </form>
      </Modal>

      {/* Statement Import Modal */}
      <Modal
        isOpen={showImportModal}
        onClose={() => setShowImportModal(false)}
        title={`Import Bank Statement: ${selectedBank?.name || ''}`}
      >
        <ErrorSummary errors={importForm.errors} />
        <form onSubmit={handleImport} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          <div
            style={{
              padding: 14,
              background: 'var(--tsl-surface-soft)',
              borderRadius: 'var(--tsl-radius-input)',
              border: '1px solid var(--tsl-border)',
              fontSize: 12,
              color: 'var(--tsl-text-muted)',
            }}
          >
            <div style={{ fontWeight: 700, color: 'var(--tsl-text)', marginBottom: 4 }}>
              Format Specifications:
            </div>
            <ul style={{ margin: 0, paddingLeft: 18 }}>
              <li>Supported formats: <strong>CSV, QIF, OFX, QFX, QBO</strong> (Max 20MB, up to 20,000 rows).</li>
              <li>CSV headings: <code>date</code> or <code>transaction date</code>; <code>description</code> or <code>narration</code>; <code>reference</code>; <code>amount</code> (signed) or <code>credit</code>/<code>debit</code>.</li>
              <li>Dates must follow standard ISO <code>YYYY-MM-DD</code> convention.</li>
              <li>Exact duplicate rows are safely skipped; existing records are preserved.</li>
            </ul>
          </div>

          <div className="form-group">
            <label htmlFor="file">Choose Statement File</label>
            <input
              id="file"
              type="file"
              accept=".csv,.qif,.ofx,.qfx,.qbo"
              onChange={e => importForm.setData('file', e.target.files?.[0] || null)}
              required
            />
            <FieldError error={importForm.errors.file} />
          </div>

          <div className="modal-footer">
            <button
              type="button"
              className="btn btn-secondary"
              onClick={() => setShowImportModal(false)}
            >
              Cancel
            </button>
            <button
              type="submit"
              className="btn btn-primary"
              disabled={importForm.processing || !importForm.data.file || !can('banking.import')}
            >
              {importForm.processing ? 'Importing Rows...' : 'Import Statement'}
            </button>
          </div>
        </form>
      </Modal>

      {/* Bank Reconciliation Modal */}
      <Modal
        isOpen={showReconcileModal}
        onClose={() => setShowReconcileModal(false)}
        title={`Bank Reconciliation: ${selectedBank?.name || ''}`}
      >
        <ErrorSummary errors={reconcileForm.errors} />
        <form onSubmit={handleReconcile} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          <div
            style={{
              padding: 12,
              background: 'var(--tsl-surface-soft)',
              borderRadius: 'var(--tsl-radius-input)',
              border: '1px solid var(--tsl-border)',
              fontSize: 12,
              color: 'var(--tsl-text-muted)',
            }}
          >
            Functional currency reconciliation compares your authentic bank statement ending
            balance against your general ledger balance at the specified period end.
          </div>

          <div className="form-group">
            <label htmlFor="period_end">Reconciliation Period End Date</label>
            <input
              id="period_end"
              type="date"
              value={reconcileForm.data.period_end}
              onChange={e => reconcileForm.setData('period_end', e.target.value)}
              required
            />
            <FieldError error={reconcileForm.errors.period_end} />
            {!balanceLoaded && <p role="status">Load the ledger for this date before comparing balances.</p>}
            <button type="button" className="btn btn-secondary btn-sm" onClick={loadPeriodBalance}>Load Ledger for Date</button>
          </div>

          <div className="form-group">
            <label htmlFor="statement_balance">
              Statement Ending Balance ({selectedBank?.currency || baseCurrency})
            </label>
            <input
              id="statement_balance"
              type="number"
              step="0.01"
              value={reconcileForm.data.statement_balance}
              onChange={e => reconcileForm.setData('statement_balance', e.target.value)}
              placeholder="0.00"
              required
            />
            <FieldError error={reconcileForm.errors.statement_balance} />
          </div>

          {/* Real-time comparison */}
          {selectedBank && balanceLoaded && statementAmount !== null && (
            <div
              style={{
                background: 'var(--tsl-surface-soft)',
                border: '1px solid var(--tsl-border)',
                borderRadius: 'var(--tsl-radius-card)',
                padding: '12px 16px',
                fontSize: 13,
              }}
            >
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
                <span>Statement Ending Balance:</span>
                <span className="font-semibold tabular">
                  <Money amount={statementAmount.toString()} currency={selectedBank.currency} />
                </span>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
                <span>General Ledger Balance at {balanceDate}:</span>
                <span className="font-semibold tabular">
                  <Money amount={selectedBank.ledger_balance_minor} currency={selectedBank.currency} />
                </span>
              </div>
              <div
                style={{
                  display: 'flex',
                  justifyContent: 'space-between',
                  paddingTop: 6,
                  borderTop: '1px dashed var(--tsl-border)',
                  fontWeight: 700,
                  color: reconcileDiff === BigInt(0) ? 'var(--tsl-success)' : 'var(--tsl-danger)',
                }}
              >
                <span>Calculated Variance (Difference):</span>
                <span className="tabular">
                  <Money amount={reconcileDiff?.toString()} currency={selectedBank.currency} />
                </span>
              </div>
              <div style={{ marginTop: 6, fontSize: 11 }}>
                {reconcileDiff === BigInt(0) ? (
                  <span className="text-success font-medium">✓ Statement matches general ledger exactly.</span>
                ) : (
                  <span className="text-danger font-medium">
                    ⚠ Variance detected. Review unposted receipts or pending bank charges.
                  </span>
                )}
              </div>
            </div>
          )}

          <div className="modal-footer">
            <button
              type="button"
              className="btn btn-secondary"
              onClick={() => setShowReconcileModal(false)}
            >
              Cancel
            </button>
            <button
              type="submit"
              className="btn btn-primary"
              disabled={reconcileForm.processing || !can('banking.reconcile') || !balanceLoaded || statementAmount === null}
            >
              {reconcileForm.processing ? 'Recording Reconciliation...' : 'Confirm Reconciliation'}
            </button>
          </div>
        </form>
      </Modal>
    </AppLayout>
  );
}
