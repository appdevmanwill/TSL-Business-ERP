import React from "react";
import { Link, useForm } from "@inertiajs/react";
import { Card, ErrorSummary, Money } from "@/Components/UI";

type Mapping = "expense" | "cit" | "levy" | "top_up";
type Account = { id: number; code: string; name: string; subtype: string };
type Posting = Record<`${Mapping}_account_id`, number | null> & {
  id: number;
  corrects_id: number | null;
  status: "pending" | "posted" | "declined";
  posting_on: string;
  currency: string;
  exchange_rate: string;
  cit_base_minor: number;
  levy_base_minor: number;
  top_up_base_minor: number;
  journal_number: string | null;
  reference: string;
  review_reference: string | null;
  can_review: boolean;
  can_correct: boolean;
};

export type CurrentTax = {
  today: string;
  currency: string;
  can_prepare: boolean;
  accounts: Account[];
  actions: Posting[];
};

const mappings = {
  expense: { subtype: "current_tax_expense", label: "Current tax expense", category: "Expense, debit" },
  cit: { subtype: "current_cit_payable", label: "Company income tax payable", category: "Liability, credit" },
  levy: { subtype: "development_levy_payable", label: "Development levy payable", category: "Liability, credit" },
  top_up: { subtype: "effective_tax_payable", label: "Effective tax top-up payable", category: "Liability, credit" },
};

