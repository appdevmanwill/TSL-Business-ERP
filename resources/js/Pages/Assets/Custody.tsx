import React, { useState } from "react";
import { Head, Link, useForm, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, ErrorSummary, Pagination, Title } from "@/Components/UI";
import type { PageList, SharedProps } from "@/types";
import "../../../css/business-workflows.css";

type Employee = {
  id: number;
  name: string;
  employee_no: string;
};

type CustodyEvent = {
  id: number;
  action: "assign" | "return";
  occurred_on: string;
  previous_custodian: string | null;
  previous_employee_number: string | null;
  previous_location: string | null;
  custodian: string | null;
  employee_number: string | null;
  location: string;
  reference: string;
  recorder: { name: string } | null;
};

type Props = {
  asset: {
    id: number;
    name: string;
    status: string;
    serial_number: string | null;
    acquired_on: string;
    custodian: string | null;
    location: string | null;
  };
  current: (CustodyEvent & { employee: { active: boolean } | null }) | null;
  history: PageList<CustodyEvent>;
  employees: Employee[];
  canManage: boolean;
};

export default function Custody({ asset, current, history, employees, canManage }: Props) {
  const { company } = usePage<SharedProps>().props;
  const today = company?.today || new Date().toISOString().slice(0, 10);
  const [editing, setEditing] = useState(false);
  const form = useForm({
    action: "assign" as "assign" | "return",
    employee_id: null as string | null,
    expected_event_id: current?.id ?? null,
    occurred_on: today,
    location: "",
    reference: "",
  });
  const canAssign = canManage && asset.status === "active" && employees.length > 0;
  const canReturn = canManage && Boolean(asset.custodian);

  const begin = (action: "assign" | "return") => {
    form.clearErrors();
    form.setData({
      action,
      employee_id: null,
      expected_event_id: current?.id ?? null,
      occurred_on: today,
      location: "",
      reference: "",
    });
    setEditing(true);
  };

  return (
    <AppLayout>
      <Head title={asset.name + " · Equipment custody"} />
      <div className="workflow-section">
        <Title
          title={asset.name}
          sub="Equipment custody"
          actions={<Link className="btn btn-secondary" href="/assets">Back to assets</Link>}
        />
        <Card title="Current custody">
          <dl className="workflow-facts">
            <dt>Serial number</dt><dd>{asset.serial_number || "Unrecorded"}</dd>
            <dt>Custodian</dt>
            <dd>
              {asset.custodian || "Unassigned"}
              {current?.employee_number && " · " + current.employee_number}
            </dd>
            <dt>Location</dt><dd>{asset.location || "Unrecorded"}</dd>
            <dt>Asset status</dt><dd>{asset.status}</dd>
          </dl>
          {current?.employee?.active === false && <p role="status">Inactive employee. Follow up on the equipment return.</p>}
          {current?.action === "assign" && !current.employee && <p>Employee is no longer linked. Confirm where the equipment is held.</p>}
          {asset.custodian && !current && <p>Custodian carried forward from the original asset register. A new handover or return starts the dated history.</p>}
          {canManage && asset.status === "active" && !employees.length && <p>Add an active employee to the staff directory to assign this asset.</p>}
          {(canAssign || canReturn) && !editing && (
            <div className="workflow-actions">
              {canAssign && <button className="btn btn-primary" onClick={() => begin("assign")}>{asset.custodian ? "Record handover" : "Assign to employee"}</button>}
              {canReturn && <button className="btn btn-secondary" onClick={() => begin("return")}>Record return</button>}
            </div>
          )}
        </Card>
        {editing && (
          <Card title={form.data.action === "return" ? "Record equipment return" : "Record equipment assignment"}>
            <form className="workflow-form" onSubmit={(event) => {
              event.preventDefault();
              form.post("/assets/" + asset.id + "/custody", { preserveScroll: true, onSuccess: () => setEditing(false) });
            }}>
              <ErrorSummary errors={form.errors} />
              {form.data.action === "assign" && (
                <div className="workflow-form">
                  <label htmlFor="custody-employee">Employee</label>
                  <select id="custody-employee" required value={form.data.employee_id ?? ""} onChange={(event) => form.setData("employee_id", event.target.value || null)}>
                    <option value="">Choose an active employee</option>
                    {employees.map((employee) => <option key={employee.id} value={employee.id}>{employee.name} · {employee.employee_no}</option>)}
                  </select>
                </div>
              )}
              <div className="workflow-grid">
                <label>
                  Date of handover or return
                  <input type="date" required min={current?.occurred_on.slice(0, 10) ?? asset.acquired_on.slice(0, 10)} max={today} value={form.data.occurred_on}
                    onChange={(event) => form.setData("occurred_on", event.target.value)} />
                </label>
                <label>
                  {form.data.action === "return" ? "Returned to location" : "New location"}
                  <input required maxLength={150} value={form.data.location} onChange={(event) => form.setData("location", event.target.value)} />
                </label>
              </div>
              <label>
                Handover or return reference
                <input required maxLength={255} value={form.data.reference} onChange={(event) => form.setData("reference", event.target.value)} />
              </label>
              <div className="workflow-actions">
                <button className="btn btn-primary" disabled={form.processing}>Save custody record</button>
                <button type="button" className="btn btn-secondary" disabled={form.processing} onClick={() => setEditing(false)}>Cancel</button>
              </div>
            </form>
          </Card>
        )}
        <Card title="Custody history">
          {!history.data.length && <p>No handovers or returns have been recorded.</p>}
          {history.data.map((entry) => (
            <div className="workflow-row" key={entry.id}>
              <strong>{entry.action === "return" ? "Return" : entry.previous_custodian ? "Handover" : "Assignment"} · {entry.occurred_on.slice(0, 10)}</strong>
              <dl className="workflow-facts">
                <dt>Previous custodian</dt><dd>{entry.previous_custodian || "Unassigned"}{entry.previous_employee_number && " · " + entry.previous_employee_number}</dd>
                <dt>Previous location</dt><dd>{entry.previous_location || "Unrecorded"}</dd>
                <dt>New custodian</dt><dd>{entry.custodian || "Unassigned"}{entry.employee_number && " · " + entry.employee_number}</dd>
                <dt>Location</dt><dd>{entry.location}</dd>
                <dt>Reference</dt><dd>{entry.reference}</dd>
                <dt>Recorded by</dt><dd>{entry.recorder?.name ?? "Former participant"}</dd>
              </dl>
            </div>
          ))}
          <Pagination p={history} />
        </Card>
      </div>
    </AppLayout>
  );
}
