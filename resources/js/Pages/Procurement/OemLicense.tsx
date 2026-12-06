import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import { PageList } from '@/types';
import { emptyTerm, LicenseStatus, TermFields, type LicenseSummary, type TermInput } from './OemLicenseFields';
import '../../../css/business-workflows.css';

type Term = Omit<TermInput, 'seats' | 'purchase_order_number'> & {
  id: number;
  kind: 'initial' | 'renewal';
  status: 'pending' | 'approved' | 'declined';
  seats: number;
  purchase_order: { id: number; number: string } | null;
  recorder: { name: string } | null;
  reviewer: { name: string } | null;
  reviewed_at: string | null;
  review_note: string | null;
  can_review: boolean;
};

function ReviewRenewal({ term, path }: { term: Term; path: string }) {
  const review = useForm({ decision: 'approve', note: '', confirmed: false });

  return <form className="workflow-form workflow-section" onSubmit={event => {
    event.preventDefault();
    review.post(`${path}/renewals/${term.id}/review`, { preserveScroll: true });
  }}>
    <h4>Review renewal</h4>
    <ErrorSummary errors={review.errors} />
    <label>Decision<select value={review.data.decision} onChange={event => review.setData(data => ({ ...data, decision: event.target.value, confirmed: false }))}>
      <option value="approve">Approve recorded term</option><option value="decline">Decline renewal</option>
    </select></label>
    <label>Review note<textarea minLength={8} maxLength={500} required={review.data.decision === 'decline'}
      value={review.data.note} onChange={event => review.setData('note', event.target.value)} /></label>
    <label className="inline-check"><input type="checkbox" checked={review.data.confirmed} onChange={event => review.setData('confirmed', event.target.checked)} />
      I reviewed the term dates, seats and supplier reference.</label>
    <button className="btn btn-primary" type="submit" disabled={review.processing || !review.data.confirmed}>Record renewal decision</button>
  </form>;
}

export default function OemLicense({ license, terms, canRecord }: {
  license: LicenseSummary & { product: { sku: string; name: string } | null; project: { code: string; name: string } | null };
  terms: PageList<Term>;
  canRecord: boolean;
}) {
  const path = `/procurement/licenses/${license.id}`;
  const renewal = useForm({ ...emptyTerm(''), confirmed: false, idempotency_key: generateUUID() });

  return <AppLayout>
    <Head title={license.name} />
    <Title title={license.name} sub={license.supplier.name} actions={<Link className="btn btn-secondary" href="/procurement/licenses">Licence register</Link>} />
    <Card title="Entitlement">
      <LicenseStatus license={license} />
      <dl className="workflow-facts">
        <dt>Entitlement reference</dt><dd>{license.entitlement_reference}</dd>
        {license.product && <><dt>Catalog item</dt><dd>{license.product.sku} · {license.product.name}</dd></>}
        {license.project && <><dt>Project</dt><dd>{license.project.code} · {license.project.name}</dd></>}
        <dt>Term starts</dt><dd>{license.starts_on}</dd>
        <dt>Term ends</dt><dd>{license.ends_on}</dd>
        <dt>Seats in this term</dt><dd>{license.seats}</dd>
        {!license.next_starts_on && <><dt>Renew by</dt><dd>{license.renew_by_on}</dd></>}
        {license.next_starts_on && <><dt>Next approved term</dt><dd>{license.next_starts_on}</dd></>}
        {license.gap_starts_on && <><dt>Coverage gap starts</dt><dd>{license.gap_starts_on}</dd></>}
      </dl>
    </Card>
    {canRecord && <Card title="Record renewal">
      <p>Record the next supplier term for independent review. Use the regular procurement workflow for approvals to spend.</p>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        renewal.post(`${path}/renewals`, { preserveScroll: true, onSuccess: () => {
          renewal.reset();
          renewal.setData('idempotency_key', generateUUID());
        } });
      }}>
        <ErrorSummary errors={renewal.errors} />
        <TermFields data={renewal.data} onChange={(field, value) => renewal.setData(data => ({ ...data, [field]: value, confirmed: false }))} />
        <label className="inline-check"><input type="checkbox" checked={renewal.data.confirmed} onChange={event => renewal.setData('confirmed', event.target.checked)} />
          I verified the renewal against the supplier record.</label>
        <button className="btn btn-primary" type="submit" disabled={renewal.processing || !renewal.data.confirmed}>Submit renewal for review</button>
      </form>
    </Card>}
    <Card title="Term history">
      {terms.data.map(term => <section key={term.id} className="workflow-row">
        <div className="workflow-actions">
          <h3>{term.kind === 'initial' ? 'Original term' : 'Renewal'} · {term.starts_on} to {term.ends_on}</h3>
          <StatusBadge value={term.status === 'declined' ? 'rejected' : term.status} label={term.kind === 'initial' ? 'Recorded' : undefined} />
        </div>
        <dl className="workflow-facts">
          <dt>Seats</dt><dd>{term.seats}</dd>
          <dt>Renew by</dt><dd>{term.renew_by_on}</dd>
          <dt>Supplier evidence</dt><dd>{term.evidence_reference}</dd>
          {term.purchase_order && <><dt>Purchase order</dt><dd><Link href={`/procurement/orders/${term.purchase_order.id}`}>{term.purchase_order.number}</Link></dd></>}
          {term.recorder && <><dt>Recorded by</dt><dd>{term.recorder.name}</dd></>}
          {term.reviewed_at && <><dt>Reviewed</dt><dd>{term.reviewer?.name} · {new Date(term.reviewed_at).toLocaleString()}</dd></>}
          {term.review_note && <><dt>Review note</dt><dd>{term.review_note}</dd></>}
        </dl>
        {term.can_review && <ReviewRenewal key={term.id} term={term} path={path} />}
      </section>)}
      <Pagination p={terms} />
    </Card>
  </AppLayout>;
}
