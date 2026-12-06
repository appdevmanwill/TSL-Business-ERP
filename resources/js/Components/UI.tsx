import React, { useState, useEffect, useRef, useId } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import {
  CheckCircle,
  AlertCircle,
  Clock,
  FileText,
  XCircle,
  Lock,
  Unlock,
  Eye,
  EyeOff,
  Sparkles,
  Download,
  Upload,
  AlertTriangle,
  X,
  FileCheck,
  Building2,
  Trash2,
} from 'lucide-react';
import { Id, Minor, Decimal, Attachment, ExplainResponse, FinancialMetric, SharedProps } from '../types';

/* -------------------------------------------------------------
 * Money Formatter
 * ----------------------------------------------------------- */
interface MoneyProps {
  amount?: Minor | Decimal | null;
  currency?: string;
  isMinor?: boolean;
  mask?: boolean;
  className?: string;
}

/** Convert an integer minor-unit value without a floating-point division. */
export const minorToDecimal = (value: number | string | bigint): string => {
  if (typeof value === 'number' && !Number.isSafeInteger(value)) throw new Error('Unsafe minor-unit amount.');
  if (!/^[+-]?\d+$/.test(String(value))) throw new Error('Invalid minor-unit amount.');
  const minor = BigInt(value);
  const absolute = minor < 0n ? -minor : minor;
  return `${minor < 0n ? '-' : ''}${absolute / 100n}.${String(absolute % 100n).padStart(2, '0')}`;
};

/** Strict two-decimal user input parser; null means invalid, never a guessed amount. */
export const decimalToMinor = (value: string): bigint | null => {
  const match = /^([+-]?)(\d+)(?:\.(\d{1,2}))?$/.exec(value.trim());
  if (!match) return null;
  const minor = BigInt(match[2]) * 100n + BigInt((match[3] || '').padEnd(2, '0'));
  return match[1] === '-' ? -minor : minor;
};

