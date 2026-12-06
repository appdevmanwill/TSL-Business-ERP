import { useState } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Modal, Money, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import { FinancialClassification, emptyClassification, type ClassificationOptions } from '@/Components/FinancialClassification';
import { PageList } from '@/types';
import '../../../css/business-workflows.css';
import '../../../css/stacked-tables.css';

type Reference = { id: number; code: string; name: string };
type Kind = 'claim' | 'advance' | 'retirement' | 'return';
type Expense = { id: number; number: string; kind: Kind; status: string; occurred_on: string; amount_minor: number; preparer?: { name: string } };
type Advance = { id: number; number: string; project_id: number | null; available_minor: number };
const emptyLine = () => ({ account_id: '', description: '', amount: '' });

export default function StaffExpenses({ records, scope, canSeeRegister, canPrepare, canConfigure, today, currency, kinds, advances,
  policy, advanceEnabled, dimensionOptions, projects, accounts }: {
  records: PageList<Expense>; scope: 'mine' | 'submitted'; canSeeRegister: boolean; canPrepare: boolean; canConfigure: boolean;
  today: string; currency: string; kinds: Record<Kind | 'correction', string>; advances: Advance[]; advanceEnabled: boolean;
  policy: { reference: string; advanceAccount: Reference } | null; dimensionOptions: ClassificationOptions | null;
  projects: Reference[]; accounts: Reference[];
}) {
  const [open, setOpen] = useState(false);
  const draft = useForm({ kind: 'claim' as Kind, occurred_on: today, advance_id: '', project_id: '', amount: '', purpose: '',
    lines: [emptyLine()], ...emptyClassification, idempotency_key: generateUUID() });
  const setup = useForm({ code: policy?.advanceAccount.code ?? '1260', reference: '', confirmed: false });
  const withLines = draft.data.kind === 'claim' || draft.data.kind === 'retirement';
  const selectsAdvance = draft.data.kind === 'retirement' || draft.data.kind === 'return';
  const advance = advances.find(row => String(row.id) === draft.data.advance_id);
  const updateLine = (index: number, patch: Partial<ReturnType<typeof emptyLine>>) => draft.setData('lines',
    draft.data.lines.map((line, row) => row === index ? { ...line, ...patch } : line));

  return <AppLayout>
    <Head title="Staff Expenses" />
    <Title title="Staff Expenses" actions={canPrepare && <button type="button" className="btn btn-primary" onClick={() => setOpen(true)}>New request</button>} />
    <Card title={scope === 'mine' ? 'My requests' : 'Submitted requests'}>
      {canSeeRegister && <div className="workflow-actions">
        <Link href="/staff-expenses?scope=mine" className="btn btn-secondary" aria-current={scope === 'mine' ? 'page' : undefined}>My requests</Link>
        <Link href="/staff-expenses?scope=submitted" className="btn btn-secondary" aria-current={scope === 'submitted' ? 'page' : undefined}>Company register</Link>
      </div>}
      {records.data.length === 0 ? <p>No staff expense requests to display.</p> : <div className="table-wrapper staff-expense-table"><table>
        <thead><tr><th>Request</th><th>Staff member</th><th>Date</th><th>Amount</th><th>Status</th></tr></thead>
        <tbody>{records.data.map(row => <tr key={row.id}>
          <td data-label="Request"><Link href={`/staff-expenses/${row.id}`}>{row.number} · {kinds[row.kind]}</Link></td>
          <td data-label="Staff member">{row.preparer?.name}</td><td data-label="Date">{row.occurred_on}</td>
          <td data-label="Amount"><Money amount={row.amount_minor} currency={currency} /></td>
          <td data-label="Status"><StatusBadge value={row.status} /></td>
        </tr>)}</tbody>
      </table></div>}
      <Pagination p={records} />
    </Card>
    {advances.length > 0 && <Card title="My outstanding advances">
      <ul>{advances.map(row => <li key={row.id}><Link href={`/staff-expenses/${row.id}`}>{row.number}</Link>{' · '}
        <Money amount={row.available_minor} currency={currency} /> outstanding</li>)}</ul>
    </Card>}
    {canConfigure && <Card title="Staff advance ledger">
      {policy ? <p>{policy.advanceAccount.code} · {policy.advanceAccount.name} · {policy.reference}</p> :
        <form className="workflow-form" onSubmit={event => { event.preventDefault(); setup.post('/staff-expenses/policy'); }}>
          <ErrorSummary errors={setup.errors} />
          <label>Unused account code<input required maxLength={32} value={setup.data.code}
            onChange={e => setup.setData(data => ({ ...data, code: e.target.value, confirmed: false }))} /></label>
          <label>Finance approval reference<input required minLength={8} maxLength={240} value={setup.data.reference}
            onChange={e => setup.setData(data => ({ ...data, reference: e.target.value, confirmed: false }))} /></label>
          <label><input type="checkbox" checked={setup.data.confirmed} onChange={e => setup.setData('confirmed', e.target.checked)} />
            Create the staff advance asset account</label>
          <button type="submit" className="btn btn-primary" disabled={!setup.data.confirmed || setup.processing}>Save advance account</button>
        </form>}
    </Card>}
    <Modal isOpen={open} title="New staff expense request" onClose={() => !draft.processing && setOpen(false)}>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        draft.transform(data => ({ ...data, advance_id: selectsAdvance ? data.advance_id : null,
          amount: withLines ? null : data.amount, lines: withLines ? data.lines : [] }));
        draft.post('/staff-expenses', { onSuccess: () => setOpen(false) });
      }}>
        <ErrorSummary errors={draft.errors} />
        <label>Request type<select value={draft.data.kind} onChange={e => draft.setData(data => ({ ...data, kind: e.target.value as Kind, advance_id: '', project_id: '' }))}>
          {Object.entries(kinds).filter(([key]) => key !== 'correction' && (key === 'claim' || (key === 'advance' ? advanceEnabled : advances.length > 0)))
            .map(([key, value]) => <option key={key} value={key}>{value}</option>)}
        </select></label>
        <label>Request date<input required type="date" max={today} value={draft.data.occurred_on}
          onChange={e => draft.setData('occurred_on', e.target.value)} /></label>
        {selectsAdvance && <label>Original advance<select required value={draft.data.advance_id} onChange={e => {
          const id = e.target.value;
          draft.setData(data => ({ ...data, advance_id: id, project_id: String(advances.find(row => String(row.id) === id)?.project_id || '') }));
        }}>
          <option value="">Select the advance</option>
          {advances.map(row => <option key={row.id} value={row.id}>{row.number}</option>)}
        </select></label>}
        {advance && <p>Outstanding <Money amount={advance.available_minor} currency={currency} /></p>}
        <label>Purpose<textarea required minLength={4} maxLength={500} value={draft.data.purpose}
          onChange={e => draft.setData('purpose', e.target.value)} /></label>
        <label>Project<select disabled={Boolean(advance?.project_id)} value={draft.data.project_id} onChange={e => draft.setData('project_id', e.target.value)}>
          <option value="">No project</option>
          {projects.map(row => <option key={row.id} value={row.id}>{row.code} · {row.name}</option>)}
        </select></label>
        <FinancialClassification options={dimensionOptions} value={draft.data} select={(key, value) => draft.setData(key, value)} />
        {withLines ? <>
          {draft.data.lines.map((line, index) => <fieldset key={index} className="workflow-section">
            <legend>Expense line {index + 1}</legend>
            <label>Expense account<select required value={line.account_id} onChange={e => updateLine(index, { account_id: e.target.value })}>
              <option value="">Select account</option>
              {accounts.map(row => <option key={row.id} value={row.id}>{row.code} · {row.name}</option>)}
            </select></label>
            <label>Description<input required maxLength={240} value={line.description} onChange={e => updateLine(index, { description: e.target.value })} /></label>
            <label>Receipt amount in {currency}<input inputMode="decimal" required value={line.amount} onChange={e => updateLine(index, { amount: e.target.value })} /></label>
            {draft.data.lines.length > 1 && <button type="button" className="btn btn-secondary"
              onClick={() => draft.setData('lines', draft.data.lines.filter((_, row) => row !== index))}>Remove expense line</button>}
          </fieldset>)}
          <button type="button" className="btn btn-secondary" disabled={draft.data.lines.length >= 50}
            onClick={() => draft.setData('lines', [...draft.data.lines, emptyLine()])}>Add expense line</button>
        </> : <label>Amount in {currency}<input required inputMode="decimal" value={draft.data.amount}
          onChange={e => draft.setData('amount', e.target.value)} /></label>}
        <button type="submit" className="btn btn-primary" disabled={draft.processing}>Save draft</button>
      </form>
    </Modal>
  </AppLayout>;
}
