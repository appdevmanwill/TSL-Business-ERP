import React from "react";
import { Head, Link, useForm } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, ErrorSummary, Money, Pagination, Title } from "@/Components/UI";
import { PageList } from "@/types";
import "../../../css/business-workflows.css";

const controlLabels = {
  asset: "Deferred tax asset", liability: "Deferred tax liability", expense: "Deferred tax expense",
  oci: "Other comprehensive income (equity)", equity: "Direct equity",
};
type Control = keyof typeof controlLabels;
const controls = Object.keys(controlLabels) as Control[];
const attributions = { expense: "Profit or loss", oci: "Other comprehensive income", equity: "Direct equity" };
type Attribution = keyof typeof attributions;
const kinds = { asset: "Asset", liability: "Liability", loss: "Unused tax loss", credit: "Unused tax credit" };
type Kind = keyof typeof kinds;
type Account = { id: number; code: string; name: string; subtype: string; type: string; active: boolean };
type Mapping = `${Control}_account_id`;
type Item = {
  code: string; description: string; authority: string; kind: Kind; attribution: Attribution;
  source_account_id: number | null; source_offset_account_id: number | null;
  book_minor: number; tax_basis_minor: number; rate_percent: string; difference_minor: number;
  recognized_basis_minor: number; asset_minor: number; liability_minor: number; unrecognized_minor: number;
  basis_reference: string; recognition_reference: string | null; exception: boolean;
};
type Detail = Record<Mapping, number | null> & {
  id: number; status: "pending" | "posted" | "declined"; reported_on: string; currency: string; reference: string;
  prior_review_id: number | null; journal_number: string | null; items: Item[]; review_reference: string | null;
  basis: {
    target: Record<Attribution, { asset: number; liability: number; unrecognized: number }>;
    lines: { account_id: number; debit_minor: number; credit_minor: number }[];
  };
};
type Row = {
  code: string; description: string; authority: string; kind: Kind; attribution: Attribution;
  source_account_id: string; source_offset_account_id: string; carrying_amount: string; tax_basis: string;
  rate_percent: string; recognized_amount: string; basis_reference: string; recognition_reference: string; exception: boolean;
};
const blank: Row = {
  code: "", description: "", authority: "", kind: "asset", attribution: "expense",
  source_account_id: "", source_offset_account_id: "", carrying_amount: "", tax_basis: "", rate_percent: "",
  recognized_amount: "", basis_reference: "", recognition_reference: "", exception: false,
};

function decimal(amount: number): string {
  const digits = Math.abs(amount).toString().padStart(3, "0");
  return `${amount < 0 ? "-" : ""}${digits.slice(0, -2)}.${digits.slice(-2)}`;
}

