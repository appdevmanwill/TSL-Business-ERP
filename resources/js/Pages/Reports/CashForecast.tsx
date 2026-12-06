import axios from 'axios';
import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Title, generateUUID } from '@/Components/UI';
import '../../../css/business-workflows.css';
import '../../../css/stacked-tables.css';

type Exposure = { receipts: number; payments: number; count: number };
type Week = { week: number; from: string; through: string; opening_minor: number; closing_minor: number; lowest_minor: number;
  receipts: number; payments: number; posted_in: number; posted_out: number; planned_in: number; planned_out: number };
type Projection = { weeks: Week[]; lowest_minor: number; closing_minor: number; first_deficit_on: string | null; beyond: Exposure };
type Forecast = { from: string; through: string; currency: string; opening_minor: number; baseline: Projection; scenario: Projection | null;
  undated: Exposure; unpriced: (Exposure & { currency: string })[]; original_rate_count: number };
type Entry = { key: string; on: string; direction: 'in' | 'out'; amount: string; description: string };
const path = '/reports/cash-forecast';

function Summary({ title, data, currency }: { title: string; data: Projection; currency: string }) {
  return <Card title={title}>
    <dl className="workflow-facts">
      <dt>Week 13 closing cash</dt><dd><Money amount={data.closing_minor} currency={currency} /></dd>
      <dt>Lowest projected cash</dt><dd><Money amount={data.lowest_minor} currency={currency} /></dd>
      <dt>First projected deficit</dt><dd className={data.first_deficit_on ? 'text-danger' : undefined}>{data.first_deficit_on ?? 'None in this period'}</dd>
    </dl>
  </Card>;
}

function ProjectionTable({ data, currency, scenario }: { data: Projection; currency: string; scenario: boolean }) {
  const columns: [keyof Week, string][] = [
    ['opening_minor', 'Opening cash'], ['receipts', 'Invoice receipts'], ['payments', 'Bill payments'],
    ['posted_in', 'Booked inflows'], ['posted_out', 'Booked outflows'],
    ...(scenario ? [['planned_in', 'Other inflows'], ['planned_out', 'Other outflows']] as [keyof Week, string][] : []),
    ['closing_minor', 'Closing cash'], ['lowest_minor', 'Lowest cash'],
  ];
  return <div className="table-wrapper stacked-table">
    <table aria-label={scenario ? 'Scenario weekly cash forecast' : 'Baseline weekly cash forecast'}>
      <thead><tr><th scope="col">Week</th>{columns.map(([key, label]) => <th scope="col" className="text-right" key={key}>{label}</th>)}</tr></thead>
      <tbody>{data.weeks.map(row => <tr key={row.week}>
        <td data-label="Week"><strong>Week {row.week}</strong><div className="text-muted">{row.from} to {row.through}</div></td>
        {columns.map(([key, label]) => <td key={key} data-label={label} className={`text-right ${Number(row[key]) < 0 ? 'text-danger' : ''}`}>
          <Money amount={Number(row[key])} currency={currency} /></td>)}
      </tr>)}</tbody>
    </table>
  </div>;
}

