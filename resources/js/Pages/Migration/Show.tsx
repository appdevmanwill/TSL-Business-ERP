import { companyToday } from '@/calendar';
import React, { useState } from 'react';
import { Head, router, useForm, Link, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
  Title,
  Card,
  StatCard,
  Money,
  StatusBadge,
  ConfirmDialog,
  ErrorSummary,
  FieldError,
  EmptyState,
} from '@/Components/UI';
import { MigrationJob, Account, Minor, SharedProps } from '@/types';
import {
  ArrowLeft,
  CheckCircle2,
  AlertTriangle,
  FileSpreadsheet,
  Lock,
  Layers,
  Sparkles,
  FileCheck2,
} from 'lucide-react';

interface MigrationShowProps {
  job: MigrationJob;
  validation: {
    debit_minor: Minor;
    credit_minor: Minor;
    difference_minor: Minor;
    unmapped: number;
    balanced: boolean;
  };
  accounts: Account[];
}

export default function MigrationShow({
  job,
  validation,
  accounts = [],
}: MigrationShowProps) {
  const { company, auth, errors } = usePage<SharedProps>().props;
  const canMap = auth.permissions.includes('migration.map');
  const canImport = auth.permissions.includes('migration.post');
  const [mappingBusy, setMappingBusy] = useState<number | null>(null);
  const baseCurrency = company?.base_currency || 'NGN';

  const isImported = job.status === 'imported';

  const importForm = useForm({
    date: companyToday(company?.timezone),
    confirmation: '',
  });

  const handleMapAccount = (itemId: number, accountId: string) => {
    if (job.status !== 'review' || !canMap || !accountId) return;
    setMappingBusy(itemId);
    router.put(
      `/migration/items/${itemId}`,
      { mapped_account_id: accountId },
      { preserveScroll: true, onFinish: () => setMappingBusy(null) }
    );
  };

  const handleImport = (e: React.FormEvent) => {
    e.preventDefault();
    if (!canImport || importForm.data.confirmation !== 'IMPORT HISTORICAL BALANCES') return;

    importForm.post(`/migration/${job.uuid}/import`);
  };

  const items = job.items || [];
  const brokenRefs = job.summary?.broken_reference_count || 0;
  const warnings = job.summary?.warnings || [];

  return (
    <AppLayout>
      <Head title={`Migration Review: ${job.source_filename || job.name} — TSL Business`} />

      <Title
        title={`Migration Review · ${job.source_filename || job.name}`}
        sub="Verify source file checksum, review automated account mappings, and balance trial accounts."
        actions={
          <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
            <Link href="/migration" className="btn btn-secondary">
              <ArrowLeft size={14} /> Back to Studio
            </Link>
            <StatusBadge value={job.status} />
          </div>
        }
      />

      <ErrorSummary errors={{ ...errors, ...importForm.errors }} />

      {/* Warnings & Broken References Notice */}
      {(brokenRefs > 0 || warnings.length > 0) && (
        <div
          style={{
            background: 'var(--tsl-warning-soft)',
            color: 'var(--tsl-warning-dark)',
            border: '1px solid var(--tsl-warning)',
            padding: 14,
            borderRadius: 'var(--tsl-radius-card)',
            marginBottom: 20,
            fontSize: 13,
          }}
        >
          <div style={{ display: 'flex', alignItems: 'center', gap: 8, fontWeight: 700, marginBottom: 4 }}>
            <AlertTriangle size={18} />
            <span>Structural Formula & Reference Warnings Detected</span>
          </div>
          <p style={{ margin: 0 }}>
            {brokenRefs > 0 && `${brokenRefs} broken #REF! formulas were identified in the source sheet. `}
            {warnings.map((w, i) => (
              <span key={i}>{w} </span>
            ))}
          </p>
        </div>
      )}

      {/* Key Stats Bar */}
      <div className="grid grid-cols-4" style={{ marginBottom: 20 }}>
        <StatCard
          label="Total Extracted Rows"
          value={String(items.length)}
          isMoney={false}
          meta={<span className="text-muted">Detected across sheets</span>}
        />
        <StatCard
          label="Unmapped Accounts"
          value={String(validation.unmapped)}
          isMoney={false}
          meta={
            <span
              style={{
                color: validation.unmapped === 0 ? 'var(--tsl-success)' : 'var(--tsl-warning)',
                fontWeight: 600,
              }}
            >
              {validation.unmapped === 0 ? '✓ All rows mapped' : '⚠ Action required'}
            </span>
          }
        />
        <StatCard
          label="Debit vs Credit Difference"
          value={validation.difference_minor}
          currency={baseCurrency}
          meta={
            <span
              style={{
                color: validation.balanced ? 'var(--tsl-success)' : 'var(--tsl-danger)',
                fontWeight: 600,
              }}
            >
              {validation.balanced ? '✓ Perfectly balanced' : '⚠ Imbalance detected'}
            </span>
          }
        />
        <StatCard
          label="Source Checksum (SHA-256)"
          value={job.source_sha256 ? `${job.source_sha256.slice(0, 10)}...` : 'Verified'}
          isMoney={false}
          meta={<span className="text-muted">Companywide duplicate protected</span>}
        />
      </div>

      {/* Account Mapping Grid */}
      <Card
        title="Account Mapping & Extraction Grid"
        subtitle="Review extracted accounts and assign them to your company chart of accounts"
      >
        {items.length === 0 ? (
          <EmptyState
            title="No Items Extracted"
            description="The uploaded source file did not yield valid trial balance rows."
            icon={FileSpreadsheet}
          />
        ) : (
          <div className="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th style={{ width: '28%' }}>Source Row / Label</th>
                  <th style={{ width: '15%' }}>Section / Location</th>
                  <th className="text-right" style={{ width: '12%' }}>Debit</th>
                  <th className="text-right" style={{ width: '12%' }}>Credit</th>
                  <th style={{ width: '10%' }}>Confidence</th>
                  <th style={{ width: '23%' }}>Mapped Account</th>
                </tr>
              </thead>
              <tbody>
                {items.map(item => {
                  const conf = parseFloat(String(item.confidence || 0)) * 100;
                  return (
                    <tr key={item.id}>
                      <td>
                        <div className="font-semibold">{item.source_label}</div>
                        {item.detected_type && (
                          <div className="text-muted" style={{ fontSize: 11 }}>
                            Type: {item.detected_type}
                          </div>
                        )}
                      </td>
                      <td>
                        <div className="text-muted" style={{ fontSize: 12 }}>
                          {item.source_section || 'Sheet 1'} · {item.source_location || '—'}
                        </div>
                      </td>
                      <td className="text-right font-medium tabular">
                        {item.debit_minor > 0 ? (
                          <Money amount={item.debit_minor} currency={baseCurrency} />
                        ) : (
                          '—'
                        )}
                      </td>
                      <td className="text-right font-medium tabular">
                        {item.credit_minor > 0 ? (
                          <Money amount={item.credit_minor} currency={baseCurrency} />
                        ) : (
                          '—'
                        )}
                      </td>
                      <td>
                        <span
                          className={`badge ${
                            conf >= 80
                              ? 'badge-success'
                              : conf >= 50
                              ? 'badge-warning'
                              : 'badge-neutral'
                          }`}
                        >
                          {conf.toFixed(0)}%
                        </span>
                      </td>
                      <td>
                        <select
                          value={item.mapped_account_id || ''}
                          onChange={e => handleMapAccount(item.id, e.target.value)}
                          disabled={job.status !== 'review' || !canMap || mappingBusy !== null}
                          style={{ minHeight: 32, padding: '4px 8px', fontSize: 12 }}
                        >
                          <option value="">Select target chart account...</option>
                          {accounts.filter(acc => acc.active).map(acc => (
                            <option key={acc.id} value={acc.id}>
                              {acc.code} · {acc.name} ({acc.type})
                            </option>
                          ))}
                        </select>
                        {item.validation_status !== 'mapped' && <div className="field-hint">Suggested account; review is still required.</div>}
                        {job.status === 'review' && canMap && item.mapped_account_id && item.validation_status !== 'mapped' && (
                          <button type="button" className="btn btn-secondary btn-sm" disabled={mappingBusy !== null}
                            onClick={() => handleMapAccount(item.id, String(item.mapped_account_id))}>
                            {mappingBusy === item.id ? 'Confirming...' : 'Confirm This Mapping'}
                          </button>
                        )}
                        {item.validation_status === 'mapped' && <span className="badge badge-success">Reviewed</span>}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
              <tfoot>
                <tr>
                  <td colSpan={2} style={{ textAlign: 'right', fontWeight: 700 }}>
                    Extracted Totals:
                  </td>
                  <td className="text-right font-bold tabular">
                    <Money amount={validation.debit_minor} currency={baseCurrency} />
                  </td>
                  <td className="text-right font-bold tabular">
                    <Money amount={validation.credit_minor} currency={baseCurrency} />
                  </td>
                  <td colSpan={2}>
                    <span
                      className={`badge ${
                        validation.balanced ? 'badge-success' : 'badge-danger'
                      }`}
                    >
                      {validation.balanced
                        ? '✓ Balanced'
                        : `Variance: ${(validation.difference_minor / 100).toFixed(2)}`}
                    </span>
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>
        )}
      </Card>

      {/* Historical Import Gate Card */}
      <Card
        title="Historical Import Gate"
        subtitle="Final verification and immutable opening ledger creation"
      >
        {isImported ? (
          <div
            style={{
              padding: 16,
              background: 'var(--tsl-success-soft)',
              color: 'var(--tsl-success-dark)',
              borderRadius: 'var(--tsl-radius-card)',
              display: 'flex',
              alignItems: 'center',
              gap: 12,
            }}
          >
            <CheckCircle2 size={24} />
            <div>
              <div style={{ fontSize: 15, fontWeight: 700 }}>
                Historical Balances Successfully Imported
              </div>
              <div style={{ fontSize: 13, marginTop: 2 }}>
                Approved by User #{job.approved_by} on {job.approved_at?.slice(0, 10)}. This
                migration dataset is now permanent and locked against modification.
              </div>
            </div>
          </div>
        ) : (
          <form onSubmit={handleImport} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
            <div
              style={{
                background: 'var(--tsl-surface-soft)',
                padding: 14,
                borderRadius: 'var(--tsl-radius-input)',
                border: '1px solid var(--tsl-border)',
                fontSize: 12,
                color: 'var(--tsl-text-muted)',
              }}
            >
              <div style={{ fontWeight: 700, color: 'var(--tsl-text)', marginBottom: 4 }}>
                Accounting Import Rules:
              </div>
              <ul style={{ margin: 0, paddingLeft: 18 }}>
                <li>All rows must be assigned to an active company account (Unmapped: {validation.unmapped}).</li>
                <li>Debits must equal credits exactly (Difference: {(validation.difference_minor / 100).toFixed(2)}).</li>
                <li>Duplicate imports of the same file checksum within this company are blocked.</li>
              </ul>
            </div>

            <div className="grid grid-cols-2">
              <div className="form-group">
                <label htmlFor="import_date">Historical Opening Balance Date</label>
                <input
                  id="import_date"
                  type="date"
                  value={importForm.data.date}
                  onChange={e => importForm.setData('date', e.target.value)}
                  required
                />
                <FieldError error={importForm.errors.date} />
              </div>

              <div className="form-group">
                <label htmlFor="confirmation">
                  Type <strong>IMPORT HISTORICAL BALANCES</strong> to confirm:
                </label>
                <input
                  id="confirmation"
                  type="text"
                  value={importForm.data.confirmation}
                  onChange={e => importForm.setData('confirmation', e.target.value)}
                  placeholder="IMPORT HISTORICAL BALANCES"
                  required
                />
                <FieldError error={importForm.errors.confirmation} />
              </div>
            </div>

            <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 10 }}>
              <button
                type="submit"
                className="btn btn-primary btn-lg"
                disabled={
                  importForm.processing ||
                  !canImport || job.status !== 'review' ||
                  !validation.balanced ||
                  validation.unmapped > 0 ||
                  importForm.data.confirmation !== 'IMPORT HISTORICAL BALANCES'
                }
              >
                {importForm.processing ? 'Importing Ledger...' : 'Post Historical Opening Balances'}
              </button>
            </div>
          </form>
        )}
      </Card>
    </AppLayout>
  );
}
