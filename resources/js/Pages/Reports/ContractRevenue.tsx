import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, Title } from '@/Components/UI';
import type { PageList } from '@/types';
import '../../../css/business-workflows.css';
import '../../../css/stacked-tables.css';

const path = '/reports/contract-revenue';
const views = { recurring: 'Recurring billing', deferred: 'Deferred revenue' };
type View = keyof typeof views;
type Schedule = { id: number; reference: string; customer: string | null; currency: string | null; net_minor: number | null;
  interval_months: number; status: string; starts_on: string; ends_on: string | null; next_on: string | null;
  retry_needed: boolean; arr_minor: number | null };
type Totals = { currency: string; schedule_count: number; mrr_minor: number; arr_minor: number };
type Contract = { id: number; reference: string; customer: string | null; billed_minor: number; earned_minor: number; advance_minor: number;
  deferred_minor: number; asset_minor: number; remaining_minor: number };
const monthColumns = [
  ['opening_minor', 'Opening deferred'], ['invoiced_minor', 'Invoiced'], ['credits_minor', 'Credits'], ['earned_minor', 'Earned'],
  ['billing_effect_minor', 'Billing effect'], ['recognition_effect_minor', 'Recognition effect'], ['advance_effect_minor', 'Advance effect'],
  ['closing_minor', 'Closing deferred'],
] as const;
type Month = Record<(typeof monthColumns)[number][0], number> & {
  period: string; deferred_difference_minor: number; asset_difference_minor: number;
};
type Deferred = { from: string; months: Month[]; deferred_minor: number; deferred_ledger_minor: number;
  asset_minor: number; asset_ledger_minor: number; unverified_movements: number; reconciles: boolean };
type Props = { allowed: Record<View, boolean>; today: string; asOf: string; currency: string } & (
  { view: 'recurring'; report: { totals: Totals[] }; rows: PageList<Schedule> }
  | { view: 'deferred'; report: Deferred | null; rows: PageList<Contract> }
);
const coverage: Record<string, string> = {
  included: 'Included in run rate', upcoming: 'Starts later', paused: 'Paused', term_ended: 'Term ended', review: 'Source needs review',
};
const interval: Record<number, string> = { 1: 'Monthly', 3: 'Quarterly', 12: 'Yearly' };

function Recurring({ totals, rows, today }: { totals: Totals[]; rows: PageList<Schedule>; today: string }) {
  return <>
    <Card title="Recurring billing run rate" subtitle={`Current position on ${today}`}>
      <p>MRR is the monthly equivalent of reviewed recurring prices after discounts and before VAT. ARR is the annualized rate. Each billing currency is reported separately.</p>
      {!totals.length && <p>No in-term schedules qualify for the current run rate.</p>}
      <div className="workflow-grid">{totals.map(total => <section className="workflow-row" key={total.currency}>
        <h4>{total.currency}</h4>
        <dl className="workflow-facts">
          <dt>Monthly run rate (MRR)</dt><dd><Money amount={total.mrr_minor} currency={total.currency} /></dd>
          <dt>Annualized run rate (ARR)</dt><dd><Money amount={total.arr_minor} currency={total.currency} /></dd>
          <dt>Included schedules</dt><dd>{total.schedule_count}</dd>
        </dl>
      </section>)}</div>
    </Card>
    <Card title="Reviewed schedules">
      <p>Coverage is based on active schedules and their reviewed source invoices. Annualization projects the current rate, regardless of upcoming expiry.</p>
      {!rows.data.length ? <p>No open reviewed schedules.</p> : <div className="table-wrapper stacked-table"><table aria-label="Reviewed recurring schedules">
        <thead><tr><th scope="col">Schedule</th><th scope="col">Coverage</th><th scope="col">Interval</th>
          <th scope="col" className="text-right">Net per bill</th><th scope="col">Next billing date</th></tr></thead>
        <tbody>{rows.data.map(row => <tr key={row.id}>
          <td data-label="Schedule"><Link href={`/recurring-invoices/${row.id}`}>{row.reference}</Link>
            {row.customer && <p className="text-muted">{row.customer}</p>}</td>
          <td data-label="Coverage">{coverage[row.status]}{row.retry_needed && <p className="text-warning">Billing retry needs attention</p>}</td>
          <td data-label="Interval">{interval[row.interval_months] ?? 'Unavailable'}</td>
          <td data-label="Net per bill" className="text-right">{row.currency && row.net_minor !== null
            ? <Money amount={row.net_minor} currency={row.currency} /> : 'Unavailable'}</td>
          <td data-label="Next billing date">{row.next_on ?? 'Unavailable'}
            {row.status === 'upcoming' && <p className="text-muted">Starts {row.starts_on}</p>}
            {row.ends_on && <p className="text-muted">Ends {row.ends_on}</p>}</td>
        </tr>)}</tbody>
      </table></div>}
      <Pagination p={rows} />
    </Card>
  </>;
}

