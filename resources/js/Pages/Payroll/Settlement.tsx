import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import PayrollBankEvidence, { type Statement } from '@/Components/PayrollBankEvidence';
import WorkflowDecision from '@/Components/WorkflowDecision';
import { PageList } from '@/types';
import '../../../css/business-workflows.css';

type Settlement = { id: number; kind: string; status: string; settled_on: string; amount_minor: number; bank: { name: string };
  bank_reference: string; evidence_reference: string; recipient: string; statement_id: number | null;
  returned_settlement_id: number | null; journal_entry_id: number | null; review_note: string | null; bank_file_id: number | null };
type Line = { id: number; amount_minor: number; balance_before_minor: number; returnable_minor: number; run: { id: number; period_start: string } };
type Beneficiary = { id: number; employee_no: string; ending: string; remaining_minor: number };
type BankReturn = { id: number; status: string; settled_on: string; amount_minor: number };

export default function Show({ settlement, lines, label, canReview, canApprove, canReturn, canViewBankFile, statements, today,
  remainingReturnMinor, returns, returnableBeneficiaries, beneficiaryReturns }: {
  settlement: Settlement; lines: Line[]; label: string; canReview: boolean; canApprove: boolean; canReturn: boolean;
  canViewBankFile: boolean; statements: Statement[]; today: string;
  remainingReturnMinor: number; returns: PageList<BankReturn> | null; returnableBeneficiaries: Beneficiary[];
  beneficiaryReturns: { id: number; employee_no: string; ending: string; amount_minor: number }[];
}) {
  const path = `/payroll/settlements/${settlement.id}`;
  const title = `${label} ${settlement.kind === 'return' ? 'return' : 'payment'}`;
  const form = useForm({ settled_on: today, bank_reference: '', evidence_reference: '', statement_id: '', confirmed: false,
    idempotency_key: generateUUID(), return_mode: 'remaining', amounts: {} as Record<number, string> });
  const allocations = settlement.bank_file_id
    ? returnableBeneficiaries.map(row => ({ id: row.id, name: `${row.employee_no} · account ending in ${row.ending}`, available: row.remaining_minor }))
    : lines.filter(line => line.returnable_minor > 0).map(line => ({ id: line.run.id, name: line.run.period_start.slice(0, 7), available: line.returnable_minor }));
  const hasPartialAmounts = allocations.some(row => form.data.amounts[row.id]?.trim());

  return <AppLayout>
    <Head title={title} />
    <Title title={title} sub={settlement.settled_on}
      actions={<Link className="btn btn-secondary" href="/payroll/settlements">Payroll settlements</Link>} />
    <Card title="Bank evidence">
      <StatusBadge value={settlement.status} />
      <dl className="workflow-facts">
        <dt>Amount</dt><dd><Money amount={settlement.amount_minor} currency="NGN" /></dd>
        {returns && <><dt>Remaining eligible for return</dt><dd><Money amount={remainingReturnMinor} currency="NGN" /></dd></>}
        <dt>Bank</dt><dd>{settlement.bank.name}</dd>
        <dt>Recipient</dt><dd>{settlement.recipient}</dd>
        <dt>Bank reference</dt><dd>{settlement.bank_reference}</dd>
        <dt>Evidence reference</dt><dd>{settlement.evidence_reference}</dd>
        {settlement.statement_id && <><dt>Statement movement</dt><dd>#{settlement.statement_id}</dd></>}
        {settlement.journal_entry_id && <><dt>Posted journal</dt><dd>#{settlement.journal_entry_id}</dd></>}
        {canViewBankFile && settlement.bank_file_id && <><dt>Approved bank file</dt><dd>
          <Link href={`/payroll/bank-files/${settlement.bank_file_id}`}>Payroll bank file #{settlement.bank_file_id}</Link>
        </dd></>}
      </dl>
      {settlement.returned_settlement_id && <Link href={`/payroll/settlements/${settlement.returned_settlement_id}`}>Open original payment</Link>}
      {settlement.review_note && <p>{settlement.review_note}</p>}
    </Card>
    <Card title="Payroll allocations">
      {lines.map(line => <section className="workflow-row" key={line.id}>
        <Link href={`/payroll/runs/${line.run.id}`}>{line.run.period_start.slice(0, 7)}</Link>
        <dl className="workflow-facts">
          <dt>Allocated amount</dt><dd><Money amount={line.amount_minor} currency="NGN" /></dd>
          <dt>Previous liability balance</dt><dd><Money amount={line.balance_before_minor} currency="NGN" /></dd>
          <dt>Reviewed remaining balance</dt><dd><Money amount={line.balance_before_minor + (settlement.kind === 'return' ? line.amount_minor : -line.amount_minor)} currency="NGN" /></dd>
        </dl>
      </section>)}
    </Card>
    {beneficiaryReturns.length > 0 && <Card title="Returned beneficiaries">
      {beneficiaryReturns.map(row => <div className="workflow-row" key={row.id}>
        {row.employee_no} · account ending in {row.ending} · <Money amount={row.amount_minor} currency="NGN" />
      </div>)}
    </Card>}
    {canReview && <Card title="Independent settlement review">
      {!canApprove && <p>Approval requires the applicable bank reconciliation and payroll bank file permissions.</p>}
      <WorkflowDecision url={path + '/review'} label="Record settlement decision" approveLabel="Approve and post bank movement" allowApproval={canApprove} />
    </Card>}
    {canReturn && <Card>
      <details className="workflow-section" open={Object.keys(form.errors).length ? true : undefined}>
        <summary>Record a bank return</summary>
        <form className="workflow-form" onSubmit={event => {
          event.preventDefault();
          form.transform(({ amounts, ...data }) => {
            if (data.return_mode !== 'partial') return data;
            const entries = allocations.filter(row => amounts[row.id]?.trim());
            return settlement.bank_file_id ? { ...data, beneficiary_allocations: entries.map(row => ({ payroll_line_id: row.id, amount: amounts[row.id] })) }
              : { ...data, allocations: entries.map(row => ({ payroll_run_id: row.id, amount: amounts[row.id] })) };
          });
          form.post(path + '/return', { onSuccess: () => form.reset() });
        }}>
          <ErrorSummary errors={form.errors} />
          <label>Return amount<select value={form.data.return_mode} onChange={event => form.setData(data => ({ ...data, return_mode: event.target.value, confirmed: false }))}>
            <option value="remaining">Return the full remaining transfer</option>
            {allocations.length > 0 && <option value="partial">Return part of the transfer</option>}
          </select></label>
          {form.data.return_mode === 'partial' && <fieldset className="workflow-section">
            <legend>{settlement.bank_file_id ? 'Returned beneficiaries' : 'Returned payroll months'}</legend>
            <div className="workflow-grid">{allocations.map(row => <label key={row.id}>
              {row.name} · up to <Money amount={row.available} currency="NGN" />
              <input aria-label={`Returned amount for ${row.name}`} inputMode="decimal" pattern="[0-9]{1,14}(\.[0-9]{1,2})?"
                value={form.data.amounts[row.id] ?? ''} onChange={event => form.setData(data => ({ ...data,
                  confirmed: false, amounts: { ...data.amounts, [row.id]: event.target.value } }))} />
            </label>)}</div>
          </fieldset>}
          <PayrollBankEvidence value={form.data} today={today} statements={statements} onChange={changes => form.setData(data => ({ ...data, ...changes, confirmed: false }))} />
          <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
            I verified the matching credit from the bank.</label>
          <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing || (form.data.return_mode === 'partial' && !hasPartialAmounts)}>
            Submit bank return for review</button>
        </form>
      </details>
    </Card>}
    {!!returns?.data.length && <Card title="Bank return history">
      {returns.data.map(item => <div className="workflow-row workflow-actions" key={item.id}>
        <Link href={`/payroll/settlements/${item.id}`}>Return #{item.id} · {item.settled_on}</Link>
        <Money amount={item.amount_minor} currency="NGN" /><StatusBadge value={item.status} />
      </div>)}
      <Pagination p={returns} />
    </Card>}
  </AppLayout>;
}
