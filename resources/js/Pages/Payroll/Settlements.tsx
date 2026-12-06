import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import PayrollBankEvidence, { type Statement } from '@/Components/PayrollBankEvidence';
import { PageList } from '@/types';
import '../../../css/business-workflows.css';

const path = '/payroll/settlements';
type Balances = Record<string, { booked: number; paid: number; due: number }>;
type Run = { id: number; period_start: string; posting_on: string; balances: Balances };
type History = { id: number; settled_on: string; kind: string; status: string; liability: string; amount_minor: number; bank: { name: string } };
const allocation = (id?: number | null) => ({ key: generateUUID(), payroll_run_id: id ? String(id) : '', amount: '' });

export default function Settlements({ reconciliation, history, liabilities, runs, canPrepare, today, month, selected, banks, statements, bankFile }: {
  reconciliation: Record<string, { due: number; ledger: number; difference: number }>; history: PageList<History>;
  liabilities: Record<string, string>; runs: Run[]; canPrepare: boolean; today: string; month: string; selected: number | null;
  banks: { id: number; name: string }[]; statements: Statement[]; bankFile: { id: number; bank_id: number; amount: string } | null;
}) {
  const [monthSearch, setMonthSearch] = useState(month);
  const form = useForm({ bank_account_id: bankFile ? String(bankFile.bank_id) : '', liability: 'salaries', recipient: '',
    settled_on: today, bank_reference: '', evidence_reference: '', statement_id: '', bank_file_id: bankFile ? String(bankFile.id) : '',
    allocations: [{ ...allocation(selected), amount: bankFile?.amount ?? '' }], confirmed: false, idempotency_key: generateUUID() });
  const available = runs.filter(run => run.balances[form.data.liability]?.due > 0);
  const update = (index: number, values: { payroll_run_id?: string; amount?: string }) =>
    form.setData(data => ({ ...data, confirmed: false, allocations: data.allocations.map((row, key) => index === key ? { ...row, ...values } : row) }));

  return <AppLayout>
    <Head title="Payroll settlements" />
    <Title title="Payroll settlements" sub="Record confirmed salary payments, remittances and bank returns."
      actions={<Link className="btn btn-secondary" href="/payroll">Payroll runs</Link>} />
    <Card title="Outstanding payroll liabilities">
      {Object.entries(reconciliation).map(([key, position]) => <section className="workflow-row" key={key}>
        <div className="workflow-actions"><strong>{liabilities[key]}</strong><Money amount={position.due} currency="NGN" /></div>
        {position.difference !== 0 && <p>Ledger difference <Money amount={position.difference} currency="NGN" /></p>}
      </section>)}
      {Object.keys(reconciliation).length === 0 && <p>Payroll accounts have not been activated.</p>}
    </Card>
    {canPrepare && <Card>
      <details className="workflow-section" open={selected || month || Object.keys(form.errors).length ? true : undefined}>
        <summary>Record a confirmed payment</summary>
        {banks.length === 0 ? <p>Set up an active dedicated NGN bank account in Banking.</p> : <>
          {!bankFile && <form className="workflow-form" onSubmit={event => { event.preventDefault(); router.get(path, monthSearch ? { month: monthSearch } : {}); }}>
            <label>Find a payroll month (optional)<input type="month" value={monthSearch} onChange={event => setMonthSearch(event.target.value)} /></label>
            <button className="btn btn-secondary">Find payroll months</button>
          </form>}
          <form className="workflow-form" onSubmit={event => {
            event.preventDefault();
            form.transform(data => ({ ...data, allocations: data.allocations.map(({ key, ...row }) => row) }));
            form.post(path);
          }}>
            <ErrorSummary errors={form.errors} />
            {bankFile && <p>Record the completed transfer for <Link href={`/payroll/bank-files/${bankFile.id}`}>approved bank file #{bankFile.id}</Link>.</p>}
            <div className="workflow-grid">
              <label>Payroll liability<select disabled={!!bankFile} value={form.data.liability} onChange={event => form.setData(data => ({ ...data, confirmed: false,
                liability: event.target.value, allocations: [allocation(selected)] }))}>
                {Object.entries(liabilities).map(([key, label]) => <option value={key} key={key}>{label}</option>)}</select></label>
              <label>Recipient or salary batch<input required minLength={3} maxLength={140} value={form.data.recipient}
                onChange={event => form.setData('recipient', event.target.value)} /></label>
              <label>Paying bank<select required disabled={!!bankFile} value={form.data.bank_account_id} onChange={event => form.setData(data => ({ ...data, confirmed: false,
                bank_account_id: event.target.value, statement_id: '' }))}>
                <option value="">Choose an account</option>{banks.map(bank => <option value={bank.id} key={bank.id}>{bank.name}</option>)}</select></label>
            </div>
            <PayrollBankEvidence value={form.data} today={today} statements={statements.filter(row => String(row.bank_account_id) === form.data.bank_account_id)}
              onChange={changes => form.setData(data => ({ ...data, ...changes, confirmed: false }))} />
            {!available.length && <p>No outstanding amount for this liability in the selected months.</p>}
            {available.length > 0 && form.data.allocations.map((row, index) => {
              const run = available.find(item => String(item.id) === row.payroll_run_id);
              return <fieldset className="workflow-section" key={row.key}><legend>Payroll allocation {index + 1}</legend>
                <div className="workflow-grid"><label>Payroll month<select required disabled={!!bankFile} value={run ? row.payroll_run_id : ''}
                  onChange={event => update(index, { payroll_run_id: event.target.value, amount: '' })}>
                  <option value="">Choose a month</option>{available.filter(item => String(item.id) === row.payroll_run_id || !form.data.allocations.some(other => other.payroll_run_id === String(item.id)))
                    .map(item => <option value={item.id} key={item.id}>{item.period_start.slice(0, 7)}</option>)}</select></label>
                  <label>Allocated amount (NGN)<input readOnly={!!bankFile} required inputMode="decimal" value={row.amount} onChange={event => update(index, { amount: event.target.value })} /></label></div>
                {run && <p>Outstanding <Money amount={run.balances[form.data.liability].due} currency="NGN" /></p>}
                {form.data.allocations.length > 1 && <button type="button" className="btn btn-secondary" onClick={() => form.setData(data => ({ ...data,
                  confirmed: false, allocations: data.allocations.filter((_, position) => position !== index) }))}>Remove allocation {index + 1}</button>}
              </fieldset>;
            })}
            {!bankFile && form.data.allocations.length < Math.min(available.length, 50) && <button type="button" className="btn btn-secondary"
              onClick={() => form.setData(data => ({ ...data, confirmed: false, allocations: [...data.allocations, allocation()] }))}>Add payroll month</button>}
            <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
              I verified that the bank transfer completed and confirmed these allocations.</label>
            <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing || !available.length}>Submit settlement for review</button>
          </form>
        </>}
      </details>
    </Card>}
    <Card title="Settlement history">
      {history.data.length === 0 && <p>No settlements recorded.</p>}
      {history.data.map(row => <section className="workflow-row" key={row.id}>
        <div className="workflow-actions"><Link href={`${path}/${row.id}`}>{liabilities[row.liability]} {row.kind === 'return' ? 'return' : 'payment'} · {row.settled_on}</Link>
          <StatusBadge value={row.status} /></div>
        <p>{row.bank.name} · <Money amount={row.amount_minor} currency="NGN" /></p>
      </section>)}
      <Pagination p={history} />
    </Card>
  </AppLayout>;
}
