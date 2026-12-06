import ContextHelp from "@/Components/ContextHelp";
import BudgetAcknowledgment, { initialBudgetAcknowledgment } from "@/Components/BudgetAcknowledgment";
import { RecordedClassification, type ClassificationLabels } from "@/Components/FinancialClassification";
import React, { useState } from "react";
import { Head, Link, router, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import {
  Title,
  Card,
  Money,
  StatusBadge,
  ConfirmDialog,
  AttachmentSection,
  ErrorSummary,
} from "@/Components/UI";
import { DocType, SharedProps } from "@/types";
import { StudioDocument } from "./studio-types";
import StudioActions from "./StudioActions";
import RevisionActions, { ArchivedRevision, RevisionAccess } from "./RevisionActions";
import DailyActions, { DailyOptions } from "./DailyActions";
import RecordCollaboration from "@/Components/RecordCollaboration";
import CancelAction from "./CancelAction";
import DocumentStatus, { DocumentDisplayStatus } from "./DocumentStatus";
import {
  ArrowLeft,
  CheckCircle2,
  ReceiptText,
  CreditCard,
  FileText,
  FileCheck,
  Building2,
  Calendar,
  Lock,
} from "lucide-react";

interface DocumentsShowProps {
  classification?: ClassificationLabels;
  document: StudioDocument;
  revisionAccess: RevisionAccess;
  revisions: ArchivedRevision[];
  dailyOptions: DailyOptions;
  displayStatus: DocumentDisplayStatus;
  approvalAccess: { needs_review: boolean; needs_preparer: boolean; can_approve: boolean; can_post: boolean };
  studioWarnings?: string[];
  convertedInvoiceId?: number | null;
  requiresStockReturnForCredit?: boolean;
  canCreditOtherLines?: boolean;
  linkedInventoryReturn?: number | null;
  supplierCreditSplit?: { ap_minor: number; recovery_minor: number } | null;
  supplierRecoveryId?: number | null;
  recurring?: { href: string; label: string } | null;
  reservedAdvanceMinor?: number;
  supplierOffsets?: Array<{ id: number; settled_on: string; target_minor: number; reference: string; credit_id: number; credit_number: string }>;
}

export default function DocumentsShow({
  document,
  revisionAccess,
  revisions,
  studioWarnings = [],
  convertedInvoiceId,
  requiresStockReturnForCredit,
  canCreditOtherLines,
  linkedInventoryReturn,
  supplierCreditSplit,
  supplierRecoveryId,
  supplierOffsets = [],
  recurring,
  reservedAdvanceMinor = 0,
  dailyOptions,
  displayStatus,
  approvalAccess,
  classification,
}: DocumentsShowProps) {
  const { auth, errors } = usePage<SharedProps>().props;
  const can = (permission: string) => auth.permissions.includes(permission);
  const [showConfirmPost, setShowConfirmPost] = useState(false);
  const [showConfirmApprove, setShowConfirmApprove] = useState(false);
  const [approvalKey] = useState(() => crypto.randomUUID());
  const [isPosting, setIsPosting] = useState(false);
  const [budgetAcknowledgment, setBudgetAcknowledgment] = useState(initialBudgetAcknowledgment);

  const isDraft = document.status === "draft";
  const isInvoiceOrBill =
    document.type === "invoice" || document.type === "bill";
  const isQuoteOrProforma =
    document.type === "quote" || document.type === "proforma";
  const isCredit =
    document.type === "sales_credit" || document.type === "purchase_credit";

  const typeLabels: Record<DocType, string> = {
    invoice: "Sales Invoice",
    bill: "Purchase Bill",
    quote: "Quotation",
    proforma: "Proforma Invoice",
    sales_credit: "Sales Credit Note",
    purchase_credit: "Purchase Debit Note",
  };

  const docTypeName = typeLabels[document.type] || document.type;

  const handleApprove = () => {
    if (!approvalAccess.can_approve) return;
    setIsPosting(true);
    router.post(`/documents/view/${document.id}/approve`, {
      expected_revision: document.draft_revision || "", confirmed: true, idempotency_key: approvalKey,
    }, { preserveScroll: true, onFinish: () => setIsPosting(false), onSuccess: () => setShowConfirmApprove(false) });
  };
  const handlePost = () => {
    if (!approvalAccess.can_post) return;
    setIsPosting(true);
    router.post(
      `/documents/view/${document.id}/post`,
      { expected_revision: document.draft_revision || "", ...budgetAcknowledgment },
      {
        onFinish: () => setIsPosting(false),
        onSuccess: () => { setShowConfirmPost(false); setBudgetAcknowledgment(initialBudgetAcknowledgment); },
      },
    );
  };

  return (
    <AppLayout>
      <Head title={`${document.number} — ${docTypeName}`} />

      <div className="document-daily-page">
        <Title
          title={`${document.number}${(document.revision_number || 1) > 1 ? ` · Revision ${document.revision_number}` : ""}`}
          sub={`${docTypeName} · Issued ${document.issue_date}`}
          actions={
            <div
              style={{
                display: "flex",
                gap: 8,
                alignItems: "center",
                flexWrap: "wrap",
              }}
            >
              <Link
                href={`/documents/${document.type}`}
                className="btn btn-secondary"
              >
                <ArrowLeft size={14} /> Back to List
              </Link>
              {recurring && <Link href={recurring.href} className="btn btn-secondary">{recurring.label}</Link>}

              {approvalAccess.can_approve && <button type="button" className="btn btn-primary" onClick={() => setShowConfirmApprove(true)}>{isDraft ? "Approve" : "Review approval"}</button>}
              {document.status === "approved" && !isQuoteOrProforma && approvalAccess.can_post && (
                <button type="button" className="btn btn-primary" onClick={() => setShowConfirmPost(true)}>Post</button>
              )}

              {/* Payment & Credit Note buttons for posted documents with balance */}
              {["posted", "paid"].includes(document.status) &&
                document.balance_minor > 0 &&
                isInvoiceOrBill && (
                  <>
                    {can("documents.create") && (!requiresStockReturnForCredit || canCreditOtherLines) && (
                      <Link
                        href={`/documents/${
                          document.type === "invoice"
                            ? "sales_credit"
                            : "purchase_credit"
                        }/create?source_document_id=${document.id}`}
                        className="btn btn-secondary"
                      >
                        <FileText size={14} /> Issue Credit Note
                      </Link>
                    )}
                    {requiresStockReturnForCredit && can("inventory.view") &&
                      <Link href="/inventory" className="btn btn-secondary">Start stock return</Link>}
                  </>
                )}
            </div>
          }
        />

        {approvalAccess.needs_review && <p className="field-hint">
          {approvalAccess.needs_preparer
            ? (isDraft ? "Save this draft to record its preparer before requesting approval." : "This version has no recorded preparer. Ask Finance to prepare a replacement draft before posting or conversion.")
            : "This version needs approval from a colleague who did not prepare it."}
        </p>}
        {document.status === "approved" && !approvalAccess.needs_review && !isQuoteOrProforma &&
          can("documents.post") && !approvalAccess.can_post && <p className="field-hint">
            Ask a colleague who did not prepare this version to post it.
          </p>}
        <DailyActions document={document} options={dailyOptions} />
        <CancelAction document={document} />
        <RevisionActions document={document} access={revisionAccess} revisions={revisions} />
        <StudioActions
          canEdit={revisionAccess.can_edit}
          canConvert={!approvalAccess.needs_review}
          document={document}
          warnings={studioWarnings}
          convertedInvoiceId={convertedInvoiceId}
        />

        <ConfirmDialog isOpen={showConfirmApprove} onClose={() => !isPosting && setShowConfirmApprove(false)} onConfirm={handleApprove}
          title={`Approve ${docTypeName}`} confirmLabel="Approve" isLoading={isPosting}
          message={<div><ErrorSummary errors={errors} /><p>Approve <strong>{document.number}</strong> after reviewing the document. This records approval only. Signing, posting and payment are separate actions.</p></div>} />
        <ConfirmDialog isOpen={showConfirmPost} onClose={() => !isPosting && setShowConfirmPost(false)} onConfirm={handlePost}
          title="Confirm Ledger Posting" confirmLabel="Post to Ledger" isLoading={isPosting}
          message={<div><p>Post <strong>{document.number}</strong> for <strong><Money amount={document.total_minor} currency={document.currency} /></strong>?</p>
            {document.type === "bill" && errors.budget && <BudgetAcknowledgment action="posting" value={budgetAcknowledgment}
              update={patch => setBudgetAcknowledgment(current => ({ ...current, ...patch }))} />}
            <p className="text-muted">This creates immutable journal entries. It does not sign the document or record a payment.</p></div>} />

        <div className="grid grid-cols-3" style={{ marginBottom: 20 }}>
          {reservedAdvanceMinor > 0 && <Card title="Approved customer advance">
            <p><Money amount={reservedAdvanceMinor} currency={document.currency} /> reserved for application when this invoice posts.</p>
          </Card>}
          {/* Document Status & Balance Card */}
          <Card title="Document Status">
            <div
              style={{
                display: "flex",
                alignItems: "center",
                gap: 10,
                marginBottom: 12,
              }}
            >
              <DocumentStatus status={displayStatus} help />
              {["posted", "paid"].includes(document.status) && !isQuoteOrProforma && (
                <span
                  className="badge badge-info"
                  style={{ display: "flex", alignItems: "center", gap: 4 }}
                >
                  <Lock size={11} /> Immutable Ledger
                </span>
              )}
            </div>

            <p className="font-semibold">{displayStatus.signature_status === "signed" ? "Signed" : "Pending Signature"}
              {displayStatus.signed_at && <span className="text-muted"> · {new Date(displayStatus.signed_at).toLocaleString()}</span>}
            </p>
            {isInvoiceOrBill && <>
              <p className="font-semibold" aria-label="Payment progress">{displayStatus.paid_percentage || "0"}% Paid — {displayStatus.outstanding_percentage || "100"}% Outstanding</p>
              <div className="daily-fields">
                <div><span className="text-muted">Amount paid</span><div className="font-bold"><Money amount={displayStatus.paid_minor || 0} currency={document.currency} /></div></div>
                <div><span className="text-muted">Outstanding</span><div className="font-bold"><Money amount={document.balance_minor} currency={document.currency} /></div></div>
              </div>
              {(displayStatus.credited_minor || 0) > 0 && <p>Credits applied: <Money amount={displayStatus.credited_minor || 0} currency={document.currency} /></p>}
            </>}
          </Card>

          {/* Contact Info Card */}
          <Card title="Contact Information">
            {document.customer_snapshot?.name ? (
              <div>
                <div style={{ fontSize: 16, fontWeight: 700 }}>
                  {document.customer_snapshot.name}
                </div>
                <p>{document.customer_snapshot.address}</p>
                <p>{document.customer_snapshot.contact_person}</p>
                <p>
                  {document.customer_snapshot.email}{" "}
                  {document.customer_snapshot.phone}
                </p>
              </div>
            ) : document.contact ? (
              <div>
                <div style={{ fontSize: 16, fontWeight: 700 }}>
                  {document.contact.name}
                </div>
                <div
                  className="text-muted"
                  style={{ fontSize: 12, marginTop: 4 }}
                >
                  Type:{" "}
                  <span className="capitalize">{document.contact.type}</span>
                </div>
                {document.contact.email && (
                  <div style={{ fontSize: 12, marginTop: 4 }}>
                    Email: {document.contact.email}
                  </div>
                )}
                {document.contact.phone && (
                  <div style={{ fontSize: 12, marginTop: 2 }}>
                    Phone: {document.contact.phone}
                  </div>
                )}
                {document.contact.address && (
                  <div
                    className="text-muted"
                    style={{ fontSize: 12, marginTop: 4 }}
                  >
                    {document.contact.address}
                  </div>
                )}
              </div>
            ) : (
              <div className="text-muted" style={{ fontStyle: "italic" }}>
                Walk-in / Unassigned Contact
              </div>
            )}
          </Card>

          {/* Audit & Reference Card */}
          <Card title="Dates & Metadata">
            <div
              style={{
                display: "flex",
                flexDirection: "column",
                gap: 6,
                fontSize: 13,
              }}
            >
              <div style={{ display: "flex", justifyContent: "space-between" }}>
                <span className="text-muted">Issue Date:</span>
                <span className="font-medium">{document.issue_date}</span>
              </div>
              <div style={{ display: "flex", justifyContent: "space-between" }}>
                <span className="text-muted">Due Date:</span>
                <span className="font-medium">{document.due_date || "—"}</span>
              </div>
              <div style={{ display: "flex", justifyContent: "space-between" }}>
                <span className="text-muted">Currency & Rate:</span>
                <span className="font-medium">
                  {document.currency} (fx:{" "}
                  {parseFloat(String(document.exchange_rate)).toFixed(4)})
                </span>
              </div>
              {document.reference && (
                <div
                  style={{ display: "flex", justifyContent: "space-between" }}
                >
                  <span className="text-muted">Reference:</span>
                  <span className="font-medium">{document.reference}</span>
                </div>
              )}
              {document.source_document_id && (
                <div
                  style={{ display: "flex", justifyContent: "space-between" }}
                >
                  <span className="text-muted">Source Doc ID:</span>
                  <Link
                    href={`/documents/view/${document.source_document_id}`}
                    className="text-primary font-semibold"
                  >
                    View #{document.source_document_id}
                  </Link>
                </div>
              )}
              {linkedInventoryReturn && <div>
                <Link href={`/inventory/movements/${linkedInventoryReturn}`}>View linked supplier return</Link>
              </div>}
              {supplierCreditSplit && supplierCreditSplit.recovery_minor > 0 && <div>
                <div>Applied to original bill <Money amount={supplierCreditSplit.ap_minor} currency={document.currency} /></div>
                <div>Recoverable from supplier <Money amount={supplierCreditSplit.recovery_minor} currency={document.currency} /></div>
                {supplierRecoveryId && <Link href={`/payments/supplier-recoveries/${supplierRecoveryId}`}>View supplier recovery</Link>}
              </div>}
            </div>
          </Card>
        </div>

        {/* Line Items Table */}
        <Card title="Line Items & Tax Breakdown">
          <div className="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th>Description</th>
                  <th>Qty</th>
                  <th className="text-right">Unit Price</th>
                  <th>Tax Code</th>
                  <th className="text-right">Subtotal</th>
                  <th className="text-right">Tax</th>
                  <th className="text-right">Total</th>
                </tr>
              </thead>
              <tbody>
                {document.lines && document.lines.length > 0 ? (
                  document.lines.map((line) => (
                    <tr key={line.id}>
                      <td>
                        <div className="font-semibold" style={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>{line.description}</div>
                        {(line.uom || line.brand) && (
                          <div className="text-muted" style={{ fontSize: 11 }}>
                            {line.brand && `Brand: ${line.brand} `}
                            {line.uom && `(${line.uom})`}
                          </div>
                        )}
                      </td>
                      <td>{line.quantity}</td>
                      <td className="text-right font-medium">
                        <Money
                          amount={line.unit_price_minor}
                          currency={document.currency}
                        />
                      </td>
                      <td>
                        {line.tax_code ? (
                          <span className="badge badge-info">
                            {line.tax_code.code} (
                            {(
                              (parseFloat(String(line.tax_code.rate)) || 0) *
                              100
                            ).toFixed(1)}
                            %)
                          </span>
                        ) : (
                          <span className="text-muted">0%</span>
                        )}
                      </td>
                      <td className="text-right font-medium">
                        <Money
                          amount={line.subtotal_minor}
                          currency={document.currency}
                        />
                      </td>
                      <td className="text-right font-medium text-muted">
                        <Money
                          amount={line.tax_minor}
                          currency={document.currency}
                        />
                      </td>
                      <td className="text-right font-bold">
                        <Money
                          amount={line.total_minor}
                          currency={document.currency}
                        />
                      </td>
                    </tr>
                  ))
                ) : (
                  <tr>
                    <td
                      colSpan={7}
                      style={{ textAlign: "center", padding: 20 }}
                      className="text-muted"
                    >
                      No line items attached.
                    </td>
                  </tr>
                )}
              </tbody>
              <tfoot>
                <tr>
                  <td colSpan={4} style={{ textAlign: "right" }}>
                    Subtotal:
                  </td>
                  <td colSpan={3} className="text-right font-semibold">
                    <Money
                      amount={document.subtotal_minor}
                      currency={document.currency}
                    />
                  </td>
                </tr>
                <tr>
                  <td colSpan={4} style={{ textAlign: "right" }}>
                    Total Tax (VAT):
                  </td>
                  <td
                    colSpan={3}
                    className="text-right font-semibold text-muted"
                  >
                    <Money
                      amount={document.tax_minor}
                      currency={document.currency}
                    />
                  </td>
                </tr>
                <tr style={{ fontSize: 15, color: "var(--tsl-blue)" }}>
                  <td
                    colSpan={4}
                    style={{ textAlign: "right", fontWeight: 800 }}
                  >
                    Grand Total:
                  </td>
                  <td colSpan={3} className="text-right font-bold">
                    <Money
                      amount={document.total_minor}
                      currency={document.currency}
                    />
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>
        </Card>

        {isInvoiceOrBill && <Card title="Payment history">
          {(displayStatus.payment_history || []).length ? <div className="table-wrapper"><table className="document-payment-history">
            <thead><tr><th>Date</th><th>Payment</th><th>Reference</th><th className="text-right">Amount received</th></tr></thead>
            <tbody>{displayStatus.payment_history?.map(payment => <tr key={payment.id}>
              <td>{payment.payment_date}</td><td>{payment.payment_no}</td><td>{payment.reference || "—"}</td>
              <td className="text-right"><Money amount={payment.amount_minor} currency={payment.currency} /></td>
            </tr>)}</tbody>
          </table></div> : <p className="text-muted">{supplierOffsets.length ? "No cash payments recorded." : "No payments recorded."}</p>}
          {supplierOffsets.length > 0 && <>
            <h3>Supplier credits applied</h3>
            <ul>{supplierOffsets.map(row => <li key={row.id}>
              <Link href={`/documents/view/${row.credit_id}`}>{row.credit_number}</Link>
              {' · '}{row.settled_on}{' · '}{row.reference}{' · '}<Money amount={row.target_minor} currency={document.currency} />
            </li>)}</ul>
          </>}
        </Card>}

        <RecordedClassification labels={classification} />
        {/* Attachments Section */}
        <AttachmentSection
          type="documents"
          id={document.id}
          attachments={document.attachments}
          canUpload={can("documents.create")}
        />
      </div>
      <div className="workflow-actions">
        <span>
          Pending Approval <ContextHelp topic="pending-approval" />
        </span>
        <span>
          Approve, then post <ContextHelp topic="approve-post" />
        </span>
        <span>
          Source conversion{" "}
          <ContextHelp
            topic={
              document.type === "proforma"
                ? "proforma-conversion"
                : "quote-conversion"
            }
          />
        </span>
        <span>
          Posted correction <ContextHelp topic="safe-corrections" />
        </span>
      </div>
      <RecordCollaboration type="documents" recordId={document.id} />
    </AppLayout>
  );
}
