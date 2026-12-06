import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import type { PageList } from '@/types';
import '../../../css/business-workflows.css';

const path = '/payroll/bank-files';
const optional = ['bank', 'narration'];
type Bank = { id: number; name: string };
type Column = { key: string; label: string };
type Run = { id: number; period_start: string; net_minor: number };
type Layout = { id: number; reference: string; bank_account_id: number; bank: Bank; columns: Column[]; with_header: boolean };
type File = { id: number; reference: string; amount_minor: number; status: string; run: Pick<Run, 'period_start'>; layout: Layout };
type Person = { id: number; employee_no: string; name: string; ending: string | null };

function LayoutForm({ banks, columns, layouts }: { banks: Bank[]; columns: Record<string, string>; layouts: Layout[] }) {
  const defaults = Object.entries(columns).map(([key, label]) => ({ key, label }));
  const form = useForm({ bank_account_id: '', reference: '', with_header: true, columns: defaults, confirmed: false });
  const updateColumns = (values: Column[]) => form.setData(data => ({ ...data, columns: values, confirmed: false }));
  const move = (index: number, offset: number) => {
    const reordered = [...form.data.columns];
    [reordered[index], reordered[index + offset]] = [reordered[index + offset], reordered[index]];
    updateColumns(reordered);
  };

  return <Card>
    <details className="workflow-section" open={Object.keys(form.errors).length ? true : undefined}>
      <summary>Configure the bank's approved CSV layout</summary>
      {!banks.length ? <p>Set up a dedicated NGN bank account in Banking.</p> :
        <form className="workflow-form" onSubmit={event => { event.preventDefault(); form.post(path + '/layout', { preserveScroll: true }); }}>
          <ErrorSummary errors={form.errors} />
          <label>Funding bank<select required value={form.data.bank_account_id} onChange={event => {
            const bank = event.target.value;
            const layout = layouts.find(item => String(item.bank_account_id) === bank);
            form.setData({ bank_account_id: bank, reference: '', with_header: layout?.with_header ?? true, columns: layout?.columns ?? defaults, confirmed: false });
          }}>
            <option value="">Choose an account</option>{banks.map(bank => <option value={bank.id} key={bank.id}>{bank.name}</option>)}
          </select></label>
          <label>Approved bank template reference<input required minLength={8} maxLength={150} value={form.data.reference}
            onChange={event => form.setData(data => ({ ...data, reference: event.target.value, confirmed: false }))} /></label>
          <label className="inline-check"><input type="checkbox" checked={form.data.with_header}
            onChange={event => form.setData(data => ({ ...data, with_header: event.target.checked, confirmed: false }))} />Include the header row</label>
          <fieldset className="workflow-section">
            <legend>Columns in the bank's required order</legend>
            {form.data.columns.map((column, index) => <div className="workflow-row" key={column.key}>
              {form.data.with_header ? <label>{columns[column.key]} header<input required maxLength={80} value={column.label}
                onChange={event => updateColumns(form.data.columns.map((row, position) => position === index ? { ...row, label: event.target.value } : row))} /></label>
                : <strong>{columns[column.key]}</strong>}
              <div className="workflow-actions">
                <button type="button" className="btn btn-secondary" aria-label={`Move ${columns[column.key]} up`} disabled={index === 0}
                  onClick={() => move(index, -1)}>Move up</button>
                <button type="button" className="btn btn-secondary" aria-label={`Move ${columns[column.key]} down`} disabled={index === form.data.columns.length - 1}
                  onClick={() => move(index, 1)}>Move down</button>
                {optional.includes(column.key) && <button type="button" className="btn btn-secondary" aria-label={`Remove ${columns[column.key]}`}
                  onClick={() => updateColumns(form.data.columns.filter(row => row.key !== column.key))}>Remove</button>}
              </div>
            </div>)}
            <div className="workflow-actions">{optional.filter(key => !form.data.columns.some(column => column.key === key)).map(key =>
              <button type="button" className="btn btn-secondary" key={key}
                onClick={() => updateColumns([...form.data.columns, { key, label: columns[key] }])}>Add {columns[key]}</button>)}</div>
          </fieldset>
          <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
            I checked this layout against the funding bank's approved template.</label>
          <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Save bank file layout</button>
        </form>}
    </details>
  </Card>;
}

