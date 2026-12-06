import { useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Modal, Money, Pagination, Title, minorToDecimal } from '@/Components/UI';
import { ClassificationEntry, ClassificationKind, ClassificationOptions, FinancialClassification, classificationLabels, emptyClassification, sourceClassification } from '@/Components/FinancialClassification';
import { PageList } from '@/types';
import '../../../css/business-workflows.css';
import '../../../css/stacked-tables.css';

type Year = { id: number; name: string; status: string };
type Reference = { id: number; code: string | null; name: string; type?: string };
type Budget = {
  id: number; amount_minor: number; actual_minor: number; difference_minor: number; version: number; effective_on: string; reference: string; basis: string;
  mode: string; available_minor: number; reserved_minor: number; open_order_minor: number;
  scope: Record<'project_id' | 'account_id' | 'department_id' | 'cost_centre_id' | 'cost_code_id', Reference | null>;
};

function CatalogForm({ kind, entry, close }: { kind: ClassificationKind; entry?: ClassificationEntry; close: () => void }) {
  const form = useForm({ code: entry?.code || '', name: entry?.name || '', active: entry?.active ?? true });
  const path = '/accounting/budgets/catalog/' + kind;
  return <Modal isOpen title={(entry ? 'Edit ' : 'New ') + classificationLabels[kind].toLowerCase()} onClose={() => !form.processing && close()}>
    <form className="workflow-form" onSubmit={event => {
      event.preventDefault();
      if (entry) form.put(path + '/' + entry.id, { onSuccess: close });
      else form.post(path, { onSuccess: close });
    }}>
      <ErrorSummary errors={form.errors} />
      <label>Code<input required maxLength={40} readOnly={Boolean(entry?.code)} value={form.data.code} onChange={e => form.setData('code', e.target.value)} /></label>
      <label>Name<input required maxLength={120} value={form.data.name} onChange={e => form.setData('name', e.target.value)} /></label>
      {entry && <label><input type="checkbox" checked={form.data.active} onChange={e => form.setData('active', e.target.checked)} /> Active for new records</label>}
      <button type="submit" className="btn btn-primary" disabled={form.processing}>Save classification</button>
    </form>
  </Modal>;
}

