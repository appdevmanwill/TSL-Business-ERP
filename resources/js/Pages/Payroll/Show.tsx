import { Head, Link, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title } from '@/Components/UI';
import WorkflowDecision from '@/Components/WorkflowDecision';
import { PageList, SharedProps } from '@/types';
import '../../../css/business-workflows.css';

const labels = { wages: 'Gross wages expense', employer: 'Employer contributions expense', salaries: 'Net salaries payable', paye: 'PAYE payable',
  pension: 'Combined pension payable', nhf: 'NHF payable', nsitf: 'NSITF payable', itf: 'ITF payable' } as const;
const lineLabels = { paye: 'PAYE', pension_employee: 'Employee pension', nhf: 'Employee NHF', pension_employer: 'Employer pension', nsitf: 'Employer NSITF', itf: 'Employer ITF' };
type Run = { id: number; status: string; reference: string | null; posting_on: string | null; period_start: string; period_end: string; review_note: string | null;
  gross_minor: number; deductions_minor: number; net_minor: number; reversal_on: string | null; reversal_reason: string | null;
  reversal_history: { date: string; reason: string; decision: string; note: string | null }[] | null;
  summary: (Record<keyof typeof labels, number> & { rates: Record<string, number> }) | null };
type Line = { id: number; current_name: string | null; current_number: string | null; gross_minor: number; deductions_minor: number; net_minor: number;
  breakdown: { employee?: { name: string; employee_no: string }; method?: 'recorded' | 'calculated'; amounts?: Record<keyof typeof lineLabels, number>;
    annual_chargeable_minor?: number; annual_tax_minor?: number; prior_registered_paye_minor?: number; outside_paye_minor?: number; remaining_months?: number;
    bases?: Record<string, number> } | null };

