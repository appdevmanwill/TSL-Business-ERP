import React, { useState } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Card, EmptyState, ErrorSummary, Money, Pagination, Title, generateUUID } from '@/Components/UI';
import AppLayout from '@/Layouts/AppLayout';
import { PageList, SharedProps } from '@/types';
import '../../../css/business-workflows.css';
import { ratePercent } from './WithholdingFields';

const statuses = {
  pending: 'Awaiting review',
  posted: 'Posted',
  declined: 'Declined',
  withdrawn: 'Withdrawn',
  all: 'All requests',
} as const;

type PaymentReview = {
  id: number;
  status: Exclude<keyof typeof statuses, 'all'>;
  preparer: string | null;
  reviewer: string | null;
  resolved_at: string | null;
  resolution_note: string | null;
  payment_no: string | null;
  source_invoice_id: number | null;
  revision: string;
  can_approve: boolean;
  can_withdraw: boolean;
  snapshot: {
    intent: {
      direction: 'receipt' | 'payment';
      payment_date: string;
      currency: string;
      exchange_rate: string;
      amount_minor: number;
      reference: string | null;
      notes: string | null;
    };
    contact: string | null;
    cash_account: string;
    base_currency: string;
    base_payment_minor: number;
    unallocated_minor: number;
    base_unallocated_minor: number;
    allocations: {
      business_document_id: number;
      document_no: string;
      currency: string;
      balance_minor: number;
      base_balance_minor: number;
      document_amount_minor: number;
      payment_amount_minor: number;
      base_allocated_minor: number;
      fx_gain_loss_minor: number;
      withholding?: {
        basis_minor: number;
        amount_minor: number;
        base_amount_minor: number;
        currency: string;
        authority: string;
        evidence_reference: string;
        exchange_rate: string;
        rule_snapshot: { code: string; name: string; rate: string; policy_reference: string };
      };
    }[];
    ledger?: { account_id: number; account: string; memo?: string; debit_minor: number; credit_minor: number }[];
  };
};

