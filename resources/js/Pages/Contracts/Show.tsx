import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import { RecordedClassification, type ClassificationLabels } from '@/Components/FinancialClassification';
import WorkflowDecision from '@/Components/WorkflowDecision';
import { PageList } from '@/types';
import { ContractAmendments, type Amendment, type Obligation } from './Amendments';
import '../../../css/business-workflows.css';

type Movement = { id: number; kind: 'recognition' | 'invoice' | 'credit' | 'advance'; status: string; posting_on: string; evidence: string | null;
  contract_obligation_id: number | null; contract_amendment_id: number | null; business_document_id: number | null; target_bps: number | null; review_note: string | null;
  amount_minor: number; liability_delta_minor: number; asset_delta_minor: number; canReview: boolean };

export default function Show({ contract, dimensions, movements, position, today, currency, asOf, canReviewContract, canRecognize, canViewDocuments,
  canAmend, amendments, amendmentKinds, canCreateInvoice, canViewAdvances }: {
  contract: { id: number; reference: string; status: string; agreed_on: string; starts_on: string; ends_on: string; price_minor: number;
    allocation_basis: string; obligations: Obligation[]; project: { id: number; name: string }; customer: { name: string }; review_note: string | null;
    parent_contract_id: number | null };
  dimensions: ClassificationLabels; movements: PageList<Movement>; position: { earned: number; billed: number; asset: number; liability: number; advance: number };
  today: string; currency: string; asOf: string; canReviewContract: boolean; canRecognize: boolean; canViewDocuments: boolean;
  canAmend: boolean; amendments: PageList<Amendment>; amendmentKinds: Record<Amendment['kind'], string>; canCreateInvoice: boolean; canViewAdvances: boolean;
}) {
  const path = `/service-contracts/${contract.id}`;
  const [asOfDate, setAsOfDate] = useState(asOf);
  const form = useForm({ obligation_id: '', posting_on: today, evidence: '', percent: '', confirmed: false, idempotency_key: generateUUID() });
  const active = contract.obligations.find(row => String(row.id) === form.data.obligation_id);
  const openObligations = contract.obligations.filter(row => !row.closed_on);
  const labels = Object.fromEntries(contract.obligations.map(item => [item.id, item.description]));

  return <AppLayout>
    <Head title={contract.reference} />
    <Title title={contract.reference} sub={`${contract.project.name} · ${contract.customer.name}`} actions={<div className="workflow-actions">
      <Link href="/service-contracts" className="btn btn-secondary">Contract register</Link>
      <Link href={path + '/costs'} className="btn btn-secondary">Fulfilment costs</Link>
      {canViewAdvances && <Link href={path + '/advances'} className="btn btn-secondary">Customer advances</Link>}
      {canCreateInvoice && <Link href={`/documents/invoice/create?service_contract_id=${contract.id}&new_draft=1`} className="btn btn-primary">Prepare invoice</Link>}
    </div>} />
    <Card title="Agreement terms">
      <StatusBadge value={contract.status} />
      <dl className="workflow-facts">
        <dt>Agreement date</dt><dd>{contract.agreed_on}</dd>
        <dt>Service dates</dt><dd>{contract.starts_on} to {contract.ends_on}</dd>
        <dt>Current fixed consideration</dt><dd><Money amount={contract.price_minor} currency={currency} /></dd>
        <dt>Price allocation basis</dt><dd>{contract.allocation_basis}</dd>
        {contract.parent_contract_id && <><dt>Original agreement</dt><dd><Link href={'/service-contracts/' + contract.parent_contract_id}>Open original agreement</Link></dd></>}
      </dl>
      <RecordedClassification labels={dimensions} />
      <ul>{contract.obligations.map(row => <li key={row.id}>{row.description} · <Money amount={row.price_minor} currency={currency} /> · {row.earned_bps / 100}% recognized
        <p>{row.method === 'progress' ? 'Reviewed progress' : 'Milestone acceptance'} · {row.basis}</p>
        {row.closed_on && <p>Remaining service closed on {row.closed_on}</p>}</li>)}</ul>
      {contract.review_note && <p>{contract.review_note}</p>}
      {canReviewContract && <WorkflowDecision url={path + '/review'} label="Record contract decision" approveLabel="Approve agreement and project billing" />}
    </Card>
    <Card title="Contract balance">
      <form className="workflow-form" onSubmit={event => { event.preventDefault(); router.get(path, { as_of: asOfDate }); }}>
        <label>Balance as of<input type="date" required max={today} value={asOfDate} onChange={event => setAsOfDate(event.target.value)} /></label>
        <button type="submit" className="btn btn-secondary">Refresh balance</button>
      </form>
      <dl className="workflow-facts">
        <dt>Net invoices</dt><dd><Money amount={Number(position.billed)} currency={currency} /></dd>
        <dt>Assigned advances awaiting application</dt><dd><Money amount={position.advance} currency={currency} /></dd>
        <dt>Recognized revenue</dt><dd><Money amount={Number(position.earned)} currency={currency} /></dd>
        <dt>Unbilled contract asset</dt><dd><Money amount={Number(position.asset)} currency={currency} /></dd>
        <dt>Deferred contract revenue</dt><dd><Money amount={Number(position.liability)} currency={currency} /></dd>
      </dl>
    </Card>
    {canRecognize && openObligations.length > 0 && <Card>
      <details className="workflow-section" open={Object.keys(form.errors).length ? true : undefined}>
        <summary>Record performance</summary>
        <form className="workflow-form" onSubmit={event => { event.preventDefault(); form.post(path + '/performance', { preserveState: 'errors' }); }}>
          <ErrorSummary errors={form.errors} />
          <label>Performance obligation<select required value={form.data.obligation_id} onChange={event => form.setData(data => ({ ...data,
            obligation_id: event.target.value, percent: '', confirmed: false }))}>
            <option value="">Choose an obligation</option>{openObligations.map(row => <option key={row.id} value={row.id}>{row.description}</option>)}
          </select></label>
          {active && <p>Recorded progress {active.earned_bps / 100}%. Use a lower cumulative value only with evidence supporting a correction.</p>}
          <label>Cumulative completion (%)<input type="number" required min={0} max={100} step={active?.method === 'milestone' ? 100 : 0.01} value={form.data.percent}
            onChange={event => form.setData('percent', event.target.value)} /></label>
          <label>Performance posting date<input type="date" required min={contract.starts_on} max={today} value={form.data.posting_on} onChange={event => form.setData('posting_on', event.target.value)} /></label>
          <label>Evidence reference and measurement<textarea required minLength={8} maxLength={240} value={form.data.evidence} onChange={event => form.setData('evidence', event.target.value)} /></label>
          <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
            I checked this cumulative progress against the agreed measure.</label>
          <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Submit performance for review</button>
        </form>
      </details>
    </Card>}
    <ContractAmendments path={path} contractId={contract.id} today={today} currency={currency} obligations={contract.obligations}
      kinds={amendmentKinds} canAmend={canAmend} amendments={amendments} />
    <Card title="Billing and recognition history">
      {movements.data.length === 0 && <p>No financial movements recorded.</p>}
      {movements.data.map(row => <section className="workflow-row" key={row.id}>
        <div className="workflow-actions"><h3>{row.contract_amendment_id ? 'Contract amendment recognition'
          : row.kind === 'recognition' ? labels[row.contract_obligation_id ?? 0] : row.kind === 'credit' ? 'Invoice credit'
            : row.kind === 'advance' ? 'Customer advance' : 'Invoice'}</h3>
          <StatusBadge value={row.status} /></div>
        <p>{row.posting_on} · <Money amount={row.amount_minor} currency={currency} />{row.target_bps !== null && ` · ${row.target_bps / 100}% cumulative`}</p>
        {row.evidence && <p>{row.evidence}</p>}
        {row.business_document_id && canViewDocuments && <Link href={`/documents/view/${row.business_document_id}`}>Open linked document</Link>}
        {row.review_note && <p>{row.review_note}</p>}
        {row.kind === 'recognition' && row.status !== 'declined' && <dl className="workflow-facts">
          <dt>Contract asset change</dt><dd><Money amount={row.asset_delta_minor} currency={currency} /></dd>
          <dt>Deferred revenue change</dt><dd><Money amount={row.liability_delta_minor} currency={currency} /></dd>
        </dl>}
        {row.canReview && <WorkflowDecision url={`${path}/performance/${row.id}/review`} label="Record performance decision" approveLabel="Approve and post recognition" />}
      </section>)}
      <Pagination p={movements} />
    </Card>
  </AppLayout>;
}
