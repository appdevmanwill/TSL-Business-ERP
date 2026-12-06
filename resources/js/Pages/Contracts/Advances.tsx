import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, EmptyState, ErrorSummary, Money, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import WorkflowDecision from '@/Components/WorkflowDecision';
import type { Minor, PageList } from '@/types';
import '../../../css/business-workflows.css';

type Kind = 'assign' | 'apply' | 'settle' | 'release' | 'reverse';
type Receipt = { id: number; number: string; date: string; remaining_minor: Minor };
type Parent = { id: number; reference: string; kind: Kind; remaining_minor: Minor };
type Invoice = { id: number; number: string | null; issue_date: string; subtotal_minor: Minor; balance_minor: Minor; status: string };
type Review = { id: number; kind: Kind; status: string; posting_on: string; amount_minor: Minor; reference: string; reason: string;
  before_billing: boolean; payment: { payment_no: string }; invoice: { number: string; status: string } | null;
  journal: { entry_no: string } | null; canReview: boolean; canCancel: boolean; review_note: string | null };

function CancelReservation({ url }: { url: string }) {
  const form = useForm({ decision: 'cancel', note: '', confirmed: false });
  return <details>
    <summary>Cancel unused reservation</summary>
    <form className="workflow-form" onSubmit={e => { e.preventDefault(); form.post(url, { preserveScroll: true }); }}>
      <ErrorSummary errors={form.errors} />
      <label>Cancellation reason<textarea required minLength={8} maxLength={500} value={form.data.note}
        onChange={e => form.setData(data => ({ ...data, note: e.target.value, confirmed: false }))} /></label>
      <label><input type="checkbox" checked={form.data.confirmed} onChange={e => form.setData('confirmed', e.target.checked)} /> Return the reservation to the available advance.</label>
      <button className="btn btn-outline" type="submit" disabled={!form.data.confirmed || form.processing}>Cancel reservation</button>
    </form>
  </details>;
}

