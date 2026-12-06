import ContextHelp from "@/Components/ContextHelp";
import React, { useState } from "react";
import { Head, Link, router, usePage } from "@inertiajs/react";
import RecordCollaboration from "@/Components/RecordCollaboration";
import AppLayout from "@/Layouts/AppLayout";
import { Card, Money, Title } from "@/Components/UI";
import { Minor, SharedProps } from "@/types";
import PurchaseBudget, { BudgetPosition } from "./PurchaseBudget";
import type { ProjectTerms } from "./ChangeOrders";
import "../../../css/business-workflows.css";
type Project = {
  id: number;
  code: string;
  name: string;
  status: string;
  currency: string;
  description?: string;
  notes?: string;
  completed_on?: string;
  contact?: { id: number; name: string };
  manager?: { name: string };
  budget_minor: number;
  contract_value_minor: number;
  budget_policy_reference?: string | null;
};
type Actuals = {
  native_activity: {
    currency: string;
    invoiced_minor: number;
    collected_minor: number;
  }[];
  as_of: string;
  base_currency: string;
  revenue_minor: number;
  cost_minor: number;
  profit_minor: number;
  collected_base_minor: number;
  budget_base_minor: number | null;
  remaining_budget_base_minor: number | null;
  over_budget: boolean;
  purchasing_budget: BudgetPosition;
  terms: ProjectTerms;
  cost_codes: { id: number | null; code: string | null; name: string; amount_minor: Minor }[];
  margin_percent: number | null;
  collection_percent: number | null;
  days_remaining: number | null;
  overdue: boolean;
  policy: string;
  pipeline: { totals: Record<string, number> };
  receivables: { currencies: { currency: string; total_minor: number }[] };
};
export default function ProjectShow({
  project: p,
  actuals: a,
  documents,
  budgetModes,
  canConfigureBudget,
}: {
  project: Project;
  actuals: Actuals;
  budgetModes: Record<string, string>;
  canConfigureBudget: boolean;
  documents: {
    data: {
      id: number;
      number: string;
      type: string;
      status: string;
      currency: string;
      total_minor: number;
    }[];
    current_page: number;
    last_page: number;
  };
}) {
  const { auth } = usePage<SharedProps>().props;
  const [asOf, setAsOf] = useState(a.as_of),
    [confirm, setConfirm] = useState(false);
  const create = (type: string) =>
    `/documents/${type}/create?project_id=${p.id}${p.contact ? `&contact_id=${p.contact.id}` : ""}`;
  return (
    <AppLayout>
      <Head title={p.name} />
      <div className="workflow-section">
        <div className="workflow-actions">
          <span>
            Projects <ContextHelp topic="projects" />
          </span>
          <span>
            Project Actuals <ContextHelp topic="project-actuals" />
          </span>
          <span>
            Sales Pipeline <ContextHelp topic="sales-pipeline" />
          </span>
        </div>
        <Title
          title={p.name}
          sub={`${p.code} · ${p.status.replaceAll("_", " ")}`}
          actions={
            <div className="workflow-actions">
              <Link className="btn btn-secondary" href="/projects">
                All projects
              </Link>
              <Link className="btn btn-secondary" href={`/projects/${p.id}/changes`}>Change orders</Link>
              {auth.permissions.includes("projects.manage") && (
                <Link
                  className="btn btn-secondary"
                  href={`/projects/${p.id}/edit`}
                >
                  Edit / change status
                </Link>
              )}
            </div>
          }
        />
        <Card title="Work and timeline">
          <p>{p.description || "No description provided."}</p>
          <p>
            Customer: {p.contact?.name || "Unassigned"} · Manager:{" "}
            {p.manager?.name || "Unassigned"}
          </p>
          {p.status === "active" && (!p.contact || !p.manager || p.budget_minor <= 0) &&
            <p>Complete the customer, manager and budget before saving this project as active.</p>}
          <p>
            Start: {a.terms.starts_on || "Not set"} · Target:{" "}
            {a.terms.ends_on || "Not set"} · Completed:{" "}
            {p.completed_on?.slice(0, 10) || "Not completed"}
          </p>
          <p>
            {a.overdue
              ? `Overdue by ${Math.abs(a.days_remaining || 0)} days`
              : a.days_remaining === null
                ? "No target deadline set"
                : `${a.days_remaining} days to target at the selected date`}
          </p>
          {p.notes && <p>Internal notes: {p.notes}</p>}
          <form
            className="workflow-form"
            onSubmit={(e) => {
              e.preventDefault();
              router.get(`/projects/${p.id}`, { as_of: asOf });
            }}
          >
            <label>
              Actuals as of
              <input
                type="date"
                required
                value={asOf}
                onChange={(e) => setAsOf(e.target.value)}
              />
            </label>
            <button className="btn btn-secondary">Refresh actuals</button>
          </form>
        </Card>
        <div className="workflow-grid">
          <Card title={`Posted results · ${a.base_currency}`}>
            <dl className="workflow-facts">
              <dt>Revenue earned</dt>
              <dd>
                <Money amount={a.revenue_minor} currency={a.base_currency} />
              </dd>
              <dt>Costs recognised</dt>
              <dd>
                <Money amount={a.cost_minor} currency={a.base_currency} />
              </dd>
              <dt>Profit / loss</dt>
              <dd>
                <Money amount={a.profit_minor} currency={a.base_currency} />
              </dd>
              <dt>Margin</dt>
              <dd>
                {a.margin_percent === null
                  ? "No revenue yet"
                  : `${a.margin_percent}%`}
              </dd>
              <dt>Cash collected</dt>
              <dd>
                <Money
                  amount={a.collected_base_minor}
                  currency={a.base_currency}
                />
              </dd>
              <dt>Collection / planned contract</dt>
              <dd>
                {a.collection_percent === null
                  ? "No planning value"
                  : `${a.collection_percent}%`}
              </dd>
            </dl>
          </Card>
          <Card title="Budget and posted project costs">
            {a.native_activity.map((row) => (
              <p key={row.currency}>
                Invoiced{" "}
                <Money amount={row.invoiced_minor} currency={row.currency} /> ·
                Collected against invoices{" "}
                <Money amount={row.collected_minor} currency={row.currency} />
              </p>
            ))}
            <p>
              Budget as of {a.as_of}{" "}
              <Money amount={a.terms.budget_minor} currency={a.terms.currency} /> · Contract{" "}
              <Money amount={a.terms.contract_value_minor} currency={a.terms.currency} />
            </p>
            {a.budget_base_minor === null ? (
              <p>
                A planning exchange rate is required before comparing this
                legacy foreign-currency budget with base-currency costs.
              </p>
            ) : (
              <>
                <p>
                  Base budget{" "}
                  <Money
                    amount={a.budget_base_minor}
                    currency={a.base_currency}
                  />
                </p>
                <p>
                  {a.over_budget ? "Overrun on posted costs" : "Remaining against posted costs"}{" "}
                  <Money
                    amount={a.remaining_budget_base_minor || 0}
                    currency={a.base_currency}
                  />
                </p>
              </>
            )}
          </Card>
        </div>
        <PurchaseBudget projectId={p.id} position={a.purchasing_budget} modes={budgetModes} currency={a.base_currency}
          reference={p.budget_policy_reference} canConfigure={canConfigureBudget} />
        {a.cost_codes.length > 0 && <Card title="Posted costs by cost code">
          <dl className="workflow-facts">
            {a.cost_codes.map(row => <React.Fragment key={row.id ?? "unclassified"}>
              <dt>{row.code && row.code + " · "}{row.name}</dt>
              <dd><Money amount={row.amount_minor} currency={a.base_currency} /></dd>
            </React.Fragment>)}
          </dl>
          {auth.permissions.includes("accounting.view") && <Link href="/accounting/budgets">Annual budget and actual report</Link>}
        </Card>}
        <Card title="Pipeline and receivables are different">
          <p>
            Quotes and proformas are prospective. Only posted invoices create
            receivables.
          </p>
          {Object.entries(a.pipeline.totals).map(([currency, value]) => (
            <p key={currency}>
              Open pipeline <Money amount={value} currency={currency} />
            </p>
          ))}
          {a.receivables.currencies.map((row) => (
            <p key={row.currency}>
              Outstanding receivable{" "}
              <Money amount={row.total_minor} currency={row.currency} />
            </p>
          ))}
          <p>{a.policy}</p>
        </Card>
        {auth.permissions.includes("documents.create") &&
          !["archived", "cancelled"].includes(p.status) && (
            <Card title="Create a linked sales document">
              <div className="workflow-actions">
                {["quote", "proforma", "invoice"].map((type) => (
                  <Link
                    className="btn btn-primary"
                    key={type}
                    href={create(type)}
                  >
                    Create {type}
                  </Link>
                ))}
              </div>
              <p>
                Conversion retains this project. Quotes and proformas create no
                revenue.
              </p>
            </Card>
          )}
        <Card title="Linked documents">
          {documents.data.map((d) => (
            <div className="workflow-row" key={d.id}>
              <Link href={`/documents/view/${d.id}`}>{d.number}</Link>
              <p>
                {d.type} · {d.status} ·{" "}
                <Money amount={d.total_minor} currency={d.currency} />
              </p>
            </div>
          ))}
          {!documents.data.length && <p>No linked documents yet.</p>}
          <div className="workflow-actions">
            <button
              className="btn btn-secondary"
              disabled={documents.current_page <= 1}
              onClick={() =>
                router.get(`/projects/${p.id}`, {
                  as_of: asOf,
                  page: documents.current_page - 1,
                })
              }
            >
              Previous documents
            </button>
            <button
              className="btn btn-secondary"
              disabled={documents.current_page >= documents.last_page}
              onClick={() =>
                router.get(`/projects/${p.id}`, {
                  as_of: asOf,
                  page: documents.current_page + 1,
                })
              }
            >
              Next documents
            </button>
          </div>
        </Card>
        {auth.permissions.includes("projects.manage") &&
          p.status === "draft" && (
            <Card title="Delete only an unused draft">
              <p>
                Projects linked to documents, transactions or evidence must be
                archived through Edit / change status.
              </p>
              <label className="workflow-actions">
                <input
                  type="checkbox"
                  checked={confirm}
                  onChange={(e) => setConfirm(e.target.checked)}
                />
                I confirm this unused draft may be deleted.
              </label>
              <button
                className="btn btn-secondary"
                disabled={!confirm}
                onClick={() =>
                  router.delete(`/projects/${p.id}`, {
                    data: { confirmed: confirm },
                  })
                }
              >
                Delete unused draft
              </button>
            </Card>
          )}
        <RecordCollaboration type="projects" recordId={p.id} />
      </div>
    </AppLayout>
  );
}
