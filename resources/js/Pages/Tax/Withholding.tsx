import { FormEvent, useState } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, EmptyState, ErrorSummary, Modal, Money, Pagination, Title, generateUUID } from '@/Components/UI';
import { Minor, PageList, SharedProps } from '@/types';
import { WithholdingRule, ratePercent } from '../Payments/WithholdingFields';
import WithholdingRemittanceReturns, { type Remittance } from './WithholdingRemittanceReturns';
import '../../../css/business-workflows.css';
import '../../../css/stacked-tables.css';

type Control = { id: number; name: string; code: string; type: 'asset' | 'liability' };
type Deduction = {
  id: number;
  direction: 'receipt' | 'payment';
  deducted_on: string;
  authority: string;
  currency: string;
  basis_minor: Minor;
  amount_minor: Minor;
  base_amount_minor: Minor;
  evidence_reference: string;
  outstanding_minor: Minor | null;
  remitted_minor: Minor | null;
  remaining_credit?: { minor: Minor; base_minor: Minor } | null;
  rule_snapshot: { code: string; name: string; rate: string };
  allocation: { document: { number: string }; payment: { payment_no: string } };
  remittance: Pick<Remittance, 'id' | 'evidence_reference' | 'remittance_date'> | null;
};
type Rule = WithholdingRule & { account_id: number; policy_reference: string };

