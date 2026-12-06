import React, { useState } from 'react';
import { Head, router, Link, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
  Title,
  Card,
  StatusBadge,
  Modal,
  ConfirmDialog,
  ErrorSummary,
  FieldError,
  EmptyState,
} from '@/Components/UI';
import { Period, CloseItem, SharedProps } from '@/types';
import ForeignBankValuations, { type BankValuationPlan } from './ForeignBankValuations';
import {
  FileCheck2,
  Lock,
  Unlock,
  CheckCircle2,
  Clock,
  AlertTriangle,
  Download,
  Calendar,
  ShieldAlert,
} from 'lucide-react';

interface ClosePageProps {
  periods: Period[];
  fiscalYears: {id:number;name:string;starts_on:string;ends_on:string;status:'open'|'closed'}[];
  initialPeriod?: number | null;
  actionReviewRequired?: boolean;
  bankValuations?: BankValuationPlan | null;
  canPostBankValuations?: boolean;
}

export default function AccountingClose({ periods = [], fiscalYears = [], initialPeriod, actionReviewRequired = false,
  bankValuations, canPostBankValuations = false }: ClosePageProps) {
  const {auth, errors} = usePage<SharedProps>().props;
  const canReview = auth.permissions.includes('periods.manage');
  const canLock = auth.permissions.includes('periods.lock');
  const selectedPeriod =
    periods.find(p => p.id === initialPeriod) || periods[0] || null;
  const selectedYear = fiscalYears.find(year => year.id === selectedPeriod?.fiscal_year_id);
  const yearOpen = selectedYear?.status === 'open';
  const yearClosed = selectedYear?.status === 'closed';
  const yearPeriods = periods.filter(period => period.fiscal_year_id === selectedYear?.id);
  const allYearPeriodsLocked = yearPeriods.length > 0 && yearPeriods.every(period => period.status === 'locked');

  // Complete Checklist Item Modal
  const [activeChecklistItem, setActiveChecklistItem] = useState<CloseItem | null>(null);
  const [evidenceText, setEvidenceText] = useState('');
  const [evidenceError, setEvidenceError] = useState<string | null>(null);
  const [submittingChecklist, setSubmittingChecklist] = useState(false);

  // Lock / Reopen Modals
  const [showConfirmLock, setShowConfirmLock] = useState(false);
  const [showConfirmReopen, setShowConfirmReopen] = useState(false);
  const [reopenReason, setReopenReason] = useState('');
  const [showCloseFYModal, setShowCloseFYModal] = useState(false);
  const [closeFYConfirmation, setCloseFYConfirmation] = useState('');
  const [processingAction, setProcessingAction] = useState(false);

  // Open checklist item completion dialog
  const handleOpenItem = (item: CloseItem) => {
    if (!yearOpen || !canReview) return;
    setActiveChecklistItem(item);
    setEvidenceText(item.evidence || '');
    setEvidenceError(null);
  };

  const handleSaveChecklistItem = (completed: boolean) => {
    if (!selectedPeriod || !activeChecklistItem || !yearOpen || !canReview) return;

    if (completed && !evidenceText.trim()) {
      setEvidenceError('Mandatory audit evidence is required when completing a close item.');
      return;
    }

    setSubmittingChecklist(true);
    router.put(
      `/accounting/close/${selectedPeriod.id}/checklist`,
      {
        key: activeChecklistItem.key,
        completed,
        evidence: evidenceText.trim(),
      },
      {
        onSuccess: () => {
          setActiveChecklistItem(null);
          setEvidenceText('');
          setSubmittingChecklist(false);
        },
        onError: errs => {
          setEvidenceError(errs.accounting || errs.message || errs.evidence || 'Failed to update checklist item.');
          setSubmittingChecklist(false);
        },
      }
    );
  };

  const handleLockPeriod = () => {
    if (!selectedPeriod || !yearOpen || !canLock) return;
    setProcessingAction(true);
    router.post(
      `/accounting/close/${selectedPeriod.id}/lock`,
      {},
      {
        onSuccess: () => setShowConfirmLock(false),
        onFinish: () => setProcessingAction(false),
      }
    );
  };

  const handleReopenPeriod = () => {
    if (!selectedPeriod || !yearOpen || !canLock || (actionReviewRequired && reopenReason.trim().length < 8)) return;
    setProcessingAction(true);
    router.post(
      `/accounting/close/${selectedPeriod.id}/reopen`,
      actionReviewRequired ? { request_review: true, confirmed: true, reason: reopenReason } : {},
      {
        onSuccess: () => {
          setShowConfirmReopen(false);
          setReopenReason('');
        },
        onFinish: () => setProcessingAction(false),
      }
    );
  };

  const handleCloseFiscalYear = (e: React.FormEvent) => {
    e.preventDefault();
    if (!selectedPeriod || !yearOpen || !canLock || !allYearPeriodsLocked) return;
    if (closeFYConfirmation !== 'CLOSE FISCAL YEAR') return;

    setProcessingAction(true);
    router.post(
      `/accounting/fiscal-years/${selectedPeriod.fiscal_year_id}/close`,
      { confirmation: 'CLOSE FISCAL YEAR' },
      {
        onSuccess: () => {
          setShowCloseFYModal(false);
          setCloseFYConfirmation('');
        },
        onFinish: () => setProcessingAction(false),
      }
    );
  };

  // Checklist completion stats
  const items = selectedPeriod?.checklist || [];
  const completedCount = items.filter(i => i.completed).length;
  const isAllComplete = items.length > 0 && completedCount === items.length;
  const isPeriodLocked = selectedPeriod?.status === 'locked';

  return (
    <AppLayout>
      <Head title="Financial Close Workspace — TSL Business" />

      <Title
        title="Financial Close Workspace"
        sub="Complete mandatory audit evidence tasks before locking periods and closing fiscal years."
        actions={
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <Link href="/accounting" className="btn btn-secondary">
              Back to Accounting Core
            </Link>
            {canLock && <Link className="btn btn-secondary" href="/accounting/action-review">Accounting Action Review</Link>}
          </div>
        }
      />

      {periods.length === 0 ? (
        <Card>
          <EmptyState
            title="No Accounting Periods Available"
            description="Create a fiscal year in the Accounting Core to generate monthly closing periods."
            action={
              <Link href="/accounting" className="btn btn-primary btn-sm">
                Go to Accounting Core
              </Link>
            }
            icon={Calendar}
          />
        </Card>
      ) : (
        <div className="grid grid-cols-3" style={{ alignItems: 'flex-start' }}>
          {/* Left Column: Periods Selector */}
          <Card title="Accounting Periods" subtitle="Select period to review checklist">
            <div style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
              {periods.map(p => {
                const isSelected = selectedPeriod?.id === p.id;
                const isLocked = p.status === 'locked';

                return (
                  <button
                    key={p.id}
                    type="button"
                    onClick={() => router.get('/accounting/close', { period: p.id }, { preserveScroll: true })}
                    style={{
                      display: 'flex',
                      alignItems: 'center',
                      justifyContent: 'space-between',
                      padding: '10px 14px',
                      borderRadius: 'var(--tsl-radius-input)',
                      border: `1px solid ${isSelected ? 'var(--tsl-blue)' : 'var(--tsl-border)'}`,
                      background: isSelected ? 'var(--tsl-surface-soft)' : 'var(--tsl-surface)',
                      cursor: 'pointer',
                      textAlign: 'left',
                    }}
                  >
                    <div>
                      <div className="font-semibold" style={{ fontSize: 13 }}>
                        {p.name}
                      </div>
                      <div className="text-muted" style={{ fontSize: 11 }}>
                        {p.starts_on} to {p.ends_on}
                      </div>
                    </div>
                    <div>
                      <StatusBadge value={p.status} />
                    </div>
                  </button>
                );
              })}
            </div>

            {selectedPeriod && (
              <div style={{ marginTop: 16, paddingTop: 16, borderTop: '1px solid var(--tsl-border)' }}>
                <p>{selectedYear?.name || `Fiscal year #${selectedPeriod.fiscal_year_id}`} · <StatusBadge value={selectedYear?.status || 'unverified'}/></p>
                {yearClosed && <p className="text-muted">This fiscal year is closed. Periods and close attestations cannot be reopened or changed.</p>}
                <button
                  type="button"
                  className="btn btn-outline btn-sm"
                  style={{ width: '100%' }}
                  onClick={() => setShowCloseFYModal(true)}
                  disabled={!canLock || processingAction || !yearOpen || !allYearPeriodsLocked}
                  title={!allYearPeriodsLocked ? 'Lock every period in this fiscal year before closing it.' : undefined}
                >
                  Close Fiscal Year #{selectedPeriod.fiscal_year_id}
                </button>
                {yearClosed && <a
                  href={`/accounting/fiscal-years/${selectedPeriod.fiscal_year_id}/close-report`}
                  className="btn btn-ghost btn-sm"
                  style={{ width: '100%', marginTop: 6, display: 'flex', alignItems: 'center', justifyContent: 'center', gap: 6 }}
                >
                  <Download size={13} /> Download JSON Close Report
                </a>}
              </div>
            )}
          </Card>

          {/* Right Column (2 cols): Selected Period Checklist & Controls */}
          {selectedPeriod && (
            <div style={{ gridColumn: 'span 2' }}>
              <Card
                title={`Close Checklist: ${selectedPeriod.name}`}
                subtitle={`Coverage: ${selectedPeriod.starts_on} to ${selectedPeriod.ends_on}`}
                actions={
                  <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
                    <span className="badge badge-neutral">
                      {completedCount} / {items.length} Completed
                    </span>

                    {isPeriodLocked ? (
                      <button
                        type="button"
                        className="btn btn-danger btn-sm"
                        onClick={() => setShowConfirmReopen(true)}
                        disabled={!canLock || processingAction || !yearOpen}
                      >
                        <Unlock size={13} /> {actionReviewRequired ? 'Request Period Reopening' : 'Reopen Period'}
                      </button>
                    ) : (
                      <button
                        type="button"
                        className="btn btn-primary btn-sm"
                        onClick={() => setShowConfirmLock(true)}
                        disabled={!isAllComplete || !canLock || processingAction || !yearOpen || Boolean(bankValuations?.unresolved)}
                        title={
                          !isAllComplete
                            ? 'All 9 checklist tasks must be completed with evidence first'
                            : bankValuations?.unresolved
                              ? 'Resolve the foreign bank closing valuations first'
                              : 'Lock period to prevent further transactions'
                        }
                      >
                        <Lock size={13} /> Lock Period
                      </button>
                    )}
                  </div>
                }
              >
                {/* Status Notice */}
                {isPeriodLocked ? (
                  <div
                    style={{
                      background: 'var(--tsl-warning-soft)',
                      color: 'var(--tsl-warning-dark)',
                      padding: 12,
                      borderRadius: 'var(--tsl-radius-input)',
                      marginBottom: 16,
                      fontSize: 12,
                      display: 'flex',
                      alignItems: 'center',
                      gap: 8,
                    }}
                  >
                    <Lock size={16} />
                    <span>
                      This period is locked. All ordinary financial postings into these dates are
                      blocked by server middleware.
                    </span>
                  </div>
                ) : (
                  <div
                    style={{
                      background: 'var(--tsl-surface-soft)',
                      color: 'var(--tsl-text-muted)',
                      padding: 12,
                      borderRadius: 'var(--tsl-radius-input)',
                      marginBottom: 16,
                      fontSize: 12,
                    }}
                  >
                    Review each of the 9 required close tasks. Click any task to review details,
                    enter mandatory verification evidence, and mark completed.
                  </div>
                )}

                {/* Checklist Items */}
                <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
                  {items.map(item => (
                    <button
                      type="button"
                      key={item.id}
                      disabled={isPeriodLocked || !canReview || !yearOpen}
                      onClick={() => handleOpenItem(item)}
                      style={{
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'space-between',
                        padding: '12px 16px',
                        borderRadius: 'var(--tsl-radius-input)',
                        border: '1px solid var(--tsl-border)',
                        background: item.completed
                          ? 'var(--tsl-surface-soft)'
                          : 'var(--tsl-surface)',
                        cursor: isPeriodLocked ? 'default' : 'pointer',
                        transition: 'all var(--tsl-transition)',
                        textAlign:'left', width:'100%', color:'inherit', font:'inherit',
                      }}
                    >
                      <div style={{ display: 'flex', alignItems: 'center', gap: 12 }}>
                        {item.completed ? (
                          <CheckCircle2 size={18} className="text-success" />
                        ) : (
                          <div
                            style={{
                              width: 18,
                              height: 18,
                              borderRadius: '50%',
                              border: '2px solid var(--tsl-border-strong)',
                            }}
                          />
                        )}
                        <div>
                          <div
                            className="font-medium"
                            style={{
                              fontSize: 13,
                              textDecoration: item.completed ? 'line-through' : 'none',
                              color: item.completed
                                ? 'var(--tsl-text-muted)'
                                : 'var(--tsl-text)',
                            }}
                          >
                            {item.label}
                          </div>
                          {item.evidence && (
                            <div className="text-muted" style={{ fontSize: 11, marginTop: 2 }}>
                              Evidence: {item.evidence.slice(0, 70)}...
                            </div>
                          )}
                        </div>
                      </div>

                      <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                        {item.completed_at && (
                          <span className="text-muted" style={{ fontSize: 11 }}>
                            {item.completed_at.slice(0, 10)}
                          </span>
                        )}
                        {!isPeriodLocked && yearOpen && (
                          <span
                            className="btn btn-ghost btn-sm"
                            style={{ padding: '4px 8px', fontSize: 11 }}
                          >
                            {item.completed ? 'Edit' : 'Complete'}
                          </span>
                        )}
                      </div>
                    </button>
                  ))}
                </div>
              </Card>
              {yearOpen && !isPeriodLocked && bankValuations && <ForeignBankValuations
                key={bankValuations.revision} period={selectedPeriod.id} plan={bankValuations} canPost={canPostBankValuations} />}
            </div>
          )}
        </div>
      )}

      {/* Complete Checklist Item Modal */}
      <Modal
        isOpen={activeChecklistItem !== null}
        onClose={() => setActiveChecklistItem(null)}
        title={activeChecklistItem?.label || 'Complete Close Task'}
      >
        {evidenceError && <div className="field-error" style={{ marginBottom: 10 }}>{evidenceError}</div>}

        <div style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          <div className="text-muted" style={{ fontSize: 13 }}>
            To complete this task, document your audit review, source bank statement reference, or
            accounting evidence below:
          </div>

          <div className="form-group">
            <label htmlFor="evidence">Mandatory Verification Evidence (Max 5,000 characters)</label>
            <textarea
              id="evidence"
              rows={4}
              value={evidenceText}
              onChange={e => setEvidenceText(e.target.value)}
              placeholder="e.g. Bank statement for period end verified against general ledger. Zero variance recorded. Reviewed by financial controller Adebayo."
              required
            />
          </div>

          <div className="modal-footer">
            {activeChecklistItem?.completed && (
              <button
                type="button"
                className="btn btn-outline"
                style={{ marginRight: 'auto' }}
                onClick={() => handleSaveChecklistItem(false)}
                disabled={submittingChecklist}
              >
                Mark Incomplete
              </button>
            )}
            <button
              type="button"
              className="btn btn-secondary"
              onClick={() => setActiveChecklistItem(null)}
            >
              Cancel
            </button>
            <button
              type="button"
              className="btn btn-primary"
              onClick={() => handleSaveChecklistItem(true)}
              disabled={submittingChecklist || !evidenceText.trim()}
            >
              {submittingChecklist ? 'Saving...' : 'Save & Mark Complete'}
            </button>
          </div>
        </div>
      </Modal>

      {/* Confirm Lock Period Modal */}
      <ConfirmDialog
        isOpen={showConfirmLock}
        onClose={() => setShowConfirmLock(false)}
        onConfirm={handleLockPeriod}
        title={`Lock Period: ${selectedPeriod?.name}`}
        message={
          <div>
            <p>
              Are you sure you want to lock <strong>{selectedPeriod?.name}</strong>?
            </p>
            <p className="text-muted" style={{ fontSize: 12 }}>
              Once locked, no invoices, bills, payments, or manual journals can be posted into this
              date range ({selectedPeriod?.starts_on} to {selectedPeriod?.ends_on}).
            </p>
          </div>
        }
        confirmLabel="Lock Period"
        isLoading={processingAction}
      />

      {/* Confirm Reopen Period Modal */}
      <ConfirmDialog
        isOpen={showConfirmReopen}
        onClose={() => {
          setShowConfirmReopen(false);
          setReopenReason('');
        }}
        onConfirm={handleReopenPeriod}
        title={actionReviewRequired ? `Request reopening of ${selectedPeriod?.name}` : `Reopen Period: ${selectedPeriod?.name}`}
        message={
          <div>
            <p>
              {actionReviewRequired
                ? 'The period stays locked while an authorised colleague reviews the request.'
                : <>Are you sure you want to reopen <strong>{selectedPeriod?.name}</strong>?</>}
            </p>
            {actionReviewRequired && <label className="form-group">
              Reason for reopening
              <textarea value={reopenReason} onChange={event => setReopenReason(event.target.value)} minLength={8} maxLength={500} required />
            </label>}
            <div
              style={{
                background: 'var(--tsl-danger-soft)',
                color: 'var(--tsl-danger-dark)',
                padding: 10,
                borderRadius: 'var(--tsl-radius-input)',
                fontSize: 12,
              }}
            >
              ⚠ Warning: Reopening resets all checklist completion attestations to ensure audit
              compliance. An open fiscal year is required.
            </div>
          </div>
        }
        confirmLabel={actionReviewRequired ? 'Send for Review' : 'Reopen Period'}
        confirmDisabled={actionReviewRequired && reopenReason.trim().length < 8}
        isDestructive={true}
        isLoading={processingAction}
      />

      {/* Close Fiscal Year Modal */}
      <Modal
        isOpen={showCloseFYModal}
        onClose={() => setShowCloseFYModal(false)}
        title={`Close Fiscal Year #${selectedPeriod?.fiscal_year_id}`}
      >
        <ErrorSummary errors={errors}/>
        <form onSubmit={handleCloseFiscalYear} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          <div
            style={{
              padding: 12,
              background: 'var(--tsl-warning-soft)',
              borderRadius: 'var(--tsl-radius-input)',
              fontSize: 12,
              color: 'var(--tsl-warning-dark)',
            }}
          >
            Closing a fiscal year is a formal audit milestone. All periods within the fiscal year
            must be locked and the trial balance must be balanced.
          </div>

          <div className="form-group">
            <label htmlFor="fy_confirm">
              Type <strong>CLOSE FISCAL YEAR</strong> to confirm:
            </label>
            <input
              id="fy_confirm"
              type="text"
              value={closeFYConfirmation}
              onChange={e => setCloseFYConfirmation(e.target.value)}
              placeholder="CLOSE FISCAL YEAR"
              required
            />
          </div>

          <div className="modal-footer">
            <button
              type="button"
              className="btn btn-secondary"
              onClick={() => setShowCloseFYModal(false)}
            >
              Cancel
            </button>
            <button
              type="submit"
              className="btn btn-danger"
              disabled={
                processingAction || closeFYConfirmation !== 'CLOSE FISCAL YEAR'
              }
            >
              {processingAction ? 'Closing Year...' : 'Confirm Year Close'}
            </button>
          </div>
        </form>
      </Modal>
    </AppLayout>
  );
}
