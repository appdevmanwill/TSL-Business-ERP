import { Head, Link, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { AttachmentSection, Card, ErrorSummary, Money, StatusBadge, Title, generateUUID } from '@/Components/UI';
import { RecordedClassification, type ClassificationLabels } from '@/Components/FinancialClassification';
import BudgetAcknowledgment, { initialBudgetAcknowledgment } from '@/Components/BudgetAcknowledgment';
import { Attachment, SharedProps } from '@/types';
import '../../../css/business-workflows.css';
import '../../../css/stacked-tables.css';

type Reference = { id: number; code: string; name: string };
type UserLabel = { name: string } | null;
type Expense = { id: number; number: string; kind: string; status: string; occurred_on: string; posted_on: string | null;
  advance_id: number | null; amount_minor: number; applied_minor: number; cash_change_minor: number; currency: string;
  correction_of_id: number | null;
  purpose: string; review_note: string | null; cash_reference: string | null; journal_entry_id: number | null;
  preparer: UserLabel; reviewer: UserLabel; poster: UserLabel;
  lines: { id: number; account: Reference; description: string; amount_minor: number }[] };

export default function StaffExpenseShow({ expense, attachments, settlements, outstanding, classification, kinds, today, canEdit, canReview,
  canPost, canWithdraw, canCorrect, correctedBy, cashAccounts }: {
  expense: Expense; attachments: Attachment[]; settlements: { id: number; number: string; kind: string; posted_on: string; applied_minor: number }[];
  outstanding: number | null; classification?: ClassificationLabels; kinds: Record<string, string>; today: string; canEdit: boolean;
  canReview: boolean; canPost: boolean; canWithdraw: boolean; canCorrect: boolean; correctedBy: number | null; cashAccounts: Reference[];
}) {
  const { errors } = usePage<SharedProps>().props;
  const path = `/staff-expenses/${expense.id}`;
  const submit = useForm({ confirmed: false });
  const review = useForm({ confirmed: false, decision: 'approve', note: '' });
  const posting = useForm({ confirmed: false, posting_date: today, cash_account_id: '', cash_reference: '',
    ...initialBudgetAcknowledgment, idempotency_key: generateUUID() });
  const withdraw = useForm({ confirmed: false });
  const correction = useForm({ date: today, reason: '', confirmed: false, idempotency_key: generateUUID() });
  const cash = expense.cash_change_minor !== 0;
  const moveLabel = expense.cash_change_minor > 0 ? 'Returned cash' : 'Cash paid';
  const receiptRequired = expense.kind !== 'advance';

  return <AppLayout>
    <Head title={expense.number} />
    <Title title={expense.number} sub={kinds[expense.kind]} actions={<Link href="/staff-expenses" className="btn btn-secondary">Staff Expenses</Link>} />
    <ErrorSummary errors={errors} />
    <Card title="Request details">
      <p>{expense.purpose}</p>
      <dl className="workflow-facts">
        <dt>Status</dt><dd><StatusBadge value={expense.status} /></dd>
        <dt>Staff member</dt><dd>{expense.preparer?.name}</dd>
        <dt>Request date</dt><dd>{expense.occurred_on}</dd>
        <dt>Amount</dt><dd><Money amount={expense.amount_minor} currency={expense.currency} /></dd>
        {expense.advance_id && <><dt>Original advance</dt><dd><Link href={`/staff-expenses/${expense.advance_id}`}>View original advance</Link></dd></>}
        {expense.correction_of_id && <><dt>Correction of</dt><dd><Link href={`/staff-expenses/${expense.correction_of_id}`}>View corrected request</Link></dd></>}
        {correctedBy && <><dt>Correction</dt><dd><Link href={`/staff-expenses/${correctedBy}`}>View posted correction</Link></dd></>}
        {expense.reviewer && <><dt>Reviewed by</dt><dd>{expense.reviewer.name}</dd></>}
        {expense.review_note && <><dt>Review note</dt><dd>{expense.review_note}</dd></>}
        {expense.applied_minor !== 0 && <><dt>{expense.applied_minor > 0 ? 'Applied to the advance' : 'Restored on the advance'}</dt>
          <dd><Money amount={Math.abs(expense.applied_minor)} currency={expense.currency} /></dd></>}
        {cash && <><dt>{expense.status === 'approved' ? 'Approved cash movement' : moveLabel}</dt>
          <dd><Money amount={Math.abs(expense.cash_change_minor)} currency={expense.currency} /></dd></>}
        {expense.posted_on && <><dt>Posted</dt><dd>{expense.posted_on} · {expense.poster?.name}</dd></>}
        {expense.cash_reference && <><dt>Payment or return reference</dt><dd>{expense.cash_reference}</dd></>}
        {outstanding !== null && <><dt>Outstanding advance</dt><dd><Money amount={outstanding} currency={expense.currency} /></dd></>}
      </dl>
      <RecordedClassification labels={classification} />
      {expense.lines.length > 0 && <div className="table-wrapper staff-expense-table"><table>
        <thead><tr><th>Expense</th><th>Account</th><th>Receipt amount</th></tr></thead>
        <tbody>{expense.lines.map(row => <tr key={row.id}>
          <td data-label="Expense">{row.description}</td><td data-label="Account">{row.account.code} · {row.account.name}</td>
          <td data-label="Receipt amount"><Money amount={row.amount_minor} currency={expense.currency} /></td>
        </tr>)}</tbody>
      </table></div>}
    </Card>
    {settlements.length > 0 && <Card title="Posted settlements"><ul>{settlements.map(row => <li key={row.id}>
      <Link href={`/staff-expenses/${row.id}`}>{kinds[row.kind]} · {row.number}</Link>{' '}
      <Money amount={row.applied_minor} currency={expense.currency} />{' · '}{row.posted_on}
    </li>)}</ul></Card>}
    <AttachmentSection type="staff-expenses" id={expense.id} attachments={attachments} canUpload={canEdit} />
    {canEdit && <Card title="Submit for review">
      <form className="workflow-form" onSubmit={event => { event.preventDefault(); submit.post(path + '/submit'); }}>
        {receiptRequired && attachments.length === 0 && <p>Attach a receipt or returned-cash record first.</p>}
        <label><input type="checkbox" checked={submit.data.confirmed} onChange={e => submit.setData('confirmed', e.target.checked)} />
          I confirm the request details and supporting records.</label>
        <button type="submit" className="btn btn-primary" disabled={submit.processing || !submit.data.confirmed || (receiptRequired && attachments.length === 0)}>Submit for review</button>
      </form>
    </Card>}
    {canReview && <Card title="Independent review">
      <form className="workflow-form" onSubmit={event => { event.preventDefault(); review.post(path + '/review'); }}>
        <label>Decision<select value={review.data.decision} onChange={e => review.setData(data => ({ ...data, confirmed: false, decision: e.target.value }))}>
          <option value="approve">Approve</option><option value="decline">Decline</option>
        </select></label>
        <label>Review note<textarea maxLength={500} minLength={review.data.decision === 'decline' ? 8 : undefined} required={review.data.decision === 'decline'}
          value={review.data.note} onChange={e => review.setData(data => ({ ...data, confirmed: false, note: e.target.value }))} /></label>
        <label><input type="checkbox" checked={review.data.confirmed} onChange={e => review.setData('confirmed', e.target.checked)} />
          I reviewed the request and supporting records.</label>
        <button type="submit" className="btn btn-primary" disabled={!review.data.confirmed || review.processing}>Record review</button>
      </form>
    </Card>}
    {canPost && <Card title="Finance posting">
      <form className="workflow-form" onSubmit={event => { event.preventDefault(); posting.post(path + '/post'); }}>
        <label>Posting date<input required type="date" min={expense.occurred_on} max={today} value={posting.data.posting_date}
          onChange={e => posting.setData(data => ({ ...data, ...initialBudgetAcknowledgment, confirmed: false, posting_date: e.target.value }))} /></label>
        {cash && <>
          {expense.kind === 'correction' ? <p>This correction uses the original cash or bank account.</p> : <label>Cash or bank account<select required value={posting.data.cash_account_id}
            onChange={e => posting.setData(data => ({ ...data, confirmed: false, cash_account_id: e.target.value }))}>
            <option value="">Select account</option>{cashAccounts.map(row => <option key={row.id} value={row.id}>{row.code} · {row.name}</option>)}
          </select></label>}
          <label>{expense.kind === 'correction' ? 'Cash evidence reference' : 'Completed payment or return reference'}<input required minLength={4} maxLength={240} value={posting.data.cash_reference}
            onChange={e => posting.setData(data => ({ ...data, confirmed: false, cash_reference: e.target.value }))} /></label>
        </>}
        {errors.budget && <BudgetAcknowledgment action="posting" value={posting.data}
          update={patch => posting.setData(data => ({ ...data, ...patch, confirmed: false }))} />}
        <label><input type="checkbox" checked={posting.data.confirmed} onChange={e => posting.setData('confirmed', e.target.checked)} />
          {cash && expense.kind === 'correction' ? 'I verified the cash evidence and authorize the correcting journal.'
            : cash ? 'I verified the completed cash movement and authorize this ledger posting.' : 'I reviewed the settlement and authorize this ledger posting.'}</label>
        <button type="submit" className="btn btn-primary" disabled={!posting.data.confirmed || posting.processing}>Post to ledger</button>
      </form>
    </Card>}
    {canWithdraw && <Card title="Withdraw request">
      <details className="workflow-section"><summary>Withdraw this unposted request</summary>
        <form className="workflow-form" onSubmit={event => { event.preventDefault(); withdraw.post(path + '/withdraw'); }}>
          <label><input type="checkbox" checked={withdraw.data.confirmed} onChange={e => withdraw.setData('confirmed', e.target.checked)} />
            Withdraw the current request.</label>
          <button type="submit" className="btn btn-secondary" disabled={!withdraw.data.confirmed || withdraw.processing}>Withdraw request</button>
        </form>
      </details>
    </Card>}
    {canCorrect && <Card title="Correct this posting">
      <details className="workflow-section"><summary>Prepare a correcting journal</summary>
        <form className="workflow-form" onSubmit={event => { event.preventDefault(); correction.post(path + '/correct'); }}>
          <label>Correction date<input required type="date" min={expense.posted_on ?? undefined} max={today} value={correction.data.date}
            onChange={e => correction.setData(data => ({ ...data, date: e.target.value, confirmed: false }))} /></label>
          <label>Reason<textarea required minLength={8} maxLength={500} value={correction.data.reason}
            onChange={e => correction.setData(data => ({ ...data, reason: e.target.value, confirmed: false }))} /></label>
          <label><input type="checkbox" checked={correction.data.confirmed} onChange={e => correction.setData('confirmed', e.target.checked)} />
            Prepare this correction for independent review.</label>
          <button type="submit" className="btn btn-secondary" disabled={!correction.data.confirmed || correction.processing}>Save correction draft</button>
        </form>
      </details>
    </Card>}
  </AppLayout>;
}