export default function Withholding({ today, status, month, rules, deductions, banks, controls, remittances }: {
  today: string;
  status: 'outstanding' | 'remitted' | 'credits' | 'all';
  month?: string | null;
  rules: PageList<Rule>;
  deductions: PageList<Deduction>;
  banks: Pick<Control, 'id' | 'code' | 'name'>[];
  controls: Control[];
  remittances: PageList<Remittance>;
}) {
  const { auth, company } = usePage<SharedProps>().props;
  const base = company?.base_currency || 'NGN';
  const canConfigure = auth.permissions.includes('tax.manage');
  const canRemit = canConfigure && auth.permissions.includes('journals.post');
  const [showRule, setShowRule] = useState(false);
  const [ending, setEnding] = useState<Rule | null>(null);
  const rule = useForm({ direction: 'payment', code: '', name: '', authority: '', account_id: '', rate_percent: '',
    effective_from: today, effective_to: '', policy_reference: '', confirmed: false });
  const end = useForm({ effective_to: '', confirmed: false });
  const remit = useForm({ deductions: [] as number[], date: today, cash_account_id: '', amount: '', exchange_rate: '1',
    evidence_reference: '', confirmed: false, idempotency_key: generateUUID() });
  const selected = deductions.data.filter(row => remit.data.deductions.includes(row.id));
  const first = selected[0];
  const selectionTotal = selected.reduce((sum, row) => sum + BigInt(row.outstanding_minor ?? 0), 0n);
  const select = (row: Deduction, checked: boolean) => remit.setData(data => ({
    ...data,
    deductions: checked ? [...data.deductions, row.id] : data.deductions.filter(id => id !== row.id),
    exchange_rate: selected.length === 0 ? (row.currency === base ? '1' : '') : data.exchange_rate,
    confirmed: false,
  }));
  const recordRemittance = (event: FormEvent) => {
    event.preventDefault();
    if (!first || !remit.data.confirmed) return;
    remit.post('/tax/withholding/remittances', { onSuccess: () => {
      remit.reset();
      remit.setData('idempotency_key', generateUUID());
    } });
  };

  return <AppLayout>
    <Head title="Withholding tax" />
    <Title title="Withholding tax" sub="Review supplier deductions, authority remittances and customer withholding credits."
      actions={<div className="workflow-actions">
        <Link href={month ? `/tax/monthly?month=${month}` : "/tax/monthly"} className="btn btn-secondary">Monthly schedules</Link>
        {auth.permissions.includes('payments.view') && <Link href="/payments" className="btn btn-secondary">Payments</Link>}
        {canConfigure && <button type="button" className="btn btn-primary" onClick={() => setShowRule(true)}>Publish rule</button>}
      </div>} />
    <Card title="Withholding register">
      <div className="workflow-actions">
        {([
          ['outstanding', 'Unremitted supplier deductions'], ['remitted', 'Remitted deductions'],
          ['credits', 'Customer withholding credits'], ['all', 'All entries'],
        ] as const).map(([value, label]) => <Link key={value}
          className={`btn ${status === value ? 'btn-primary' : 'btn-outline'}`}
          href={`/tax/withholding?status=${value}${month ? `&month=${month}` : ''}`} aria-current={status === value ? 'page' : undefined}>{label}</Link>)}
        {month && <Link className="btn btn-secondary" href={`/tax/withholding?status=${status}`}>Clear deduction month {month}</Link>}
      </div>
      {!deductions.data.length ? <EmptyState title="No withholding entries for this view" description="Deductions appear after a reviewed withholding settlement posts." /> : <>
        <div className="table-wrapper withholding-table"><table>
          <thead><tr>{canRemit && status === 'outstanding' && <th>Remit</th>}
            <th>Date</th><th>Document and payment</th><th>Authority and rule</th><th>Basis</th>
            <th>Withholding</th><th>Evidence</th></tr></thead>
          <tbody>{deductions.data.map(row => <tr key={row.id}>
            {canRemit && status === 'outstanding' && <td data-label="Select for remittance"><input type="checkbox"
              aria-label={`Select deduction for ${row.allocation.document.number}`}
              checked={remit.data.deductions.includes(row.id)}
              disabled={!!first && (row.authority !== first.authority || row.currency !== first.currency)}
              onChange={event => select(row, event.target.checked)} /></td>}
            <td data-label="Date">{row.deducted_on}</td>
            <td data-label="Document and payment">{row.allocation.document.number} · {row.allocation.payment.payment_no}</td>
            <td data-label="Authority and rule">{row.authority} · {row.rule_snapshot.code} ({ratePercent(row.rule_snapshot.rate)}%)</td>
            <td data-label="Basis"><Money amount={row.basis_minor} currency={row.currency} /></td>
            <td data-label="Withholding"><Money amount={row.amount_minor} currency={row.currency} />
              {row.outstanding_minor !== null && Number(row.remitted_minor) > 0 && Number(row.outstanding_minor) > 0 &&
                <div><Money amount={row.outstanding_minor} currency={row.currency} /> outstanding</div>}
              {row.remaining_credit && <div>Credit #{row.id} · <Money amount={row.remaining_credit.minor} currency={row.currency} /> unapplied</div>}
              {row.currency !== base && <div className="text-muted"><Money amount={row.base_amount_minor} currency={base} /></div>}</td>
            <td data-label="Evidence">{row.evidence_reference}{row.remittance && <div>Latest remittance {row.remittance.remittance_date} · {row.remittance.evidence_reference}</div>}</td>
          </tr>)}</tbody>
        </table></div>
        <Pagination p={deductions} />
      </>}
      {first && status === 'outstanding' && canRemit && <form className="workflow-form" onSubmit={recordRemittance}>
        <h3>Record completed remittance</h3>
        <p>{first.authority} · {selected.length} deductions · <Money amount={selectionTotal.toString()} currency={first.currency} /></p>
        <ErrorSummary errors={remit.errors} />
        <div className="grid grid-cols-2">
          <label>Remittance date<input type="date" max={today} required value={remit.data.date} onChange={e => remit.setData('date', e.target.value)} /></label>
          <label>Cash or bank account<select required value={remit.data.cash_account_id} onChange={e => remit.setData('cash_account_id', e.target.value)}>
            <option value="">Choose account</option>{banks.map(bank => <option key={bank.id} value={bank.id}>{bank.code} · {bank.name}</option>)}
          </select></label>
          <label>Amount on authority receipt ({first.currency})<input inputMode="decimal" required value={remit.data.amount} onChange={e => remit.setData('amount', e.target.value)} /></label>
          {first.currency !== base && <label>Settlement exchange rate ({base} per {first.currency})<input inputMode="decimal" required
            value={remit.data.exchange_rate} onChange={e => remit.setData('exchange_rate', e.target.value)} /></label>}
          <label>Authority receipt reference<input required maxLength={160} value={remit.data.evidence_reference} onChange={e => remit.setData('evidence_reference', e.target.value)} /></label>
        </div>
        <label className="inline-check"><input type="checkbox" checked={remit.data.confirmed} onChange={e => remit.setData('confirmed', e.target.checked)} />
          I checked the completed remittance and its authority receipt.
        </label>
        <button type="submit" className="btn btn-primary" disabled={remit.processing || !remit.data.confirmed}>Post recorded remittance</button>
      </form>}
    </Card>
    <Card title="Approved withholding rules">
      {rules.data.length ? <>
        <div className="table-wrapper withholding-table"><table>
          <thead><tr><th>Rule</th><th>Direction</th><th>Authority</th><th>Rate</th><th>Validity</th><th>Policy reference</th>{canConfigure && <th>Action</th>}</tr></thead>
          <tbody>{rules.data.map(row => <tr key={row.id}>
            <td data-label="Rule">{row.code} · {row.name}</td><td data-label="Direction">{row.direction === 'payment' ? 'Supplier deduction' : 'Customer credit'}</td>
            <td data-label="Authority">{row.authority}</td><td data-label="Rate">{ratePercent(row.rate)}%</td>
            <td data-label="Validity">{row.effective_from} to {row.effective_to || 'open end'}</td>
            <td data-label="Policy reference">{row.policy_reference}</td>
            {canConfigure && <td><button className="btn btn-outline btn-sm" type="button" onClick={() => {
              end.setData({ effective_to: row.effective_to || today, confirmed: false });
              end.clearErrors();
              setEnding(row);
            }}>End validity</button></td>}
          </tr>)}</tbody>
        </table></div>
        <Pagination p={rules} />
      </> : <EmptyState title="No approved withholding rules" description="Publish the approved policy and map its dedicated tax account before preparing a withholding settlement." />}
    </Card>
    <WithholdingRemittanceReturns remittances={remittances} today={today} banks={banks} />
    <Modal isOpen={showRule} title="Publish withholding rule" onClose={() => !rule.processing && setShowRule(false)}>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        rule.post('/tax/withholding/rules', { onSuccess: () => { rule.reset(); setShowRule(false); } });
      }}>
        <ErrorSummary errors={rule.errors} />
        {!controls.length && <p>Add a dedicated tax asset or liability account in Accounting to publish a withholding rule.</p>}
        <label>Settlement direction<select value={rule.data.direction} onChange={e => rule.setData(data => ({ ...data, direction: e.target.value, account_id: '' }))}>
          <option value="payment">Supplier deduction</option><option value="receipt">Customer withholding credit</option>
        </select></label>
        <label>Tax control account<select required value={rule.data.account_id} onChange={e => rule.setData('account_id', e.target.value)}>
          <option value="">Choose account</option>{controls.filter(item => item.type === (rule.data.direction === 'receipt' ? 'asset' : 'liability'))
            .map(item => <option key={item.id} value={item.id}>{item.code} · {item.name}</option>)}
        </select></label>
        <div className="grid grid-cols-2">
          <label>Rule code<input required maxLength={35} value={rule.data.code} onChange={e => rule.setData('code', e.target.value)} /></label>
          <label>Approved transaction category<input required maxLength={120} value={rule.data.name} onChange={e => rule.setData('name', e.target.value)} /></label>
          <label>Relevant tax authority<input required maxLength={100} value={rule.data.authority} onChange={e => rule.setData('authority', e.target.value)} /></label>
          <label>Approved rate (%)<input required inputMode="decimal" value={rule.data.rate_percent} onChange={e => rule.setData('rate_percent', e.target.value)} /></label>
          <label>Effective from<input required type="date" value={rule.data.effective_from} onChange={e => rule.setData('effective_from', e.target.value)} /></label>
          <label>Effective through<input type="date" min={rule.data.effective_from} value={rule.data.effective_to} onChange={e => rule.setData('effective_to', e.target.value)} /></label>
        </div>
        <label>Policy reference<input required maxLength={240} value={rule.data.policy_reference} onChange={e => rule.setData('policy_reference', e.target.value)} /></label>
        <label className="inline-check"><input type="checkbox" checked={rule.data.confirmed} onChange={e => rule.setData('confirmed', e.target.checked)} />
          I verified the category, rate, authority, effective dates and account.
        </label>
        <div className="modal-footer">
          <button type="button" className="btn btn-secondary" onClick={() => setShowRule(false)}>Cancel</button>
          <button type="submit" className="btn btn-primary" disabled={rule.processing || !rule.data.confirmed}>Publish approved rule</button>
        </div>
      </form>
    </Modal>
    {ending && <Modal isOpen title="End withholding rule validity" onClose={() => !end.processing && setEnding(null)}>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        end.put(`/tax/withholding/rules/${ending.id}/end`, { onSuccess: () => setEnding(null) });
      }}>
        <ErrorSummary errors={end.errors} />
        <p>{ending.code} · {ending.name}</p>
        <label>Last valid date<input required type="date" value={end.data.effective_to} onChange={e => end.setData('effective_to', e.target.value)} /></label>
        <label className="inline-check"><input type="checkbox" checked={end.data.confirmed} onChange={e => end.setData('confirmed', e.target.checked)} />
          I confirm this is the last effective date.
        </label>
        <button type="submit" className="btn btn-primary" disabled={end.processing || !end.data.confirmed}>Save last valid date</button>
      </form>
    </Modal>}
  </AppLayout>;
}
