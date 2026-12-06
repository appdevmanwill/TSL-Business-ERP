import ContextHelp from "@/Components/ContextHelp";
import React, { useState } from "react";
import axios from "axios";
import { Card } from "@/Components/UI";

type MappingRow = {
  source_summary: Record<string, string | number | null>;
  source_ref: string;
  entity: string;
  label: string;
  classification: string;
  selected_choice: string;
  allowed_choices: string[];
  local_candidates: { ref: string; label: string }[];
};
type MappingPage = {
  data: MappingRow[];
  current_page: number;
  last_page: number;
  total: number;
};
export type RestorePlan = {
  fingerprint: string;
  mode: string;
  selected: number;
  skipped: number;
  expires_at: string;
};
type Plan = RestorePlan;
type Report = {
  status: string;
  completed_units: number;
  total_units: number;
  created: number;
  reused: number;
  journals: number;
  files: number;
  skipped: number;
};
const title = (value: string) => value.replaceAll("_", " ");

/** Separate explicit mutation flow; upload and the legacy inspection plan remain read-only. */
export default function RestoreExecutionPanel({
  artifactId,
  companyName,
  initialPlan,
}: {
  artifactId: string;
  companyName: string;
  initialPlan?: Plan | null;
}) {
  const base = `/admin/settings/portability/inspections/${artifactId}`;
  const [page, setPage] = useState<MappingPage | null>(null),
    [choices, setChoices] = useState<Record<string, string>>({});
  const [mode, setMode] = useState(initialPlan?.mode || "master"),
    [plan, setPlan] = useState<Plan | null>(initialPlan || null),
    [report, setReport] = useState<Report | null>(null);
  const [name, setName] = useState(""),
    [ack, setAck] = useState(false),
    [busy, setBusy] = useState(false),
    [error, setError] = useState(""),
    [notice, setNotice] = useState("");
  const failure = (e: unknown) => {
    setError(
      axios.isAxiosError(e)
        ? String(
            e.response?.data?.message ||
              "The request could not finish. Check your connection and permissions, then retry the same reviewed plan.",
          )
        : "The request could not finish. Review the selected records and try again.",
    );
  };
  const dirty =
    !!page &&
    page.data.some((row) => choices[row.source_ref] !== row.selected_choice);
  async function load(number: number) {
    if (dirty) {
      setError("Save this page before changing review pages.");
      return;
    }
    setBusy(true);
    setError("");
    try {
      const result = await axios.get<MappingPage>(
        `${base}/mapping?page=${number}`,
      );
      setPage(result.data);
      setChoices(
        Object.fromEntries(
          result.data.data.map((row) => [row.source_ref, row.selected_choice]),
        ),
      );
    } catch (e) {
      failure(e);
    } finally {
      setBusy(false);
    }
  }
  async function save() {
    setBusy(true);
    setError("");
    try {
      await axios.put(`${base}/mapping`, { choices });
      setPlan(null);
      setPage((current) =>
        current
          ? {
              ...current,
              data: current.data.map((row) => ({
                ...row,
                selected_choice: choices[row.source_ref] || "skip",
              })),
            }
          : current,
      );
      setNotice(
        "This page's choices are saved. No business data changed. Review the other pages, then prepare a dry run.",
      );
    } catch (e) {
      failure(e);
    } finally {
      setBusy(false);
    }
  }
  async function prepare() {
    if (dirty) {
      setError("Save the current mapping page before preparing a dry run.");
      return;
    }
    setBusy(true);
    setError("");
    try {
      const result = await axios.post<Plan>(`${base}/execution-plan`, {
        mode,
        acknowledged: ack,
      });
      setPlan(result.data);
      setReport(null);
      setNotice(
        "Dry run prepared. Zero business records or journals have been created by this dry run.",
      );
    } catch (e) {
      failure(e);
    } finally {
      setBusy(false);
    }
  }
  async function execute() {
    if (!plan) return;
    setBusy(true);
    setError("");
    try {
      let progress: Report;
      do {
        const result = await axios.post<Report>(`${base}/execute`, {
          fingerprint: plan.fingerprint,
          company_name: name,
          confirmed: ack,
        });
        progress = result.data;
        setReport(progress);
      } while (progress.status === "running");
      setNotice(
        "The reviewed import is complete. Download the import report and verify the resulting records. Retrying this plan does not duplicate completed units.",
      );
    } catch (e) {
      failure(e);
      setNotice(
        "Import stopped safely. Any completed units remain recorded; the failing unit was rolled back. Keep this plan to retry, or reinspect if the target changed.",
      );
    } finally {
      setBusy(false);
    }
  }
  return (
    <Card title="Review every record and restore a supported mode">
      <div className="workflow-actions">
        <span>
          Controlled restore <ContextHelp topic="restore-execution" />
        </span>
        <span>
          Resolve conflicts <ContextHelp topic="import-conflicts" />
        </span>
      </div>
      <p>
        Uploading and inspecting do not import anything. This separate flow
        changes only the records you explicitly select. Original identifiers are
        mapped to this company; logins, roles and signing authority are never
        restored.
      </p>
      <p>
        Execution accepts a bounded 25 MiB decoded record index and coherent
        financial groups up to 2,000 records. Larger connected histories require
        a separately reviewed operator migration; ordinary independent records
        use resumable checkpoints. Nothing is partially overwritten to fit these
        bounds.
      </p>
      <p>
        Protect your operator recovery backup before importing. Each coherent
        unit is transactional. Completed units remain saved if a later unit
        fails, and progress is shown here. A portability archive is not a full
        server recovery backup.
      </p>
      {error && (
        <div role="alert" className="alert alert-error">
          {error}
        </div>
      )}
      {notice && <p role="status">{notice}</p>}
      {!page && (
        <button
          className="btn btn-secondary"
          disabled={busy}
          onClick={() => void load(1)}
        >
          Open complete mapping review
        </button>
      )}
      {page && (
        <>
          <p>
            {page.total} records · Page {page.current_page} of {page.last_page}.
            All unspecified choices remain skipped. Save this page before moving
            to another page.
          </p>
          <div className="daily-action-grid">
            <button
              className="btn btn-secondary"
              disabled={busy}
              onClick={() =>
                setChoices(
                  Object.fromEntries(
                    page.data.map((row) => [
                      row.source_ref,
                      row.allowed_choices.includes("new") ? "new" : "skip",
                    ]),
                  ),
                )
              }
            >
              Propose new supported records on this page
            </button>
            <button
              className="btn btn-secondary"
              disabled={busy}
              onClick={() =>
                setChoices(
                  Object.fromEntries(
                    page.data.map((row) => [row.source_ref, "skip"]),
                  ),
                )
              }
            >
              Skip this page
            </button>
          </div>
          <div className="portability-mapping-list">
            {page.data.map((row) => (
              <article className="portability-mapping" key={row.source_ref}>
                <h4>{row.label}</h4>
                <p>
                  {title(row.entity)} · {title(row.classification)}
                </p>
                <details>
                  <summary>
                    Review source values · amounts are integer minor units
                  </summary>
                  <dl>
                    {Object.entries(row.source_summary).map(([key, value]) => (
                      <React.Fragment key={key}>
                        <dt>{title(key)}</dt>
                        <dd style={{ overflowWrap: "anywhere" }}>
                          {String(value ?? "Not supplied")}
                        </dd>
                      </React.Fragment>
                    ))}
                  </dl>
                </details>
                <label htmlFor={`restore-${row.source_ref}`}>
                  Reviewed choice
                </label>
                <select
                  id={`restore-${row.source_ref}`}
                  disabled={busy}
                  value={choices[row.source_ref] || "skip"}
                  onChange={(e) =>
                    setChoices({ ...choices, [row.source_ref]: e.target.value })
                  }
                >
                  {row.allowed_choices.map((choice) => (
                    <option key={choice} value={choice}>
                      {choice === "skip"
                        ? "Skip — leave existing data unchanged"
                        : choice === "new"
                          ? "Create using the selected import mode"
                          : `Use existing: ${row.local_candidates.find((candidate) => candidate.ref === choice)?.label || choice}`}
                    </option>
                  ))}
                </select>
              </article>
            ))}
          </div>
          <div className="daily-action-grid">
            <button
              className="btn btn-primary"
              disabled={busy}
              onClick={() => void save()}
            >
              Save this page's choices
            </button>
            <button
              className="btn btn-secondary"
              disabled={busy || page.current_page <= 1}
              onClick={() => void load(page.current_page - 1)}
            >
              Previous review page
            </button>
            <button
              className="btn btn-secondary"
              disabled={busy || page.current_page >= page.last_page}
              onClick={() => void load(page.current_page + 1)}
            >
              Next review page
            </button>
          </div>
        </>
      )}
      <div className="daily-action-form">
        <label htmlFor="restore-mode">
          How should selected records be imported?
        </label>
        <select
          id="restore-mode"
          disabled={busy}
          value={mode}
          onChange={(e) => {
            setMode(e.target.value);
            setPlan(null);
          }}
        >
          <option value="master">
            Master data — supported contacts, projects and reference data
          </option>
          <option value="drafts">
            Operational drafts — unposted documents through normal document
            rules
          </option>
          <option value="historical">
            Historical migration — recorded financial objects and their original
            balanced journals
          </option>
        </select>
        <p>
          Historical migration preserves recorded amounts, rates, taxes and
          snapshots through the existing migration engine. It does not approve
          new business or grant signature authority. Closed periods, missing
          dependencies and identifier conflicts block the affected work.
        </p>
        <label className="document-settings-check">
          <input
            type="checkbox"
            disabled={busy}
            checked={ack}
            onChange={(e) => setAck(e.target.checked)}
          />
          I have reviewed the selected records, mappings, exclusions and target
          company. I understand the selected import mode and checkpoint
          behavior.
        </label>
        <button
          className="btn btn-secondary"
          disabled={busy || !ack}
          onClick={() => void prepare()}
        >
          Prepare complete dry run
        </button>
        {plan && (
          <div role="status">
            <p>
              {plan.selected} selected, {plan.skipped} skipped. Plan expires{" "}
              {new Date(plan.expires_at).toLocaleString()}. No business records
              or journals are created by planning.
            </p>
            <label htmlFor="restore-target-name">
              Type the target company name to confirm: {companyName}
            </label>
            <input
              id="restore-target-name"
              autoComplete="off"
              disabled={busy}
              value={name}
              onChange={(e) => setName(e.target.value)}
            />
            <button
              className="btn btn-primary"
              disabled={busy || !ack || name !== companyName}
              onClick={() => void execute()}
            >
              {busy
                ? "Processing reviewed units…"
                : "Execute / Resume reviewed import"}
            </button>
          </div>
        )}
        {report && (
          <div role="status">
            <h4>Import progress — {title(report.status)}</h4>
            <p>
              {report.completed_units} of {report.total_units} units completed ·{" "}
              {report.created} source records created/mapped · {report.reused}{" "}
              reused · {report.journals} recorded journals · {report.files}{" "}
              files restored.
            </p>
            <a
              className="btn btn-secondary"
              href={`${base}/import-report.json`}
            >
              Download import report
            </a>
          </div>
        )}
      </div>
    </Card>
  );
}
