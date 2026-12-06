import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import { PageList } from '@/types';
import Decision from '@/Components/WorkflowDecision';
import '../../../css/business-workflows.css';

type Reference = { id: number; code: string; name: string };
type Sheet = { id: number; user_id: number; worked_on: string; status: string; worker: { name: string }; review_note: string | null;
  lines: { id: number; project: Reference | null; cost_code: Reference | null; minutes: number; activity: string; labour_allocation_id: number | null }[] };
const blank = () => ({ project_id: '', cost_code_id: '', minutes: '', activity: '' });

export default function Timesheets({ sheets, actorId, canRecord, canReview, canFinance, scope, today, projects, costCodes }: {
  sheets: PageList<Sheet>; actorId: number; canRecord: boolean; canReview: boolean; canFinance: boolean;
  scope: 'mine' | 'team'; today: string; projects: Reference[]; costCodes: Reference[];
}) {
  const form = useForm({ worked_on: today, lines: [blank()], confirmed: false, idempotency_key: generateUUID() });
  const update = (index: number, values: Partial<ReturnType<typeof blank>>) => form.setData(data => ({ ...data, confirmed: false,
    lines: data.lines.map((line, position) => position === index ? { ...line, ...values } : line) }));

  return <AppLayout>
    <Head title="Timesheets" />
    <Title title="Timesheets" sub="Submit project and general time for independent review."
      actions={canFinance && <Link href="/timesheets/allocations" className="btn btn-secondary">Labour allocations</Link>} />
    {canRecord && scope === 'mine' && <Card title="Submit a timesheet">
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        form.post('/timesheets', { onSuccess: () => { form.reset(); form.setData('idempotency_key', generateUUID()); } });
      }}>
        <ErrorSummary errors={form.errors} />
        <label>Work date<input type="date" max={today} value={form.data.worked_on} required onChange={event => form.setData('worked_on', event.target.value)} /></label>
        {form.data.lines.map((line, index) => <fieldset className="workflow-section" key={index}>
          <legend>Activity {index + 1}</legend>
          <div className="workflow-grid">
            <label>Project<select value={line.project_id} onChange={event => update(index, { project_id: event.target.value, cost_code_id: '' })}>
              <option value="">General time</option>{projects.map(option => <option key={option.id} value={option.id}>{option.code} · {option.name}</option>)}
            </select></label>
            {line.project_id && <label>Cost code<select value={line.cost_code_id} required onChange={event => update(index, { cost_code_id: event.target.value })}>
              <option value="">Select a cost code</option>{costCodes.map(option => <option key={option.id} value={option.id}>{option.code} · {option.name}</option>)}
            </select></label>}
            <label>Minutes<input type="number" value={line.minutes} min={1} max={1440} required onChange={event => update(index, { minutes: event.target.value })} /></label>
            <label>Activity description<input value={line.activity} maxLength={240} required onChange={event => update(index, { activity: event.target.value })} /></label>
          </div>
          {form.data.lines.length > 1 && <button type="button" className="btn btn-secondary" onClick={() => form.setData(data => ({ ...data, confirmed: false,
            lines: data.lines.filter((_, position) => position !== index) }))}>Remove activity {index + 1}</button>}
        </fieldset>)}
        {form.data.lines.length < 40 && <button type="button" className="btn btn-secondary" onClick={() => form.setData(data => ({ ...data, confirmed: false,
          lines: [...data.lines, blank()] }))}>Add activity</button>}
        <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
          I recorded the work performed on this date.</label>
        <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Submit time for review</button>
      </form>
    </Card>}
    <Card title={scope === 'team' ? 'Company timesheets' : 'My timesheets'}>
      {canReview && <div className="workflow-actions">
        <Link href="/timesheets" className="btn btn-secondary" aria-current={scope === 'mine' ? 'page' : undefined}>My timesheets</Link>
        <Link href="/timesheets?scope=team" className="btn btn-secondary" aria-current={scope === 'team' ? 'page' : undefined}>Review company timesheets</Link>
      </div>}
      {sheets.data.length === 0 && <p>No timesheets recorded.</p>}
      {sheets.data.map(sheet => <section className="workflow-row" key={sheet.id}>
        <div className="workflow-actions"><h3>{sheet.worked_on} · {sheet.worker.name}</h3><StatusBadge value={sheet.status} /></div>
        <ul>{sheet.lines.map(line => <li key={line.id}>{line.project ? `${line.project.name} · ${line.cost_code?.code}` : 'General time'} · {line.minutes} min · {line.activity}
          {line.labour_allocation_id && ' · Allocated'}</li>)}</ul>
        {sheet.review_note && <p>{sheet.review_note}</p>}
        {canReview && sheet.user_id !== actorId && sheet.status === 'pending' && <Decision url={`/timesheets/${sheet.id}/review`}
          approveLabel="Approve time" label="Record timesheet decision" />}
      </section>)}
      <Pagination p={sheets} />
    </Card>
  </AppLayout>;
}
