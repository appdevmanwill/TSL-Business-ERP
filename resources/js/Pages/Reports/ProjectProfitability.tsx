import { Head, Link, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, Title } from '@/Components/UI';
import type { PageList, SharedProps } from '@/types';
import '../../../css/business-workflows.css';
import '../../../css/stacked-tables.css';

type Figures = { revenue_minor: number; cost_minor: number; profit_minor: number; margin_percent: number | null };
type Row = Figures & { id: number; name: string; code?: string; client?: string | null; client_conflict?: boolean; project_count?: number };
type View = 'projects' | 'clients';
type Props = {
  from: string;
  to: string;
  view: View;
  search: string;
  rows: PageList<Row>;
  summaries: Record<'ledger' | 'unassigned_project' | 'unassigned_client', Figures>;
};
const url = '/reports/project-profitability';
const views = { projects: 'Projects', clients: 'Clients' };
const summaryLabels = { ledger: 'Company ledger', unassigned_project: 'Outside project totals', unassigned_client: 'Outside client totals' };

export default function ProjectProfitability({ from, to, view, search, rows, summaries }: Props) {
  const currency = usePage<SharedProps>().props.company?.base_currency || 'NGN';
  const form = useForm({ from, to, search, view });
  return <AppLayout>
    <Head title="Project and client margin" />
    <div className="workflow-section">
      <Title title="Project and client margin" sub={`Posted activity from ${from} to ${to} · ${currency}`}
        actions={<Link href="/reports" className="btn btn-secondary">Financial reports</Link>} />
      <Card>
        <form className="workflow-form" onSubmit={event => { event.preventDefault(); form.get(url); }}>
          <ErrorSummary errors={form.errors} />
          <div className="workflow-grid">
            <label>From<input type="date" required max={form.data.to} value={form.data.from}
              onChange={event => form.setData('from', event.target.value)} /></label>
            <label>Through<input type="date" required min={form.data.from} value={form.data.to}
              onChange={event => form.setData('to', event.target.value)} /></label>
            <label>Find {view === 'projects' ? 'a project or client' : 'a client'}<input type="search"
              value={form.data.search} maxLength={100} onChange={event => form.setData('search', event.target.value)} /></label>
          </div>
          <div className="workflow-actions"><button className="btn btn-primary" disabled={form.processing}>Apply filters</button></div>
        </form>
      </Card>
      <Card title={views[view]} subtitle={`${rows.total} ${rows.total === 1 ? 'result' : 'results'} · Lowest profit first`}>
        <nav className="workflow-actions" aria-label="Margin view">
          {(Object.entries(views) as [View, string][]).map(([key, label]) => <Link key={key} href={url}
            data={{ from, to, view: key }} aria-current={view === key ? 'page' : undefined}
            className={`btn ${view === key ? 'btn-primary' : 'btn-secondary'}`}>By {label.toLowerCase()}</Link>)}
        </nav>
        {rows.data.length === 0 ? <p>No {view} with posted activity match these filters.</p> : (
          <div className="table-wrapper stacked-table">
            <table aria-label={`${views[view]} margin comparison`}>
              <thead><tr><th scope="col">{view === 'projects' ? 'Project' : 'Client'}</th>
                <th scope="col" className="text-right">Revenue</th><th scope="col" className="text-right">Costs</th>
                <th scope="col" className="text-right">Profit or loss</th><th scope="col" className="text-right">Margin</th></tr></thead>
              <tbody>{rows.data.map(row => <tr key={row.id}>
                <td data-label={view === 'projects' ? 'Project' : 'Client'}>
                  {view === 'projects' ? <>
                    <Link href={`/projects/${row.id}?as_of=${to}`}>{row.code} · {row.name}</Link>
                    <p className="text-muted">{row.client_conflict ? 'Client assignment needs review' : row.client ?? 'Client unassigned'}</p>
                  </> : <><strong>{row.name}</strong><p className="text-muted">{row.project_count
                      ? `${row.project_count} linked ${row.project_count === 1 ? 'project' : 'projects'}` : 'Direct sales'}</p></>}
                </td>
                <td data-label="Revenue" className="text-right"><Money amount={row.revenue_minor} currency={currency} /></td>
                <td data-label="Costs" className="text-right"><Money amount={row.cost_minor} currency={currency} /></td>
                <td data-label="Profit or loss" className={`text-right font-bold ${row.profit_minor < 0 ? 'text-danger' : ''}`}>
                  <Money amount={row.profit_minor} currency={currency} /></td>
                <td data-label="Margin" className="text-right">{row.margin_percent === null ? 'Unavailable' : `${row.margin_percent.toFixed(1)}%`}</td>
              </tr>)}</tbody>
            </table>
          </div>
        )}
        {view === 'projects' && rows.data.length > 0 && <p className="text-muted">Project links open cumulative actuals through {to}.</p>}
        <Pagination p={rows} />
      </Card>
      <Card title="Reconcile to the company ledger">
        <div className="workflow-grid">{Object.entries(summaries).map(([key, figures]) => <section key={key}>
          <h4>{summaryLabels[key as keyof typeof summaryLabels]}</h4>
          <dl className="workflow-facts">
            <dt>Revenue</dt><dd><Money amount={figures.revenue_minor} currency={currency} /></dd>
            <dt>Costs</dt><dd><Money amount={figures.cost_minor} currency={currency} /></dd>
            <dt>Profit or loss</dt><dd><Money amount={figures.profit_minor} currency={currency} /></dd>
          </dl>
        </section>)}</div>
        <p>Totals cover all posted activity in the selected dates. Client totals include linked projects and directly recorded client sales. Missing or conflicting client assignments appear under Outside client totals.</p>
      </Card>
    </div>
  </AppLayout>;
}
