import React, { useState } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Card, EmptyState, ErrorSummary, Money, Pagination, Title, generateUUID } from '@/Components/UI';
import AppLayout from '@/Layouts/AppLayout';
import { PageList, SharedProps } from '@/types';
import '../../../css/business-workflows.css';

const statuses = {
  pending: 'Awaiting review',
  approved: 'Approved',
  declined: 'Declined',
  withdrawn: 'Withdrawn',
  all: 'All requests',
} as const;

const actions = {
  journal_reversal: 'Manual journal reversal',
  transaction_reversal: 'Transaction reversal',
  period_reopen: 'Period reopening',
} as const;

type ActionRequest = {
  id: number;
  target_id: number;
  action: keyof typeof actions;
  status: Exclude<keyof typeof statuses, 'all'>;
  requester: string | null;
  reviewer: string | null;
  resolved_at: string | null;
  snapshot: {
    label: string;
    journal?: string;
    source_date?: string;
    description?: string;
    debit_minor?: number;
    start?: string;
    end?: string;
    locked_at?: string | null;
    lines?: { id: number; account: string; debit_minor: number; credit_minor: number; memo: string | null }[];
  };
  effective_date: string | null;
  reason: string;
  revision: string;
  resolution_note: string | null;
  can_approve: boolean;
  can_withdraw: boolean;
};

function ActionRequestCard({ item, currency }: { item: ActionRequest; currency: string }) {
  const period = item.action === 'period_reopen';
  const [closing, setClosing] = useState(false);
  const form = useForm({ expected_revision: item.revision, confirmed: false, reason: '' });
  const submit = (decision: 'approve' | 'decline') => {
    form.post(`/accounting/action-review/${item.id}/${decision}`, {
      headers: { 'Idempotency-Key': generateUUID() },
      preserveScroll: true,
    });
  };

  return (
    <Card title={`${actions[item.action]} · ${item.snapshot.label}`} subtitle={statuses[item.status]}>
      <div className="workflow-section">
        <p>Requested by {item.requester || 'Recorded user'} · {item.reason}</p>
        {period ? (
          <p>
            Period from {item.snapshot.start} to {item.snapshot.end}.{' '}
            <Link href={`/accounting/close?period=${item.target_id}`}>Open close checklist</Link>
          </p>
        ) : (
          <>
            <p>
              {item.snapshot.journal} dated {item.snapshot.source_date} · {item.snapshot.description}
              {' · '}<Money amount={item.snapshot.debit_minor ?? 0} currency={currency} />.
              Reversal date {item.effective_date}.
            </p>
            <details>
              <summary>Original journal lines</summary>
              <div className="table-wrap">
                <table className="data-table">
                  <thead><tr><th scope="col">Account</th><th scope="col">Debit</th><th scope="col">Credit</th></tr></thead>
                  <tbody>{item.snapshot.lines?.map(line => (
                    <tr key={line.id}>
                      <td>{line.account}{line.memo && <div>{line.memo}</div>}</td>
                      <td><Money amount={line.debit_minor} currency={currency} /></td>
                      <td><Money amount={line.credit_minor} currency={currency} /></td>
                    </tr>
                  ))}</tbody>
                </table>
              </div>
            </details>
          </>
        )}
        {item.resolved_at && <p>{statuses[item.status]} by {item.reviewer || 'Recorded user'} on {item.resolved_at.slice(0, 10)}.</p>}
        {item.resolution_note && <p>{item.resolution_note}</p>}
        <ErrorSummary errors={form.errors} />
        {item.can_approve && !closing && (
          <>
            <label className="workflow-actions">
              <input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
              {period ? 'I reviewed the reason and authorise reopening this period.' : 'I reviewed the journal and authorise this dated reversal.'}
            </label>
            <div className="workflow-actions">
              <button className="btn btn-danger" disabled={!form.data.confirmed || form.processing} onClick={() => submit('approve')}>
                {period ? 'Approve and Reopen Period' : 'Approve and Post Reversal'}
              </button>
              <button className="btn btn-secondary" disabled={form.processing} onClick={() => setClosing(true)}>Decline Request</button>
            </div>
          </>
        )}
        {item.can_withdraw && !closing && (
          <div className="workflow-actions">
            <span>Another authorised colleague must review this request.</span>
            <button className="btn btn-secondary" onClick={() => setClosing(true)}>Withdraw Request</button>
          </div>
        )}
        {closing && (
          <form className="workflow-form" onSubmit={event => { event.preventDefault(); submit('decline'); }}>
            <label>
              {item.can_withdraw ? 'Reason for withdrawal' : 'Reason for declining'}
              <textarea value={form.data.reason} onChange={event => form.setData('reason', event.target.value)} minLength={8} maxLength={500} required />
            </label>
            <div className="workflow-actions">
              <button className="btn btn-secondary" type="button" onClick={() => { setClosing(false); form.reset('confirmed', 'reason'); }}>Cancel</button>
              <button className="btn btn-primary" disabled={form.processing || form.data.reason.trim().length < 8}>
                {item.can_withdraw ? 'Confirm Withdrawal' : 'Confirm Decline'}
              </button>
            </div>
          </form>
        )}
      </div>
    </Card>
  );
}

export default function AccountingActionReview({ reviews, status }: { reviews: PageList<ActionRequest>; status: keyof typeof statuses }) {
  const { company } = usePage<SharedProps>().props;

  return (
    <AppLayout>
      <Head title="Accounting Action Review" />
      <Title title="Accounting Action Review" sub="Review requests to reverse posted entries or reopen a locked period." />
      <div className="workflow-section">
        <nav className="workflow-actions" aria-label="Request status">
          {Object.entries(statuses).map(([key, label]) => (
            <Link key={key} href={`/accounting/action-review?status=${key}`}
              className={`btn ${status === key ? 'btn-primary' : 'btn-secondary'}`}
              aria-current={status === key ? 'page' : undefined}>
              {label}
            </Link>
          ))}
        </nav>
        {reviews.data.map(item => <ActionRequestCard key={`${item.id}-${item.status}-${item.revision}`} item={item} currency={company?.base_currency || 'NGN'} />)}
        {reviews.data.length === 0 && <Card><EmptyState title="No matching requests" description="There are no accounting actions in this view." /></Card>}
        <Pagination p={reviews} />
      </div>
    </AppLayout>
  );
}