function PaymentReviewCard({ item, canViewDocuments }: { item: PaymentReview; canViewDocuments: boolean }) {
  const { intent, allocations, base_currency: baseCurrency, ledger } = item.snapshot;
  const [closing, setClosing] = useState(false);
  const form = useForm({ expected_revision: item.revision, confirmed: false, reason: '' });
  const submit = (action: 'approve' | 'decline') => {
    form.post(`/payments/review/${item.id}/${action}`, {
      headers: { 'Idempotency-Key': generateUUID() },
      preserveScroll: true,
    });
  };
  const title = `${intent.direction === 'receipt' ? 'Receipt' : 'Supplier payment'} request #${item.id}`;

  return (
    <Card title={title} subtitle={statuses[item.status]}>
      <div className="workflow-section">
        <p>
          <Money amount={intent.amount_minor} currency={intent.currency} /> on {intent.payment_date} · {item.snapshot.cash_account}
          {item.snapshot.contact && ` · ${item.snapshot.contact}`}
        </p>
        <p>
          <Money amount={item.snapshot.base_payment_minor} currency={baseCurrency} /> at {intent.exchange_rate} {baseCurrency} per {intent.currency}.
          {' '}Prepared by {item.preparer || 'Recorded user'}.
        </p>
        {intent.reference && <p>Reference {intent.reference}</p>}
        {intent.notes && <p>{intent.notes}</p>}
        {item.source_invoice_id && canViewDocuments && <p><Link href={`/documents/view/${item.source_invoice_id}`}>Open original invoice</Link></p>}
        {allocations.length > 0 && <details open>
          <summary>Allocations and balances</summary>
          <ul>
            {allocations.map(line => <li key={line.business_document_id}>
              <strong>{line.document_no}</strong>{' '}
              Apply <Money amount={line.document_amount_minor} currency={line.currency} /> of{' '}
              <Money amount={line.balance_minor} currency={line.currency} /> outstanding using{' '}
              <Money amount={line.payment_amount_minor} currency={intent.currency} />.
              <div>
                Carrying value applied <Money amount={line.base_allocated_minor} currency={baseCurrency} />.
                {' '}Realized FX difference <Money amount={line.fx_gain_loss_minor} currency={baseCurrency} />.
              </div>
              {line.withholding && <div className="workflow-section">
                <strong>Withholding tax</strong> <Money amount={line.withholding.amount_minor} currency={line.withholding.currency} />.
                {' '}Basis <Money amount={line.withholding.basis_minor} currency={line.withholding.currency} /> at {ratePercent(line.withholding.rule_snapshot.rate)}%.
                {' '}Functional value <Money amount={line.withholding.base_amount_minor} currency={baseCurrency} /> at rate {line.withholding.exchange_rate}.
                <p>{line.withholding.rule_snapshot.code} · {line.withholding.rule_snapshot.name} · {line.withholding.authority}</p>
                <p>Evidence {line.withholding.evidence_reference} · Policy {line.withholding.rule_snapshot.policy_reference}</p>
              </div>}
            </li>)}
          </ul>
        </details>}
        {item.snapshot.unallocated_minor > 0 && <p>
          {intent.direction === 'receipt' ? 'Customer deposit' : 'Supplier advance'}{' '}
          <Money amount={item.snapshot.unallocated_minor} currency={intent.currency} />.
        </p>}
        {ledger && <details>
          <summary>Journal preview in {baseCurrency}</summary>
          <div className="table-wrap">
            <table className="data-table">
              <thead><tr><th scope="col">Account</th><th scope="col">Debit</th><th scope="col">Credit</th></tr></thead>
              <tbody>{ledger.map((line, index) => <tr key={`${line.account_id}-${index}`}>
                <td>{line.account}{line.memo && <div>{line.memo}</div>}</td>
                <td><Money amount={line.debit_minor} currency={baseCurrency} /></td>
                <td><Money amount={line.credit_minor} currency={baseCurrency} /></td>
              </tr>)}</tbody>
            </table>
          </div>
        </details>}
        {item.resolved_at && <p>
          {statuses[item.status]} by {item.reviewer || 'Recorded user'} on {item.resolved_at.slice(0, 10)}
          {item.payment_no && ` · ${item.payment_no}`}.
        </p>}
        {item.resolution_note && <p>{item.resolution_note}</p>}
        <ErrorSummary errors={form.errors} />
        {item.can_approve && !closing && <>
          <label className="workflow-actions">
            <input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
            I verified the payment details and authorise posting.
          </label>
          <div className="workflow-actions">
            <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing} onClick={() => submit('approve')}>Approve and Post Payment</button>
            <button className="btn btn-secondary" disabled={form.processing} onClick={() => setClosing(true)}>Decline Request</button>
          </div>
        </>}
        {item.can_withdraw && !closing && (
          <div className="workflow-actions">
            <span>Another authorised colleague must review this payment.</span>
            <button className="btn btn-secondary" onClick={() => setClosing(true)}>Withdraw Request</button>
          </div>
        )}
        {closing && <form className="workflow-form" onSubmit={event => { event.preventDefault(); submit('decline'); }}>
          <label>
            {item.can_withdraw ? 'Reason for withdrawal' : 'Reason for declining'}
            <textarea value={form.data.reason} onChange={event => form.setData('reason', event.target.value)} minLength={8} maxLength={500} required />
          </label>
          <div className="workflow-actions">
            <button type="button" className="btn btn-secondary" onClick={() => { setClosing(false); form.reset('confirmed', 'reason'); }}>Cancel</button>
            <button className="btn btn-primary" disabled={form.processing || form.data.reason.trim().length < 8}>
              {item.can_withdraw ? 'Confirm Withdrawal' : 'Confirm Decline'}
            </button>
          </div>
        </form>}
      </div>
    </Card>
  );
}

export default function PaymentReviewIndex({ reviews, status, canViewPayments }: {
  reviews: PageList<PaymentReview>;
  status: keyof typeof statuses;
  canViewPayments: boolean;
}) {
  const { auth } = usePage<SharedProps>().props;
  const canViewDocuments = auth.permissions.includes('documents.view');
  return (
    <AppLayout>
      <Head title="Payment Review" />
      <Title title="Payment Review" sub="Review receipts and supplier payments before they reach the ledger."
        actions={canViewPayments && <Link className="btn btn-secondary" href="/payments">Payments & Allocations</Link>} />
      <div className="workflow-section">
        <nav className="workflow-actions" aria-label="Payment request status">
          {Object.entries(statuses).map(([key, label]) => <Link key={key} href={`/payments/review?status=${key}`}
            className={`btn ${status === key ? 'btn-primary' : 'btn-secondary'}`}
            aria-current={status === key ? 'page' : undefined}>{label}</Link>)}
        </nav>
        {reviews.data.map(item => <PaymentReviewCard key={`${item.id}-${item.status}-${item.revision}`} item={item} canViewDocuments={canViewDocuments} />)}
        {reviews.data.length === 0 && <Card><EmptyState title="No matching payment requests" description="There are no payment requests in this view." /></Card>}
        <Pagination p={reviews} />
      </div>
    </AppLayout>
  );
}
