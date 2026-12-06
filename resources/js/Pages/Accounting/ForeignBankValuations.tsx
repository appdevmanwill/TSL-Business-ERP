import { Link, useForm, usePage } from '@inertiajs/react';
import { Card, ErrorSummary, Money, generateUUID } from '@/Components/UI';
import type { SharedProps } from '@/types';

export type BankValuationPlan = {
  date: string;
  currency: string;
  unresolved: number;
  postable: number;
  revision: string;
  rows: {
    bank_id: number;
    name: string;
    currency: string;
    native_minor?: number;
    carrying_minor?: number;
    status: 'matched' | 'needs_posting' | 'blocked';
    message?: string;
    preview?: { rate: string; source: string | null; closing_minor: number; difference_minor: number };
  }[];
};

const statusLabel = {
  matched: 'Matches closing rate',
  needs_posting: 'Adjustment required',
  blocked: 'Review required',
};

export default function ForeignBankValuations({ period, plan, canPost }: { period: number; plan: BankValuationPlan; canPost: boolean }) {
  const { auth } = usePage<SharedProps>().props;
  const form = useForm({ revision: plan.revision, confirmed: false, idempotency_key: generateUUID() });
  if (!plan.rows.length && !plan.unresolved) return null;

  return <Card title="Foreign bank closing valuations" subtitle={plan.date}>
    {plan.rows.length === 0 && <p>Foreign bank balances need review before the period can be locked.</p>}
    {plan.rows.map(bank => <section className="workflow-row" key={bank.bank_id}>
      <div className="workflow-actions">
        <h3>{bank.name}</h3>
        <span className={`badge ${bank.status === 'matched' ? 'badge-success' : 'badge-warning'}`}>{statusLabel[bank.status]}</span>
      </div>
      <dl className="workflow-facts">
        {bank.native_minor != null && <><dt>Bank currency balance</dt><dd><Money amount={bank.native_minor} currency={bank.currency} /></dd></>}
        {bank.carrying_minor != null && <><dt>Posted carrying value</dt><dd><Money amount={bank.carrying_minor} currency={plan.currency} /></dd></>}
        {bank.preview && <>
          <dt>Closing rate</dt><dd>{bank.preview.rate} {plan.currency}/{bank.currency}{bank.preview.source && ` · ${bank.preview.source}`}</dd>
          <dt>Closing value</dt><dd><Money amount={bank.preview.closing_minor} currency={plan.currency} /></dd>
          <dt>Adjustment</dt><dd><Money amount={bank.preview.difference_minor} currency={plan.currency} /></dd>
        </>}
      </dl>
      {bank.message && <p>{bank.message}</p>}
      {auth.permissions.includes('banking.view') && <Link href={`/banking?bank_account=${bank.bank_id}&period_end=${plan.date}`}>Open bank account</Link>}
    </section>)}
    {canPost && plan.postable > 0 && <form className="workflow-form" onSubmit={event => {
      event.preventDefault();
      form.post(`/accounting/close/${period}/foreign-bank-valuations`, { preserveScroll: true });
    }}>
      <ErrorSummary errors={form.errors} />
      <label className="inline-check"><input type="checkbox" checked={form.data.confirmed}
        onChange={event => form.setData('confirmed', event.target.checked)} />
        I checked the dated closing rates and the adjustments to post.
      </label>
      <button type="submit" className="btn btn-primary" disabled={form.processing || !form.data.confirmed}>
        Post reviewed bank valuations
      </button>
    </form>}
  </Card>;
}
