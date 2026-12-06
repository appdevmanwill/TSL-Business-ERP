import { useEffect } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import BudgetAcknowledgment, { initialBudgetAcknowledgment as initialException } from '@/Components/BudgetAcknowledgment';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Title, generateUUID } from '@/Components/UI';
import { SharedProps } from '@/types';
import { BudgetPosition } from '../Projects/PurchaseBudget';
import { Requisition, Terms } from './Terms';
import '../../../css/business-workflows.css';

type Projection = BudgetPosition & {
  candidate_minor: number; projected_minor: number; overrun_minor: number | null; covered: boolean;
};
type AnnualWarning = { id: number; mode: string; amount_minor: number; projected_minor: number; overrun_minor: number; reference: string };

export default function PurchaseRequisition({ requisition, quoteSource, quoteExpired, canReview, canIssue, canWithdraw, budget, canOverrideBudget, annualWarnings = [], annualBudgetRevision = null, replacedOrder }: {
  requisition: Requisition; canReview: boolean; canIssue: boolean; canWithdraw: boolean; budget: Projection | null; canOverrideBudget: boolean;
  quoteSource?: { id: number; number: string; reference: string } | null;
  quoteExpired?: boolean;
  annualWarnings?: AnnualWarning[];
  annualBudgetRevision?: string | null;
  replacedOrder: { id: number; number: string; closed_at: string | null } | null;
}) {
  const { company } = usePage<SharedProps>().props;
  const currency = company?.base_currency || 'NGN';
  const review = useForm({ decision: 'approve', note: '', confirmed: false, ...initialException });
  const issue = useForm({ confirmed: false, idempotency_key: generateUUID(), ...initialException });
  const withdraw = useForm({ reason: '', confirmed: false });
  const projectOverrun = Boolean(budget && budget.mode !== 'off' && (budget.overrun_minor ?? 0) > 0 && !budget.covered);
  const needsException = projectOverrun || annualWarnings.length > 0;
  const blocked = !canOverrideBudget && ((projectOverrun && budget?.mode === 'enforce') || annualWarnings.some(row => row.mode === 'enforce'));
  const approving = review.data.decision === 'approve';
  const path = `/procurement/requests/${requisition.id}`;
  useEffect(() => {
    review.setData(data => ({ ...data, ...initialException, confirmed: false }));
    issue.setData(data => ({ ...data, ...initialException, confirmed: false }));
  }, [annualBudgetRevision]);

  return <AppLayout>
    <Head title={requisition.number} />
    <Title title={requisition.number} sub={replacedOrder ? 'Purchase order amendment' : 'Purchase requisition'} actions={<Link className="btn btn-secondary" href="/procurement">Procurement</Link>} />
    <Card title="Requested terms">
      {replacedOrder && <>
        <p>Original order <Link href={`/procurement/orders/${replacedOrder.id}`}>{replacedOrder.number}</Link></p>
        <p>Supplier amendment reference {requisition.amendment_reference}</p>
      </>}
      {quoteSource && <p>Selected quote {quoteSource.reference} · <Link href={`/procurement/rfqs/${quoteSource.id}`}>{quoteSource.number}</Link></p>}
      {quoteExpired && <p>The selected quote has expired. Withdraw this requisition and obtain updated terms before issuing a purchase order.</p>}
      <Terms requisition={requisition} baseCurrency={currency} />
    </Card>
    {budget && <Card title="Project budget before purchase">
      <dl className="workflow-facts">
        <dt>Project budget</dt><dd>{budget.ceiling_minor === null ? 'Planning rate required' : <Money amount={budget.ceiling_minor} currency={currency} />}</dd>
        <dt>Posted spend and current commitments</dt><dd><Money amount={budget.used_minor} currency={currency} /></dd>
        <dt>Projected budget use</dt><dd><Money amount={budget.projected_minor} currency={currency} /></dd>
        {(budget.overrun_minor ?? 0) > 0 && <><dt>Projected overrun</dt><dd><Money amount={budget.overrun_minor ?? 0} currency={currency} /></dd></>}
      </dl>
      {blocked && <p>An independent reviewer with Finance exception permission must authorize this overrun.</p>}
      {budget.covered && (budget.overrun_minor ?? 0) > 0 && <p>The recorded exception covers the current overrun.</p>}
    </Card>}
    {annualWarnings.length > 0 && <Card title="Annual budget overruns">
      <ul>{annualWarnings.map(row => <li key={row.id}>{row.reference} · projected <Money amount={row.projected_minor} currency={currency} />
        {' '}against <Money amount={row.amount_minor} currency={currency} /> approved.
        {' '}Over by <Money amount={row.overrun_minor} currency={currency} />.</li>)}</ul>
      {blocked && <p>An independent reviewer with Finance exception permission must authorize the annual overrun.</p>}
    </Card>}
    {canReview && <Card title="Independent review">
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        review.transform(data => ({ ...data, annual_budget_revision: annualBudgetRevision }));
        review.post(path + '/review', { onSuccess: () => review.reset() });
      }}>
        <ErrorSummary errors={review.errors} />
        <label>Decision<select value={review.data.decision} onChange={e => review.setData(data => ({ ...data, decision: e.target.value, confirmed: false, ...initialException }))}>
          <option value="approve">Approve</option><option value="decline">Decline</option>
        </select></label>
        <label>Review note<textarea required={review.data.decision === 'decline'} maxLength={500} value={review.data.note} onChange={e => review.setData('note', e.target.value)} /></label>
        {approving && needsException && !blocked && <BudgetAcknowledgment value={review.data}
          update={patch => review.setData(data => ({ ...data, ...patch, confirmed: false }))} />}
        <label className="inline-check"><input type="checkbox" checked={review.data.confirmed} onChange={e => review.setData('confirmed', e.target.checked)} /> I reviewed the supplier, prices and accounts.</label>
        <button type="submit" className="btn btn-primary" disabled={review.processing || !review.data.confirmed ||
          (approving && needsException && (blocked || !review.data.budget_acknowledged))}>Record decision</button>
      </form>
    </Card>}
    {canIssue && <Card title="Issue approved purchase order">
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        issue.transform(data => ({ ...data, annual_budget_revision: annualBudgetRevision }));
        issue.post(path + '/order');
      }}>
        <ErrorSummary errors={issue.errors} />
        {needsException && !blocked && <BudgetAcknowledgment value={issue.data}
          update={patch => issue.setData(data => ({ ...data, ...patch, confirmed: false }))} />}
        <label className="inline-check"><input type="checkbox" checked={issue.data.confirmed} onChange={e => issue.setData('confirmed', e.target.checked)} />
          {replacedOrder ? `Use the revised terms for future deliveries and close ${replacedOrder.number} to new receipts.` : 'Issue an order using these approved terms.'}</label>
        <button type="submit" className="btn btn-primary" disabled={issue.processing || !issue.data.confirmed ||
          (needsException && (blocked || !issue.data.budget_acknowledged))}>{replacedOrder ? 'Issue amended purchase order' : 'Issue purchase order'}</button>
      </form>
    </Card>}
    {canWithdraw && <Card title="Withdraw requisition">
      <details className="workflow-section">
        <summary>Release this requisition</summary>
        <form className="workflow-form" onSubmit={event => { event.preventDefault(); withdraw.post(path + '/withdraw'); }}>
          <ErrorSummary errors={withdraw.errors} />
          <label>Withdrawal reason<textarea required minLength={8} maxLength={500} value={withdraw.data.reason}
            onChange={e => withdraw.setData(data => ({ ...data, reason: e.target.value, confirmed: false }))} /></label>
          <label><input type="checkbox" checked={withdraw.data.confirmed} onChange={e => withdraw.setData('confirmed', e.target.checked)} />
            Release any budget reserved for this requisition.</label>
          <button type="submit" className="btn btn-secondary" disabled={!withdraw.data.confirmed || withdraw.processing}>Withdraw requisition</button>
        </form>
      </details>
    </Card>}
    {requisition.order && <Link className="btn btn-primary" href={`/procurement/orders/${requisition.order.id}`}>Open purchase order {requisition.order.number}</Link>}
  </AppLayout>;
}
