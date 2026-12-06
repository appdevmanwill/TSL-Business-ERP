import { Head, Link, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import { PageList, SharedProps } from '@/types';
import '../../../css/business-workflows.css';

type Employee = { id: number; employee_no: string; name: string; basic_salary_minor: number; housing_minor: number; transport_minor: number; allowance_minor: number };
type Run = { id: number; period_start: string; period_end: string; status: string; gross_minor: number; net_minor: number; reference: string | null };
const recorded = { gross: 'Approved gross pay', paye: 'PAYE', pension_employee: 'Employee pension', nhf: 'Employee NHF',
  pension_employer: 'Employer pension', nsitf: 'Employer NSITF', itf: 'Employer ITF' };
const calculated = { extra_earnings: 'Extra cash earnings', annual_chargeable: 'Reviewed annual chargeable income', outside_paye: 'Prior PAYE outside this register',
  pension_basis: 'Eligible pension basis', nhf_basis: 'Eligible NHF basis', nsitf_basis: 'Eligible NSITF basis', itf_basis: 'Eligible ITF basis' };
const blank = () => ({ key: generateUUID(), employee_id: '', method: 'recorded',
  gross: '', paye: '0', pension_employee: '0', nhf: '0', pension_employer: '0', nsitf: '0', itf: '0',
  extra_earnings: '0', annual_chargeable: '', outside_paye: '0', pension_basis: '0', nhf_basis: '0', nsitf_basis: '0', itf_basis: '0' });

export default function Index({ today, month, controls, canPrepare, canConfigure, canManage, activeEmployees, runs }: {
  today: string; month: string; controls: boolean; canPrepare: boolean; canConfigure: boolean; canManage: boolean;
  activeEmployees: Employee[]; runs: PageList<Run>;
}) {
  const canViewBankFiles = usePage<SharedProps>().props.auth.permissions?.includes('payroll.bank');
  const setup = useForm({ prefix: '', reference: '', confirmed: false });
  const form = useForm({ month, posting_on: today, reference: '', rates: { nhf: '0', nsitf: '0', itf: '0' },
    lines: [blank()], confirmed: false, idempotency_key: generateUUID() });
  const updateLine = (index: number, field: keyof ReturnType<typeof blank>, value: string) =>
    form.setData(data => ({ ...data, confirmed: false, lines: data.lines.map((line, key) => key === index ? { ...line, [field]: value } : line) }));
  const usesEstimate = form.data.lines.some(line => line.method === 'calculated');
  form.transform(data => ({ ...data, lines: data.lines.map(({ key, ...values }) => values) }));

  return <AppLayout>
    <Head title="Payroll" />
    <Title title="Payroll" sub="Prepare monthly pay and review the journal before posting."
      actions={<div className="workflow-actions"><Link className="btn btn-secondary" href="/payroll/employees">{canManage ? 'Manage employees' : 'Employees'}</Link>
        <Link className="btn btn-secondary" href="/payroll/settlements">Payroll settlements</Link>
        {canViewBankFiles && <Link className="btn btn-secondary" href="/payroll/bank-files">Payroll bank files</Link>}
        <Link className="btn btn-secondary" href="/payslips">My payslips</Link></div>} />
    {canConfigure && <Card title="Activate payroll accounts">
      <form className="workflow-form" onSubmit={event => { event.preventDefault(); setup.post('/payroll/controls'); }}>
        <ErrorSummary errors={setup.errors} />
        <p>Creates separate accounts for salary expense, employer contributions, net pay and each statutory liability.</p>
        <label>Unused account code prefix<input required minLength={2} maxLength={12} value={setup.data.prefix} onChange={event => setup.setData('prefix', event.target.value)} /></label>
        <label>Finance approval reference<input required minLength={8} maxLength={160} value={setup.data.reference} onChange={event => setup.setData('reference', event.target.value)} /></label>
        <label className="inline-check"><input type="checkbox" checked={setup.data.confirmed} onChange={event => setup.setData('confirmed', event.target.checked)} />
          I approve these dedicated payroll accounts.</label>
        <button className="btn btn-primary" disabled={!setup.data.confirmed || setup.processing}>Activate payroll accounts</button>
      </form>
    </Card>}
    {controls && canPrepare && <Card>
      <details className="workflow-section" open={Object.keys(form.errors).length ? true : undefined}>
        <summary>Prepare monthly payroll</summary>
        {activeEmployees.length === 0 ? <p>Add an active employee before preparing payroll.</p> :
          <form className="workflow-form" onSubmit={event => { event.preventDefault(); form.post('/payroll/runs'); }}>
            <ErrorSummary errors={form.errors} />
            <div className="workflow-grid">
              <label>Pay month<input type="month" required max={month} value={form.data.month} onChange={event => form.setData('month', event.target.value)} /></label>
              <label>Posting date<input type="date" required max={today} min={form.data.month ? form.data.month + '-01' : undefined}
                value={form.data.posting_on} onChange={event => form.setData('posting_on', event.target.value)} /></label>
              <label>Payroll and statutory evidence reference<input required minLength={8} maxLength={160} value={form.data.reference} onChange={event => form.setData('reference', event.target.value)} /></label>
            </div>
            {usesEstimate && <fieldset className="workflow-section">
              <legend>Approved company contribution rates</legend>
              <p>Enter rates in basis points. For example, 100 is 1%. Use zero for a contribution that does not apply.</p>
              <div className="workflow-grid">{(['nhf', 'nsitf', 'itf'] as const).map(field => <label key={field}>{field.toUpperCase()} rate (basis points)
                <input type="number" min={0} max={10000} required value={form.data.rates[field]}
                  onChange={event => form.setData(data => ({ ...data, confirmed: false, rates: { ...data.rates, [field]: event.target.value } }))} /></label>)}</div>
            </fieldset>}
            {form.data.lines.map((line, index) => {
              const staff = activeEmployees.find(employee => String(employee.id) === line.employee_id);
              const amounts = line.method === 'recorded' ? recorded : calculated;
              return <fieldset className="workflow-section" key={line.key}>
                <legend>Employee pay {index + 1}</legend>
                <div className="workflow-grid">
                  <label>Employee<select required value={line.employee_id} onChange={event => updateLine(index, 'employee_id', event.target.value)}>
                    <option value="">Choose an employee</option>
                    {activeEmployees.filter(employee => String(employee.id) === line.employee_id || !form.data.lines.some(item => item.employee_id === String(employee.id)))
                      .map(employee => <option key={employee.id} value={employee.id}>{employee.employee_no} · {employee.name}</option>)}
                  </select></label>
                  <label>Assessment method<select value={line.method} onChange={event => updateLine(index, 'method', event.target.value)}>
                    <option value="recorded">Record externally assessed amounts</option><option value="calculated">Estimate 2026 deductions</option>
                  </select></label>
                </div>
                {line.method === 'calculated' && <p>Gross pay comes from the saved salary and extra earnings. Enter annual chargeable income after verified reliefs and any PAYE outside this register.
                  {staff && <> Saved monthly gross <Money amount={staff.basic_salary_minor + staff.housing_minor + staff.transport_minor + staff.allowance_minor} currency="NGN" />.</>}</p>}
                <div className="workflow-grid">{Object.entries(amounts).map(([field, label]) =>
                  <label key={field}>{label} (NGN)<input required inputMode="decimal" value={line[field as keyof typeof line]}
                    onChange={event => updateLine(index, field as keyof typeof line, event.target.value)} /></label>)}</div>
                {form.data.lines.length > 1 && <button type="button" className="btn btn-secondary" onClick={() => form.setData(data => ({ ...data, confirmed: false,
                  lines: data.lines.filter((_, position) => index !== position) }))}>Remove employee pay {index + 1}</button>}
              </fieldset>;
            })}
            {form.data.lines.length < Math.min(activeEmployees.length, 250) && <button type="button" className="btn btn-secondary"
              onClick={() => form.setData(data => ({ ...data, confirmed: false, lines: [...data.lines, blank()] }))}>Add employee pay</button>}
            <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
              I checked the employee amounts, eligibility and statutory evidence.</label>
            <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Submit payroll for review</button>
          </form>}
      </details>
    </Card>}
    <Card title="Monthly runs">
      {!runs.data.length && <p>No payroll runs recorded.</p>}
      {runs.data.map(run => <section className="workflow-row" key={run.id}>
        <div className="workflow-actions"><Link href={`/payroll/runs/${run.id}`}>{run.period_start.slice(0, 7)} · {run.reference || 'Recorded payroll'}</Link><StatusBadge value={run.status} /></div>
        <p>Gross <Money amount={run.gross_minor} currency="NGN" /> · Net <Money amount={run.net_minor} currency="NGN" /></p>
      </section>)}
      <Pagination p={runs} />
    </Card>
  </AppLayout>;
}
