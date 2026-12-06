import React, { useState } from "react";
import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, ErrorSummary, Money, Pagination, Title } from "@/Components/UI";
import type { PageList, SharedProps } from "@/types";
import "../../../css/business-workflows.css";

type Account = { id: number; name: string; code: string; type: string; subtype: string; normal_balance: string };
type Role = "asset_account_id" | "contra_account_id" | "expense_account_id" | "wip_account_id";
type Candidate = { id: number; account_id: number; debit_minor: number; entry_no: string; entry_date: string; description: string };
export type SoftwareAsset = {
  id: number;
  name: string;
  origin: "purchased" | "developed";
  status: "pending" | "active" | "declined" | "disposed";
  available_on: string;
  criteria_met_on: string | null;
  reference: string;
  recognition_basis: string;
  review_reference: string | null;
  recognition_journal_id: number | null;
  useful_life_months: number;
  cost_minor: number;
  amortised_minor: number;
  impairment_minor: number;
  disposed_on: string | null;
};
type Props = {
  assets: PageList<SoftwareAsset>;
  accounts: Account[];
  candidates: Candidate[];
  accountRoles: Record<Role, [string, string, string, string]>;
  criteria: Record<string, string>;
  filter: { source?: string };
  canPrepare: boolean;
};

export default function Software({ assets, accounts, candidates, accountRoles, criteria, filter, canPrepare }: Props) {
  const { company } = usePage<SharedProps>().props;
  const currency = company?.base_currency || "NGN";
  const today = company?.today || new Date().toISOString().slice(0, 10);
  const [source, setSource] = useState(filter.source ?? "");
  const form = useForm({
    origin: "purchased",
    name: "",
    reference: "",
    recognition_basis: "",
    available_on: today,
    criteria_met_on: "",
    useful_life_months: "",
    asset_account_id: "",
    contra_account_id: "",
    expense_account_id: "",
    wip_account_id: "",
    development_criteria: {} as Record<string, boolean>,
    source_line_ids: [] as number[],
    cost_confirmed: false,
  });
  const developed = form.data.origin === "developed";
  const roles = (Object.entries(accountRoles) as [Role, [string, string, string, string]][])
    .filter(([role]) => developed || role !== "wip_account_id");
  const options = (subtype: string, type: string, normal: string) => accounts.filter(
    (account) => account.subtype === subtype && account.type === type && account.normal_balance === normal,
  );
  const ready = roles.every(([, [subtype, type, normal]]) => options(subtype, type, normal).length > 0);
  const sourceAccount = Number(developed ? form.data.wip_account_id : form.data.asset_account_id);
  const selectable = candidates.filter((line) => line.account_id === sourceAccount);
  const review = () => {
    form.transform((data) => ({
      ...data,
      criteria_met_on: developed ? data.criteria_met_on : null,
      wip_account_id: developed ? data.wip_account_id : null,
      development_criteria: developed ? data.development_criteria : null,
    }));
    form.post("/assets/software");
  };

  return (
    <AppLayout>
      <Head title="Software intangibles" />
      <div className="workflow-section">
        <Title title="Software intangibles" sub="Reviewed capitalisation and amortisation"
          actions={<Link className="btn btn-secondary" href="/assets">Equipment and other assets</Link>} />
        {canPrepare && (
          <Card title="Submit software for review">
            <form className="workflow-form" onSubmit={(event) => { event.preventDefault(); review(); }}>
              <ErrorSummary errors={form.errors} />
              <div className="workflow-grid">
                <div>
                  <label htmlFor="software-origin">Origin</label>
                  <select id="software-origin" value={form.data.origin} onChange={(event) => {
                    form.setData({ ...form.data, origin: event.target.value, source_line_ids: [] });
                  }}>
                    <option value="purchased">Purchased software</option>
                    <option value="developed">Internally developed software</option>
                  </select>
                </div>
                <label>Software name<input required maxLength={150} value={form.data.name} onChange={(event) => form.setData("name", event.target.value)} /></label>
                <label>Available-for-use date<input type="date" required max={today} value={form.data.available_on}
                  onChange={(event) => form.setData("available_on", event.target.value)} /></label>
                <label>Useful life in months<input type="number" required min={1} max={1200} value={form.data.useful_life_months}
                  onChange={(event) => form.setData("useful_life_months", event.target.value)} /></label>
              </div>
              {!ready && <p role="status">Finance can add the missing account types in the <Link href="/accounting">Chart of Accounts</Link>.</p>}
              <div className="workflow-grid">
                {roles.map(([role, [subtype, type, normal, label]]) => (
                  <div key={role}>
                    <label htmlFor={role}>{label}</label>
                    <select id={role} required value={form.data[role]} onChange={(event) => {
                      form.setData({ ...form.data, [role]: event.target.value,
                        source_line_ids: ["asset_account_id", "wip_account_id"].includes(role) ? [] : form.data.source_line_ids });
                    }}>
                      <option value="">Choose account</option>
                      {options(subtype, type, normal).map((account) => <option value={account.id} key={account.id}>{account.code} · {account.name}</option>)}
                    </select>
                    {!options(subtype, type, normal).length && <p>Use subtype <code>{subtype}</code> with type {type} and normal {normal} balance.</p>}
                  </div>
                ))}
              </div>
              <label>Evidence reference<input required maxLength={160} value={form.data.reference}
                onChange={(event) => form.setData("reference", event.target.value)} /></label>
              <label>Recognition evidence<textarea required minLength={16} maxLength={2000} value={form.data.recognition_basis}
                onChange={(event) => form.setData("recognition_basis", event.target.value)} /></label>
              {developed && (
                <fieldset className="workflow-form">
                  <legend>Development recognition criteria</legend>
                  <label>Date all criteria were met<input type="date" required max={form.data.available_on} value={form.data.criteria_met_on}
                    onChange={(event) => form.setData("criteria_met_on", event.target.value)} /></label>
                  {Object.entries(criteria).map(([key, label]) => (
                    <label key={key}><input type="checkbox" required checked={Boolean(form.data.development_criteria[key])}
                      onChange={(event) => form.setData("development_criteria", { ...form.data.development_criteria, [key]: event.target.checked })} />{label}</label>
                  ))}
                </fieldset>
              )}
              <fieldset className="workflow-form">
                <legend>Posted cost evidence</legend>
                <p>{developed ? "Select posted development-in-progress debits from the eligibility date onward." : "Select posted software intangible cost debits."}</p>
                <div className="workflow-actions">
                  <label>Find journal by number or description<input type="search" maxLength={60} value={source} onChange={(event) => setSource(event.target.value)} /></label>
                  <button type="button" className="btn btn-secondary" onClick={() => router.get("/assets/software", { source: source || undefined }, { preserveState: true, preserveScroll: true })}>Find journal</button>
                </div>
                {selectable.length === 0 && <p>No eligible journal debits are shown for the selected source account.</p>}
                {selectable.map((line) => (
                  <label key={line.id}>
                    <input type="checkbox" checked={form.data.source_line_ids.includes(line.id)} onChange={(event) => {
                      form.setData("source_line_ids", event.target.checked
                        ? [...form.data.source_line_ids, line.id]
                        : form.data.source_line_ids.filter((id) => id !== line.id));
                    }} />
                    <span>{line.entry_no} · {line.entry_date} · {line.description} · <Money amount={line.debit_minor} currency={currency} /></span>
                  </label>
                ))}
                <p>{form.data.source_line_ids.length} cost lines selected</p>
              </fieldset>
              <label><input type="checkbox" required checked={form.data.cost_confirmed}
                onChange={(event) => form.setData("cost_confirmed", event.target.checked)} />
                I verified the identifiable software, its expected benefits, the attributable cost and useful life.
              </label>
              <div><button className="btn btn-primary" disabled={!ready || form.processing || !form.data.source_line_ids.length}>Submit for review</button></div>
            </form>
          </Card>
        )}
        <Card title="Software register">
          {!assets.data.length && <p>No software recognitions have been recorded.</p>}
          {assets.data.map((asset) => (
            <div className="workflow-row" key={asset.id}>
              <Link href={"/assets/software/" + asset.id}>{asset.name}</Link>
              <p>{asset.status} · {asset.origin === "developed" ? "Internally developed" : "Purchased"} · <Money amount={asset.cost_minor} currency={currency} /></p>
            </div>
          ))}
          <Pagination p={assets} />
        </Card>
      </div>
    </AppLayout>
  );
}
