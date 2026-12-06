import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title, decimalToMinor, generateUUID } from '@/Components/UI';
import WorkflowDecision from '@/Components/WorkflowDecision';
import AppLayout from '@/Layouts/AppLayout';
import type { PageList } from '@/types';

type Pool = { id: number; label: string; balance_minor: number; banks: { id: number; name: string; active: boolean }[] };
type Ledger = { id: number; code: string; name: string };
type Allocation = { bank_account_id: number; target_account_id: string; opening_balance: string; statement_reference: string };
type Cutover = {
  id: number; reference: string; effective_on: string; currency: string; status: string; pool_balance_minor: number;
  retained_balance_minor: number; retained_evidence: string | null; review_note: string | null; canReview: boolean;
  source: Ledger; journal: { entry_no: string } | null;
  allocations: { bank_account_id: number; target_account_id: number; opening_balance_minor: number; statement_reference: string }[];
};
const path = '/banking/ledger-cutovers';
const money = '-?[0-9]{1,14}([.][0-9]{1,2})?';

function Prepare({ pool, destinations, currency, today }: { pool: Pool; destinations: Ledger[]; currency: string; today: string }) {
  const form = useForm({
    effective_on: today, reference: '', retained_balance: '0.00', retained_evidence: '', confirmed: false, idempotency_key: generateUUID(),
    allocations: pool.banks.map(bank => ({ bank_account_id: bank.id, target_account_id: '', opening_balance: '', statement_reference: '' })),
  });
  const change = (patch: Partial<typeof form.data>) => form.setData(data => ({ ...data, ...patch, confirmed: false }));
  const edit = (id: number, patch: Partial<Allocation>) => change({
    allocations: form.data.allocations.map(line => line.bank_account_id === id ? { ...line, ...patch } : line),
  });
  const amounts = [form.data.retained_balance, ...form.data.allocations.map(line => line.opening_balance)].map(decimalToMinor);
  const unallocated = amounts.every(amount => amount !== null)
    ? amounts.reduce<bigint>((balance, amount) => balance - (amount ?? 0n), BigInt(pool.balance_minor)) : null;

  return <form className="workflow-form workflow-section" onSubmit={event => {
    event.preventDefault();
    form.post(`${path}/accounts/${pool.id}`);
  }}>
    <ErrorSummary errors={form.errors} />
    <p>Posted shared balance <strong><Money amount={pool.balance_minor} currency={currency} /></strong></p>
    <div className="workflow-grid">
      <label>Cutover date<input type="date" max={today} required value={form.data.effective_on}
        onChange={event => change({ effective_on: event.target.value })} /></label>
      <label>Cutover reconciliation reference<input required minLength={3} maxLength={160} value={form.data.reference}
        onChange={event => change({ reference: event.target.value })} /></label>
    </div>
    {pool.banks.map((bank, index) => {
      const line = form.data.allocations[index];
      return <fieldset className="workflow-section" key={bank.id}>
        <legend>{bank.name}{bank.active ? '' : ' (inactive)'}</legend>
        <label>Dedicated ledger<select required value={line.target_account_id} onChange={event => edit(bank.id, { target_account_id: event.target.value })}>
          <option value="">Choose an unused ledger</option>
          {destinations.map(ledger => <option key={ledger.id} value={ledger.id} disabled={form.data.allocations.some(other =>
            other.bank_account_id !== bank.id && other.target_account_id === String(ledger.id))}>{ledger.code} · {ledger.name}</option>)}
        </select></label>
        <label>Reconciled opening balance<input required inputMode="decimal" pattern={money} value={line.opening_balance}
          onChange={event => edit(bank.id, { opening_balance: event.target.value })} /></label>
        <label>Bank statement and reconciliation reference<input required minLength={3} maxLength={200} value={line.statement_reference}
          onChange={event => edit(bank.id, { statement_reference: event.target.value })} /></label>
      </fieldset>;
    })}
    <label>Cash retained in the original ledger<input required inputMode="decimal" pattern={money} value={form.data.retained_balance}
      onChange={event => change({ retained_balance: event.target.value })} /></label>
    <label>Retained cash reference<input minLength={3} maxLength={200}
      required={amounts[0] !== null && amounts[0] !== 0n} value={form.data.retained_evidence}
      onChange={event => change({ retained_evidence: event.target.value })} /></label>
    {unallocated !== null && <p>Unallocated difference <Money amount={unallocated.toString()} currency={currency} /></p>}
    <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
      I checked the reconciled balances and references for every profile.</label>
    <button type="submit" className="btn btn-primary" disabled={!form.data.confirmed || unallocated !== 0n || form.processing}>
      Submit cutover for review
    </button>
  </form>;
}

export default function LedgerCutovers({ pools, canPrepare, today, currency, destinations, history, bankNames, ledgerLabels }: {
  pools: Pool[]; canPrepare: boolean; today: string; currency: string; destinations: Ledger[]; history: PageList<Cutover>;
  bankNames: Record<number, string>; ledgerLabels: Record<number, string>;
}) {
  const [selected, setSelected] = useState('');
  const pool = pools.find(candidate => String(candidate.id) === selected);
  return <AppLayout>
    <Head title="Bank ledger cutovers" />
    <Title title="Bank ledger cutovers" sub="Move reconciled company-currency openings from a shared ledger into dedicated ledgers."
      actions={<Link href="/banking" className="btn btn-secondary">Banking</Link>} />
    {canPrepare && pools.length > 0 && <Card title="Prepare a cutover">
      <div className="workflow-form">
        <label>Shared ledger<select value={selected} onChange={event => setSelected(event.target.value)}>
          <option value="">Choose a shared ledger</option>
          {pools.map(item => <option value={item.id} key={item.id}>{item.label}</option>)}
        </select></label>
      </div>
      {pool && (destinations.length < pool.banks.length
        ? <p>Add an unused cash or bank account in the chart of accounts for each bank profile.</p>
        : <Prepare key={pool.id} pool={pool} destinations={destinations} currency={currency} today={today} />)}
    </Card>}
    <Card title="Cutover history">
      {history.data.length === 0 && <p>No bank ledger cutovers recorded.</p>}
      {history.data.map(row => <section className="workflow-row" key={row.id}>
        <div className="workflow-actions"><h3>{row.reference}</h3><StatusBadge value={row.status} /></div>
        <p>{row.source.code} · {row.source.name} · {row.effective_on}</p>
        <dl className="workflow-facts">
          <dt>Shared ledger balance</dt><dd><Money amount={row.pool_balance_minor} currency={row.currency} /></dd>
          <dt>Retained cash</dt><dd><Money amount={row.retained_balance_minor} currency={row.currency} />{row.retained_evidence && ` · ${row.retained_evidence}`}</dd>
          {row.journal && <><dt>Opening journal</dt><dd>{row.journal.entry_no}</dd></>}
        </dl>
        <ul>{row.allocations.map(line => <li key={line.bank_account_id}>
          {bankNames[line.bank_account_id]} · {ledgerLabels[line.target_account_id]} · <Money amount={line.opening_balance_minor} currency={row.currency} />
          <p>{line.statement_reference}</p>
        </li>)}</ul>
        {row.review_note && <p>{row.review_note}</p>}
        {row.canReview && <WorkflowDecision url={`${path}/${row.id}/review`} label="Record cutover decision" approveLabel="Approve cutover and post opening journal" />}
      </section>)}
      <Pagination p={history} />
    </Card>
  </AppLayout>;
}
