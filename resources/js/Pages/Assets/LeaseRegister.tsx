import React, { useState } from "react";
import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, ErrorSummary, Money, Pagination, Title } from "@/Components/UI";
import type { PageList, SharedProps } from "@/types";
import "../../../css/business-workflows.css";

export type Lease = {
  id: number; name: string; category: "office" | "colocation"; status: "pending" | "active" | "declined"; currency: string;
  reference: string; assessment: string; discount_basis: string; discount_percent: string; interest_cash_class: string;
  commences_on: string; expires_on: string; accrued_through: string | null; review_reference: string | null;
  recognition_journal_id: number | null; initial_liability_minor: number; initial_adjustment_minor: number;
  rou_cost_minor: number; accrued_interest_minor: number; depreciation_minor: number; paid_minor: number;
};
type Role = "rou_account_id" | "contra_account_id" | "liability_account_id" | "interest_account_id" | "depreciation_account_id" | "clearing_account_id";
type Account = { id: number; name: string; code: string; type: string; subtype: string; normal_balance: string };
type Due = { due_on: string; amount: string };
type Props = {
  leases: PageList<Lease>; suppliers: { id: number; name: string }[]; accounts: Account[]; canPrepare: boolean;
  accountRoles: Record<Role, [string, string, string, string]>;
  openingEvidence: { id: number; account_id: number; debit_minor: number; credit_minor: number; entry_no: string; entry_date: string; description: string }[];
  filter: { source?: string };
};