function Prepare({ currentTax, calculationId, periodEnd, amounts }: {
  currentTax: CurrentTax; calculationId: number; periodEnd: string; amounts: Record<Mapping, number>;
}) {
  const required = (Object.keys(mappings) as Mapping[]).filter((key) => amounts[key] > 0);
  const choices = (key: Mapping) => currentTax.accounts.filter((account) => account.subtype === mappings[key].subtype);
  const missing = required.filter((key) => choices(key).length === 0);
  const form = useForm({ posting_on: periodEnd, reference: "", confirmed: false, exchange_rate: "",
    expense_account_id: "", cit_account_id: "", levy_account_id: "", top_up_account_id: "" });
  return <form className="workflow-form" onSubmit={(event) => {
    event.preventDefault();
    form.post(`/tax/calculations/${calculationId}/current-tax`, { preserveScroll: true });
  }}>
    <ErrorSummary errors={form.errors} />
    <p>Choose the accounts for the saved calculation. A separate reviewer confirms the accounting entry.</p>
    {missing.length > 0 && <div>
      <p>Create the missing accounts in <Link href="/accounting">Accounting</Link> with these subtypes.</p>
      <ul>{missing.map((key) => <li key={key}>{mappings[key].label} · {mappings[key].category} · <code>{mappings[key].subtype}</code></li>)}</ul>
    </div>}
    <div className="workflow-grid">
      <label>Posting date<input type="date" required min={periodEnd} max={currentTax.today} value={form.data.posting_on}
        onChange={(event) => form.setData("posting_on", event.target.value)} /></label>
      {currentTax.currency !== "NGN" && <label>Reviewed {currentTax.currency} per NGN<input inputMode="decimal" required
        value={form.data.exchange_rate} onChange={(event) => form.setData("exchange_rate", event.target.value)} /></label>}
      {required.map((key) => <div key={key}>
        <label htmlFor={`current-tax-${key}`}>{mappings[key].label}</label>
        <select id={`current-tax-${key}`} required value={form.data[`${key}_account_id`]} onChange={(event) => form.setData(`${key}_account_id`, event.target.value)}>
          <option value="">Choose account</option>
          {choices(key).map((account) => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}
        </select>
      </div>)}
    </div>
    <label>Calculation and accounting reference<input required minLength={8} maxLength={500} value={form.data.reference}
      onChange={(event) => form.setData("reference", event.target.value)} /></label>
    <label><span><input type="checkbox" required checked={form.data.confirmed} onChange={(event) => form.setData("confirmed", event.target.checked)} />
      {" "}I checked the basis period, account mappings and supporting evidence.</span></label>
    <div><button className="btn btn-primary" disabled={form.processing || missing.length > 0}>Submit tax provision</button></div>
  </form>;
}

function Review({ action }: { action: Posting }) {
  const form = useForm({ decision: "approve", review_reference: "", confirmed: false });
  return <form className="workflow-form" onSubmit={(event) => {
    event.preventDefault();
    form.post(`/tax/current-tax/${action.id}/review`, { preserveScroll: true });
  }}>
    <ErrorSummary errors={form.errors} />
    <label>Decision<select value={form.data.decision} onChange={(event) => form.setData("decision", event.target.value)}>
      <option value="approve">Approve accounting entry</option><option value="decline">Decline request</option>
    </select></label>
    <label>Review reference<input required minLength={8} maxLength={500} value={form.data.review_reference}
      onChange={(event) => form.setData("review_reference", event.target.value)} /></label>
    <label><span><input type="checkbox" required checked={form.data.confirmed} onChange={(event) => form.setData("confirmed", event.target.checked)} />
      {" "}I independently checked the tax calculation and proposed accounting entry.</span></label>
    <div><button className="btn btn-primary" disabled={form.processing}>Record tax decision</button></div>
  </form>;
}

function Correction({ action, today }: { action: Posting; today: string }) {
  const form = useForm({ posting_on: today, reference: "", confirmed: false });
  return <details>
    <summary>Request correction</summary>
    <form className="workflow-form" onSubmit={(event) => {
      event.preventDefault();
      form.post(`/tax/current-tax/${action.id}/correct`, { preserveScroll: true });
    }}>
      <ErrorSummary errors={form.errors} />
      <p>An approved correction reverses the journal and retains the original provision in the history.</p>
      <label>Correction date<input type="date" required min={action.posting_on} max={today} value={form.data.posting_on}
        onChange={(event) => form.setData("posting_on", event.target.value)} /></label>
      <label>Correction reason<input required minLength={8} maxLength={500} value={form.data.reference}
        onChange={(event) => form.setData("reference", event.target.value)} /></label>
      <label><span><input type="checkbox" required checked={form.data.confirmed} onChange={(event) => form.setData("confirmed", event.target.checked)} />
        {" "}I checked the reason and accounting date for the correction.</span></label>
      <div><button className="btn btn-secondary" disabled={form.processing}>Submit tax correction</button></div>
    </form>
  </details>;
}

export default function CurrentTaxPosting({ currentTax, calculationId, periodEnd, amounts }: {
  currentTax: CurrentTax; calculationId: number; periodEnd: string; amounts: Record<Mapping, number>;
}) {
  if (!currentTax.can_prepare && currentTax.actions.length === 0) return null;
  return <Card title="Current tax posting">
    {currentTax.can_prepare && <Prepare currentTax={currentTax} calculationId={calculationId} periodEnd={periodEnd} amounts={amounts} />}
    {currentTax.actions.map((action) => <div className="workflow-row" key={action.id}>
      <h3>{action.corrects_id ? "Provision correction" : "Current tax provision"} #{action.id}</h3>
      <p>{action.posting_on} · {action.status === "posted" && !action.journal_number ? "Reviewed at zero" : action.status}
        {action.journal_number && ` · ${action.journal_number}`}</p>
      <dl className="workflow-facts">
        {(["cit", "levy", "top_up"] as const).map((kind) => {
          const account = currentTax.accounts.find((row) => row.id === action[`${kind}_account_id`]);
          return <React.Fragment key={kind}><dt>{mappings[kind].label}{account && ` · ${account.code} ${account.name}`}</dt>
            <dd><Money amount={action[`${kind}_base_minor`]} currency={action.currency} /></dd></React.Fragment>;
        })}
      </dl>
      {action.currency !== "NGN" && <p>Reviewed rate {action.exchange_rate} {action.currency} per NGN</p>}
      {action.expense_account_id && currentTax.accounts.find((row) => row.id === action.expense_account_id) &&
        <p>Expense account {currentTax.accounts.find((row) => row.id === action.expense_account_id)?.name}</p>}
      <p>{action.reference}</p>
      {action.review_reference && <p>{action.review_reference}</p>}
      {action.can_review && <Review action={action} />}
      {action.can_correct && <Correction action={action} today={currentTax.today} />}
    </div>)}
  </Card>;
}
