import React from "react";
import { Link, useForm } from "@inertiajs/react";
import { Card, ErrorSummary, Money, Pagination } from "@/Components/UI";
import { PageList } from "@/types";

const components = { cit: "Company income tax", levy: "Development levy", top_up: "Effective tax top-up" };
type Component = keyof typeof components;
const parts: Component[] = ["cit", "levy", "top_up"];
type Provision = {
  id: number; posting_on: string; journal_number: string; can_prepare: boolean;
  remaining: Record<Component, { minor: number; base_minor: number }>;
};
type Settlement = Record<`${Component}_minor` | `${Component}_base_minor`, number> & {
  id: number; corrects_id: number | null; current_tax_posting_id: number; kind: "credit" | "cash";
  status: "pending" | "posted" | "declined"; settled_on: string; authority: string; reference: string;
  source_currency: string; functional_currency: string; source_minor: number; source_base_minor: number;
  booked_source_base_minor: number; withholding_entry_id: number | null; journal_number: string | null;
  review_reference: string | null; can_review: boolean; can_correct: boolean;
};
export type TaxSettlements = {
  today: string; currency: string; provisions: Provision[]; history: PageList<Settlement>;
  banks: { id: number; code: string; name: string }[];
};

function Prepare({ data, provision }: { data: TaxSettlements; provision: Provision }) {
  const form = useForm({
    kind: provision.remaining.cit.minor > 0 ? "credit" : "cash", settled_on: data.today, authority: "", reference: "", source_amount: "",
    source_currency: "NGN", cit_amount: "", levy_amount: "", top_up_amount: "", withholding_entry_id: "",
    cash_account_id: "", exchange_rate: data.currency === "NGN" ? "1" : "", confirmed: false,
  });
  const credit = form.data.kind === "credit";
  const amountParts = parts.filter((part) => provision.remaining[part].minor > 0 && (!credit || part === "cit"));
  return <form className="workflow-form" onSubmit={(event) => {
    event.preventDefault();
    form.transform((values) => credit ? { ...values, levy_amount: "", top_up_amount: "", cash_account_id: "", exchange_rate: "" } : values);
    form.post(`/tax/current-tax/${provision.id}/settlements`, { preserveScroll: true, onSuccess: () => form.reset() });
  }}>
    <ErrorSummary errors={form.errors} />
    <div className="workflow-grid">
      <div><label htmlFor={`tax-settlement-kind-${provision.id}`}>Settlement type</label>
        <select id={`tax-settlement-kind-${provision.id}`} value={form.data.kind}
          onChange={(event) => form.setData("kind", event.target.value)}>
          <option value="credit" disabled={provision.remaining.cit.minor <= 0}>Apply customer withholding credit</option>
          <option value="cash">Record a cash or bank payment</option>
        </select>
      </div>
      <label>Settlement date<input type="date" required min={provision.posting_on} max={data.today} value={form.data.settled_on}
        onChange={(event) => form.setData("settled_on", event.target.value)} /></label>
      <label>Tax authority<input required minLength={2} maxLength={100} value={form.data.authority}
        onChange={(event) => form.setData("authority", event.target.value)} /></label>
      <label>Authority settlement reference<input required minLength={3} maxLength={160} value={form.data.reference}
        onChange={(event) => form.setData("reference", event.target.value)} /></label>
      {credit ? <div>
        <label>Withholding credit number<input required type="number" min="1" step="1" value={form.data.withholding_entry_id}
          onChange={(event) => form.setData("withholding_entry_id", event.target.value)} /></label>
        <Link target="_blank" rel="noopener" href="/tax/withholding?status=credits">Look up customer credits</Link>
      </div> : <div>
        <label htmlFor={`tax-settlement-bank-${provision.id}`}>Cash or bank ledger</label>
        <select id={`tax-settlement-bank-${provision.id}`} required value={form.data.cash_account_id}
          onChange={(event) => form.setData("cash_account_id", event.target.value)}>
          <option value="">Choose an account</option>
          {data.banks.map((bank) => <option key={bank.id} value={bank.id}>{bank.code} · {bank.name}</option>)}
        </select>
      </div>}
      <label>{credit ? "Credit currency" : "Payment currency"}<input required maxLength={3} pattern="[A-Z]{3}"
        value={form.data.source_currency} onChange={(event) => {
          const currency = event.target.value.toUpperCase();
          form.setData({ ...form.data, source_currency: currency, exchange_rate: currency === data.currency ? "1" : "" });
        }} /></label>
      <label>{credit ? "Amount applied from credit" : "Amount paid"}<input required inputMode="decimal" value={form.data.source_amount}
        onChange={(event) => form.setData("source_amount", event.target.value)} /></label>
      {!credit && <label>{data.currency} per unit of payment currency<input required inputMode="decimal" value={form.data.exchange_rate}
        onChange={(event) => form.setData("exchange_rate", event.target.value)} /></label>}
      {amountParts.map((part) => <label key={part}>{components[part]} settled (NGN)
        <input inputMode="decimal" value={form.data[`${part}_amount`]}
          onChange={(event) => form.setData(`${part}_amount`, event.target.value)} /></label>)}
    </div>
    <label><span><input type="checkbox" required checked={form.data.confirmed} onChange={(event) => form.setData("confirmed", event.target.checked)} />
      {" "}I checked the taxpayer, assessment, dates and authority evidence for this settlement.</span></label>
    <div><button className="btn btn-primary" disabled={form.processing || amountParts.length === 0}>Submit tax settlement</button></div>
  </form>;
}

