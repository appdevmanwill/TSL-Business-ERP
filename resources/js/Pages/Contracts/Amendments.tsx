import { Link, useForm } from '@inertiajs/react';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, generateUUID } from '@/Components/UI';
import WorkflowDecision from '@/Components/WorkflowDecision';
import { PageList } from '@/types';

type Kind = 'separate' | 'prospective' | 'catch_up';
export type Obligation = {
  id: number; description: string; method: 'milestone' | 'progress'; basis: string; price_minor: number; earned_bps: number; closed_on: string | null;
};
type AddedObligation = { description: string; method: 'milestone' | 'progress'; basis: string; amount: string };
type Change = { obligation_id: string; amount: string };
export type Amendment = {
  id: number; kind: Kind; status: string; reference: string; basis: string; effective_on: string; ends_on: string | null; before_price_minor: number;
  result_price_minor: number; before_billed_minor: number; before_earned_minor: number; adjustment_minor: number; result_contract_id: number | null;
  review_note: string | null; canReview: boolean; lines: Array<{
    id: number; description: string; operation: 'add' | 'retire' | 'reprice'; before_price_minor: number | null; price_minor: number;
  }>;
};
const emptyAddition = (): AddedObligation => ({ description: '', amount: '', method: 'milestone', basis: '' });
const emptyChange = (): Change => ({ obligation_id: '', amount: '' });

