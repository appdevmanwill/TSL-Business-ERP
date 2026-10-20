import React from 'react';
import { Head, Link } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
  Title,
  Card,
  Money,
  StatusBadge,
  Pagination,
  EmptyState,
} from '@/Components/UI';
import { BusinessDocument, PageList, DocType } from '@/types';
import {
  ReceiptText,
  ShoppingCart,
  FileCheck,
  FileText,
  Plus,
  ArrowRight,
} from 'lucide-react';

interface DocumentsIndexProps {
  type: DocType;
  documents: PageList<BusinessDocument>;
}

const DOC_TYPES: { key: DocType; label: string; icon: React.ComponentType<{ size?: number }> }[] = [
  { key: 'invoice', label: 'Invoices', icon: ReceiptText },
  { key: 'bill', label: 'Bills', icon: ShoppingCart },
  { key: 'quote', label: 'Quotes', icon: FileCheck },
  { key: 'proforma', label: 'Proformas', icon: FileText },
  { key: 'sales_credit', label: 'Sales Credits', icon: ReceiptText },
  { key: 'purchase_credit', label: 'Purchase Credits', icon: ShoppingCart },
];

export default function DocumentsIndex({ type, documents }: DocumentsIndexProps) {
  const currentMeta = DOC_TYPES.find(d => d.key === type) || DOC_TYPES[0];

  const typeLabels: Record<DocType, { singular: string; action: string }> = {
    invoice: { singular: 'Sales Invoice', action: 'New Invoice' },
    bill: { singular: 'Purchase Bill', action: 'New Bill' },
    quote: { singular: 'Quotation', action: 'New Quote' },
    proforma: { singular: 'Proforma Invoice', action: 'New Proforma' },
    sales_credit: { singular: 'Credit Note (Sales)', action: 'New Credit Note' },
    purchase_credit: { singular: 'Debit Note (Purchase)', action: 'New Debit Note' },
  };

  const info = typeLabels[type] || { singular: type, action: `New ${type}` };

  return (
    <AppLayout>
      <Head title={`${currentMeta.label} — TSL Business`} />

      <Title
        title={currentMeta.label}
        sub={`Manage ${currentMeta.label.toLowerCase()} with rule-first tax calculation and audit history.`}
        actions={
          <Link className="btn btn-primary" href={`/documents/${type}/create`}>
            <Plus size={15} />
            {info.action}
          </Link>
        }
      />

      {/* Document Types Navigation Tabs */}
      <div className="tabs-header">
        {DOC_TYPES.map(dt => (
          <Link
            key={dt.key}
            href={`/documents/${dt.key}`}
            className={`tab-btn ${type === dt.key ? 'active' : ''}`}
          >
            {dt.label}
          </Link>
        ))}
      </div>

      <Card>
        {documents.data.length === 0 ? (
          <EmptyState
            title={`No ${currentMeta.label} Recorded`}
            description={`Create your first ${info.singular.toLowerCase()} to get started.`}
            action={
              <Link className="btn btn-primary btn-sm" href={`/documents/${type}/create`}>
                <Plus size={14} />
                {info.action}
              </Link>
            }
            icon={currentMeta.icon}
          />
        ) : (
          <>
            <div className="table-wrapper">
              <table>
                <thead>
                  <tr>
                    <th>Number</th>
                    <th>Contact</th>
                    <th>Issue Date</th>
                    <th>Due Date</th>
                    <th className="text-right">Total</th>
                    <th className="text-right">Balance</th>
                    <th>Status</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  {documents.data.map(doc => (
                    <tr key={doc.id}>
                      <td className="font-semibold">
                        <Link href={`/documents/view/${doc.id}`} className="text-primary font-bold">
                          {doc.number}
                        </Link>
                        {doc.reference && (
                          <div className="text-muted" style={{ fontSize: 11 }}>
                            Ref: {doc.reference}
                          </div>
                        )}
                      </td>
                      <td>
                        <div className="font-medium">{doc.contact?.name || 'Walk-in'}</div>
                        {doc.contact?.email && (
                          <div className="text-muted" style={{ fontSize: 11 }}>
                            {doc.contact.email}
                          </div>
                        )}
                      </td>
                      <td>{doc.issue_date}</td>
                      <td>{doc.due_date || '—'}</td>
                      <td className="text-right font-semibold">
                        <Money amount={doc.total_minor} currency={doc.currency} />
                      </td>
                      <td className="text-right font-medium">
                        <Money amount={doc.balance_minor} currency={doc.currency} />
                      </td>
                      <td>
                        <StatusBadge value={doc.status} />
                      </td>
                      <td>
                        <Link
                          href={`/documents/view/${doc.id}`}
                          className="btn btn-outline btn-sm"
                        >
                          View
                        </Link>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <Pagination p={documents} />
          </>
        )}
      </Card>
    </AppLayout>
  );
}