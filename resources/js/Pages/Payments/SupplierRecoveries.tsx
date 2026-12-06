import { Head, Link, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, Title } from '@/Components/UI';
import type { Minor, PageList, SharedProps } from '@/types';
import '../../../css/business-workflows.css';
import '../../../css/stacked-tables.css';

export type Recovery = {
  id: number; currency: string; amount_minor: Minor; remaining_minor: Minor; base_remaining_minor: Minor;
  supplier: { name: string }; credit: { id: number; number: string; issue_date: string };
};

export default function SupplierRecoveries({ items, policy, canConfigure, accounts }: {
  items: PageList<Recovery>; policy: { reference: string; outstanding: Minor; ledger: Minor; difference: Minor } | null;
  canConfigure: boolean; accounts: Array<{ id: number; code: string; name: string }>;
}) {
  const base = usePage<SharedProps>().props.company?.base_currency || 'NGN';
  const form = useForm({ account_id: '', reference: '', confirmed: false });
  return <AppLayout>
    <Head title="Supplier recoveries" />
    <Title title="Supplier recoveries" actions={<Link className="btn btn-secondary" href="/payments">Payments</Link>} />
    {policy && <Card title="Ledger reconciliation">
      <dl className="workflow-facts">
        <dt>Outstanding recoveries</dt><dd><Money amount={policy.outstanding} currency={base} /></dd>
        <dt>Posted ledger balance</dt><dd><Money amount={policy.ledger} currency={base} /></dd>
        <dt>Difference</dt><dd><Money amount={policy.difference} currency={base} /></dd>
        <dt>Activation reference</dt><dd>{policy.reference}</dd>
      </dl>
    </Card>}
    {canConfigure && <Card title="Activate the supplier recovery ledger">
      {accounts.length ? <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        form.post('/payments/supplier-recoveries/policy');
      }}>
        <ErrorSummary errors={form.errors} />
        <label>Dedicated asset account<select required value={form.data.account_id} onChange={e => form.setData(data => ({
          ...data, account_id: e.target.value, confirmed: false,
        }))}>
          <option value="">Choose an unused account</option>
          {accounts.map(account => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}
        </select></label>
        <label>Finance approval reference<input required minLength={8} maxLength={160} value={form.data.reference}
          onChange={e => form.setData(data => ({ ...data, reference: e.target.value, confirmed: false }))} /></label>
        <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={e => form.setData('confirmed', e.target.checked)} />
          I approve this account for supplier recoveries.</label>
        <button type="submit" className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Activate recovery ledger</button>
      </form> : <p>Create a dedicated current asset account with a zero opening balance in the chart of accounts.</p>}
    </Card>}
    {!policy && !canConfigure && <p>A Finance owner can activate the supplier recovery ledger.</p>}
    <Card title="Supplier balances">
      {items.data.length ? <>
        <div className="table-wrapper procurement-table"><table>
          <thead><tr><th>Source credit</th><th>Supplier</th><th>Issued</th><th>Original recovery</th><th>Outstanding</th></tr></thead>
          <tbody>{items.data.map(row => <tr key={row.id}>
            <td data-label="Source credit"><Link href={`/payments/supplier-recoveries/${row.id}`}>{row.credit.number}</Link></td>
            <td data-label="Supplier">{row.supplier.name}</td><td data-label="Issued">{row.credit.issue_date}</td>
            <td data-label="Original recovery"><Money amount={row.amount_minor} currency={row.currency} /></td>
            <td data-label="Outstanding"><Money amount={row.remaining_minor} currency={row.currency} /></td>
          </tr>)}</tbody>
        </table></div>
        <Pagination p={items} />
      </> : <p>Excess supplier credits from stock returns appear here after posting.</p>}
    </Card>
  </AppLayout>;
}