function Prepare({ path, today, obligations, kinds }: { path: string; today: string; obligations: Obligation[]; kinds: Record<Kind, string> }) {
  const form = useForm({
    kind: '' as Kind | '', effective_on: today, ends_on: '', reference: '', basis: '', obligations: [] as AddedObligation[],
    changes: [] as Change[], close_obligations: [] as number[], confirmed: false, idempotency_key: generateUUID(),
  });
  const active = obligations.filter(row => !row.closed_on);
  const change = (patch: Partial<typeof form.data>) => form.setData(data => ({ ...data, ...patch, confirmed: false }));
  const updateAddition = (index: number, patch: Partial<AddedObligation>) => change({
    obligations: form.data.obligations.map((line, position) => position === index ? { ...line, ...patch } : line),
  });
  const updatePrice = (index: number, patch: Partial<Change>) => change({
    changes: form.data.changes.map((line, position) => position === index ? { ...line, ...patch } : line),
  });
  const money = '[0-9]{1,14}([.][0-9]{1,2})?';

  return <Card>
    <details className="workflow-section" open={Object.keys(form.errors).length ? true : undefined}>
      <summary>Prepare contract amendment</summary>
      <form className="workflow-form workflow-section" onSubmit={event => {
        event.preventDefault();
        form.post(path + '/amendments', { onSuccess: () => form.reset() });
      }}>
        <ErrorSummary errors={form.errors} />
        <label>Accounting treatment<select required value={form.data.kind} onChange={event => {
          const kind = event.target.value as Kind | '';
          change({ kind, close_obligations: [], changes: kind === 'catch_up' ? [emptyChange()] : [],
            obligations: kind === 'separate' || kind === 'prospective' ? [emptyAddition()] : [] });
        }}>
          <option value="">Choose the Finance-approved treatment</option>
          {Object.entries(kinds).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
        </select></label>
        <div className="workflow-grid">
          <label>Effective date<input type="date" max={today} required value={form.data.effective_on} onChange={event => change({ effective_on: event.target.value })} /></label>
          <label>{form.data.kind === 'separate' ? 'End date for the added contract' : 'Revised end date (optional)'}
            <input type="date" min={form.data.effective_on} value={form.data.ends_on} onChange={event => change({ ends_on: event.target.value })} />
          </label>
        </div>
        <label>Customer amendment reference<input required minLength={3} maxLength={160} value={form.data.reference}
          onChange={event => change({ reference: event.target.value })} /></label>
        <label>Approval and allocation evidence<textarea required minLength={8} maxLength={500} value={form.data.basis}
          onChange={event => change({ basis: event.target.value })} /></label>
        {form.data.kind === 'prospective' && <fieldset className="workflow-section">
          <legend>Remaining obligations covered by the change</legend>
          {active.filter(row => row.earned_bps < 10000).map(row => <label key={row.id}>
            <input type="checkbox" checked={form.data.close_obligations.includes(row.id)} onChange={event => change({
              close_obligations: event.target.checked ? [...form.data.close_obligations, row.id] : form.data.close_obligations.filter(id => id !== row.id),
            })} />{' '}{row.description}
          </label>)}
        </fieldset>}
        {form.data.kind === 'catch_up' && <>
          {form.data.changes.map((line, index) => <fieldset className="workflow-section" key={index}>
            <legend>Revised allocation {index + 1}</legend>
            <label>Existing obligation<select required value={line.obligation_id} onChange={event => updatePrice(index, { obligation_id: event.target.value })}>
              <option value="">Choose an obligation</option>
              {active.map(row => <option key={row.id} value={row.id} disabled={form.data.changes.some((other, i) =>
                i !== index && other.obligation_id === String(row.id))}>{row.description}</option>)}
            </select></label>
            <label>New allocated price<input required pattern={money} inputMode="decimal" value={line.amount}
              onChange={event => updatePrice(index, { amount: event.target.value })} /></label>
            {form.data.changes.length > 1 && <button type="button" className="btn btn-secondary" onClick={() => change({
              changes: form.data.changes.filter((_, i) => i !== index),
            })}>Remove revised allocation</button>}
          </fieldset>)}
          <button type="button" className="btn btn-secondary" disabled={form.data.changes.length >= Math.min(active.length, 50)}
            onClick={() => change({ changes: [...form.data.changes, emptyChange()] })}>Revise another obligation</button>
        </>}
        {(form.data.kind === 'separate' || form.data.kind === 'prospective') && <>
          {form.data.obligations.map((line, index) => <fieldset className="workflow-section" key={index}>
            <legend>New obligation {index + 1}</legend>
            <label>Service or deliverable<input required maxLength={240} value={line.description}
              onChange={event => updateAddition(index, { description: event.target.value })} /></label>
            <label>Allocated price<input required pattern={money} inputMode="decimal" value={line.amount}
              onChange={event => updateAddition(index, { amount: event.target.value })} /></label>
            <label>Recognition measure<select value={line.method}
              onChange={event => updateAddition(index, { method: event.target.value as AddedObligation['method'] })}>
              <option value="milestone">Milestone acceptance</option><option value="progress">Reviewed progress</option>
            </select></label>
            <label>Measure and supporting evidence<textarea required minLength={8} maxLength={500} value={line.basis}
              onChange={event => updateAddition(index, { basis: event.target.value })} /></label>
            <button type="button" className="btn btn-secondary" onClick={() => change({
              obligations: form.data.obligations.filter((_, i) => i !== index),
            })}>Remove new obligation</button>
          </fieldset>)}
          <button type="button" className="btn btn-secondary" disabled={form.data.obligations.length >= 50}
            onClick={() => change({ obligations: [...form.data.obligations, emptyAddition()] })}>Add obligation</button>
        </>}
        <label className="inline-check"><input type="checkbox" checked={form.data.confirmed}
          onChange={event => form.setData('confirmed', event.target.checked)} />
          I checked this treatment against the agreed change and supporting evidence.</label>
        <button type="submit" className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Submit amendment for review</button>
      </form>
    </details>
  </Card>;
}

export function ContractAmendments({ path, contractId, today, currency, obligations, kinds, canAmend, amendments }: {
  path: string; contractId: number; today: string; currency: string; obligations: Obligation[]; kinds: Record<Kind, string>;
  canAmend: boolean; amendments: PageList<Amendment>;
}) {
  return <>
    {canAmend && <Prepare path={path} today={today} obligations={obligations} kinds={kinds} />}
    {amendments.data.length > 0 && <Card title="Contract amendments">
      {amendments.data.map(row => <section className="workflow-row" key={row.id}>
        <div className="workflow-actions"><h3>{row.reference}</h3><StatusBadge value={row.status} /></div>
        <p>{kinds[row.kind]} · {row.effective_on}</p>
        <p>{row.basis}</p>
        <dl className="workflow-facts">
          <dt>Prior consideration</dt><dd><Money amount={row.before_price_minor} currency={currency} /></dd>
          <dt>{row.kind === 'separate' ? 'Added contract consideration' : 'Revised consideration'}</dt>
          <dd><Money amount={row.result_price_minor} currency={currency} /></dd>
          <dt>Earned before amendment</dt><dd><Money amount={row.before_earned_minor} currency={currency} /></dd>
          <dt>Net billing before amendment</dt><dd><Money amount={row.before_billed_minor} currency={currency} /></dd>
          <dt>Recognition adjustment</dt><dd><Money amount={row.adjustment_minor} currency={currency} /></dd>
          {row.ends_on && <><dt>End date</dt><dd>{row.ends_on}</dd></>}
        </dl>
        <ul>{row.lines.map(line => <li key={line.id}>
          {line.description} · {line.operation === 'retire' ? 'Close remaining service' : line.operation === 'reprice' ? 'Revise allocated price' : 'Add obligation'} ·{' '}
          <Money amount={line.price_minor} currency={currency} />
        </li>)}</ul>
        {row.review_note && <p>{row.review_note}</p>}
        {row.result_contract_id && row.result_contract_id !== contractId && <Link href={'/service-contracts/' + row.result_contract_id}>Open added agreement</Link>}
        {row.canReview && <WorkflowDecision url={`${path}/amendments/${row.id}/review`} label="Record amendment decision" approveLabel="Approve amendment" />}
      </section>)}
      <Pagination p={amendments} />
    </Card>}
  </>;
}