export default function FinancialBudgets({ years, year, asOf, today, catalog, report, canManage, required, currency, accounts, projects, budgetModes }: {
  years: Year[]; year: Year | null; asOf: string; today: string; catalog: ClassificationOptions; report: PageList<Budget> | null;
  canManage: boolean; required: boolean; currency: string; accounts: Reference[]; projects: Reference[];
  budgetModes: Record<string, string>;
}) {
  const [selectedYear, setYear] = useState(String(year?.id || ''));
  const [date, setDate] = useState(asOf);
  const [budgetOpen, setBudgetOpen] = useState(false);
  const [editor, setEditor] = useState<{ kind: ClassificationKind; entry?: ClassificationEntry } | null>(null);
  const budget = useForm({ fiscal_year_id: '', amount: '', reference: '', confirmed: false, project_id: '', account_id: '', mode: 'off', ...emptyClassification });
  const policy = useForm({ required, confirmed: false });
  const changeBudget = (field: Exclude<keyof typeof budget.data, 'confirmed'>, value: string) =>
    budget.setData(data => ({ ...data, [field]: value, confirmed: false }));
  const isRevenue = (accountId: string) => ['income', 'other_income'].includes(accounts.find(row => String(row.id) === accountId)?.type || '');
  const startBudget = (current?: Budget) => {
    budget.setData({
      fiscal_year_id: String(year?.status === 'open' ? year.id : years.find(row => row.status === 'open')?.id || ''),
      amount: current ? minorToDecimal(current.amount_minor) : '', reference: '', confirmed: false,
      mode: current?.mode || 'off',
      project_id: String(current?.scope.project_id?.id || ''), account_id: String(current?.scope.account_id?.id || ''),
      ...sourceClassification({ department_id: current?.scope.department_id?.id, cost_centre_id: current?.scope.cost_centre_id?.id,
        cost_code_id: current?.scope.cost_code_id?.id }),
    });
    setBudgetOpen(true);
  };

  return <AppLayout>
    <Head title="Annual budgets" />
    <Title title="Annual budgets" sub="Review approved budgets, posted activity and purchase commitments."
      actions={<div className="workflow-actions">
        <Link href="/accounting" className="btn btn-secondary">Accounting</Link>
        {canManage && <button type="button" className="btn btn-primary" disabled={!years.some(row => row.status === 'open')}
          onClick={() => startBudget()}>New annual budget</button>}
      </div>} />
    <Card title="Budget and actual">
      {years.length ? <form className="workflow-form workflow-section" onSubmit={event => {
        event.preventDefault();
        router.get('/accounting/budgets', { year: selectedYear, as_of: date });
      }}>
        <div className="workflow-grid">
          <label>Fiscal year<select value={selectedYear} onChange={e => setYear(e.target.value)}>
            {years.map(row => <option key={row.id} value={row.id}>{row.name}</option>)}</select></label>
          <label>As of<input type="date" max={today} required value={date} onChange={e => setDate(e.target.value)} /></label>
        </div>
        <div className="workflow-actions"><button type="submit" className="btn btn-secondary">View budget and actual</button></div>
      </form> : <p>Set up a fiscal year before approving an annual budget.</p>}
      {report && !report.data.length && <p>No budgets have been approved through this date.</p>}
      {report && report.data.length > 0 && <>
        <p>Budget scopes can overlap. Each expense budget accounts for posted activity and outstanding commitments in its scope.</p>
        <div className="table-wrapper budget-table"><table>
          <thead><tr><th>Scope</th><th>Approved budget</th><th>Posted actual</th><th>Budget minus actual</th><th>Commitments</th><th>Available</th><th>Approval</th></tr></thead>
          <tbody>{report.data.map(row => <tr key={row.id}>
            <td data-label="Scope">{row.basis}
              {Object.values(row.scope).filter(Boolean).map((scope, index) => <div key={index}>{scope?.code && scope.code + ' · '}{scope?.name}</div>)}
            </td>
            <td data-label="Approved budget"><Money amount={row.amount_minor} currency={currency} /></td>
            <td data-label="Posted actual"><Money amount={row.actual_minor} currency={currency} /></td>
            <td data-label="Budget minus actual"><Money amount={row.difference_minor} currency={currency} /></td>
            <td data-label="Commitments">{row.basis === 'Revenue' ? '—' : <>
              <div>Requisitions <Money amount={row.reserved_minor} currency={currency} /></div>
              <div>Open orders <Money amount={row.open_order_minor} currency={currency} /></div>
            </>}</td>
            <td data-label="Available">{row.basis === 'Revenue' ? '—' : <>
              <Money amount={row.available_minor} currency={currency} />
              {row.available_minor < 0 && <div>Over budget</div>}
            </>}</td>
            <td data-label="Approval">Version {row.version} · {row.effective_on}<div>{row.reference}</div>
              <div>{budgetModes[row.mode]}</div>
              {canManage && year?.status === 'open' && <button type="button" className="btn btn-secondary" onClick={() => startBudget(row)}>Revise budget</button>}
            </td>
          </tr>)}</tbody>
        </table></div>
        <Pagination p={report} />
      </>}
    </Card>
    {canManage && <>
      <Card title="Project cost code policy">
        <form className="workflow-form" onSubmit={event => {
          event.preventDefault();
          policy.put('/accounting/budgets/cost-code-policy', { onSuccess: () => policy.setData('confirmed', false) });
        }}>
          <ErrorSummary errors={policy.errors} />
          <label><input type="checkbox" checked={policy.data.required} onChange={e => policy.setData(data => ({ ...data, required: e.target.checked, confirmed: false }))} />
            Require a cost code on project postings and a project on cost-of-sales purchases and expenses</label>
          <label><input type="checkbox" checked={policy.data.confirmed} onChange={e => policy.setData('confirmed', e.target.checked)} />
            Apply this policy to the company</label>
          <button type="submit" className="btn btn-primary" disabled={policy.processing || !policy.data.confirmed}>Save cost code policy</button>
        </form>
      </Card>
      <Card title="Cost classifications">
        <div className="workflow-grid">{(Object.keys(classificationLabels) as ClassificationKind[]).map(kind => <section key={kind} className="workflow-section">
          <h4>{classificationLabels[kind]}</h4>
          <button type="button" className="btn btn-secondary" onClick={() => setEditor({ kind })}>Add {classificationLabels[kind].toLowerCase()}</button>
          {catalog[kind].map(entry => <div className="workflow-row" key={entry.id}>
            <div>{entry.code && entry.code + ' · '}{entry.name}{!entry.active && ' · Archived'}</div>
            <button type="button" className="btn btn-secondary" onClick={() => setEditor({ kind, entry })}>Edit {entry.name}</button>
          </div>)}
        </section>)}</div>
      </Card>
    </>}
    {editor && <CatalogForm kind={editor.kind} entry={editor.entry} close={() => setEditor(null)} />}
    <Modal isOpen={budgetOpen} title="Approve annual budget" onClose={() => !budget.processing && setBudgetOpen(false)}>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        budget.post('/accounting/budgets', { onSuccess: () => setBudgetOpen(false) });
      }}>
        <ErrorSummary errors={budget.errors} />
        <label>Open fiscal year<select required value={budget.data.fiscal_year_id} onChange={e => changeBudget('fiscal_year_id', e.target.value)}>
          {years.filter(row => row.status === 'open').map(row => <option key={row.id} value={row.id}>{row.name}</option>)}
        </select></label>
        <label>Project<select value={budget.data.project_id} onChange={e => changeBudget('project_id', e.target.value)}>
          <option value="">All projects and other company activity</option>
          {projects.map(row => <option key={row.id} value={row.id}>{row.code} · {row.name}</option>)}
        </select></label>
        <label>Ledger account<select value={budget.data.account_id} onChange={e => {
          const account = e.target.value;
          budget.setData(data => ({ ...data, account_id: account, mode: isRevenue(account) ? 'off' : data.mode, confirmed: false }));
        }}>
          <option value="">All expense and cost-of-sales accounts</option>
          {accounts.map(row => <option key={row.id} value={row.id}>{row.code} · {row.name}</option>)}
        </select></label>
        {!isRevenue(budget.data.account_id) && <label>Spending control<select value={budget.data.mode} onChange={e => changeBudget('mode', e.target.value)}>
          {Object.entries(budgetModes).map(([mode, label]) => <option key={mode} value={mode}>{label}</option>)}
        </select></label>}
        {budget.data.mode === 'enforce' && <p>Over-budget requisitions need an independent Finance exception. Direct over-budget bills and expenses require a revised budget or an authorized purchase order.</p>}
        <FinancialClassification options={catalog} value={budget.data} select={changeBudget} />
        <label>Budget amount in {currency}<input required inputMode="decimal" value={budget.data.amount} onChange={e => changeBudget('amount', e.target.value)} /></label>
        <label>Finance approval reference<input required minLength={8} maxLength={240} value={budget.data.reference} onChange={e => changeBudget('reference', e.target.value)} /></label>
        <label><input type="checkbox" checked={budget.data.confirmed} onChange={e => budget.setData('confirmed', e.target.checked)} />
          Approve this budget version</label>
        <button className="btn btn-primary" type="submit" disabled={!budget.data.confirmed || budget.processing}>Approve annual budget</button>
      </form>
    </Modal>
  </AppLayout>;
}
