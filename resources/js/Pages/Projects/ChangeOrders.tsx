import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import { Minor, PageList } from '@/types';
import '../../../css/business-workflows.css';

export type ProjectTerms = {
  currency: string;
  contract_value_minor: Minor;
  budget_minor: Minor;
  budget_exchange_rate: string | null;
  starts_on: string | null;
  ends_on: string | null;
};

type ChangeOrder = {
  id: number;
  number: string;
  status: 'pending' | 'approved' | 'declined';
  reference: string;
  evidence_on: string;
  effective_on: string | null;
  scope_change: string;
  original_terms: ProjectTerms;
  proposed_terms: ProjectTerms;
  customer: { name: string } | null;
  requester: { name: string } | null;
  reviewer: { name: string } | null;
  review_note: string | null;
  can_review: boolean;
  can_approve: boolean;
  requires_finance: boolean;
};

function Terms({ terms }: { terms: ProjectTerms }) {
  return <dl className="workflow-facts">
    <dt>Contract value</dt><dd><Money amount={terms.contract_value_minor} currency={terms.currency} /></dd>
    <dt>Spending budget</dt><dd><Money amount={terms.budget_minor} currency={terms.currency} /></dd>
    <dt>Planning rate</dt><dd>{terms.budget_exchange_rate || 'Not recorded'}</dd>
    <dt>Start date</dt><dd>{terms.starts_on || 'Not set'}</dd>
    <dt>Target date</dt><dd>{terms.ends_on || 'Not set'}</dd>
  </dl>;
}

function Review({ order, path }: { order: ChangeOrder; path: string }) {
  const review = useForm({ decision: order.can_approve ? 'approve' : 'decline', note: '', confirmed: false });

  return <form className="workflow-form workflow-section" onSubmit={event => {
    event.preventDefault();
    review.post(`${path}/${order.id}/review`, { preserveScroll: true });
  }}>
    <ErrorSummary errors={review.errors} />
    <label>Decision<select value={review.data.decision} onChange={event => review.setData(data => ({ ...data, decision: event.target.value, confirmed: false }))}>
      {order.can_approve && <option value="approve">Approve change order</option>}
      <option value="decline">Decline change order</option>
    </select></label>
    {order.requires_finance && !order.can_approve && <p>A Finance owner must approve this budget or planning-rate change.</p>}
    <label>Review note<textarea minLength={8} maxLength={500} required={review.data.decision === 'decline'}
      value={review.data.note} onChange={event => review.setData('note', event.target.value)} /></label>
    <label className="inline-check"><input type="checkbox" checked={review.data.confirmed} onChange={event => review.setData('confirmed', event.target.checked)} />
      I checked the recorded scope, evidence and proposed terms.</label>
    <button className="btn btn-primary" type="submit" disabled={review.processing || !review.data.confirmed}>Record change decision</button>
  </form>;
}

export default function ChangeOrders({ project, orders, terms, proposedBudget, proposedContract, canRequest, termsRevision, today }: {
  project: { id: number; code: string; name: string };
  orders: PageList<ChangeOrder>;
  terms: ProjectTerms;
  proposedBudget: string;
  proposedContract: string;
  canRequest: boolean;
  termsRevision: string;
  today: string;
}) {
  const path = `/projects/${project.id}/changes`;
  const form = useForm({ reference: '', evidence_on: today, scope_change: '', contract_value: proposedContract, budget: proposedBudget,
    budget_exchange_rate: terms.budget_exchange_rate || '', starts_on: terms.starts_on || '', ends_on: terms.ends_on || '',
    terms_revision: termsRevision, confirmed: false, idempotency_key: generateUUID() });

  return <AppLayout>
    <Head title={`Change orders · ${project.code}`} />
    <Title title="Project change orders" sub={`${project.code} · ${project.name}`}
      actions={<Link href={`/projects/${project.id}`} className="btn btn-secondary">Project actuals</Link>} />
    <Card title="Current project terms"><Terms terms={terms} /></Card>
    {canRequest && <Card>
      <details className="workflow-section" open={Object.keys(form.errors).length ? true : undefined}>
      <summary>Request a change order</summary>
      <p>Record the agreed scope and its evidence. Approved changes take effect on the company’s review date.</p>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        form.post(path, { preserveState: 'errors' });
      }}>
        <ErrorSummary errors={form.errors} />
        <div className="workflow-grid">
          <label>Evidence reference<input required maxLength={160} value={form.data.reference} onChange={event => form.setData('reference', event.target.value)} /></label>
          <label>Evidence date<input type="date" required max={today} value={form.data.evidence_on} onChange={event => form.setData('evidence_on', event.target.value)} /></label>
          <label>Proposed contract value ({terms.currency})<input required inputMode="decimal" value={form.data.contract_value}
            onChange={event => form.setData('contract_value', event.target.value)} /></label>
          <label>Proposed spending budget ({terms.currency})<input required inputMode="decimal" value={form.data.budget}
            onChange={event => form.setData('budget', event.target.value)} /></label>
          <label>Planning rate<input inputMode="decimal" value={form.data.budget_exchange_rate}
            onChange={event => form.setData('budget_exchange_rate', event.target.value)} /></label>
          <label>Proposed start date<input type="date" value={form.data.starts_on} onChange={event => form.setData('starts_on', event.target.value)} /></label>
          <label>Proposed target date<input type="date" min={form.data.starts_on} value={form.data.ends_on} onChange={event => form.setData('ends_on', event.target.value)} /></label>
        </div>
        <label>Scope change<textarea required minLength={8} maxLength={4000} value={form.data.scope_change}
          onChange={event => form.setData('scope_change', event.target.value)} /></label>
        <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
          I checked the proposed terms against the evidence reference.</label>
        <button className="btn btn-primary" type="submit" disabled={form.processing || !form.data.confirmed}>Submit change for review</button>
      </form>
      </details>
    </Card>}
    <Card title="Change history">
      {orders.data.length === 0 && <p>No change orders recorded.</p>}
      {orders.data.map(order => <section className="workflow-row" key={order.id}>
        <div className="workflow-actions"><h3>{order.number}</h3><StatusBadge value={order.status === 'declined' ? 'rejected' : order.status}
          label={order.status === 'declined' ? 'Declined' : undefined} /></div>
        <p>{order.scope_change}</p>
        <dl className="workflow-facts">
          <dt>Evidence</dt><dd>{order.reference} · {order.evidence_on}</dd>
          {order.customer && <><dt>Customer at request</dt><dd>{order.customer.name}</dd></>}
          {order.requester && <><dt>Requested by</dt><dd>{order.requester.name}</dd></>}
          {order.reviewer && <><dt>Reviewed by</dt><dd>{order.reviewer.name}</dd></>}
          {order.effective_on && <><dt>Effective from</dt><dd>{order.effective_on}</dd></>}
          {order.review_note && <><dt>Review note</dt><dd>{order.review_note}</dd></>}
        </dl>
        <div className="workflow-grid">
          <section><h4>Original terms</h4><Terms terms={order.original_terms} /></section>
          <section><h4>Proposed terms</h4><Terms terms={order.proposed_terms} /></section>
        </div>
        {order.can_review && <Review key={order.id} order={order} path={path} />}
      </section>)}
      <Pagination p={orders} />
    </Card>
  </AppLayout>;
}