export default function Show({ run, lines, accounts, today, canReview, canRequestReversal, canReviewReversal }: {
  run: Run; lines: PageList<Line>; accounts: { code: string; name: string }[]; today: string;
  canReview: boolean; canRequestReversal: boolean; canReviewReversal: boolean;
}) {
  const path = `/payroll/runs/${run.id}`;
  const canViewBankFiles = usePage<SharedProps>().props.auth.permissions?.includes('payroll.bank');
  const reversal = useForm({ date: today, reason: '', confirmed: false });
  const posted = ['posted', 'reversal_pending', 'reversed'].includes(run.status);
  return <AppLayout>
    <Head title={`Payroll ${run.period_start.slice(0, 7)}`} />
    <Title title={`Payroll ${run.period_start.slice(0, 7)}`} sub={run.reference || undefined}
      actions={<div className="workflow-actions"><Link className="btn btn-secondary" href="/payroll">Payroll runs</Link>
        {run.status === 'posted' && <Link className="btn btn-secondary" href={`/payroll/settlements?run=${run.id}`}>Payroll liabilities</Link>}
        {run.status === 'posted' && canViewBankFiles && <Link className="btn btn-secondary" href={`/payroll/bank-files?run=${run.id}`}>Payroll bank files</Link>}</div>} />
    <Card title="Payroll summary">
      <StatusBadge value={run.status} />
      <dl className="workflow-facts">
        <dt>Pay period</dt><dd>{run.period_start} to {run.period_end}</dd>
        {run.posting_on && <><dt>Posting date</dt><dd>{run.posting_on}</dd></>}
        <dt>Gross pay</dt><dd><Money amount={run.gross_minor} currency="NGN" /></dd>
        <dt>Employee deductions</dt><dd><Money amount={run.deductions_minor} currency="NGN" /></dd>
        <dt>Net pay</dt><dd><Money amount={run.net_minor} currency="NGN" /></dd>
      </dl>
      {run.review_note && <p>{run.review_note}</p>}
    </Card>
    {run.summary && <Card title={posted ? 'Recorded journal amounts' : 'Proposed journal amounts'}>
      <dl className="workflow-facts">{(Object.keys(labels) as (keyof typeof labels)[]).map(key =>
        <div key={key}><dt>{labels[key]}</dt><dd><Money amount={run.summary![key]} currency="NGN" /></dd></div>)}</dl>
      <details className="workflow-section"><summary>Payroll account codes</summary>
        <ul>{accounts.map(account => <li key={account.code}>{account.code} · {account.name}</li>)}</ul>
      </details>
    </Card>}
    <Card title="Employee pay and assessment">
      {lines.data.map(line => <section className="workflow-row" key={line.id}>
        <h3>{line.breakdown?.employee?.employee_no || line.current_number} · {line.breakdown?.employee?.name || line.current_name}</h3>
        <p>Gross <Money amount={line.gross_minor} currency="NGN" /> · Net <Money amount={line.net_minor} currency="NGN" /></p>
        <details className="workflow-section">
          <summary>Show assessment amounts</summary>
          <p>{line.breakdown?.method === 'calculated' ? '2026 estimate using recorded inputs' : line.breakdown?.method === 'recorded' ? 'Amounts recorded from external assessment' : 'Historical payroll entry'}</p>
          {line.breakdown?.amounts && <dl className="workflow-facts">{(Object.keys(lineLabels) as (keyof typeof lineLabels)[]).map(key =>
            <div key={key}><dt>{lineLabels[key]}</dt><dd><Money amount={line.breakdown!.amounts![key]} currency="NGN" /></dd></div>)}</dl>}
          {line.breakdown?.method === 'calculated' && <dl className="workflow-facts">
            <dt>Annual chargeable income</dt><dd><Money amount={line.breakdown.annual_chargeable_minor ?? 0} currency="NGN" /></dd>
            <dt>Estimated annual PAYE</dt><dd><Money amount={line.breakdown.annual_tax_minor ?? 0} currency="NGN" /></dd>
            <dt>PAYE from prior runs</dt><dd><Money amount={line.breakdown.prior_registered_paye_minor ?? 0} currency="NGN" /></dd>
            <dt>Prior PAYE outside this register</dt><dd><Money amount={line.breakdown.outside_paye_minor ?? 0} currency="NGN" /></dd>
            <dt>Remaining pay months</dt><dd>{line.breakdown.remaining_months}</dd>
            {Object.entries(line.breakdown.bases ?? {}).map(([name, value]) =>
              <div key={name}><dt>{name.toUpperCase()} basis</dt><dd><Money amount={value} currency="NGN" /></dd></div>)}
          </dl>}
        </details>
        {posted && line.breakdown?.amounts && <a href={`/payslips/${line.id}/pdf`} className="btn btn-secondary">Download payslip</a>}
      </section>)}
      <Pagination p={lines} />
    </Card>
    {canReview && <Card title="Independent payroll review"><WorkflowDecision url={path + '/review'} label="Record payroll decision" approveLabel="Approve and post payroll" /></Card>}
    {(run.reversal_on || canRequestReversal || canReviewReversal || !!run.reversal_history?.length) && <Card title="Payroll corrections">
      {run.reversal_on && <p>{run.reversal_on} · {run.reversal_reason}</p>}
      {canRequestReversal && <details className="workflow-section">
        <summary>Request payroll reversal</summary>
        <form className="workflow-form" onSubmit={event => { event.preventDefault(); reversal.post(path + '/reversal'); }}>
          <ErrorSummary errors={reversal.errors} />
          <label>Reversal date<input type="date" required min={run.posting_on ?? undefined} max={today} value={reversal.data.date}
            onChange={event => reversal.setData('date', event.target.value)} /></label>
          <label>Reason<textarea required minLength={8} maxLength={500} value={reversal.data.reason}
            onChange={event => reversal.setData('reason', event.target.value)} /></label>
          <label className="inline-check"><input type="checkbox" checked={reversal.data.confirmed} onChange={event => reversal.setData('confirmed', event.target.checked)} />
            I checked the payroll and correction date.</label>
          <button className="btn btn-secondary" disabled={!reversal.data.confirmed || reversal.processing}>Submit reversal request</button>
        </form>
      </details>}
      {canReviewReversal && <WorkflowDecision url={path + '/reversal/review'} label="Record reversal decision" approveLabel="Approve and post reversal" />}
      {run.reversal_history?.map((item, index) => <p key={index}>{item.date} · {item.decision} · {item.reason}{item.note && ` · ${item.note}`}</p>)}
    </Card>}
  </AppLayout>;
}
