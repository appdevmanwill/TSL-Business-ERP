import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, EmptyState, ErrorSummary, Modal, Money, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import WorkflowDecision from '@/Components/WorkflowDecision';
import type { Minor, PageList } from '@/types';
import '../../../css/business-workflows.css';

type Kind = 'capitalise' | 'amortise' | 'recoverability' | 'write_off';
type Obligation = { id: number; description: string; closed_on: string | null; earned_bps: number };
type Candidate = { id: number; entry_no: string; entry_date: string; description: string; debit_minor: Minor };
type Asset = { id: number; reference: string; contract_obligation_id: number; input_minor: Minor; carrying_minor: Minor;
  unimpaired_minor: Minor; transferred_bps: number; last_posting_on: string; closed: boolean; canChange: boolean };
type Review = { id: number; kind: Kind; posting_on: string; reference: string; basis: string; status: string; before_minor: Minor;
  carrying_minor: Minor; transferred_bps: number; contract_obligation_id: number; source_line_id: number; review_note: string | null;
  canReview: boolean; journal: { entry_no: string } | null };
type CostProps = {
  contract: { id: number; reference: string; agreed_on: string }; currency: string; today: string; asOf: string; search: string;
  configured: boolean; canConfigure: boolean; canPrepare: boolean; kinds: Record<Kind, string>; obligations: Obligation[]; candidates: Candidate[];
  position: Record<'carrying' | 'cost' | 'amortised' | 'losses' | 'ledger', Minor>; assets: PageList<Asset>; reviews: PageList<Review>;
};