function Review({ settlement }: { settlement: Settlement }) {
  const form = useForm({ decision: "approve", review_reference: "", confirmed: false });
  return <form className="workflow-form" onSubmit={(event) => {
    event.preventDefault();
    form.post(`/tax/current-tax-settlements/${settlement.id}/review`, { preserveScroll: true });
  }}>
    <ErrorSummary errors={form.errors} />
    <div><label htmlFor={`tax-settlement-review-${settlement.id}`}>Settlement decision</label>
      <select id={`tax-settlement-review-${settlement.id}`} value={form.data.decision}
        onChange={(event) => form.setData("decision", event.target.value)}>
        <option value="approve">Approve settlement journal</option><option value="decline">Decline request</option>
      </select>
    </div>
    <label>Settlement review reference<input required minLength={8} maxLength={500} value={form.data.review_reference}
      onChange={(event) => form.setData("review_reference", event.target.value)} /></label>
    <label><span><input type="checkbox" required checked={form.data.confirmed} onChange={(event) => form.setData("confirmed", event.target.checked)} />
      {" "}I independently checked the evidence and proposed settlement journal.</span></label>
    <div><button className="btn btn-primary" disabled={form.processing}>Record settlement decision</button></div>
  </form>;
}

function Correction({ settlement, today }: { settlement: Settlement; today: string }) {
  const form = useForm({ settled_on: today, reference: "", confirmed: false });
  return <details>
    <summary>Request settlement correction</summary>
    <form className="workflow-form" onSubmit={(event) => {
      event.preventDefault();
      form.post(`/tax/current-tax-settlements/${settlement.id}/correct`, { preserveScroll: true });
    }}>
      <ErrorSummary errors={form.errors} />
      <label>Settlement correction date<input required type="date" min={settlement.settled_on} max={today} value={form.data.settled_on}
        onChange={(event) => form.setData("settled_on", event.target.value)} /></label>
      <label>Correction evidence or reason<input required minLength={8} maxLength={160} value={form.data.reference}
        onChange={(event) => form.setData("reference", event.target.value)} /></label>
      <label><span><input type="checkbox" required checked={form.data.confirmed} onChange={(event) => form.setData("confirmed", event.target.checked)} />
        {" "}I verified that the original settlement was cancelled or returned.</span></label>
      <div><button className="btn btn-secondary" disabled={form.processing}>Submit settlement correction</button></div>
    </form>
  </details>;
}

export default function CurrentTaxSettlement({ data }: { data: TaxSettlements }) {
  if (!data.provisions.length && !data.history.data.length) return null;
  return <Card title="Tax settlements">
    {data.provisions.map((provision) => <div className="workflow-row" key={provision.id}>
      <h3>Open balances · {provision.journal_number}</h3>
      <dl className="workflow-facts">{parts.map((part) => <React.Fragment key={part}>
        <dt>{components[part]} remaining</dt><dd><Money amount={provision.remaining[part].minor} currency="NGN" />
          {data.currency !== "NGN" && <> · <Money amount={provision.remaining[part].base_minor} currency={data.currency} /></>}</dd>
      </React.Fragment>)}</dl>
      {provision.can_prepare && parts.some((part) => provision.remaining[part].minor > 0) &&
        <Prepare data={data} provision={provision} />}
    </div>)}
    {data.history.data.map((settlement) => {
      const liability = parts.reduce((sum, part) => sum + settlement[`${part}_base_minor`], 0);
      const fx = (settlement.booked_source_base_minor - liability) * (settlement.corrects_id ? -1 : 1);
      const kind = settlement.kind === "credit" ? "Withholding credit" : "Cash or bank payment";
      return <div className="workflow-row" key={settlement.id}>
        <h3>{settlement.corrects_id ? "Settlement correction" : kind} #{settlement.id}</h3>
        <p>{settlement.settled_on} · {settlement.status}{settlement.journal_number && ` · ${settlement.journal_number}`}</p>
        <p>{settlement.authority} · {settlement.reference}{settlement.withholding_entry_id && ` · Credit #${settlement.withholding_entry_id}`}</p>
        <dl className="workflow-facts">
          {parts.filter((part) => settlement[`${part}_minor`] > 0).map((part) => <React.Fragment key={part}>
            <dt>{components[part]}</dt><dd><Money amount={settlement[`${part}_minor`]} currency="NGN" /></dd>
          </React.Fragment>)}
          <dt>Source amount</dt><dd><Money amount={settlement.source_minor} currency={settlement.source_currency} /></dd>
          <dt>Liability carrying amount</dt><dd><Money amount={liability} currency={settlement.functional_currency} /></dd>
          <dt>Source carrying amount</dt><dd><Money amount={settlement.booked_source_base_minor} currency={settlement.functional_currency} /></dd>
          {fx !== 0 && <><dt>{fx < 0 ? "FX gain" : "FX loss"}</dt><dd><Money amount={Math.abs(fx)} currency={settlement.functional_currency} /></dd></>}
        </dl>
        {settlement.review_reference && <p>{settlement.review_reference}</p>}
        {settlement.can_review && <Review settlement={settlement} />}
        {settlement.can_correct && <Correction settlement={settlement} today={data.today} />}
      </div>;
    })}
    <Pagination p={data.history} />
  </Card>;
}
