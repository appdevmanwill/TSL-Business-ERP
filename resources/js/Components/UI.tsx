import React, { useState, useEffect } from 'react';
import { Link, router } from '@inertiajs/react';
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
import { Id, Minor, Decimal, Attachment, ExplainResponse } from '../types';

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

export const formatMoney = (
  amount: Minor | Decimal | null | undefined,
  currency = 'NGN',
  isMinor = true
): string => {
  if (amount === null || amount === undefined || isNaN(Number(amount))) {
    return '—';
  }
  const numeric = typeof amount === 'number' ? amount : parseFloat(String(amount));
  const finalValue = isMinor ? numeric / 100 : numeric;
  try {
    return new Intl.NumberFormat('en-US', {
      style: 'currency',
      currency,
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    }).format(finalValue);
  } catch {
    return `${currency} ${finalValue.toFixed(2)}`;
  }
};

export const Money: React.FC<MoneyProps> = ({
  amount,
  currency = 'NGN',
  isMinor = true,
  mask = false,
  className = '',
}) => {
  if (mask) {
    return <span className={`money ${className}`}>••••••</span>;
  }
  const formatted = formatMoney(amount, currency, isMinor);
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

  if (
    val.includes('paid') ||
    val.includes('posted') ||
    val.includes('approved') ||
    val.includes('active') ||
    val.includes('complete') ||
    val.includes('balanced') ||
    val.includes('mapped') ||
    val.includes('verified')
  ) {
    badgeClass = 'badge-success';
    Icon = CheckCircle;
  } else if (
    val.includes('overdue') ||
    val.includes('failed') ||
    val.includes('rejected') ||
    val.includes('banned') ||
    val.includes('critical') ||
    val.includes('error') ||
    val.includes('unbalanced')
  ) {
    badgeClass = 'badge-danger';
    Icon = XCircle;
  } else if (
    val.includes('draft') ||
    val.includes('pending') ||
    val.includes('review') ||
    val.includes('warning') ||
    val.includes('locked') ||
    val.includes('unallocated') ||
    val.includes('unclosed')
  ) {
    badgeClass = 'badge-warning';
    Icon = val.includes('locked') ? Lock : AlertTriangle;
  } else if (val.includes('open')) {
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
          title="Explain this number from the verified general ledger"
        >
          <Sparkles size={10} />
          Explain
        </button>
      )}
    </div>
    <div className="stat-card-value">
      {isMoney ? (
        <Money amount={typeof value === 'string' ? parseFloat(value) : value} currency={currency} />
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
              dangerouslySetInnerHTML={{ __html: cleanLabel }}
            />
          );
        }

        return (
          <Link
            key={idx}
            href={link.url}
            className={link.active ? 'active' : ''}
            dangerouslySetInnerHTML={{ __html: cleanLabel }}
          />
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
  useEffect(() => {
    const handleKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape' && isOpen) onClose();
    };
    if (isOpen) {
      document.body.style.overflow = 'hidden';
      window.addEventListener('keydown', handleKeyDown);
    }
    return () => {
      document.body.style.overflow = '';
      window.removeEventListener('keydown', handleKeyDown);
    };
  }, [isOpen, onClose]);

  if (!isOpen) return null;

  return (
    <div className="modal-backdrop" onClick={onClose} role="dialog" aria-modal="true">
      <div
        className={`modal-card ${size === 'large' ? 'modal-lg' : ''}`}
        onClick={e => e.stopPropagation()}
      >
        <div className="modal-header">
          <h3>{title}</h3>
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
  isDestructive?: boolean;
  isLoading?: boolean;
}> = ({
  isOpen,
  onClose,
  onConfirm,
  title,
  message,
  confirmLabel = 'Confirm',
  isDestructive = false,
  isLoading = false,
}) => (
  <Modal isOpen={isOpen} onClose={onClose} title={title}>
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
        disabled={isLoading}
      >
        {isLoading ? 'Processing...' : confirmLabel}
      </button>
    </div>
  </Modal>
);

/* -------------------------------------------------------------
 * Form Error Summary & Field Error
 * ----------------------------------------------------------- */
export const ErrorSummary: React.FC<{ errors?: Record<string, string> }> = ({ errors }) => {
  if (!errors || Object.keys(errors).length === 0) return null;

  return (
    <div className="error-summary" role="alert">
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
  metric: 'revenue' | 'expenses' | 'profit' | 'assets' | 'cash' | null;
  from?: string;
  to?: string;
  isOpen: boolean;
  onClose: () => void;
}> = ({ metric, from, to, isOpen, onClose }) => {
  const [data, setData] = useState<ExplainResponse | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!isOpen || !metric) return;
    setLoading(true);
    setError(null);
    setData(null);

    const params = new URLSearchParams();
    params.set('metric', metric);
    if (from) params.set('from', from);
    if (to) params.set('to', to);

    fetch(`/reports/explain?${params.toString()}`, {
      headers: { Accept: 'application/json' },
    })
      .then(res => {
        if (!res.ok) throw new Error(`HTTP error ${res.status}`);
        return res.json();
      })
      .then((res: ExplainResponse) => {
        setData(res);
        setLoading(false);
      })
      .catch(err => {
        setError(err.message || 'Failed to fetch provenance data');
        setLoading(false);
      });
  }, [isOpen, metric, from, to]);

  if (!isOpen) return null;

  return (
    <Modal
      isOpen={isOpen}
      onClose={onClose}
      title={`Explain This Number: ${metric ? metric.toUpperCase() : ''}`}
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
              ✓ Verified rule-first general ledger provenance. AI not used for this balance.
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
        </div>
      )}
    </Modal>
  );
};

/* -------------------------------------------------------------
 * Attachment Panel (Upload & Private Download Links)
 * ----------------------------------------------------------- */
export const AttachmentSection: React.FC<{
  type: 'documents' | 'transactions';
  id: Id;
  attachments?: Attachment[];
  canUpload?: boolean;
}> = ({ type, id, attachments = [], canUpload = true }) => {
  const [uploading, setUploading] = useState(false);
  const [uploadError, setUploadError] = useState<string | null>(null);

  const handleUpload = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;

    setUploading(true);
    setUploadError(null);

    const formData = new FormData();
    formData.append('file', file);

    fetch(`/attachments/${type}/${id}`, {
      method: 'POST',
      body: formData,
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
      },
    })
      .then(async res => {
        if (!res.ok) {
          const err = await res.json().catch(() => ({ message: 'Upload failed' }));
          throw new Error(err.message || 'Upload failed');
        }
        router.reload();
      })
      .catch(err => {
        setUploadError(err.message || 'Failed to upload attachment');
        setUploading(false);
      });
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

        {canUpload && (
          <div style={{ marginTop: 8 }}>
            <label
              className="btn btn-secondary btn-sm"
              style={{ display: 'inline-flex', cursor: uploading ? 'not-allowed' : 'pointer' }}
            >
              <Upload size={14} />
              {uploading ? 'Uploading...' : 'Upload Attachment'}
              <input
                type="file"
                style={{ display: 'none' }}
                onChange={handleUpload}
                disabled={uploading}
                accept=".pdf,.jpg,.jpeg,.png,.webp,.txt,.csv,.xlsx,.docx"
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