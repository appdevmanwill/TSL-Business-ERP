import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title, formatMoney, generateUUID } from '@/Components/UI';
import { PageList } from '@/types';
import Decision from '@/Components/WorkflowDecision';
import '../../../css/business-workflows.css';

type Source = { id: number; entry_no: string; entry_date: string; code: string; name: string; debit_minor: number };
type Worker = { id: number; name: string; minutes: number; allocated: number };
type Batch = { id: number; reference: string; status: string; posting_on: string; reversal_on: string | null; reversal_reason: string | null;
  sourceEntry: string;
  source_minor: number; allocated_minor: number; journal_entry_id: number | null; reversal_journal_id: number | null;
  starts_on: string; ends_on: string; canReview: boolean; canRequestReversal: boolean; canReviewReversal: boolean;
  projects: { project: string; cost_code: string; project_id: number; cost_code_id: number; amount_minor: number }[];
  workers: { user_id: number; name: string; cost_minor: number }[] };
const path = '/timesheets/allocations';

function Reversal({ batch, today }: { batch: Batch; today: string }) {
  const form = useForm({ date: today, reason: '', confirmed: false });
  return <form className="workflow-form" onSubmit={event => {
    event.preventDefault();
    form.post(`${path}/${batch.id}/reverse`, { preserveScroll: true });
  }}>
    <ErrorSummary errors={form.errors} />
    <label>Reversal date<input type="date" min={batch.posting_on} max={today} value={form.data.date} required onChange={event => form.setData('date', event.target.value)} /></label>
    <label>Reason for reversal<textarea value={form.data.reason} minLength={8} maxLength={500} required onChange={event => form.setData('reason', event.target.value)} /></label>
    <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} /> Confirm reversal request</label>
    <button className="btn btn-secondary" disabled={!form.data.confirmed || form.processing}>Request reversal</button>
  </form>;
}

