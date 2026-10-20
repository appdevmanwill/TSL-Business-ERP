import React, { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
  Title,
  Card,
  Money,
  StatusBadge,
  ConfirmDialog,
  AttachmentSection,
  ErrorSummary,
} from '@/Components/UI';
import { BusinessDocument, DocType, SharedProps } from '@/types';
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
} from 'lucide-react';

interface DocumentsShowProps {
  document: BusinessDocument;
}

export default function DocumentsShow({ document }: DocumentsShowProps) {
  const { auth, errors } = usePage<SharedProps>().props;
  const can = (permission: string) => auth.permissions.includes(permission);
  const [showConfirmPost, setShowConfirmPost] = useState(false);
  const [isPosting, setIsPosting] = useState(false);

  const isDraft = document.status === 'draft';
  const isInvoiceOrBill = document.type === 'invoice' || document.type === 'bill';
  const isQuoteOrProforma = document.type === 'quote' || document.type === 'proforma';
  const isCredit = document.type === 'sales_credit' || document.type === 'purchase_credit';

  const typeLabels: Record<DocType, string> = {
    invoice: 'Sales Invoice',
    bill: 'Purchase Bill',
    quote: 'Quotation',
    proforma: 'Proforma Invoice',
    sales_credit: 'Sales Credit Note',
    purchase_credit: 'Purchase Debit Note',
  };

  const docTypeName = typeLabels[document.type] || document.type;

  const handlePost = () => {
    if (!can('documents.post')) return;
    setIsPosting(true);
    router.post(
      `/documents/view/${document.id}/post`,
      {},
      {
        onFinish: () => setIsPosting(false),
        onSuccess: () => setShowConfirmPost(false),
      }
    );
  };

  return (
    <AppLayout>
      <Head title={`${document.number} — ${docTypeName}`} />

      <Title
        title={document.number}
        sub={`${docTypeName} · Issued ${document.issue_date}`}
        actions={
          <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
            <Link href={`/documents/${document.type}`} className="btn btn-secondary">
              <ArrowLeft size={14} /> Back to List
            </Link>

            {/* Post button for draft */}
            {isDraft && can('documents.post') && (
              <button
                type="button"
                className="btn btn-primary"
                onClick={() => setShowConfirmPost(true)}
              >
                {isQuoteOrProforma ? 'Approve Quote' : 'Post to Ledger'}
              </button>
            )}

            {/* Payment & Credit Note buttons for posted documents with balance */}
            {!isDraft && document.balance_minor > 0 && isInvoiceOrBill && (
              <>
                {can('payments.post') && <Link
                  href={`/payments?contact_id=${document.contact_id || ''}&direction=${document.type === 'bill' ? 'payment' : 'receipt'}&document_id=${document.id}`}
                  className="btn btn-primary"
                >
                  <CreditCard size={14} /> Record Payment
                </Link>}
                {can('documents.create') && <Link
                  href={`/documents/${
                    document.type === 'invoice' ? 'sales_credit' : 'purchase_credit'
                  }/create?source_document_id=${document.id}`}
                  className="btn btn-secondary"
                >
                  <FileText size={14} /> Issue Credit Note
                </Link>}
              </>
            )}
          </div>
        }
      />

      {/* Confirmation Dialog for Posting */}
      <ConfirmDialog
        isOpen={showConfirmPost}
        onClose={() => !isPosting && setShowConfirmPost(false)}
        onConfirm={handlePost}
        title={isQuoteOrProforma ? 'Approve Quotation' : 'Confirm Ledger Posting'}
        message={
          <div>
            <ErrorSummary errors={errors} />
            <p style={{ margin: '0 0 8px' }}>
              Are you sure you want to {isQuoteOrProforma ? 'approve' : 'post'}{' '}
              <strong>{document.number}</strong> for total amount{' '}
              <strong>
                <Money amount={document.total_minor} currency={document.currency} />
              </strong>
              ?
            </p>
            {!isQuoteOrProforma && (
              <p className="text-muted" style={{ fontSize: 12, margin: 0 }}>
                This creates immutable journal entries in the general ledger. Posted documents
                cannot be edited or deleted.
              </p>
            )}
          </div>
        }
        confirmLabel={isQuoteOrProforma ? 'Approve' : 'Post to Ledger'}
        isLoading={isPosting}
      />

      <div className="grid grid-cols-3" style={{ marginBottom: 20 }}>
        {/* Document Status & Balance Card */}
        <Card title="Document Status">
          <div style={{ display: 'flex', alignItems: 'center', gap: 10, marginBottom: 12 }}>
            <StatusBadge value={document.status} />
            {!isDraft && (
              <span className="badge badge-info" style={{ display: 'flex', alignItems: 'center', gap: 4 }}>
                <Lock size={11} /> Immutable Ledger
              </span>
            )}
          </div>

          <div style={{ fontSize: 12, color: 'var(--tsl-text-muted)' }}>Total Amount:</div>
          <div style={{ fontSize: 26, fontWeight: 800, color: 'var(--tsl-text)', margin: '2px 0 10px' }}>
            <Money amount={document.total_minor} currency={document.currency} />
          </div>

          <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 13, borderTop: '1px solid var(--tsl-border)', paddingTop: 10 }}>
            <span className="text-muted">Outstanding Balance:</span>
            <span className="font-bold tabular">
              <Money amount={document.balance_minor} currency={document.currency} />
            </span>
          </div>
        </Card>

        {/* Contact Info Card */}
        <Card title="Contact Information">
          {document.contact ? (
            <div>
              <div style={{ fontSize: 16, fontWeight: 700 }}>{document.contact.name}</div>
              <div className="text-muted" style={{ fontSize: 12, marginTop: 4 }}>
                Type: <span className="capitalize">{document.contact.type}</span>
              </div>
              {document.contact.email && (
                <div style={{ fontSize: 12, marginTop: 4 }}>Email: {document.contact.email}</div>
              )}
              {document.contact.phone && (
                <div style={{ fontSize: 12, marginTop: 2 }}>Phone: {document.contact.phone}</div>
              )}
              {document.contact.address && (
                <div className="text-muted" style={{ fontSize: 12, marginTop: 4 }}>
                  {document.contact.address}
                </div>
              )}
            </div>
          ) : (
            <div className="text-muted" style={{ fontStyle: 'italic' }}>
              Walk-in / Unassigned Contact
            </div>
          )}
        </Card>

        {/* Audit & Reference Card */}
        <Card title="Dates & Metadata">
          <div style={{ display: 'flex', flexDirection: 'column', gap: 6, fontSize: 13 }}>
            <div style={{ display: 'flex', justifyContent: 'space-between' }}>
              <span className="text-muted">Issue Date:</span>
              <span className="font-medium">{document.issue_date}</span>
            </div>
            <div style={{ display: 'flex', justifyContent: 'space-between' }}>
              <span className="text-muted">Due Date:</span>
              <span className="font-medium">{document.due_date || '—'}</span>
            </div>
            <div style={{ display: 'flex', justifyContent: 'space-between' }}>
              <span className="text-muted">Currency & Rate:</span>
              <span className="font-medium">
                {document.currency} (fx: {parseFloat(String(document.exchange_rate)).toFixed(4)})
              </span>
            </div>
            {document.reference && (
              <div style={{ display: 'flex', justifyContent: 'space-between' }}>
                <span className="text-muted">Reference:</span>
                <span className="font-medium">{document.reference}</span>
              </div>
            )}
            {document.source_document_id && (
              <div style={{ display: 'flex', justifyContent: 'space-between' }}>
                <span className="text-muted">Source Doc ID:</span>
                <Link
                  href={`/documents/view/${document.source_document_id}`}
                  className="text-primary font-semibold"
                >
                  View #{document.source_document_id}
                </Link>
              </div>
            )}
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
                document.lines.map(line => (
                  <tr key={line.id}>
                    <td>
                      <div className="font-semibold">{line.description}</div>
                      {(line.uom || line.brand) && (
                        <div className="text-muted" style={{ fontSize: 11 }}>
                          {line.brand && `Brand: ${line.brand} `}
                          {line.uom && `(${line.uom})`}
                        </div>
                      )}
                    </td>
                    <td>{line.quantity}</td>
                    <td className="text-right font-medium">
                      <Money amount={line.unit_price_minor} currency={document.currency} />
                    </td>
                    <td>
                      {line.tax_code ? (
                        <span className="badge badge-info">
                          {line.tax_code.code} (
                          {((parseFloat(String(line.tax_code.rate)) || 0) * 100).toFixed(1)}%)
                        </span>
                      ) : (
                        <span className="text-muted">0%</span>
                      )}
                    </td>
                    <td className="text-right font-medium">
                      <Money amount={line.subtotal_minor} currency={document.currency} />
                    </td>
                    <td className="text-right font-medium text-muted">
                      <Money amount={line.tax_minor} currency={document.currency} />
                    </td>
                    <td className="text-right font-bold">
                      <Money amount={line.total_minor} currency={document.currency} />
                    </td>
                  </tr>
                ))
              ) : (
                <tr>
                  <td colSpan={7} style={{ textAlign: 'center', padding: 20 }} className="text-muted">
                    No line items attached.
                  </td>
                </tr>
              )}
            </tbody>
            <tfoot>
              <tr>
                <td colSpan={4} style={{ textAlign: 'right' }}>
                  Subtotal:
                </td>
                <td colSpan={3} className="text-right font-semibold">
                  <Money amount={document.subtotal_minor} currency={document.currency} />
                </td>
              </tr>
              <tr>
                <td colSpan={4} style={{ textAlign: 'right' }}>
                  Total Tax (VAT):
                </td>
                <td colSpan={3} className="text-right font-semibold text-muted">
                  <Money amount={document.tax_minor} currency={document.currency} />
                </td>
              </tr>
              <tr style={{ fontSize: 15, color: 'var(--tsl-blue)' }}>
                <td colSpan={4} style={{ textAlign: 'right', fontWeight: 800 }}>
                  Grand Total:
                </td>
                <td colSpan={3} className="text-right font-bold">
                  <Money amount={document.total_minor} currency={document.currency} />
                </td>
              </tr>
            </tfoot>
          </table>
        </div>
      </Card>

      {/* Attachments Section */}
      <AttachmentSection
        type="documents"
        id={document.id}
        attachments={document.attachments}
        canUpload={can('documents.create')}
      />
    </AppLayout>
  );
}