export default function CashForecast({ forecast }: { forecast: Forecast }) {
  const [result, setResult] = useState(forecast);
  const [delay, setDelay] = useState('0');
  const [entries, setEntries] = useState<Entry[]>([]);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [working, setWorking] = useState(false);
  const [showScenario, setShowScenario] = useState(false);
  const [applied, setApplied] = useState('');
  const draft = JSON.stringify([delay, entries]);
  const currency = result.currency;
  const activeScenario = showScenario && result.scenario;
  const visible = activeScenario || result.baseline;

  async function calculate(event: React.FormEvent) {
    event.preventDefault();
    setWorking(true);
    setErrors({});
    try {
      const response = await axios.post<Forecast>(path + '/scenario', {
        receipt_delay_days: Number(delay), entries: entries.map(({ key, ...entry }) => entry),
      }, { headers: { Accept: 'application/json' } });
      setResult(response.data);
      setApplied(draft);
      setShowScenario(true);
    } catch (error) {
      const response = axios.isAxiosError<{ errors?: Record<string, string[]>; message?: string }>(error) ? error.response?.data : undefined;
      setErrors(response?.errors ? Object.fromEntries(Object.entries(response.errors).map(([key, messages]) => [key, messages[0]]))
        : { scenario: response?.message ?? 'The forecast could not be calculated. Try again.' });
    } finally {
      setWorking(false);
    }
  }
  function edit(key: string, values: Partial<Entry>) {
    setEntries(rows => rows.map(row => row.key === key ? { ...row, ...values } : row));
  }

  return <AppLayout>
    <Head title="13-week cash forecast" />
    <div className="workflow-section">
      <Title title="13-week cash forecast" sub={`${result.from} to ${result.through} · ${currency}`}
        actions={<Link href="/reports/business" className="btn btn-secondary">Receivables and payables aging</Link>} />
      <Card title="Posted opening cash">
        <p><strong><Money amount={result.opening_minor} currency={currency} /></strong> in the ledger through {result.from}.</p>
        <p>The baseline uses outstanding invoices and bills on their saved due dates, with overdue items starting in week one. Booked future cash movements keep their posted dates. Expected amounts in other currencies use the effective rate on {result.from}, with the original document rate as a fallback.</p>
      </Card>
      <div className="workflow-grid" aria-live="polite">
        <Summary title="Baseline" data={result.baseline} currency={currency} />
        {result.scenario && <Summary title="Scenario" data={result.scenario} currency={currency} />}
      </div>
      <Card title="Test a cash scenario">
        <p>Use other cash events for expected amounts outside the baseline, such as future payroll, tax or new business. Scenario inputs last while this page is open.</p>
        <form className="workflow-form" onSubmit={calculate}>
          <ErrorSummary errors={errors} />
          <fieldset disabled={working}>
            <div className="workflow-form">
              <label>Delay outstanding invoice receipts by days<input type="number" required min={0} max={91} step={1} value={delay}
                onChange={event => setDelay(event.target.value)} /></label>
              {entries.map((entry, index) => <fieldset key={entry.key}>
                <legend>Other cash event {index + 1}</legend>
                <div className="workflow-grid">
                  <label>Description<input required maxLength={120} value={entry.description}
                    onChange={event => edit(entry.key, { description: event.target.value })} /></label>
                  <label>Date<input type="date" required min={result.from} max={result.through} value={entry.on}
                    onChange={event => edit(entry.key, { on: event.target.value })} /></label>
                  <label>Direction<select value={entry.direction} onChange={event => edit(entry.key, { direction: event.target.value as Entry['direction'] })}>
                    <option value="out">Payment</option><option value="in">Receipt</option></select></label>
                  <label>Amount ({currency})<input required inputMode="decimal" pattern="[0-9]{1,14}([.][0-9]{1,2})?" value={entry.amount}
                    onChange={event => edit(entry.key, { amount: event.target.value })} /></label>
                </div>
                <button type="button" className="btn btn-secondary" onClick={() => setEntries(rows => rows.filter(row => row.key !== entry.key))}>
                  Remove event {index + 1}
                </button>
              </fieldset>)}
              <div className="workflow-actions">
                <button type="button" className="btn btn-secondary" disabled={entries.length === 30}
                  onClick={() => setEntries(rows => [...rows, { key: generateUUID(), description: '', on: result.from, direction: 'out', amount: '' }])}>
                  Add cash event
                </button>
                <button className="btn btn-primary" type="submit">{working ? 'Calculating' : 'Calculate scenario'}</button>
                {result.scenario && <button type="button" className="btn btn-secondary" onClick={() => {
                  setDelay('0');
                  setEntries([]);
                  setShowScenario(false);
                  setApplied('');
                  setResult(data => ({ ...data, scenario: null }));
                  setErrors({});
                }}>Reset scenario</button>}
              </div>
              {result.scenario && applied !== draft && <p className="text-muted" aria-live="polite">
                Calculate the scenario again to apply these edits.
              </p>}
            </div>
          </fieldset>
        </form>
      </Card>
      <Card title="Weekly cash projection">
        {result.scenario && <div className="workflow-actions">
          <button type="button" className={`btn ${showScenario ? 'btn-secondary' : 'btn-primary'}`} aria-pressed={!showScenario}
            onClick={() => setShowScenario(false)}>Show baseline</button>
          <button type="button" className={`btn ${showScenario ? 'btn-primary' : 'btn-secondary'}`} aria-pressed={showScenario}
            onClick={() => setShowScenario(true)}>Show scenario</button>
        </div>}
        <ProjectionTable data={visible} currency={currency} scenario={!!activeScenario} />
      </Card>
      <Card title="Outside the weekly projection">
        <dl className="workflow-facts">
          <dt>Undated invoices and bills ({result.undated.count})</dt><dd>
            <Money amount={result.undated.receipts} currency={currency} /> to collect · <Money amount={result.undated.payments} currency={currency} /> to pay</dd>
          <dt>Due after week 13 ({visible.beyond.count})</dt><dd>
            <Money amount={visible.beyond.receipts} currency={currency} /> to collect · <Money amount={visible.beyond.payments} currency={currency} /> to pay</dd>
        </dl>
        {result.unpriced.map(item => <p className="text-warning" key={item.currency}>
          {item.currency} items with no usable exchange rate ({item.count}) · <Money amount={item.receipts} currency={item.currency} /> to collect ·{' '}
          <Money amount={item.payments} currency={item.currency} /> to pay
        </p>)}
        {result.original_rate_count > 0 && <p>{result.original_rate_count} open documents used their original exchange rate.</p>}
      </Card>
    </div>
  </AppLayout>;
}