export default function LabourAllocations({ allocations, sources, workers, accounts, startsOn, endsOn, today, currency, canPrepare }: {
  allocations: PageList<Batch>; sources: Source[]; workers: Worker[]; accounts: { id: number; code: string; name: string }[];
  startsOn: string; endsOn: string; today: string; currency: string; canPrepare: boolean;
}) {
  const [range, setRange] = useState({ starts_on: startsOn, ends_on: endsOn });
  const form = useForm({ starts_on: startsOn, ends_on: endsOn, posting_on: today, source_line_id: '', expense_account_id: '',
    reference: '', costs: {} as Record<number, string>, confirmed: false, idempotency_key: generateUUID() });

  return <AppLayout>
    <Head title="Labour allocations" />
    <Title title="Labour allocations" sub="Reclassify posted payroll to projects using reviewed time."
      actions={<Link href="/timesheets" className="btn btn-secondary">Timesheets</Link>} />
    {canPrepare && <Card title="Prepare an allocation">
      <form className="workflow-form" onSubmit={event => { event.preventDefault(); router.get(path, range); }}>
        <div className="workflow-grid">
          <label>Work period starts<input type="date" required value={range.starts_on} onChange={event => setRange({ ...range, starts_on: event.target.value })} /></label>
          <label>Work period ends<input type="date" min={range.starts_on} max={today} required value={range.ends_on} onChange={event => setRange({ ...range, ends_on: event.target.value })} /></label>
        </div>
        <button className="btn btn-secondary">Load reviewed time</button>
      </form>
      {workers.length > 0 && sources.length > 0 ? <form className="workflow-form workflow-row" onSubmit={event => {
        event.preventDefault();
        form.transform(({ costs, ...data }) => ({ ...data, workers: workers.filter(worker => !Number(worker.allocated) && costs[worker.id]?.trim())
          .map(worker => ({ user_id: worker.id, cost: costs[worker.id] })) }));
        form.post(`${path}?starts_on=${startsOn}&ends_on=${endsOn}`, { preserveState: 'errors' });
      }}>
        <ErrorSummary errors={form.errors} />
        <p>Enter the recorded payroll cost in {currency} for each staff member covered by this debit. General time and any remaining costs stay in the source account.</p>
        <div className="workflow-grid">
          <label>Payroll debit<select required value={form.data.source_line_id} onChange={event => form.setData('source_line_id', event.target.value)}>
            <option value="">Choose the posted payroll debit</option>{sources.map(option => <option value={option.id} key={option.id}>
              {option.entry_no} · {option.entry_date} · {option.name} · {formatMoney(option.debit_minor, currency)}</option>)}
          </select></label>
          <label>Project labour expense account<select required value={form.data.expense_account_id} onChange={event => form.setData('expense_account_id', event.target.value)}>
            <option value="">Choose an expense account</option>{accounts.map(account => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}
          </select></label>
          <label>Posting date<input type="date" min={endsOn} max={today} required value={form.data.posting_on} onChange={event => form.setData('posting_on', event.target.value)} /></label>
          <label>Payroll evidence reference<input required maxLength={160} value={form.data.reference} onChange={event => form.setData('reference', event.target.value)} /></label>
        </div>
        <fieldset className="workflow-section"><legend>Staff payroll costs</legend>
          {workers.map(worker => <label key={worker.id}>{worker.name} · {worker.minutes} min
            {Number(worker.allocated) ? <small>Time already allocated</small> : <input inputMode="decimal" value={form.data.costs[worker.id] || ''}
              onChange={event => form.setData(data => ({ ...data, confirmed: false, costs: { ...data.costs, [worker.id]: event.target.value } }))} />}
          </label>)}
        </fieldset>
        <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
          I checked the costs against the payroll evidence.</label>
        <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Submit allocation for review</button>
      </form> : <p>Load a period with reviewed time and a posted debit to an active payroll expense account.</p>}
    </Card>}
    <Card title="Allocation history">
      {allocations.data.length === 0 && <p>No labour allocations recorded.</p>}
      {allocations.data.map(batch => <section className="workflow-row" key={batch.id}>
        <div className="workflow-actions"><h3>{batch.reference}</h3><StatusBadge value={batch.status} /></div>
        <p>{batch.starts_on} to {batch.ends_on} · Posting date {batch.posting_on}</p>
        <dl className="workflow-facts">
          <dt>Source debit</dt><dd><Money amount={batch.source_minor} currency={currency} /></dd>
          <dt>Source journal</dt><dd>{batch.sourceEntry}</dd>
          <dt>Allocated to projects</dt><dd><Money amount={batch.allocated_minor} currency={currency} /></dd>
          <dt>Retained in payroll expense</dt><dd><Money amount={batch.source_minor - batch.allocated_minor} currency={currency} /></dd>
        </dl>
        <ul>{batch.projects.map(project => <li key={`${project.project_id}:${project.cost_code_id}`}>
          {project.project} · {project.cost_code} · <Money amount={project.amount_minor} currency={currency} />
        </li>)}</ul>
        <details className="workflow-section"><summary>Reviewed payroll costs</summary><ul>{batch.workers.map(worker => <li key={worker.user_id}>
          {worker.name} · <Money amount={worker.cost_minor} currency={currency} /></li>)}</ul></details>
        {batch.canReview && <Decision url={`${path}/${batch.id}/review`} approveLabel="Approve and post labour" label="Record allocation decision" />}
        {batch.canRequestReversal && <details className="workflow-section"><summary>Reverse allocation</summary><Reversal batch={batch} today={today} /></details>}
        {batch.reversal_reason && <p>Reversal dated {batch.reversal_on} · {batch.reversal_reason}</p>}
        {batch.canReviewReversal && <Decision url={`${path}/${batch.id}/reversal-review`} approveLabel="Approve and post reversal" label="Record reversal decision" />}
      </section>)}
      <Pagination p={allocations} />
    </Card>
  </AppLayout>;
}