export default function LeaseRegister({ leases, suppliers, accounts, canPrepare, accountRoles, openingEvidence, filter }: Props) {
  const { company } = usePage<SharedProps>().props;
  const currency = company?.base_currency || "NGN";
  const today = company?.today || new Date().toISOString().slice(0, 10);
  const [source, setSource] = useState(filter.source || "");
  const [batch, setBatch] = useState("");
  const [batchError, setBatchError] = useState("");
  const form = useForm({
    supplier_id: "", name: "", category: "office", reference: "", assessment: "", discount_basis: "",
    discount_percent: "", interest_cash_class: "financing", commences_on: today, expires_on: "",
    rou_account_id: "", contra_account_id: "", liability_account_id: "", interest_account_id: "", depreciation_account_id: "",
    clearing_account_id: "", payments: [{ due_on: "", amount: "" }] as Due[], opening_lines: [] as number[], eligibility_confirmed: false,
  });
  const options = (subtype: string, type: string, normal: string) =>
    accounts.filter((item) => item.subtype === subtype && item.type === type && item.normal_balance === normal);
  const roles = Object.entries(accountRoles) as [Role, [string, string, string, string]][];
  const ready = roles.filter(([key]) => key !== "clearing_account_id").every(([, [subtype, type, normal]]) =>
    options(subtype, type, normal).length > 0,
  );
  const allowedEvidence = openingEvidence.filter((item) => item.account_id === Number(form.data.clearing_account_id));
  function readBatch() {
    const lines = batch.trim().split(/\r?\n/).map((line) => line.split(/[,;\t]/).map((cell) => cell.trim()));
    if (lines.length > 360 || lines.some((cells) => cells.length !== 2 || !/^\d{4}-\d{2}-\d{2}$/.test(cells[0]) || !/^\d+(?:\.\d{1,2})?$/.test(cells[1]))) {
      setBatchError("Enter up to 360 lines, each with a date in YYYY-MM-DD and a decimal amount.");
      return;
    }
    setBatchError("");
    form.setData("payments", lines.map(([due_on, amount]) => ({ due_on, amount })));
  }
  return (
    <AppLayout>
      <Head title="Lease register" />
      <div className="workflow-section">
        <Title title="Office and colocation leases" sub={"Lease accounting in " + currency}
          actions={<Link className="btn btn-secondary" href="/assets">Back to assets</Link>} />
        {canPrepare && (
          <Card title="Prepare a lease">
            <form className="workflow-form" onSubmit={(event) => {
              event.preventDefault();
              form.transform((data) => ({ ...data, clearing_account_id: data.clearing_account_id || null }));
              form.post("/assets/leases");
            }}>
              <ErrorSummary errors={form.errors} />
              <div className="workflow-grid">
                <label>Lease name<input required maxLength={150} value={form.data.name} onChange={(event) => form.setData("name", event.target.value)} /></label>
                <div><label htmlFor="lease-category">Category</label>
                  <select id="lease-category" value={form.data.category} onChange={(event) => form.setData("category", event.target.value)}>
                    <option value="office">Office</option><option value="colocation">Colocation</option>
                  </select>
                </div>
                <div><label htmlFor="lease-supplier">Supplier</label>
                  <select id="lease-supplier" required value={form.data.supplier_id} onChange={(event) => form.setData("supplier_id", event.target.value)}>
                    <option value="">Choose supplier</option>
                    {suppliers.map((party) => <option key={party.id} value={party.id}>{party.name}</option>)}
                  </select>
                </div>
                <label>Signed contract reference<input required minLength={3} maxLength={160} value={form.data.reference}
                  onChange={(event) => form.setData("reference", event.target.value)} /></label>
                <label>Commencement date<input required type="date" value={form.data.commences_on} onChange={(event) => form.setData("commences_on", event.target.value)} /></label>
                <label>Expiry date<input required type="date" min={form.data.commences_on} value={form.data.expires_on}
                  onChange={(event) => form.setData("expires_on", event.target.value)} /></label>
                <label>Effective annual discount rate (%)<input required type="number" min="0" max="100" step="0.000001" value={form.data.discount_percent}
                  onChange={(event) => form.setData("discount_percent", event.target.value)} /></label>
                <div><label htmlFor="lease-interest-cash">Company cash-flow classification for interest paid</label>
                  <select id="lease-interest-cash" value={form.data.interest_cash_class} onChange={(event) => form.setData("interest_cash_class", event.target.value)}>
                    <option value="financing">Financing</option><option value="operating">Operating</option>
                  </select>
                </div>
              </div>
              <label>Discount basis reference<input required minLength={8} maxLength={255} value={form.data.discount_basis}
                onChange={(event) => form.setData("discount_basis", event.target.value)} /></label>
              <label>Finance recognition assessment<textarea required minLength={16} maxLength={2000} value={form.data.assessment}
                onChange={(event) => form.setData("assessment", event.target.value)} /></label>
              {!ready && <p role="status">Add the required account types in the <Link href="/accounting">Chart of Accounts</Link>.</p>}
              <div className="workflow-grid">
                {roles.map(([key, [subtype, type, normal, label]]) => (
                  <div key={key}>
                    <label htmlFor={key}>{label}{key === "clearing_account_id" ? " (optional)" : ""}</label>
                    <select id={key} required={key !== "clearing_account_id"} value={form.data[key]} onChange={(event) => {
                      form.setData({ ...form.data, [key]: event.target.value, opening_lines: key === "clearing_account_id" ? [] : form.data.opening_lines });
                    }}>
                      <option value="">Choose account</option>
                      {options(subtype, type, normal).map((account) => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}
                    </select>
                    {!options(subtype, type, normal).length && <small>Subtype <code>{subtype}</code>, {type} with normal {normal} balance.</small>}
                  </div>
                ))}
              </div>
              {!!form.data.clearing_account_id && (
                <fieldset className="workflow-form">
                  <legend>Posted commencement evidence</legend>
                  <p>Select the posted clearing lines for eligible prepayments, direct costs, restoration items or incentives.</p>
                  <label>Find by journal number or description<input type="search" maxLength={60} value={source} onChange={(event) => setSource(event.target.value)} /></label>
                  <div><button type="button" className="btn btn-secondary" onClick={() => router.get("/assets/leases", { source: source || undefined }, { preserveState: true, preserveScroll: true })}>Find clearing journals</button></div>
                  {allowedEvidence.map((item) => <label key={item.id}>
                    <input type="checkbox" checked={form.data.opening_lines.includes(item.id)} onChange={(event) => form.setData("opening_lines", event.target.checked
                      ? [...form.data.opening_lines, item.id] : form.data.opening_lines.filter((id) => id !== item.id))} />
                    <span>{item.entry_no} · {item.entry_date} · {item.description} · <Money amount={item.debit_minor - item.credit_minor} currency={currency} /></span>
                  </label>)}
                  <p>{form.data.opening_lines.length} clearing lines selected</p>
                </fieldset>
              )}
              <fieldset className="workflow-form">
                <legend>Unpaid contracted instalments</legend>
                <p>Enter scheduled lease amounts due after commencement, after the applicable fixed incentives. Use the opening evidence for amounts already recorded by commencement.</p>
                <details>
                  <summary>Paste a dated schedule</summary>
                  <label>Schedule rows<textarea value={batch} onChange={(event) => setBatch(event.target.value)} placeholder="2026-12-01, 150000.00" /></label>
                  {batchError && <p role="alert">{batchError}</p>}
                  <button type="button" className="btn btn-secondary" onClick={readBatch}>Load schedule rows</button>
                </details>
                {form.data.payments.map((payment, i) => (
                  <div className="workflow-grid workflow-row" key={i}>
                    <label>Payment {i + 1} due date<input type="date" required min={form.data.commences_on} max={form.data.expires_on || undefined} value={payment.due_on}
                      onChange={(event) => form.setData("payments", form.data.payments.map((row, index) => index === i ? { ...row, due_on: event.target.value } : row))} /></label>
                    <label>Payment {i + 1} amount ({currency})<input type="number" step="0.01" min="0.01" required value={payment.amount}
                      onChange={(event) => form.setData("payments", form.data.payments.map((row, index) => index === i ? { ...row, amount: event.target.value } : row))} /></label>
                    {form.data.payments.length > 1 && <div><button type="button" className="btn btn-secondary" onClick={() => form.setData("payments", form.data.payments.filter((_, index) => index !== i))}>Remove instalment {i + 1}</button></div>}
                  </div>
                ))}
                <div><button type="button" className="btn btn-secondary" disabled={form.data.payments.length >= 360}
                  onClick={() => form.setData("payments", [...form.data.payments, { due_on: "", amount: "" }])}>Add instalment</button></div>
              </fieldset>
              <label><input type="checkbox" required checked={form.data.eligibility_confirmed}
                onChange={(event) => form.setData("eligibility_confirmed", event.target.checked)} />
                I verified the identified asset, the right to control its use, the lease term, the fixed cash flows and the discount basis.
              </label>
              <div><button className="btn btn-primary" disabled={!ready || form.processing}>Submit lease for review</button></div>
            </form>
          </Card>
        )}
        <Card title="Lease register">
          {!leases.data.length && <p>No lease proposals have been recorded.</p>}
          {leases.data.map((lease) => <div className="workflow-row" key={lease.id}>
            <Link href={"/assets/leases/" + lease.id}>{lease.name}</Link>
            <p>{lease.category} · {lease.status} · Opening liability <Money amount={lease.initial_liability_minor} currency={lease.currency} /></p>
          </div>)}
          <Pagination p={leases} />
        </Card>
      </div>
    </AppLayout>
  );
}