function Waterfall({ report, rows, currency, asOf, today }: { report: Deferred | null; rows: PageList<Contract>; currency: string; asOf: string; today: string }) {
  const form = useForm({ view: 'deferred', as_of: asOf });
  return <>
    <Card title="Deferred revenue waterfall" subtitle={report ? `Posted activity from ${report.from} through ${asOf} · ${currency}` : undefined}>
      {report ? <>
        <form className="workflow-form" onSubmit={event => { event.preventDefault(); form.get(path); }}>
          <ErrorSummary errors={form.errors} />
          <div className="workflow-grid">
            <label>Through<input type="date" required min="1001-01-01" max={today} value={form.data.as_of}
              onChange={event => form.setData('as_of', event.target.value)} /></label>
          </div>
          <div className="workflow-actions"><button className="btn btn-primary" disabled={form.processing}>Apply date</button></div>
        </form>
      </> : <p>Dedicated contract accounts can be activated in <Link href="/service-contracts">Service contracts</Link>.</p>}
    </Card>
    {report && <>
      <Card title="General ledger reconciliation">
        <dl className="workflow-facts">
          <dt>Closing deferred revenue</dt><dd><Money amount={report.deferred_minor} currency={currency} /></dd>
          <dt>Deferred revenue in the ledger</dt><dd><Money amount={report.deferred_ledger_minor} currency={currency} /></dd>
          <dt>Closing unbilled contract assets</dt><dd><Money amount={report.asset_minor} currency={currency} /></dd>
          <dt>Unbilled contract assets in the ledger</dt><dd><Money amount={report.asset_ledger_minor} currency={currency} /></dd>
        </dl>
        <p className={report.reconciles ? 'text-success' : 'text-danger'}>{report.reconciles
          ? 'Opening and monthly closing balances reconcile to the ledger.'
          : 'Review ledger differences or missing links before using this report.'}</p>
        {report.unverified_movements > 0 && <p>{report.unverified_movements} posted contract movements have no matching posted journal.</p>}
      </Card>
      <Card title="Monthly movement">
        <p>Opening deferred revenue plus the signed effects of billing, credits and recognition equals closing deferred revenue. Invoiced and earned amounts show their full posted values.</p>
        <div className="table-wrapper stacked-table"><table aria-label="Monthly deferred revenue waterfall">
          <thead><tr><th scope="col">Month</th>{monthColumns.map(([key, label]) =>
            <th scope="col" className="text-right" key={key}>{label}</th>)}</tr></thead>
          <tbody>{[...report.months].reverse().map(row => <tr key={row.period}>
            <td data-label="Month">{row.period}
              {(row.deferred_difference_minor !== 0 || row.asset_difference_minor !== 0) && <p className="text-danger">Ledger difference</p>}</td>
            {monthColumns.map(([key, label]) => <td data-label={label} className="text-right" key={key}>
              <Money amount={row[key]} currency={currency} /></td>)}
          </tr>)}</tbody>
        </table></div>
      </Card>
      <Card title="Contract balances" subtitle={`Posted activity through ${asOf}`}>
        <p>Remaining consideration is the agreed amount still to be earned. Recognition dates depend on approved delivery evidence.</p>
        {!rows.data.length ? <p>No linked posted contract movements through this date.</p> : <div className="table-wrapper stacked-table">
          <table aria-label="Posted contract balances"><thead><tr><th scope="col">Contract</th><th scope="col" className="text-right">Net billed</th>
            <th scope="col" className="text-right">Assigned advances</th><th scope="col" className="text-right">Earned</th><th scope="col" className="text-right">Deferred</th>
            <th scope="col" className="text-right">Unbilled</th><th scope="col" className="text-right">Remaining consideration</th></tr></thead>
            <tbody>{rows.data.map(row => <tr key={row.id}>
              <td data-label="Contract"><Link href={`/service-contracts/${row.id}?as_of=${asOf}`}>{row.reference}</Link>
                {row.customer && <p className="text-muted">{row.customer}</p>}</td>
              <td data-label="Net billed" className="text-right"><Money amount={row.billed_minor} currency={currency} /></td>
              <td data-label="Assigned advances" className="text-right"><Money amount={row.advance_minor} currency={currency} /></td>
              <td data-label="Earned" className="text-right"><Money amount={row.earned_minor} currency={currency} /></td>
              <td data-label="Deferred" className="text-right"><Money amount={row.deferred_minor} currency={currency} /></td>
              <td data-label="Unbilled" className="text-right"><Money amount={row.asset_minor} currency={currency} /></td>
              <td data-label="Remaining consideration" className="text-right"><Money amount={row.remaining_minor} currency={currency} /></td>
            </tr>)}</tbody>
          </table>
        </div>}
        <Pagination p={rows} />
      </Card>
    </>}
  </>;
}

export default function ContractRevenue(props: Props) {
  const { view, allowed, today, asOf, currency } = props;
  return <AppLayout>
    <Head title="Recurring and deferred revenue" />
    <div className="workflow-section">
      <Title title="Recurring and deferred revenue" actions={<Link className="btn btn-secondary" href="/reports">Financial reports</Link>} />
      {allowed.recurring && allowed.deferred && <nav className="workflow-actions" aria-label="Revenue report">
        {(Object.entries(views) as [View, string][]).map(([key, label]) => <Link key={key} href={path} data={{ view: key, as_of: asOf }}
          aria-current={view === key ? 'page' : undefined} className={`btn ${view === key ? 'btn-primary' : 'btn-secondary'}`}>{label}</Link>)}
      </nav>}
      {props.view === 'recurring' ? <Recurring totals={props.report.totals} rows={props.rows} today={today} /> :
        <Waterfall report={props.report} rows={props.rows} currency={currency} asOf={asOf} today={today} />}
    </div>
  </AppLayout>;
}