function Prepare({ accounts, prior, today, currency }: { accounts: Account[]; prior: Detail | null; today: string; currency: string }) {
  const form = useForm({
    reported_on: today, reference: "", confirmed: false,
    asset_account_id: String(prior?.asset_account_id ?? ""), liability_account_id: String(prior?.liability_account_id ?? ""),
    expense_account_id: String(prior?.expense_account_id ?? ""), oci_account_id: String(prior?.oci_account_id ?? ""),
    equity_account_id: String(prior?.equity_account_id ?? ""),
    items: prior?.items.map((item): Row => ({
      code: item.code, description: item.description, authority: item.authority, kind: item.kind, attribution: item.attribution,
      source_account_id: String(item.source_account_id ?? ""), source_offset_account_id: String(item.source_offset_account_id ?? ""),
      carrying_amount: item.source_account_id ? "" : decimal(item.book_minor), tax_basis: decimal(item.tax_basis_minor),
      rate_percent: item.rate_percent, recognized_amount: item.difference_minor < 0 || item.exception ? decimal(item.recognized_basis_minor) : "",
      basis_reference: item.basis_reference, recognition_reference: item.recognition_reference ?? "", exception: item.exception,
    })) ?? [{ ...blank }],
  });
  const update = (index: number, change: Partial<Row>) =>
    form.setData("items", form.data.items.map((row, i) => i === index ? { ...row, ...change } : row));
  return <Card title="Prepare deferred tax schedule">
    <form className="workflow-form" onSubmit={(event) => { event.preventDefault(); form.post("/tax/deferred"); }}>
      <ErrorSummary errors={form.errors} />
      <div className="workflow-grid">
        <label>Reporting date<input required type="date" min={prior?.reported_on} max={today} value={form.data.reported_on}
          onChange={(event) => form.setData("reported_on", event.target.value)} /></label>
        <label>Schedule workpaper reference<input required minLength={8} maxLength={500} value={form.data.reference}
          onChange={(event) => form.setData("reference", event.target.value)} /></label>
      </div>
      <details>
        <summary>Deferred tax account mappings</summary>
        <p>Use dedicated accounts in <Link href="/accounting">Accounting</Link>. Retain the mappings from the previous schedule.</p>
        <div className="workflow-grid">{controls.map((kind) => {
          const field: Mapping = `${kind}_account_id`;
          const choices = accounts.filter((account) => account.subtype === `deferred_tax_${kind}` && account.active);
          return <div key={kind}><label htmlFor={field}>{controlLabels[kind]}</label>
            <select id={field} value={form.data[field]} disabled={!!prior?.[field]}
              onChange={(event) => form.setData(field, event.target.value)}>
              <option value="">Choose if applicable</option>
              {choices.map((account) => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}
            </select>
          </div>;
        })}</div>
      </details>
      {form.data.items.map((item, index) => {
        const linked = item.kind === "asset" || item.kind === "liability";
        const fixed = index < (prior?.items.length ?? 0);
        const sourceAccounts = accounts.filter((account) => account.type === item.kind && !account.subtype?.startsWith("deferred_tax_"));
        return <div className="workflow-row" key={index}>
          <h3>{item.code || "New schedule item"}</h3>
          <div className="workflow-grid">
            <label>Item code<input required maxLength={32} pattern="[a-zA-Z0-9][a-zA-Z0-9_-]{0,31}" readOnly={fixed}
              value={item.code} onChange={(event) => update(index, { code: event.target.value })} /></label>
            <label>Description<input required maxLength={160} value={item.description}
              onChange={(event) => update(index, { description: event.target.value })} /></label>
            <label>Tax authority<input required minLength={2} maxLength={100} readOnly={fixed} value={item.authority}
              onChange={(event) => update(index, { authority: event.target.value })} /></label>
            <div><label htmlFor={`deferred-kind-${index}`}>Item type</label>
              <select id={`deferred-kind-${index}`} value={item.kind} disabled={fixed}
                onChange={(event) => update(index, { kind: event.target.value as Kind, source_account_id: "", source_offset_account_id: "", carrying_amount: "" })}>
                {Object.entries(kinds).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
              </select></div>
            <div><label htmlFor={`deferred-attribution-${index}`}>Recognise movement in</label>
              <select id={`deferred-attribution-${index}`} value={item.attribution} disabled={fixed}
                onChange={(event) => update(index, { attribution: event.target.value as Attribution })}>
                {Object.entries(attributions).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
              </select></div>
            {linked && <>
              <div><label htmlFor={`deferred-source-${index}`}>Source ledger account</label>
                <select id={`deferred-source-${index}`} value={item.source_account_id}
                  onChange={(event) => update(index, { source_account_id: event.target.value, source_offset_account_id: "", carrying_amount: "" })}>
                  <option value="">Enter reviewed carrying amount</option>
                  {sourceAccounts.map((account) => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}
                </select></div>
              {item.source_account_id ? <div><label htmlFor={`deferred-offset-${index}`}>Contra ledger account</label>
                <select id={`deferred-offset-${index}`} value={item.source_offset_account_id}
                  onChange={(event) => update(index, { source_offset_account_id: event.target.value })}>
                  <option value="">None</option>
                  {sourceAccounts.filter((account) => String(account.id) !== item.source_account_id)
                    .map((account) => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}
                </select></div> : <label>Reviewed carrying amount ({currency})<input required inputMode="decimal" value={item.carrying_amount}
                  onChange={(event) => update(index, { carrying_amount: event.target.value })} /></label>}
            </>}
            <label>{linked ? "Tax basis" : "Unused amount"} ({currency})<input required inputMode="decimal" value={item.tax_basis}
              onChange={(event) => update(index, { tax_basis: event.target.value })} /></label>
            {item.kind !== "credit" && <label>Applicable rate (%)<input required inputMode="decimal" value={item.rate_percent}
              onChange={(event) => update(index, { rate_percent: event.target.value })} /></label>}
            <label>Recognisable deductible amount ({currency})<input inputMode="decimal" value={item.recognized_amount}
              onChange={(event) => update(index, { recognized_amount: event.target.value })} /></label>
            <label>Tax basis and rate evidence<input required minLength={8} maxLength={500} value={item.basis_reference}
              onChange={(event) => update(index, { basis_reference: event.target.value })} /></label>
            <label>Recoverability or exception evidence<input maxLength={500} value={item.recognition_reference}
              onChange={(event) => update(index, { recognition_reference: event.target.value })} /></label>
          </div>
          <label><span><input type="checkbox" checked={item.exception}
            onChange={(event) => update(index, { exception: event.target.checked, recognized_amount: event.target.checked ? "0" : "" })} />
            {" "}A documented recognition exception applies</span></label>
          {!fixed && form.data.items.length > 1 && <button type="button" className="btn btn-secondary"
            onClick={() => form.setData("items", form.data.items.filter((_, i) => i !== index))}>Remove item</button>}
        </div>;
      })}
      <div><button type="button" className="btn btn-secondary" disabled={form.data.items.length >= 100}
        onClick={() => form.setData("items", [...form.data.items, { ...blank }])}>Add item</button></div>
      <p>Enter the recoverable deductible amount or zero with evidence. Leave it blank for a fully taxable difference. Record prior items at zero when they reverse.</p>
      <label><span><input type="checkbox" required checked={form.data.confirmed}
        onChange={(event) => form.setData("confirmed", event.target.checked)} />
        {" "}I checked the carrying values, tax bases, enacted rates, recoverability and presentation.</span></label>
      <div><button className="btn btn-primary" disabled={form.processing}>Submit deferred tax schedule</button></div>
    </form>
  </Card>;
}

function Review({ id }: { id: number }) {
  const form = useForm({ decision: "approve", review_reference: "", confirmed: false });
  return <form className="workflow-form" onSubmit={(event) => { event.preventDefault(); form.post(`/tax/deferred/${id}/review`); }}>
    <ErrorSummary errors={form.errors} />
    <div><label htmlFor="deferred-decision">Review decision</label>
      <select id="deferred-decision" value={form.data.decision} onChange={(event) => form.setData("decision", event.target.value)}>
        <option value="approve">Approve the deferred tax movement</option><option value="decline">Decline schedule</option>
      </select></div>
    <label>Deferred tax review reference<input required minLength={8} maxLength={500} value={form.data.review_reference}
      onChange={(event) => form.setData("review_reference", event.target.value)} /></label>
    <label><span><input type="checkbox" required checked={form.data.confirmed} onChange={(event) => form.setData("confirmed", event.target.checked)} />
      {" "}I independently checked the schedule and its journal movements.</span></label>
    <div><button className="btn btn-primary" disabled={form.processing}>Record deferred tax decision</button></div>
  </form>;
}

export default function DeferredTax({ currency, today, canPrepare, canReview, pending, selected, prior, accounts, records }: {
  currency: string; today: string; canPrepare: boolean; canReview: boolean; pending: boolean;
  selected: Detail | null; prior: Detail | null; accounts: Account[];
  records: PageList<Pick<Detail, "id" | "reported_on" | "status">>;
}) {
  return <AppLayout>
    <Head title="Deferred tax" />
    <div className="workflow-section">
      <Title title="Deferred tax" sub="Reviewed closing tax balances and journal movements"
        actions={<Link className="btn btn-secondary" href="/tax">Tax workspace</Link>} />
      {selected && <Card title={`Schedule #${selected.id}`}>
        <p>{selected.reported_on} · {selected.status}{selected.journal_number && ` · ${selected.journal_number}`}</p>
        <p>{selected.reference}</p>
        {selected.review_reference && <p>{selected.review_reference}</p>}
        <a className="btn btn-secondary" href={`/tax/deferred/${selected.id}/download`}>Download schedule</a>
        <div className="workflow-grid">{selected.items.map((item) => <div className="workflow-row" key={item.code}>
          <h3>{item.code} · {item.description}</h3>
          <p>{item.authority} · {attributions[item.attribution]} · {Number(item.rate_percent)}%</p>
          <dl className="workflow-facts">
            <dt>Carrying amount</dt><dd><Money amount={item.book_minor} currency={currency} /></dd>
            <dt>{["asset", "liability"].includes(item.kind) ? "Tax basis" : "Unused amount"}</dt><dd><Money amount={item.tax_basis_minor} currency={currency} /></dd>
            <dt>Taxable or deductible difference</dt><dd><Money amount={item.difference_minor} currency={currency} /></dd>
            <dt>Recognised asset</dt><dd><Money amount={item.asset_minor} currency={currency} /></dd>
            <dt>Recognised liability</dt><dd><Money amount={item.liability_minor} currency={currency} /></dd>
            <dt>Unrecognised tax amount</dt><dd><Money amount={item.unrecognized_minor} currency={currency} /></dd>
          </dl>
          <p>{item.basis_reference}</p>
          {item.recognition_reference && <p>{item.recognition_reference}</p>}
        </div>)}</div>
        <h3>Journal movement</h3>
        {selected.basis.lines.length ? <ul>{selected.basis.lines.map((line) => {
          const account = accounts.find((row) => row.id === line.account_id);
          return <li key={line.account_id}>{account ? `${account.code} · ${account.name}` : `Account #${line.account_id}`}
            {" · "}{line.debit_minor ? "Debit" : "Credit"} <Money amount={line.debit_minor || line.credit_minor} currency={currency} /></li>;
        })}</ul> : <p>No journal movement at this date.</p>}
        {canReview && <Review id={selected.id} />}
      </Card>}
      {canPrepare && <Prepare accounts={accounts} prior={prior} today={today} currency={currency} />}
      {pending && !selected && <p>Resolve the pending schedule before preparing another.</p>}
      <Card title="Deferred tax history">
        {!records.data.length && <p>No deferred tax schedules have been prepared.</p>}
        <ul>{records.data.map((row) => <li key={row.id}>
          <Link href={`/tax/deferred/${row.id}`}>{row.reported_on} · Schedule #{row.id} · {row.status}</Link>
        </li>)}</ul>
        <Pagination p={records} />
      </Card>
    </div>
  </AppLayout>;
}