export default function Advances({ contract, currency, today, kinds, canPrepare, filters, receipts, parents, invoices, reviews }: {
  contract: { id: number; reference: string; agreed_on: string; advance_minor: Minor }; currency: string; today: string;
  kinds: Record<Kind, string>; canPrepare: boolean; filters: Partial<Record<'receipt' | 'invoice' | 'evidence', string>>;
  receipts: Receipt[]; parents: Parent[]; invoices: Invoice[]; reviews: PageList<Review>;
}) {
  const agreement = `/service-contracts/${contract.id}`;
  const path = agreement + '/advances';
  const [search, setSearch] = useState({ receipt: filters.receipt || '', invoice: filters.invoice || '', evidence: filters.evidence || '' });
  const form = useForm({ kind: 'assign' as Kind, payment_id: '', parent_id: '', invoice_id: '', amount: '', posting_on: today,
    reference: '', reason: '', confirmed: false, idempotency_key: generateUUID() });
  const set = (patch: Partial<typeof form.data>) => form.setData(data => ({ ...data, ...patch, confirmed: false }));
  const { kind } = form.data;
  const needsReceipt = kind === 'assign' || kind === 'settle';
  const needsInvoice = kind === 'apply' || kind === 'settle';
  const matchingInvoices = kind === 'settle' ? invoices.filter(row => row.status === 'posted' && Number(row.balance_minor) > 0)
    : invoices.filter(row => row.status !== 'paid');
  const matchingParents = parents.filter(row => kind === 'reverse' ? row.kind !== 'assign' : row.kind === 'assign');
  const selectedInvoice = matchingInvoices.find(row => String(row.id) === form.data.invoice_id);
  const selectedReceipt = receipts.find(row => String(row.id) === form.data.payment_id);
  const selectedParent = matchingParents.find(row => String(row.id) === form.data.parent_id);
  const reservation = selectedInvoice && ['draft', 'approved'].includes(selectedInvoice.status);
  const reviewUrl = (id: number) => `${path}/${id}/review`;

  return <AppLayout>
    <Head title="Customer advances" />
    <Title title="Customer advances" sub={contract.reference} actions={<Link className="btn btn-secondary" href={agreement}>Back to agreement</Link>} />
    <Card title="Assigned advances awaiting application"><Money amount={contract.advance_minor} currency={currency} /></Card>
    {canPrepare && <Card title="Prepare customer advance">
      <details className="workflow-section">
        <summary>Find a receipt, invoice or earlier review</summary>
        <form className="workflow-form" onSubmit={e => { e.preventDefault(); router.get(path, search, { preserveState: true, preserveScroll: true }); }}>
          <div className="workflow-grid">
            <label>Receipt number<input maxLength={100} value={search.receipt} onChange={e => setSearch({ ...search, receipt: e.target.value })} /></label>
            <label>Invoice number<input maxLength={100} value={search.invoice} onChange={e => setSearch({ ...search, invoice: e.target.value })} /></label>
            <label>Advance evidence reference<input maxLength={100} value={search.evidence} onChange={e => setSearch({ ...search, evidence: e.target.value })} /></label>
          </div>
          <button type="submit" className="btn btn-secondary">Find records</button>
        </form>
      </details>
      <form className="workflow-form" onSubmit={e => {
        e.preventDefault();
        form.post(path, { preserveScroll: true, onSuccess: () => { form.reset(); form.setData('idempotency_key', generateUUID()); } });
      }}>
        <ErrorSummary errors={form.errors} />
        <label>Advance action<select value={kind} onChange={e => set({ kind: e.target.value as Kind, payment_id: '', parent_id: '', invoice_id: '', amount: '', posting_on: today })}>
          {Object.entries(kinds).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
        </select></label>
        {needsReceipt ? <label>Posted customer receipt<select required value={form.data.payment_id} onChange={e => set({ payment_id: e.target.value })}>
          <option value="">Choose a receipt</option>{receipts.map(row => <option value={row.id} key={row.id}>{row.number} · {row.date}</option>)}
        </select></label> : <label>Earlier approved advance<select required value={form.data.parent_id} onChange={e => set({ parent_id: e.target.value })}>
          <option value="">Choose an advance review</option>{matchingParents.map(row => <option value={row.id} key={row.id}>{row.reference}</option>)}
        </select></label>}
        {(selectedReceipt || selectedParent) && <p>Available for review <Money amount={(selectedReceipt || selectedParent)!.remaining_minor} currency={currency} /></p>}
        {needsInvoice && <label>Contract invoice<select required value={form.data.invoice_id} onChange={e => {
          const target = matchingInvoices.find(row => String(row.id) === e.target.value);
          set({ invoice_id: e.target.value, posting_on: target && ['draft', 'approved'].includes(target.status) ? target.issue_date : today });
        }}><option value="">Choose an invoice</option>{matchingInvoices.map(row => <option key={row.id} value={row.id}>{row.number || `Draft #${row.id}`} · {row.status}</option>)}
        </select></label>}
        {reservation && <p>Approval reserves the amount. The application journal posts when this invoice posts.</p>}
        <div className="workflow-grid">
          <label>Net consideration ({currency})<input required inputMode="decimal" pattern="[0-9]{1,14}([.][0-9]{1,2})?" value={form.data.amount} onChange={e => set({ amount: e.target.value })} /></label>
          <label>Posting date<input type="date" required min={contract.agreed_on} max={today} value={form.data.posting_on} readOnly={Boolean(reservation)} onChange={e => set({ posting_on: e.target.value })} /></label>
        </div>
        <label>Evidence reference<input required minLength={3} maxLength={160} value={form.data.reference} onChange={e => set({ reference: e.target.value })} /></label>
        <label>Allocation basis or reason<textarea required minLength={12} maxLength={500} value={form.data.reason} onChange={e => set({ reason: e.target.value })} /></label>
        <label><input type="checkbox" checked={form.data.confirmed} onChange={e => form.setData('confirmed', e.target.checked)} /> I verified the receipt, customer and net consideration.</label>
        <button className="btn btn-primary" type="submit" disabled={form.processing || !form.data.confirmed}>Submit advance for review</button>
      </form>
    </Card>}
    <Card title="Advance history">
      {reviews.data.length === 0 && <EmptyState title="No advance reviews yet" description="Requests and decisions for this agreement will appear here." />}
      {reviews.data.map(row => <section className="workflow-row" key={row.id}>
        <h3>{row.reference}</h3>
        <p>{kinds[row.kind]} · {row.posting_on} · <StatusBadge value={row.status} /></p>
        <p>{row.payment.payment_no}{row.invoice ? ` · ${row.invoice.number || 'Saved invoice'}` : ''} · <Money amount={row.amount_minor} currency={currency} /></p>
        <p>{row.reason}</p>
        {row.journal && <p>Application journal {row.journal.entry_no}</p>}
        {row.review_note && <p>{row.review_note}</p>}
        {row.canReview && <WorkflowDecision url={reviewUrl(row.id)} label="Record advance decision"
          approveLabel={row.before_billing ? 'Reserve for this invoice' : 'Approve and post advance'} />}
        {row.canCancel && <CancelReservation url={reviewUrl(row.id)} />}
      </section>)}
      <Pagination p={reviews} />
    </Card>
  </AppLayout>;
}