function PrepareCost({ path, today, minimum, currency, obligations, candidates, kinds, asset, onSuccess }: {
  path: string; today: string; minimum: string; currency: string; obligations: Obligation[]; candidates: Candidate[];
  kinds: Record<Kind, string>; asset?: Asset; onSuccess?: () => void;
}) {
  const form = useForm({ kind: (asset ? 'amortise' : 'capitalise') as Kind, capitalisation_id: asset?.id || '', obligation_id: '', source_line_id: '',
    posting_on: today, transfer_percent: '', amount: '', reference: '', basis: '', confirmed: false, idempotency_key: generateUUID() });
  const set = (patch: Partial<typeof form.data>) => form.setData(data => ({ ...data, ...patch, confirmed: false }));
  const source = candidates.find(row => String(row.id) === form.data.source_line_id);
  const recoverability = form.data.kind === 'recoverability';

  return <form className="workflow-form" onSubmit={event => {
    event.preventDefault();
    form.post(path, { preserveScroll: true, onSuccess: () => {
      form.reset(); form.setData('idempotency_key', generateUUID()); onSuccess?.();
    } });
  }}>
    <ErrorSummary errors={form.errors} />
    {asset ? <>
      <p>Carrying amount <Money amount={asset.carrying_minor} currency={currency} /> · {asset.transferred_bps / 100}% transferred</p>
      <label>Cost action<select value={form.data.kind} onChange={e => set({ kind: e.target.value as Kind, amount: '', transfer_percent: '', basis: '' })}>
        {(['amortise', 'recoverability', 'write_off'] as const).map(kind => <option key={kind} value={kind}>{kinds[kind]}</option>)}
      </select></label>
    </> : <>
      <label>Future service obligation<select value={form.data.obligation_id} required onChange={e => set({ obligation_id: e.target.value })}>
        <option value="">Choose an obligation</option>
        {obligations.filter(row => !row.closed_on && row.earned_bps < 10000).map(row => <option key={row.id} value={row.id}>{row.description}</option>)}
      </select></label>
      <label>Posted project cost<select value={form.data.source_line_id} required onChange={e => set({ source_line_id: e.target.value, amount: '' })}>
        <option value="">Choose a posted cost line</option>
        {candidates.map(row => <option key={row.id} value={row.id}>{row.entry_no} · {row.entry_date} · {row.description} · line #{row.id}</option>)}
      </select></label>
      {source && <p>Original cost <Money amount={source.debit_minor} currency={currency} /></p>}
    </>}
    {(!asset || recoverability) && <label>{recoverability ? 'Reviewed recoverable amount' : 'Eligible cost amount'} ({currency})
      <input required inputMode="decimal" pattern="[0-9]{1,14}([.][0-9]{1,2})?" value={form.data.amount} onChange={e => set({ amount: e.target.value })} /></label>}
    {form.data.kind === 'amortise' && <label>Cumulative transfer covered by this cost (%)
      <input required type="number" min={(asset?.transferred_bps || 0) / 100 + 0.01} max="100" step="0.01" value={form.data.transfer_percent}
        onChange={e => set({ transfer_percent: e.target.value })} /></label>}
    <label>Posting date<input type="date" required min={asset?.last_posting_on || minimum} max={today} value={form.data.posting_on}
      onChange={e => set({ posting_on: e.target.value })} /></label>
    <label>Evidence reference<input required minLength={3} maxLength={160} value={form.data.reference} onChange={e => set({ reference: e.target.value })} /></label>
    <label>{!asset ? 'Direct relationship, future use, expected recovery and transfer basis' : recoverability ? 'Expected remaining consideration, costs and impairment assessment' : 'Transfer evidence or reason for closing the asset'}
      <textarea required minLength={15} maxLength={1000} value={form.data.basis} onChange={e => set({ basis: e.target.value })} /></label>
    <label><input type="checkbox" checked={form.data.confirmed} onChange={e => form.setData('confirmed', e.target.checked)} />
      {!asset ? 'I checked this cost directly relates to future contract service, is expected to be recovered and falls outside another standard.'
        : 'I checked the cost basis, service evidence and proposed accounting date.'}</label>
    <button className="btn btn-primary" type="submit" disabled={!form.data.confirmed || form.processing}>Submit cost for review</button>
  </form>;
}

export default function FulfilmentCosts(props: CostProps) {
  const { contract, currency, today, asOf, search, configured, canConfigure, canPrepare, kinds, obligations, candidates, position, assets, reviews } = props;
  const agreement = `/service-contracts/${contract.id}`;
  const path = agreement + '/costs';
  const setup = useForm({ code: '', reference: '', confirmed: false });
  const [date, setDate] = useState(asOf);
  const [query, setQuery] = useState(search);
  const [selected, select] = useState<Asset | null>(null);
  const names = Object.fromEntries(obligations.map(row => [row.id, row.description]));

  return <AppLayout>
    <Head title="Contract fulfilment costs" />
    <Title title="Contract fulfilment costs" sub={contract.reference} actions={<Link href={agreement} className="btn btn-secondary">Back to agreement</Link>} />
    {canConfigure && <Card title="Dedicated asset account">
      <form className="workflow-form" onSubmit={event => { event.preventDefault(); setup.post(path + '/account'); }}>
        <ErrorSummary errors={setup.errors} />
        <label>New account code<input required maxLength={24} value={setup.data.code} onChange={e => setup.setData(data => ({ ...data, code: e.target.value, confirmed: false }))} /></label>
        <label>Finance approval reference<input required minLength={8} maxLength={160} value={setup.data.reference} onChange={e => setup.setData(data => ({ ...data, reference: e.target.value, confirmed: false }))} /></label>
        <label><input type="checkbox" checked={setup.data.confirmed} onChange={e => setup.setData('confirmed', e.target.checked)} /> I approve this dedicated asset account.</label>
        <button type="submit" className="btn btn-primary" disabled={!setup.data.confirmed || setup.processing}>Configure fulfilment account</button>
      </form>
    </Card>}
    {!configured && !canConfigure && <EmptyState title="Fulfilment account required" description="A Finance owner can configure the dedicated account once the company has contract accounting enabled." />}
    {configured && <Card title="Dated carrying balance">
      <form className="workflow-form" onSubmit={e => { e.preventDefault(); router.get(path, { as_of: date, search }); }}>
        <label>As of<input type="date" required max={today} value={date} onChange={e => setDate(e.target.value)} /></label>
        <button type="submit" className="btn btn-secondary">Refresh cost balance</button>
      </form>
      <dl className="workflow-facts">
        <dt>Capitalised</dt><dd><Money amount={position.cost} currency={currency} /></dd>
        <dt>Amortised</dt><dd><Money amount={position.amortised} currency={currency} /></dd>
        <dt>Net impairment and write-offs</dt><dd><Money amount={position.losses} currency={currency} /></dd>
        <dt>Remaining carrying amount</dt><dd><Money amount={position.carrying} currency={currency} /></dd>
        <dt>Posted ledger movement</dt><dd><Money amount={position.ledger} currency={currency} /></dd>
      </dl>
      {String(position.carrying) !== String(position.ledger) && <p role="alert">The carrying balance differs from the posted ledger and requires Finance review.</p>}
    </Card>}
    {canPrepare && <Card title="Prepare cost capitalisation">
      <form className="workflow-form" onSubmit={e => { e.preventDefault(); router.get(path, { as_of: asOf, search: query }, { preserveScroll: true }); }}>
        <label>Find a posted project cost<input value={query} maxLength={120} placeholder="Journal number or description" onChange={e => setQuery(e.target.value)} /></label>
        <button type="submit" className="btn btn-secondary">Find costs</button>
      </form>
      {candidates.length ? <PrepareCost key={search} {...{ path, today, currency, obligations, candidates, kinds }} minimum={contract.agreed_on} />
        : <p>No eligible posted cost lines were found for this project and search.</p>}
    </Card>}
    {assets.data.length > 0 && <Card title="Approved cost assets">
      {assets.data.map(asset => <section key={asset.id} className="workflow-row">
        <h3>{asset.reference}</h3>
        <p>{names[asset.contract_obligation_id]} · <Money amount={asset.carrying_minor} currency={currency} /> carrying · {asset.closed ? 'Closed' : `${asset.transferred_bps / 100}% transferred`}</p>
        {asset.canChange && <button type="button" className="btn btn-outline" onClick={() => select(asset)}>Review cost asset</button>}
      </section>)}
      <Pagination p={assets} />
    </Card>}
    {reviews.data.length > 0 && <Card title="Cost review history">
      {reviews.data.map(row => <section key={row.id} className="workflow-row">
        <h3>{row.reference}</h3>
        <p>{kinds[row.kind]} · {row.posting_on} · <StatusBadge value={row.status} /></p>
        <p>{names[row.contract_obligation_id]} · Source journal line #{row.source_line_id}</p>
        <p>Carrying amount from <Money amount={row.before_minor} currency={currency} /> to <Money amount={row.carrying_minor} currency={currency} />
          {' '}· {row.transferred_bps / 100}% transferred</p>
        <p>{row.basis}</p>
        {row.journal && <p>Journal {row.journal.entry_no}</p>}
        {row.review_note && <p>{row.review_note}</p>}
        {row.canReview && <WorkflowDecision url={`${path}/${row.id}/review`} label="Record cost decision" approveLabel="Approve reviewed cost movement" />}
      </section>)}
      <Pagination p={reviews} />
    </Card>}
    {selected && <Modal isOpen title={selected.reference} onClose={() => select(null)}>
      <PrepareCost {...{ path, today, currency, obligations, candidates, kinds }} asset={selected} minimum={contract.agreed_on} onSuccess={() => select(null)} />
    </Modal>}
  </AppLayout>;
}
