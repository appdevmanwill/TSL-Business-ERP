import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title } from '@/Components/UI';
import { PageList } from '@/types';
import '../../../css/business-workflows.css';

type Schedule = { id: number; reference: string; status: string; starts_on: string; ends_on: string | null; next_on: string | null;
  interval_months: number; due_days: number; month_end: boolean; reviewed_at: string | null; review_note: string | null; last_error: string | null };
type Occurrence = { id: number; kind: string; scheduled_on: string; note: string | null; document: { id: number; number: string; status: string } | null };

export default function Show({ schedule, source, sourceChanged, history, today, canViewDocuments, canReview, canGenerate, canSkip }: {
  schedule: Schedule; source: { id: number; number: string; total_minor: number; currency: string; contact: { name: string } | null };
  sourceChanged: boolean; history: PageList<Occurrence>; today: string;
  canViewDocuments: boolean; canReview: boolean; canGenerate: boolean; canSkip: boolean;
}) {
  const path = `/recurring-invoices/${schedule.id}`;
  const decisions = schedule.status === 'pending' ? { approve: 'Approve schedule', decline: 'Decline schedule' }
    : schedule.status === 'active' ? { pause: 'Pause schedule', end: 'End schedule' }
    : schedule.status === 'paused' ? { resume: 'Resume schedule', end: 'End schedule' } : {};
  const reviewer = useForm({ decision: '', note: '', confirmed: false });
  const generate = useForm({ scheduled_on: schedule.next_on, confirmed: false });
  const skip = useForm({ scheduled_on: schedule.next_on, note: '', confirmed: false });

  return <AppLayout>
    <Head title={schedule.reference} />
    <Title title={schedule.reference} sub={source.contact?.name || 'Recurring invoice schedule'}
      actions={<Link className="btn btn-secondary" href="/recurring-invoices">Invoice schedules</Link>} />
    <Card title="Schedule terms">
      <StatusBadge value={schedule.status} />
      <dl className="workflow-facts">
        <dt>Original invoice</dt><dd>{canViewDocuments ? <Link href={`/documents/view/${source.id}`}>{source.number}</Link> : source.number}</dd>
        <dt>Original total</dt><dd><Money amount={Number(source.total_minor)} currency={source.currency} /></dd>
        <dt>Frequency</dt><dd>{schedule.interval_months === 1 ? 'Monthly' : schedule.interval_months === 3 ? 'Quarterly' : 'Yearly'}{schedule.month_end && ' · Month-end'}</dd>
        <dt>First recurring date</dt><dd>{schedule.starts_on}</dd>
        <dt>Last eligible date</dt><dd>{schedule.ends_on || 'Ongoing'}</dd>
        <dt>Next occurrence</dt><dd>{schedule.next_on || 'None'}</dd>
        <dt>Payment due</dt><dd>{schedule.due_days === 0 ? 'On issue' : `${schedule.due_days} days from issue`}</dd>
      </dl>
      {schedule.review_note && <p>{schedule.review_note}</p>}
      {sourceChanged && <p role="status">The original invoice changed or is no longer eligible. Review the agreement before preparing a replacement schedule.</p>}
      {schedule.last_error && <p role="status">{schedule.last_error}</p>}
      {schedule.status === 'active' && schedule.next_on && schedule.next_on < today &&
        <p>The next occurrence is overdue. Its draft will use the actual issue date and keep the original scheduled date in the history.</p>}
      {canReview && Object.keys(decisions).length > 0 && <form className="workflow-form" onSubmit={event => {
        event.preventDefault(); reviewer.post(path + '/decide', { preserveScroll: true, onSuccess: () => reviewer.reset() });
      }}>
        <ErrorSummary errors={reviewer.errors} />
        <label>Schedule decision<select required value={reviewer.data.decision}
          onChange={event => reviewer.setData(data => ({ ...data, decision: event.target.value, confirmed: false }))}>
          <option value="">Choose a decision</option>{Object.entries(decisions).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
        </select></label>
        {reviewer.data.decision === 'resume' && <p>Overdue occurrences become eligible for draft generation when the schedule resumes.</p>}
        <label>Decision note<textarea minLength={8} maxLength={400} required={!!reviewer.data.decision && reviewer.data.decision !== 'approve'}
          value={reviewer.data.note} onChange={event => reviewer.setData('note', event.target.value)} /></label>
        <label className="inline-check"><input type="checkbox" checked={reviewer.data.confirmed} onChange={event => reviewer.setData('confirmed', event.target.checked)} />
          I checked the original invoice and schedule terms.</label>
        <button className="btn btn-primary" disabled={reviewer.processing || !reviewer.data.confirmed || !reviewer.data.decision}>Record schedule decision</button>
      </form>}
    </Card>
    {(canGenerate || canSkip) && <Card title="Due occurrence">
      {canGenerate && <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        generate.transform(data => ({ ...data, scheduled_on: schedule.next_on }));
        generate.post(path + '/generate');
      }}>
        <ErrorSummary errors={generate.errors} />
        <label className="inline-check"><input type="checkbox" checked={generate.data.confirmed} onChange={event => generate.setData('confirmed', event.target.checked)} />
          Create the draft for {schedule.next_on}.</label>
        <button className="btn btn-primary" disabled={generate.processing || !generate.data.confirmed}>Generate invoice draft</button>
      </form>}
      {canSkip && <details className="workflow-section">
        <summary>Skip this occurrence</summary>
        <form className="workflow-form" onSubmit={event => {
          event.preventDefault();
          skip.transform(data => ({ ...data, scheduled_on: schedule.next_on }));
          skip.post(path + '/skip', { onSuccess: () => skip.reset() });
        }}>
          <ErrorSummary errors={skip.errors} />
          <label>Reason to skip<textarea required minLength={8} maxLength={400} value={skip.data.note} onChange={event => skip.setData('note', event.target.value)} /></label>
          <label className="inline-check"><input type="checkbox" checked={skip.data.confirmed} onChange={event => skip.setData('confirmed', event.target.checked)} />
            Skip the occurrence dated {schedule.next_on}.</label>
          <button className="btn btn-secondary" disabled={skip.processing || !skip.data.confirmed}>Record skipped occurrence</button>
        </form>
      </details>}
    </Card>}
    <Card title="Occurrence history">
      {!history.data.length && <p>No occurrences recorded.</p>}
      {history.data.map(item => <section className="workflow-row" key={item.id}>
        <div className="workflow-actions"><strong>{item.scheduled_on}</strong><StatusBadge value={item.kind} /></div>
        {item.document && <p>{canViewDocuments ? <Link href={`/documents/view/${item.document.id}`}>{item.document.number}</Link> : item.document.number}
          {' · '}<StatusBadge value={item.document.status} /></p>}
        {item.note && <p>{item.note}</p>}
      </section>)}
      <Pagination p={history} />
    </Card>
  </AppLayout>;
}