export const formatMoney = (
  amount: Minor | Decimal | null | undefined,
  currency = 'NGN',
  isMinor = true,
  locale = 'en-NG'
): string => {
  if (amount === null || amount === undefined) return '—';
  try {
    if (!isMinor) return new Intl.NumberFormat(locale, { style: 'currency', currency, minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(amount));
    const decimal = minorToDecimal(amount);
    const negative = decimal.startsWith('-');
    const [whole, fraction] = decimal.replace('-', '').split('.');
    const formatter = new Intl.NumberFormat(locale, { style: 'currency', currency, minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const groupedWhole = new Intl.NumberFormat(locale, { maximumFractionDigits: 0 }).format(BigInt(whole));
    // Format a signed template, then replace its digits with the exact BigInt parts.
    let emittedInteger = false;
    return formatter.formatToParts(negative ? -1 : 1).map(part => {
      if (part.type === 'integer') { if (emittedInteger) return ''; emittedInteger = true; return groupedWhole; }
      if (part.type === 'group') return '';
      return part.type === 'fraction' ? fraction : part.value;
    }).join('');
  } catch {
    return '—';
  }
};

export const Money: React.FC<MoneyProps> = ({
  amount,
  currency = 'NGN',
  isMinor = true,
  mask = false,
  className = '',
}) => {
  const { company } = usePage<SharedProps>().props;
  if (mask) {
    return <span className={`money ${className}`}>••••••</span>;
  }
  const formatted = formatMoney(amount, currency, isMinor, company?.locale || 'en-NG');
  const isNegative = typeof amount === 'number' ? amount < 0 : parseFloat(String(amount || 0)) < 0;
  return (
    <span
      className={`money ${isNegative ? 'text-danger font-medium' : ''} ${className}`}
    >
      {formatted}
    </span>
  );
};

/* -------------------------------------------------------------
 * Status Badge Component (Icon + Label + Semantic Color)
 * ----------------------------------------------------------- */
export const StatusBadge: React.FC<{
  value?: string;
  status?: string;
  label?: string;
  className?: string;
}> = ({
  value,
  status,
  label: customLabel,
  className = '',
}) => {
  const effectiveVal = value || status || '';
  const val = effectiveVal.toLowerCase().trim();

  let badgeClass = 'badge-neutral';
  let Icon = Clock;

  if (['paid', 'posted', 'approved', 'active', 'complete', 'completed', 'balanced', 'mapped', 'verified', 'imported', 'success'].includes(val)) {
    badgeClass = 'badge-success';
    Icon = CheckCircle;
  } else if (['overdue', 'failed', 'rejected', 'banned', 'critical', 'error', 'unbalanced'].includes(val)) {
    badgeClass = 'badge-danger';
    Icon = XCircle;
  } else if (['draft', 'pending', 'review', 'warning', 'locked', 'unallocated', 'unclosed', 'inactive', 'suspended', 'incomplete', 'unmapped', 'unverified'].includes(val)) {
    badgeClass = 'badge-warning';
    Icon = val.includes('locked') ? Lock : AlertTriangle;
  } else if (val === 'open') {
    badgeClass = 'badge-info';
    Icon = Unlock;
  } else if (val.includes('ai') || val.includes('assist') || val.includes('suggested')) {
    badgeClass = 'badge-purple';
    Icon = Sparkles;
  }

  const label = customLabel || (effectiveVal ? effectiveVal.replace(/_/g, ' ') : 'Unknown');

  return (
    <span className={`badge ${badgeClass} ${className}`}>
      <Icon size={12} aria-hidden="true" />
      <span className="capitalize">{label}</span>
    </span>
  );
};

/* -------------------------------------------------------------
 * Title / Page Header
 * ----------------------------------------------------------- */
export const Title: React.FC<{
  title: string;
  sub?: string;
  actions?: React.ReactNode;
}> = ({ title, sub, actions }) => (
  <div className="tsl-page-header">
    <div className="tsl-page-title">
      <h1>{title}</h1>
      {sub && <p>{sub}</p>}
    </div>
    {actions && <div className="tsl-page-actions">{actions}</div>}
  </div>
);

/* -------------------------------------------------------------
 * Card Component
 * ----------------------------------------------------------- */
export const Card: React.FC<{
  title?: string;
  subtitle?: string;
  actions?: React.ReactNode;
  children: React.ReactNode;
  className?: string;
}> = ({ title, subtitle, actions, children, className = '' }) => (
  <section className={`card ${className}`}>
    {(title || actions) && (
      <div className="card-header">
        <div>
          {title && <h3>{title}</h3>}
          {subtitle && <p>{subtitle}</p>}
        </div>
        {actions && <div>{actions}</div>}
      </div>
    )}
    {children}
  </section>
);

/* -------------------------------------------------------------
 * Stat / KPI Card
 * ----------------------------------------------------------- */
export const StatCard: React.FC<{
  label: string;
  value: Minor | Decimal | string;
  currency?: string;
  isMoney?: boolean;
  meta?: React.ReactNode;
  onExplain?: () => void;
  clickable?: boolean;
}> = ({
  label,
  value,
  currency = 'NGN',
  isMoney = true,
  meta,
  onExplain,
  clickable = false,
}) => (
  <div className={`stat-card ${clickable ? 'clickable' : ''}`}>
    <div className="stat-card-label">
      <span>{label}</span>
      {onExplain && (
        <button
          type="button"
          onClick={e => {
            e.stopPropagation();
            onExplain();
          }}
          className="stat-card-explain-btn"
          title="View the posted ledger entries behind this number"
          aria-label={`Explain ${label}`}
        >
          <Sparkles size={10} />
          Explain
        </button>
      )}
    </div>
    <div className="stat-card-value">
      {isMoney ? (
        <Money amount={value} currency={currency} />
      ) : (
        value
      )}
    </div>
    {meta && <div className="stat-card-meta">{meta}</div>}
  </div>
);

/* -------------------------------------------------------------
 * Accessible Pagination
 * ----------------------------------------------------------- */
export const Pagination: React.FC<{
  p: {
    last_page?: number;
    links?: { url: string | null; label: string; active: boolean }[];
  } | null | undefined;
}> = ({ p }) => {
  if (!p || !p.last_page || p.last_page <= 1 || !p.links) return null;

  return (
    <nav className="pagination" aria-label="Pagination">
      {p.links.map((link, idx) => {
        const cleanLabel = link.label
          .replace(/&laquo;/g, '«')
          .replace(/&raquo;/g, '»');

        if (!link.url) {
          return (
            <span
              key={idx}
              className="text-muted"
            >{cleanLabel}</span>
          );
        }

        return (
          <Link
            key={idx}
            href={link.url}
            className={link.active ? 'active' : ''}
            aria-current={link.active ? 'page' : undefined}
          >{cleanLabel}</Link>
        );
      })}
    </nav>
  );
};

/* -------------------------------------------------------------
 * Accessible Modal & Dialog
 * ----------------------------------------------------------- */
export const Modal: React.FC<{
  isOpen: boolean;
  onClose: () => void;
  title: string;
  children: React.ReactNode;
  footer?: React.ReactNode;
  size?: 'normal' | 'large';
}> = ({ isOpen, onClose, title, children, footer, size = 'normal' }) => {
  const dialogRef = useRef<HTMLDivElement>(null);
  const closeRef = useRef(onClose);
  closeRef.current = onClose;
  const titleId = useId();
  useEffect(() => {
    if (!isOpen) return;
    const previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    const previousOverflow = document.body.style.overflow;
    const dialog = dialogRef.current;
    const focusables = () => Array.from(dialog?.querySelectorAll<HTMLElement>('button:not(:disabled),a[href],input:not(:disabled),select:not(:disabled),textarea:not(:disabled),[tabindex="0"]') || []).filter(el => el.getClientRects().length > 0);
    const handleKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') { e.preventDefault(); closeRef.current(); }
      if (e.key === 'Tab') {
        const elements = focusables();
        const first = elements[0];
        const last = elements[elements.length - 1];
        if (!first) { e.preventDefault(); dialog?.focus(); }
        else if (e.shiftKey && (document.activeElement === first || !dialog?.contains(document.activeElement))) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && (document.activeElement === last || !dialog?.contains(document.activeElement))) { e.preventDefault(); first.focus(); }
      }
    };
    const constrainFocus = (event: FocusEvent) => { if (event.target instanceof Node && !dialog?.contains(event.target)) (focusables()[0] || dialog)?.focus(); };
    document.body.style.overflow = 'hidden';
    document.addEventListener('keydown', handleKeyDown);
    document.addEventListener('focusin', constrainFocus);
    const frame = requestAnimationFrame(() => (dialog?.querySelector<HTMLElement>('input:not(:disabled),textarea:not(:disabled),select:not(:disabled)') || focusables()[0] || dialog)?.focus());
    return () => {
      cancelAnimationFrame(frame);
      document.body.style.overflow = previousOverflow;
      document.removeEventListener('keydown', handleKeyDown);
      document.removeEventListener('focusin', constrainFocus);
      if (previousFocus?.isConnected) previousFocus.focus();
    };
  }, [isOpen]);

  if (!isOpen) return null;

  return (
    <div className="modal-backdrop" onClick={onClose}>
      <div
        ref={dialogRef}
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        tabIndex={-1}
        className={`modal-card ${size === 'large' ? 'modal-lg' : ''}`}
        onClick={e => e.stopPropagation()}
      >
        <div className="modal-header">
          <h3 id={titleId}>{title}</h3>
          <button
            type="button"
            className="tsl-btn-icon"
            onClick={onClose}
            aria-label="Close dialog"
          >
            <X size={18} />
          </button>
        </div>
        <div className="modal-body">{children}</div>
        {footer && <div className="modal-footer">{footer}</div>}
      </div>
    </div>
  );
};

/* -------------------------------------------------------------
 * Confirmation Dialog
 * ----------------------------------------------------------- */
export const ConfirmDialog: React.FC<{
  isOpen: boolean;
  onClose: () => void;
  onConfirm: () => void;
  title: string;
  message: string | React.ReactNode;
  confirmLabel?: string;
  confirmDisabled?: boolean;
  isDestructive?: boolean;
  isLoading?: boolean;
}> = ({
  isOpen,
  onClose,
  onConfirm,
  title,
  message,
  confirmLabel = 'Confirm',
  confirmDisabled = false,
  isDestructive = false,
  isLoading = false,
}) => {
  const {errors} = usePage<SharedProps>().props;
  return (
  <Modal isOpen={isOpen} onClose={() => { if (!isLoading) onClose(); }} title={title}>
    <ErrorSummary errors={errors}/>
    <div style={{ display: 'flex', gap: 14, alignItems: 'flex-start' }}>
      <div
        style={{
          width: 40,
          height: 40,
          borderRadius: '50%',
          background: isDestructive ? 'var(--tsl-danger-soft)' : 'var(--tsl-info-soft)',
          color: isDestructive ? 'var(--tsl-danger)' : 'var(--tsl-blue)',
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'center',
          flexShrink: 0,
        }}
      >
        <AlertTriangle size={22} />
      </div>
      <div style={{ flex: 1 }}>{message}</div>
    </div>
    <div className="modal-footer" style={{ marginTop: 20 }}>
      <button type="button" className="btn btn-secondary" onClick={onClose} disabled={isLoading}>
        Cancel
      </button>
      <button
        type="button"
        className={`btn ${isDestructive ? 'btn-danger' : 'btn-primary'}`}
        onClick={onConfirm}
        disabled={isLoading || confirmDisabled}
      >
        {isLoading ? 'Processing...' : confirmLabel}
      </button>
    </div>
  </Modal>
);
};

/* -------------------------------------------------------------
 * Form Error Summary & Field Error
 * ----------------------------------------------------------- */
export const ErrorSummary: React.FC<{ errors?: Record<string, string> }> = ({ errors }) => {
  const summary = useRef<HTMLDivElement>(null);
  const signature = JSON.stringify(errors || {});
  useEffect(() => {
    if (!errors || Object.keys(errors).length === 0) return;
    const dialog = document.querySelector('[role="dialog"]');
    if (!dialog || dialog.contains(summary.current)) summary.current?.focus();
  }, [signature]);
  if (!errors || Object.keys(errors).length === 0) return null;

  return (
    <div ref={summary} className="error-summary" role="alert" tabIndex={-1}>
      <h4>Please correct the following errors:</h4>
      <ul>
        {Object.entries(errors).map(([field, err]) => (
          <li key={field}>
            <strong>{field.replace(/_/g, ' ')}:</strong> {err}
          </li>
        ))}
      </ul>
    </div>
  );
};

export const FieldError: React.FC<{ error?: string; message?: string }> = ({ error, message }) => {
  const err = error || message;
  if (!err) return null;
  return <div className="field-error">{err}</div>;
};

/* -------------------------------------------------------------
 * Explain This Number Modal (Deterministic /reports/explain)
 * ----------------------------------------------------------- */
export const ExplainModal: React.FC<{
  metric: FinancialMetric | null;
  from?: string;
  to?: string;
  isOpen: boolean;
  onClose: () => void;
}> = ({ metric, from, to, isOpen, onClose }) => {
  const [data, setData] = useState<ExplainResponse | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const scope = JSON.stringify([metric, from, to]);
  const [pagination, setPagination] = useState({ scope, page: 1 });
  const currentPage = pagination.scope === scope ? pagination.page : 1;

  useEffect(() => {
    if (!isOpen || !metric) return;
    setLoading(true);
    setError(null);
    setData(null);
    const controller = new AbortController();

    const params = new URLSearchParams();
    params.set('metric', metric);
    if (from) params.set('from', from);
    if (to) params.set('to', to);
    params.set('page', String(currentPage));

    fetch(`/reports/explain?${params.toString()}`, {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
      signal: controller.signal,
    })
      .then(res => {
        if (!res.ok) throw new Error(res.status === 403 ? 'You do not have permission to view this ledger evidence.' : 'Ledger evidence is unavailable. Try again.');
        return res.json();
      })
      .then((res: ExplainResponse) => {
        setData(res);
        setLoading(false);
      })
      .catch(err => {
        if (controller.signal.aborted) return;
        setError(err.message || 'Failed to fetch provenance data');
        setLoading(false);
      });
    return () => controller.abort();
  }, [isOpen, metric, from, to, currentPage]);

  if (!isOpen) return null;

  return (
    <Modal
      isOpen={isOpen}
      onClose={onClose}
      title={`Explain This Number: ${metric ? metric.replaceAll('_', ' ').toUpperCase() : ''}`}
      size="large"
    >
      {loading && (
        <div style={{ textAlign: 'center', padding: '40px 0' }}>
          <Sparkles className="animate-spin text-primary" size={32} />
          <p className="text-muted" style={{ marginTop: 12 }}>
            Calculating deterministic provenance from general ledger...
          </p>
        </div>
      )}

      {error && (
        <div className="error-summary">
          <h4>Failed to explain number:</h4>
          <p>{error}</p>
        </div>
      )}

      {data && (
        <div>
          <div
            style={{
              background: 'var(--tsl-surface-soft)',
              padding: 16,
              borderRadius: 'var(--tsl-radius-card)',
              marginBottom: 16,
              border: '1px solid var(--tsl-border)',
            }}
          >
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
              <div>
                <span className="text-muted" style={{ fontSize: 12 }}>
                  Deterministic Scope:
                </span>
                <div className="font-semibold">
                  {data.from ? `${data.from} to ${data.to}` : `Cumulative through ${data.to}`}
                </div>
              </div>
              <div style={{ textAlign: 'right' }}>
                <span className="text-muted" style={{ fontSize: 12 }}>
                  Calculated Total:
                </span>
                <div style={{ fontSize: 20, fontWeight: 700, color: 'var(--tsl-blue)' }}>
                  <Money amount={data.total_minor} currency={data.currency} />
                </div>
              </div>
            </div>
            <div style={{ marginTop: 10, fontSize: 12, color: 'var(--tsl-text-muted)' }}>
              <strong>Calculation:</strong> {data.calculation}
            </div>
            <div style={{ marginTop: 4, fontSize: 11, color: 'var(--tsl-success-dark)' }}>
              Posted ledger line provenance. AI was not used for this balance.
            </div>
          </div>

          <div className="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th>Entry No</th>
                  <th>Date</th>
                  <th>Account</th>
                  <th>Description</th>
                  <th className="text-right">Debit</th>
                  <th className="text-right">Credit</th>
                </tr>
              </thead>
              <tbody>
                {data.lines?.data?.length === 0 ? (
                  <tr>
                    <td colSpan={6} style={{ textAlign: 'center', padding: 24 }} className="text-muted">
                      No contributing ledger entries in this period.
                    </td>
                  </tr>
                ) : (
                  data.lines?.data?.map(line => (
                    <tr key={line.id}>
                      <td className="font-semibold">{line.entry_no}</td>
                      <td>{line.entry_date}</td>
                      <td>
                        <span className="font-medium">{line.code}</span> · {line.account_name}
                      </td>
                      <td>
                        {line.description}
                        {line.memo && <small className="text-muted block">Memo: {line.memo}</small>}
                      </td>
                      <td className="text-right">
                        {line.debit_minor > 0 ? (
                          <Money amount={line.debit_minor} currency={data.currency} />
                        ) : (
                          '—'
                        )}
                      </td>
                      <td className="text-right">
                        {line.credit_minor > 0 ? (
                          <Money amount={line.credit_minor} currency={data.currency} />
                        ) : (
                          '—'
                        )}
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
          {data.lines.last_page > 1 && <nav aria-label="Ledger evidence pagination" className="pagination">
            <button className="btn btn-secondary btn-sm" disabled={loading || data.lines.current_page <= 1} onClick={() => setPagination({scope, page:data.lines.current_page - 1})}>Previous evidence page</button>
            <span role="status">Page {data.lines.current_page} of {data.lines.last_page} · {data.lines.total} lines</span>
            <button className="btn btn-secondary btn-sm" disabled={loading || data.lines.current_page >= data.lines.last_page} onClick={() => setPagination({scope, page:data.lines.current_page + 1})}>Next evidence page</button>
          </nav>}
        </div>
      )}
    </Modal>
  );
};

/* -------------------------------------------------------------
 * Attachment Panel (Upload & Private Download Links)
 * ----------------------------------------------------------- */
export const AttachmentSection: React.FC<{
  type: 'documents' | 'transactions' | 'staff-expenses' | 'procurement-quotes';
  id: Id;
  attachments?: Attachment[];
  canUpload?: boolean;
}> = ({ type, id, attachments = [], canUpload }) => {
  const {auth} = usePage<SharedProps>().props;
  const uploadAllowed = type === 'documents'
    ? canUpload !== false && auth.permissions.includes('documents.create')
    : canUpload ?? auth.permissions.includes({ 'staff-expenses': 'staff_expenses.submit', transactions: 'transactions.post',
      'procurement-quotes': 'procurement.request' }[type]);
  const [uploading, setUploading] = useState(false);
  const [uploadError, setUploadError] = useState<string | null>(null);

  const handleUpload = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const input = e.currentTarget;
    const file = e.target.files?.[0];
    if (!file || !uploadAllowed || uploading) return;

    setUploading(true);
    setUploadError(null);

    const formData = new FormData();
    formData.append('file', file);

    try {
    const xsrfCookie = document.cookie.split('; ').find(cookie => cookie.startsWith('XSRF-TOKEN='));
    const token = xsrfCookie ? decodeURIComponent(xsrfCookie.slice('XSRF-TOKEN='.length)) : null;
    const metaToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
    const response = await fetch(`/attachments/${type}/${id}`, {
      method: 'POST',
      body: formData,
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(token ? {'X-XSRF-TOKEN':token} : metaToken ? {'X-CSRF-TOKEN':metaToken} : {}),
      },
      credentials:'same-origin',
    });
    if (!response.ok) {
      const error = await response.json().catch(() => ({}));
      throw new Error(error.errors?.file?.[0] || error.message || (response.status === 419 ? 'Your session expired. Reload this page and try again.' : 'Upload failed. Try again.'));
    }
    router.reload();
    } catch (error) { setUploadError(error instanceof Error ? error.message : 'Failed to upload attachment'); }
    finally { setUploading(false); input.value = ''; }
  };

  return (
    <Card title="Attachments & Evidence" subtitle="Private tenant-isolated receipts and source documents">
      {uploadError && <div className="field-error" style={{ marginBottom: 12 }}>{uploadError}</div>}

      <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}>
        {attachments.length === 0 ? (
          <p className="text-muted" style={{ fontSize: 13, margin: 0 }}>
            No attachments uploaded yet.
          </p>
        ) : (
          attachments.map(att => (
            <div
              key={att.id}
              style={{
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'space-between',
                padding: '10px 14px',
                borderRadius: 'var(--tsl-radius-input)',
                border: '1px solid var(--tsl-border)',
                background: 'var(--tsl-surface-soft)',
              }}
            >
              <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                <FileText size={18} className="text-primary" />
                <div>
                  <div className="font-medium" style={{ fontSize: 13 }}>
                    {att.original_name}
                  </div>
                  <div className="text-muted" style={{ fontSize: 11 }}>
                    {(att.size / 1024).toFixed(1)} KB · SHA256: {att.sha256?.substring(0, 12)}...
                  </div>
                </div>
              </div>
              <a
                href={att.download_url || `/attachments/${att.id}/download`}
                className="btn btn-secondary btn-sm"
                download
              >
                <Download size={13} />
                Download
              </a>
            </div>
          ))
        )}

        {uploadAllowed && (
          <div style={{ marginTop: 8 }}>
            <label
              className="btn btn-secondary btn-sm"
              style={{ display: 'inline-flex', cursor: uploading ? 'not-allowed' : 'pointer' }}
            >
              <Upload size={14} />
              {uploading ? 'Uploading...' : 'Upload Attachment'}
              <input
                type="file"
                className="sr-only"
                aria-label="Upload evidence attachment"
                onChange={handleUpload}
                disabled={uploading}
                accept={type === 'staff-expenses' ? '.pdf,.jpg,.jpeg,.png,.webp' : '.pdf,.jpg,.jpeg,.png,.webp,.txt,.csv,.xlsx,.docx'}
              />
            </label>
            <span className="field-hint" style={{ marginLeft: 10 }}>
              Max 10MB (PDF, PNG, JPG, CSV, XLSX, DOCX)
            </span>
          </div>
        )}
      </div>
    </Card>
  );
};

/* -------------------------------------------------------------
 * Empty State Component
 * ----------------------------------------------------------- */
export const EmptyState: React.FC<{
  title: string;
  description: string;
  action?: React.ReactNode;
  icon?: React.ComponentType<{ size?: number; className?: string }>;
}> = ({ title, description, action, icon: Icon = FileText }) => (
  <div
    style={{
      padding: '48px 24px',
      textAlign: 'center',
      display: 'flex',
      flexDirection: 'column',
      alignItems: 'center',
      justifyContent: 'center',
      gap: 12,
    }}
  >
    <div
      style={{
        width: 56,
        height: 56,
        borderRadius: '50%',
        background: 'var(--tsl-surface-soft)',
        border: '1px solid var(--tsl-border)',
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
        color: 'var(--tsl-text-muted)',
      }}
    >
      <Icon size={26} />
    </div>
    <h3 style={{ margin: 0, fontSize: 16, fontWeight: 700 }}>{title}</h3>
    <p className="text-muted" style={{ margin: 0, maxWidth: 400, fontSize: 13 }}>
      {description}
    </p>
    {action && <div style={{ marginTop: 8 }}>{action}</div>}
  </div>
);

/* -------------------------------------------------------------
 * UUID Generator for Idempotency Keys
 * ----------------------------------------------------------- */
export const generateUUID = (): string => {
  if (typeof crypto !== 'undefined' && crypto.randomUUID) {
    return crypto.randomUUID();
  }
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
    const r = (Math.random() * 16) | 0;
    const v = c === 'x' ? r : (r & 0x3) | 0x8;
    return v.toString(16);
  });
};
