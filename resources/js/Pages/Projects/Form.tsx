import ContextHelp from "@/Components/ContextHelp";
import React from "react";
import { Head, Link, useForm, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, ErrorSummary, Title } from "@/Components/UI";
import { SharedProps, ALLOWED_CURRENCIES } from "@/types";
import { configuredRate, CurrencyConfiguration } from "@/currency-rates";
import "../../../css/business-workflows.css";
type ProjectData = {
  id: number;
  code: string;
  name: string;
  description?: string;
  contact_id?: number;
  manager_id?: number;
  currency: string;
  budget: string;
  contract_value: string;
  budget_exchange_rate?: string;
  starts_on?: string;
  ends_on?: string;
  notes?: string;
  status: string;
  terms_locked: boolean;
};
export default function ProjectForm({
  project: p,
  customers,
  managers,
  statuses,
  today,
  currencyConfiguration,
}: {
  project: ProjectData | null;
  customers: { id: number; name: string }[];
  managers: { id: number; name: string }[];
  statuses: string[];
  today: string;
  currencyConfiguration: CurrencyConfiguration;
}) {
  const { auth, company } = usePage<SharedProps>().props;
  const base = company?.base_currency || "NGN";
  const termsLocked = p?.terms_locked ?? false;
  const form = useForm({
    code: p?.code || "",
    name: p?.name || "",
    description: p?.description || "",
    contact_id: String(p?.contact_id || ""),
    manager_id: String(p?.manager_id || ""),
    currency: p?.currency || base,
    budget: p?.budget || "0.00",
    contract_value: p?.contract_value || "0.00",
    budget_exchange_rate: p?.budget_exchange_rate ?? (termsLocked ? "" :
      configuredRate(currencyConfiguration, base, p?.currency || base, today)),
    starts_on: p ? (p.starts_on?.slice(0, 10) ?? "") : today,
    ends_on: p?.ends_on?.slice(0, 10) || "",
    notes: p?.notes || "",
    status: p?.status || "draft",
  });
  return (
    <AppLayout>
      <Head title={p ? "Edit project" : "Create project"} />
      <div className="workflow-section">
        <div className="workflow-actions">
          <span>
            Projects <ContextHelp topic="projects" />
          </span>
          <span>
            Project Actuals <ContextHelp topic="project-actuals" />
          </span>
        </div>
        <Title
          title={p ? "Edit project" : "Create project"}
          actions={
            <Link
              href={p ? `/projects/${p.id}` : "/projects"}
              className="btn btn-secondary"
            >
              Back to projects
            </Link>
          }
        />
        <Card title="Project details">
          <form
            className="workflow-form"
            onSubmit={(e) => {
              e.preventDefault();
              p ? form.put(`/projects/${p.id}`) : form.post("/projects");
            }}
          >
            <ErrorSummary errors={form.errors} />
            {termsLocked && <p>
              The contract, budget and dates use reviewed change orders.
              {auth.permissions.includes("projects.view") && <> <Link href={`/projects/${p?.id}/changes`}>Open change orders</Link></>}
            </p>}
            <div className="workflow-grid">
              <label>
                Project reference
                <input
                  required
                  maxLength={80}
                  value={form.data.code}
                  onChange={(e) => form.setData("code", e.target.value)}
                />
              </label>
              <label>
                Project name
                <input
                  required
                  maxLength={255}
                  value={form.data.name}
                  onChange={(e) => form.setData("name", e.target.value)}
                />
              </label>
              <label>
                Customer
                <select
                  required={form.data.status === "active"}
                  value={form.data.contact_id}
                  onChange={(e) => form.setData("contact_id", e.target.value)}
                >
                  <option value="">Unassigned</option>
                  {customers.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                Manager
                <select
                  required={form.data.status === "active"}
                  value={form.data.manager_id}
                  onChange={(e) => form.setData("manager_id", e.target.value)}
                >
                  <option value="">Unassigned</option>
                  {managers.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                Currency
                <select
                  disabled={termsLocked}
                  value={form.data.currency}
                  onChange={(e) => {
                    form.setData("currency", e.target.value);
                    form.setData(
                      "budget_exchange_rate",
                      configuredRate(
                        currencyConfiguration,
                        base,
                        e.target.value,
                        today,
                      ),
                    );
                  }}
                >
                  {ALLOWED_CURRENCIES.map((c) => (
                    <option key={c} value={c}>
                      {c}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                Budget · {form.data.currency}
                <input
                  readOnly={termsLocked}
                  type="number"
                  min={form.data.status === "active" ? "0.01" : "0"}
                  step="0.01"
                  required
                  value={form.data.budget}
                  onChange={(e) => form.setData("budget", e.target.value)}
                />
              </label>
              <label>
                Contract value · {form.data.currency}
                <input
                  readOnly={termsLocked}
                  type="number"
                  min="0"
                  step="0.01"
                  required
                  value={form.data.contract_value}
                  onChange={(e) =>
                    form.setData("contract_value", e.target.value)
                  }
                />
              </label>
              <label>
                Planning rate · {base} per {form.data.currency}
                <input
                  readOnly={termsLocked}
                  type="number"
                  min="0.00000001"
                  step="0.00000001"
                  required={!termsLocked}
                  value={form.data.budget_exchange_rate}
                  onChange={(e) =>
                    form.setData("budget_exchange_rate", e.target.value)
                  }
                />
              </label>
              <label>
                Start date
                <input
                  readOnly={termsLocked}
                  type="date"
                  value={form.data.starts_on}
                  onChange={(e) => form.setData("starts_on", e.target.value)}
                />
              </label>
              <label>
                Target date
                <input
                  readOnly={termsLocked}
                  type="date"
                  value={form.data.ends_on}
                  onChange={(e) => form.setData("ends_on", e.target.value)}
                />
              </label>
              <label>
                Status
                <select
                  value={form.data.status}
                  onChange={(e) => form.setData("status", e.target.value)}
                >
                  {statuses.map((s) => (
                    <option key={s} value={s}>
                      {s.replaceAll("_", " ")}
                    </option>
                  ))}
                </select>
              </label>
            </div>
            <label>
              Description
              <textarea
                maxLength={4000}
                value={form.data.description}
                onChange={(e) => form.setData("description", e.target.value)}
              />
            </label>
            <label>
              Internal project notes
              <textarea
                maxLength={4000}
                value={form.data.notes}
                onChange={(e) => form.setData("notes", e.target.value)}
              />
            </label>
            <p>
              Active projects require a customer, an active manager and a positive budget.
              The saved planning rate converts budget and contract comparisons
              only. It never rewrites a posted invoice, cost or payment rate.
              Archive linked projects instead of deleting their history.
            </p>
            <button className="btn btn-primary" disabled={form.processing}>
              {form.processing ? "Saving…" : "Save project"}
            </button>
          </form>
        </Card>
      </div>
    </AppLayout>
  );
}
