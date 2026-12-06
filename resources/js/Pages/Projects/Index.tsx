import React, { useState } from "react";
import { Head, Link, router, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, Money, Title } from "@/Components/UI";
import { SharedProps } from "@/types";
import "../../../css/business-workflows.css";
type Row = {
  id: number;
  code: string;
  name: string;
  currency: string;
  status: string;
  contract_value_minor: number;
  budget_minor: number;
  ends_on?: string;
  contact?: { name: string };
  manager?: { name: string };
};
export default function Projects({
  projects,
  filters,
  totals,
  statuses,
}: {
  projects: { data: Row[]; current_page: number; last_page: number };
  filters: { search?: string; status?: string };
  totals: { currency: string; contract_minor: number; budget_minor: number }[];
  statuses: string[];
}) {
  const { auth } = usePage<SharedProps>().props;
  const [search, setSearch] = useState(filters.search || ""),
    [status, setStatus] = useState(filters.status || "");
  const load = (page = 1) =>
    router.get("/projects", { search, status, page }, { preserveState: true });
  return (
    <AppLayout>
      <Head title="Projects & Contracts" />
      <div className="workflow-section">
        <Title
          title="Projects & Contracts"
          sub="Plan work, track deadlines and compare posted costs and collections with your budget."
          actions={
            <div className="workflow-actions">
              {auth.permissions.includes("reports.view") && auth.permissions.includes("contacts.view") && (
                <Link className="btn btn-secondary" href="/reports/project-profitability">
                  Project and client margin
                </Link>
              )}
              {auth.permissions.includes("projects.manage") && (
                <Link className="btn btn-primary" href="/projects/create">
                  Create project
                </Link>
              )}
            </div>
          }
        />
        <form
          className="workflow-form workflow-grid"
          onSubmit={(e) => {
            e.preventDefault();
            load();
          }}
        >
          <label>
            Find project
            <input
              value={search}
              maxLength={100}
              onChange={(e) => setSearch(e.target.value)}
            />
          </label>
          <label>
            Status
            <select value={status} onChange={(e) => setStatus(e.target.value)}>
              <option value="">All statuses</option>
              {statuses.map((s) => (
                <option key={s} value={s}>
                  {s.replaceAll("_", " ")}
                </option>
              ))}
            </select>
          </label>
          <button className="btn btn-secondary">Apply filters</button>
        </form>
        <div className="workflow-grid">
          {totals.map((t) => (
            <Card key={t.currency} title={`${t.currency} · filtered register`}>
              <p>
                Contract value{" "}
                <Money amount={t.contract_minor} currency={t.currency} />
              </p>
              <p>
                Budget <Money amount={t.budget_minor} currency={t.currency} />
              </p>
            </Card>
          ))}
        </div>
        <div className="workflow-grid">
          {projects.data.map((p) => (
            <Card key={p.id} title={p.name}>
              <p>
                {p.code} · {p.status.replaceAll("_", " ")}
              </p>
              <p>Customer: {p.contact?.name || "Unassigned"}</p>
              <p>Manager: {p.manager?.name || "Unassigned"}</p>
              <p>
                Contract{" "}
                <Money amount={p.contract_value_minor} currency={p.currency} />{" "}
                · Budget <Money amount={p.budget_minor} currency={p.currency} />
              </p>
              {p.ends_on && <p>Target: {p.ends_on.slice(0, 10)}</p>}
              <Link className="btn btn-secondary" href={`/projects/${p.id}`}>
                Open actuals & timeline
              </Link>
            </Card>
          ))}
        </div>
        {!projects.data.length && (
          <Card title="No matching projects">
            <p>
              Create a project to connect quotations, invoices and costs to one
              job.
            </p>
          </Card>
        )}
        <div className="workflow-actions">
          <button
            className="btn btn-secondary"
            disabled={projects.current_page <= 1}
            onClick={() => load(projects.current_page - 1)}
          >
            Previous projects
          </button>
          <span>
            Page {projects.current_page} of {projects.last_page}
          </span>
          <button
            className="btn btn-secondary"
            disabled={projects.current_page >= projects.last_page}
            onClick={() => load(projects.current_page + 1)}
          >
            Next projects
          </button>
        </div>
      </div>
    </AppLayout>
  );
}