function BeneficiaryForm({ people, selected }: { people: Person[]; selected: number | null }) {
  const blank = { name: '', number: '', bank: '', code: '', reference: '' };
  const form = useForm({ employee: selected ? String(selected) : '', beneficiary: blank, confirmed: false });
  const person = people.find(item => String(item.id) === form.data.employee);
  return <Card>
    <details className="workflow-section" open={selected || Object.keys(form.errors).length ? true : undefined}>
      <summary>Record verified employee bank details</summary>
      <p><Link href="/payroll/employees">Open employee records</Link> to choose an employee.</p>
      {!people.length ? <p>No employee records match this selection.</p> :
        <form className="workflow-form" autoComplete="off" onSubmit={event => {
          event.preventDefault();
          if (!person) return;
          form.transform(({ beneficiary, confirmed }) => ({ beneficiary, confirmed }));
          form.put(path + '/beneficiary/' + person.id, { preserveScroll: true, onSuccess: () => form.reset() });
        }}>
          <ErrorSummary errors={form.errors} />
          <label>Employee<select value={form.data.employee} required
            onChange={event => form.setData({ employee: event.target.value, beneficiary: blank, confirmed: false })}>
            <option value="">Choose an employee</option>{people.map(item => <option key={item.id} value={item.id}>{item.employee_no} · {item.name}</option>)}
          </select></label>
          {person?.ending && <p>Current verified account ends in {person.ending}. Enter all fields to replace it.</p>}
          <div className="workflow-grid">
            {([
              ['name', 'Beneficiary account name', 120, undefined],
              ['number', '10-digit account number', 10, '[0-9]{10}'],
              ['bank', 'Beneficiary bank', 100, undefined],
              ['code', 'Bank code', 6, '[0-9]{3,6}'],
              ['reference', 'Account verification reference', 160, undefined],
            ] as const).map(([key, label, length, pattern]) => <label key={key}>{label}<input required maxLength={length}
              value={form.data.beneficiary[key]} inputMode={pattern ? 'numeric' : undefined} pattern={pattern}
              onChange={event => form.setData(data => ({ ...data, beneficiary: { ...data.beneficiary, [key]: event.target.value }, confirmed: false }))} /></label>)}
          </div>
          <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
            I verified the account holder and bank details against the recorded evidence.</label>
          <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Save verified beneficiary</button>
        </form>}
    </details>
  </Card>;
}

export default function BankFiles({ files, canConfigure, canPrepare, canManage, columns, layouts, selected, selectedEmployee, banks, people, runs }: {
  files: PageList<File>; canConfigure: boolean; canPrepare: boolean; canManage: boolean; columns: Record<string, string>;
  layouts: Layout[]; selected: number | null; selectedEmployee: number | null; banks: Bank[]; people: Person[]; runs: Run[];
}) {
  const form = useForm({ run_id: selected ? String(selected) : '', layout_id: '', reference: '', confirmed: false, idempotency_key: generateUUID() });

  return <AppLayout>
    <Head title="Payroll bank files" />
    <Title title="Payroll bank files" sub="Prepare and review a CSV for a posted salary run."
      actions={<Link className="btn btn-secondary" href="/payroll">Payroll runs</Link>} />
    {canPrepare && <Card title="Prepare a bank file">
      <p>A replacement after a bank return includes only amounts still owed to beneficiaries.</p>
      {!layouts.length ? <p>Save the funding bank's approved CSV layout first.</p> : !runs.length ? <p>No posted payroll runs match this selection.</p> :
        <form className="workflow-form" onSubmit={event => { event.preventDefault(); form.post(path); }}>
          <ErrorSummary errors={form.errors} />
          <div className="workflow-grid">
            <label>Posted payroll month<select required value={form.data.run_id}
              onChange={event => form.setData(data => ({ ...data, run_id: event.target.value, confirmed: false }))}>
              <option value="">Choose a posted month</option>{runs.map(run => <option key={run.id} value={run.id}>{run.period_start.slice(0, 7)}</option>)}
            </select></label>
            <label>Bank file layout<select required value={form.data.layout_id}
              onChange={event => form.setData(data => ({ ...data, layout_id: event.target.value, confirmed: false }))}>
              <option value="">Choose a layout</option>{layouts.map(layout => <option key={layout.id} value={layout.id}>{layout.bank.name} · {layout.reference}</option>)}
            </select></label>
            <label>Salary batch reference<input required minLength={8} maxLength={160} value={form.data.reference}
              onChange={event => form.setData(data => ({ ...data, reference: event.target.value, confirmed: false }))} /></label>
          </div>
          <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
            I checked the selected payroll and funding bank.</label>
          <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Submit bank file for review</button>
        </form>}
    </Card>}
    {canConfigure && <LayoutForm banks={banks} columns={columns} layouts={layouts} />}
    {canManage && <BeneficiaryForm key={selectedEmployee ?? 'all'} people={people} selected={selectedEmployee} />}
    <Card title="Bank file history">
      {!files.data.length && <p>No payroll bank files recorded.</p>}
      {files.data.map(file => <section key={file.id} className="workflow-row">
        <div className="workflow-actions"><Link href={`${path}/${file.id}`}>{file.run.period_start.slice(0, 7)} · {file.reference}</Link>
          <StatusBadge value={file.status} label={file.status === 'partial_return' ? 'Partially returned' : undefined} /></div>
        <p>{file.layout.bank.name} · <Money amount={file.amount_minor} currency="NGN" /></p>
      </section>)}
      <Pagination p={files} />
    </Card>
  </AppLayout>;
}
