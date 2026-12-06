import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title } from '@/Components/UI';
import { PageList, SharedProps } from '@/types';
import '../../../css/business-workflows.css';

const salary = { basic_salary_minor: 'Monthly basic pay', housing_minor: 'Monthly housing', transport_minor: 'Monthly transport', allowance_minor: 'Other fixed allowances' };
type Person = { id: number; name: string; employee_no: string; email: string | null; user_id: number | null; active: boolean } & Record<keyof typeof salary, number>;
type Member = { id: number; name: string };
const fresh = { employee_no: '', name: '', email: '', user_id: '', active: true, basic_salary_minor: '0', housing_minor: '0', transport_minor: '0', allowance_minor: '0' };

export default function Employees({ people, canManage, members }: { people: PageList<Person>; canManage: boolean; members: Member[] }) {
  const permissions = usePage<SharedProps>().props.auth.permissions;
  const canManageBankDetails = canManage && permissions?.includes('payroll.bank');
  const [editing, setEditing] = useState<number | 'new' | null>(null);
  const form = useForm(fresh);
  const edit = (person?: Person) => {
    setEditing(person?.id ?? 'new');
    form.clearErrors();
    form.setData(person ? { employee_no: person.employee_no, name: person.name, email: person.email ?? '', user_id: person.user_id ? String(person.user_id) : '', active: person.active,
      basic_salary_minor: (person.basic_salary_minor / 100).toFixed(2), housing_minor: (person.housing_minor / 100).toFixed(2),
      transport_minor: (person.transport_minor / 100).toFixed(2), allowance_minor: (person.allowance_minor / 100).toFixed(2) } : fresh);
  };
  const save = () => {
    const options = { preserveScroll: true, onSuccess: () => setEditing(null) };
    if (editing === 'new') form.post('/payroll/employees', options);
    else form.put(`/payroll/employees/${editing}`, options);
  };

  return <AppLayout>
    <Head title="Payroll employees" />
    <Title title="Payroll employees" actions={<div className="workflow-actions"><Link className="btn btn-secondary" href="/payroll">Payroll runs</Link>
      {canManage && <button type="button" className="btn btn-primary" onClick={() => edit()}>Add employee</button>}</div>} />
    {canManage && editing && <Card title={editing === 'new' ? 'New employee' : 'Edit employee'}>
      <form className="workflow-form" onSubmit={event => { event.preventDefault(); save(); }}>
        <ErrorSummary errors={form.errors} />
        <div className="workflow-grid">
          <label>Employee number<input required maxLength={40} value={form.data.employee_no} onChange={event => form.setData('employee_no', event.target.value)} /></label>
          <label>Employee name<input required maxLength={140} value={form.data.name} onChange={event => form.setData('name', event.target.value)} /></label>
          <label>Work email<input type="email" maxLength={200} value={form.data.email} onChange={event => form.setData('email', event.target.value)} /></label>
          <label>Member linked to private payslips<select value={form.data.user_id} onChange={event => form.setData('user_id', event.target.value)}>
            <option value="">No member linked</option>
            {members.map(member => <option key={member.id} value={member.id}>{member.name}</option>)}
          </select></label>
          {Object.entries(salary).map(([field, label]) => <label key={field}>{label} (NGN)<input required inputMode="decimal"
            value={form.data[field as keyof typeof salary]} onChange={event => form.setData(field as keyof typeof salary, event.target.value)} /></label>)}
        </div>
        <label className="inline-check"><input type="checkbox" checked={form.data.active} onChange={event => form.setData('active', event.target.checked)} />Active for future payroll</label>
        <div className="workflow-actions"><button type="submit" className="btn btn-primary" disabled={form.processing}>Save employee</button>
          <button type="button" className="btn btn-secondary" onClick={() => setEditing(null)}>Cancel</button></div>
      </form>
    </Card>}
    <Card title="Employee records">
      {!people.data.length && <p>No employee records.</p>}
      {people.data.map(person => <section className="workflow-row" key={person.id}>
        <div className="workflow-actions"><strong>{person.employee_no} · {person.name}</strong><StatusBadge value={person.active ? 'active' : 'inactive'} /></div>
        <p>Monthly basic pay <Money amount={person.basic_salary_minor} currency="NGN" /></p>
        {canManage && <div className="workflow-actions">
          <button type="button" className="btn btn-secondary" onClick={() => edit(person)}>Edit employee {person.employee_no}</button>
          {canManageBankDetails && <Link href={`/payroll/bank-files?employee=${person.id}`} className="btn btn-secondary">Manage bank details</Link>}
        </div>}
      </section>)}
      <Pagination p={people} />
    </Card>
  </AppLayout>;
}
