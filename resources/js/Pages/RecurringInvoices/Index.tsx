import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import { PageList, SharedProps } from '@/types';
import '../../../css/business-workflows.css';

const path = '/recurring-invoices';
type Source = { id: number; number: string; currency: string; total_minor: number; contact: { name: string; payment_terms_days: number } | null };
type Schedule = { id: number; reference: string; status: string; starts_on: string; next_on: string | null;
  source: { number: string }; last_error: string | null };

export default function Index({ sources, schedules, canPrepare, today, query, selected }: {
  sources: Source[]; schedules: PageList<Schedule>; canPrepare: boolean; today: string; query: string; selected: number | null;
}) {
  const canViewReports = usePage<SharedProps>().props.auth.permissions.includes('reports.view');
  const start = sources.find(source => source.id === Number(selected));
  const [search, setSearch] = useState(query);
  const form = useForm({ source_document_id: start ? String(start.id) : '', reference: '', interval_months: '1',
    due_days: String(start?.contact?.payment_terms_days ?? 30), starts_on: '', ends_on: '', month_end: false, confirmed: false, idempotency_key: generateUUID() });
  const source = sources.find(row => String(row.id) === form.data.source_document_id);

  return <AppLayout>
    <Head title="Recurring invoices" />
    <Title title="Recurring invoices" sub="Schedule invoice drafts for subscriptions and service agreements."
      actions={canViewReports && <Link className="btn btn-secondary" href="/reports/contract-revenue?view=recurring">Recurring revenue report</Link>} />
    {canPrepare && <Card>
      <details className="workflow-section" open={start || query || Object.keys(form.errors).length ? true : undefined}>
        <summary>Set up recurring billing</summary>
        <form className="workflow-form" onSubmit={event => { event.preventDefault(); router.get(path, search ? { q: search } : {}); }}>
          <label>Find an original invoice by number<input maxLength={100} value={search} onChange={event => setSearch(event.target.value)} /></label>
          <button type="submit" className="btn btn-secondary">Find invoice</button>
        </form>
        {sources.length === 0 ? <p>Choose an approved or posted original invoice linked to a customer. An invoice can have one open schedule.</p> :
          <form className="workflow-form" onSubmit={event => { event.preventDefault(); form.post(path, { preserveState: 'errors' }); }}>
            <ErrorSummary errors={form.errors} />
            <div className="workflow-grid">
              <label>Original invoice<select required value={form.data.source_document_id} onChange={event => {
                const value = event.target.value;
                const terms = sources.find(row => String(row.id) === value)?.contact?.payment_terms_days;
                form.setData(data => ({ ...data, source_document_id: value, due_days: terms == null ? data.due_days : String(terms), confirmed: false }));
              }}><option value="">Choose an invoice</option>
                {sources.map(row => <option key={row.id} value={row.id}>{row.number} · {row.contact?.name}</option>)}
              </select></label>
              <label>Agreement or billing reference<input required minLength={3} maxLength={100} value={form.data.reference} onChange={event => form.setData('reference', event.target.value)} /></label>
              <label>First recurring date<input required type="date" min={today} value={form.data.starts_on} onChange={event => form.setData('starts_on', event.target.value)} /></label>
              <label>Last eligible date (optional)<input type="date" min={form.data.starts_on || today} value={form.data.ends_on} onChange={event => form.setData('ends_on', event.target.value)} /></label>
              <label>Frequency<select value={form.data.interval_months} onChange={event => form.setData('interval_months', event.target.value)}>
                <option value="1">Monthly</option><option value="3">Quarterly</option><option value="12">Yearly</option>
              </select></label>
              <label>Payment due days after issue<input required type="number" min={0} max={365} value={form.data.due_days}
                onChange={event => form.setData('due_days', event.target.value)} /></label>
            </div>
            <label className="inline-check"><input type="checkbox" checked={form.data.month_end} onChange={event => form.setData('month_end', event.target.checked)} />
              Always schedule on the last day of the month.</label>
            {source && <p>Original invoice total <Money amount={Number(source.total_minor)} currency={source.currency} />. Each new draft uses current tax and exchange-rate settings.</p>}
            <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
              I checked the dates and original invoice against the customer agreement.</label>
            <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Submit schedule for review</button>
          </form>}
      </details>
    </Card>}
    <Card title="Invoice schedules">
      {!schedules.data.length && <p>No recurring invoice schedules yet.</p>}
      {schedules.data.map(row => <section className="workflow-row" key={row.id}>
        <div className="workflow-actions"><Link href={`${path}/${row.id}`}>{row.reference}</Link><StatusBadge value={row.status} /></div>
        <p>{row.source.number} · {row.next_on ? `Next occurrence ${row.next_on}` : `Started ${row.starts_on}`}</p>
        {row.last_error && <p>{row.last_error}</p>}
      </section>)}
      <Pagination p={schedules} />
    </Card>
  </AppLayout>;
}
