import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import { Minor, PageList } from '@/types';
import { quantity } from './Shared';
import '../../../css/business-workflows.css';

type Product = { id: number; sku: string; name: string; specific_costing?: boolean };
type Summary = { id: number; product: Product; assessed_on: string; status: string; write_down_minor: Minor; reversal_minor: Minor; serial_number: string | null };
type Assessment = Summary & {
  gross_minor: Minor; quantity_units: number; selling_price_minor: Minor; completion_cost_minor: Minor; selling_cost_minor: Minor;
  prior_allowance_minor: Minor; allowance_minor: Minor; reference: string; review_reference: string | null; journal_id: number | null;
};
const path = '/inventory/accounting/nrv';

function Prepare({ product, currency, start, today }: { product: Product | null; currency: string; start: string | null; today: string }) {
  const form = useForm({ sku: product?.sku ?? '', assessed_on: today, selling_price: '', completion_cost: '0.00', selling_cost: '0.00',
    serial_number: '', reference: '', confirmed: false, idempotency_key: generateUUID() });
  const moneyInputs = { selling_price: 'Estimated selling price', completion_cost: 'Cost to complete', selling_cost: 'Costs necessary to sell' } as const;

  return <Card title="Prepare stock assessment">
    <form className="workflow-form" onSubmit={event => { event.preventDefault(); form.post(path); }}>
      <ErrorSummary errors={form.errors} />
      <p>Enter the estimates per stock unit in {currency}. For individual costing, assess the selected serial.</p>
      <div className="workflow-grid">
        <label>Stock SKU<input value={form.data.sku} required maxLength={80}
          onChange={event => form.setData(data => ({ ...data, sku: event.target.value, serial_number: '', confirmed: false }))} /></label>
        <label>Serial for individual costing<input maxLength={120} required={product?.specific_costing && form.data.sku === product.sku}
          value={form.data.serial_number} onChange={event => form.setData(data => ({ ...data, serial_number: event.target.value, confirmed: false }))} /></label>
        <label>Assessment date<input type="date" required min={start ?? undefined} max={today} value={form.data.assessed_on}
          onChange={event => form.setData(data => ({ ...data, assessed_on: event.target.value, confirmed: false }))} /></label>
        {(Object.keys(moneyInputs) as (keyof typeof moneyInputs)[]).map(field => <label key={field}>{moneyInputs[field]}
          <input inputMode="decimal" required pattern="[0-9]{1,14}(\.[0-9]{1,2})?" value={form.data[field]}
            onChange={event => form.setData(data => ({ ...data, [field]: event.target.value, confirmed: false }))} /></label>)}
        <label>Valuation evidence reference<input required minLength={8} maxLength={240} value={form.data.reference}
          onChange={event => form.setData(data => ({ ...data, reference: event.target.value, confirmed: false }))} /></label>
      </div>
      <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
        I checked the stock and the evidence for these estimates.</label>
      <button className="btn btn-primary" disabled={form.processing || !form.data.confirmed}>Submit stock assessment for review</button>
    </form>
  </Card>;
}

function Review({ id }: { id: number }) {
  const form = useForm({ decision: 'approve', review_reference: '', confirmed: false });
  return <Card title="Independent valuation review">
    <form className="workflow-form" onSubmit={event => { event.preventDefault(); form.post(`${path}/${id}/review`); }}>
      <ErrorSummary errors={form.errors} />
      <div className="workflow-grid">
        <label>Decision<select value={form.data.decision} onChange={event => form.setData(data => ({ ...data, decision: event.target.value, confirmed: false }))}>
          <option value="approve">Approve valuation</option><option value="decline">Decline valuation</option>
        </select></label>
        <label>Review reference<input required minLength={8} maxLength={500} value={form.data.review_reference}
          onChange={event => form.setData(data => ({ ...data, review_reference: event.target.value, confirmed: false }))} /></label>
      </div>
      <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
        I confirm this valuation decision.</label>
      <button className="btn btn-primary" disabled={form.processing || !form.data.confirmed}>Record valuation decision</button>
    </form>
  </Card>;
}

export default function NetRealisableValue({ history, selected, product, currency, start, today, canPrepare, canReview }: {
  history: PageList<Summary>; selected: Assessment | null; product: Product | null; currency: string; start: string | null; today: string;
  canPrepare: boolean; canReview: boolean;
}) {
  const money = (amount: Minor) => <Money currency={currency} amount={amount} />;
  return <AppLayout>
    <Head title="Inventory net realisable value" />
    <div className="workflow-section">
      <Title title="Net realisable value" actions={<div className="workflow-actions">
        <Link href="/inventory/accounting" className="btn btn-secondary">Stock accounting</Link>
        {selected && <Link href={path} className="btn btn-secondary">Assessment history</Link>}
      </div>} />
      {canPrepare && <Prepare product={product} currency={currency} today={today} start={start} />}
      {!start && <Card><p>Activate stock accounting before preparing an assessment.</p></Card>}
      {selected ? <>
        <Card title={`${selected.product.sku} · ${selected.product.name}`}>
          <p>{selected.assessed_on} <StatusBadge value={selected.status} /></p>
          <dl className="workflow-facts">
            {selected.serial_number && <><dt>Serial number</dt><dd>{selected.serial_number}</dd></>}
            <dt>Valued quantity</dt><dd>{quantity(selected.quantity_units)}</dd>
            <dt>Gross cost</dt><dd>{money(selected.gross_minor)}</dd>
            <dt>Selling price per unit</dt><dd>{money(selected.selling_price_minor)}</dd>
            <dt>Completion cost per unit</dt><dd>{money(selected.completion_cost_minor)}</dd>
            <dt>Selling costs per unit</dt><dd>{money(selected.selling_cost_minor)}</dd>
            <dt>Existing write-down</dt><dd>{money(selected.prior_allowance_minor)}</dd>
            <dt>New write-down expense</dt><dd>{money(selected.write_down_minor)}</dd>
            <dt>Write-down reversal</dt><dd>{money(selected.reversal_minor)}</dd>
            <dt>Net carrying amount after assessment</dt><dd>{money(Number(selected.gross_minor) - Number(selected.allowance_minor))}</dd>
            <dt>Evidence reference</dt><dd>{selected.reference}</dd>
            {selected.review_reference && <><dt>Review reference</dt><dd>{selected.review_reference}</dd></>}
            {selected.journal_id && <><dt>Posted journal</dt><dd>#{selected.journal_id}</dd></>}
          </dl>
        </Card>
        {canReview && <Review key={selected.id} id={selected.id} />}
      </> : <Card title="Assessment history">
        {history.data.length ? <ul>{history.data.map(item => <li className="workflow-row" key={item.id}>
          <Link href={`${path}/${item.id}`}>{item.product.sku} · {item.assessed_on}{item.serial_number && ' · ' + item.serial_number}</Link> <StatusBadge value={item.status} />
          <p>Write-down {money(item.write_down_minor)} · Reversal {money(item.reversal_minor)}</p>
        </li>)}</ul> : <p>No assessments have been submitted.</p>}
        <Pagination p={history} />
      </Card>}
    </div>
  </AppLayout>;
}
