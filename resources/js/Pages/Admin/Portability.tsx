import React, { useState } from "react";
import { Head, Link, useForm, usePage } from "@inertiajs/react";
import axios from "axios";
import {
  Archive,
  CheckCircle2,
  Download,
  FileSearch,
  FolderOpen,
  LockKeyhole,
  Share2,
  ShieldCheck,
  Upload,
} from "lucide-react";
import AppLayout from "@/Layouts/AppLayout";
import {
  Card,
  ErrorSummary,
  FieldError,
  StatusBadge,
  Title,
} from "@/Components/UI";
import ContextHelp from "@/Components/ContextHelp";
import RestoreExecutionPanel, {
  type RestorePlan,
} from "./RestoreExecutionPanel";
import { SharedProps } from "@/types";
import "../../../css/portability.css";

type Capabilities = {
  exportOwn: boolean;
  exportUser: boolean;
  exportCompany: boolean;
  inspect: boolean;
  viewReport: boolean;
};
type DataObject = Record<string, unknown>;
type ExportRecord = {
  id: string;
  scope: string;
  status: string;
  created_at: string;
  expires_at: string;
  counts: Record<string, number>;
  bytes: number;
  download_url: string | null;
};
type InspectionRecord = {
  id: string;
  status: string;
  created_at: string;
  report_url: string;
};
type Report = {
  id: string;
  status: string;
  manifest: DataObject | null;
  errors: string[];
  warnings: string[];
  counts: Record<string, number>;
  attachments: DataObject[];
  entities: DataObject[];
  candidates: DataObject[];
  external_dependencies: string[] | Record<string, string>;
  plan: DataObject | null;
  report_download_url: string;
  execution_plan?: RestorePlan;
};
interface Props {
  capabilities: Capabilities;
  users: { id: number; name: string }[];
  exports: ExportRecord[];
  inspections: InspectionRecord[];
  limits: { upload_mb: number; max_records: number; retention_hours: number };
  currentReport: Report | null;
  executionAvailable: boolean;
}
const base = "/admin/settings/portability";
const label = (key: string) =>
  key.replace(/[_-]/g, " ").replace(/^./, (letter) => letter.toUpperCase());
const text = (value: unknown, fallback = "Not supplied") =>
  typeof value === "string" || typeof value === "number"
    ? String(value)
    : fallback;
const record = (value: unknown): DataObject =>
  value && typeof value === "object" && !Array.isArray(value)
    ? (value as DataObject)
    : {};
const list = (value: unknown): unknown[] => (Array.isArray(value) ? value : []);
const time = (value: string) => {
  const date = new Date(value);
  return Number.isNaN(date.valueOf()) ? value : date.toLocaleString();
};
const bytes = (value: number) =>
  Number.isFinite(value) && value > 0
    ? value >= 1048576
      ? `${(value / 1048576).toFixed(1)} MiB`
      : `${Math.ceil(value / 1024)} KiB`
    : "Size unavailable";
const safeLink = (value: string | null, kind: "exports" | "inspections") => {
  if (
    !value ||
    !value.startsWith(`${base}/${kind}/`) ||
    value.startsWith("//") ||
    /[\\\u0000-\u001f]/.test(value)
  )
    return null;
  return value;
};
const scopeName = (scope: string) =>
  ({
    own: "My created business records",
    user: "Selected company user’s records",
    company: "Company data",
  })[scope] || label(scope);

export default function Portability({
  capabilities,
  users = [],
  exports = [],
  inspections = [],
  limits,
  currentReport,
  executionAvailable,
}: Props) {
  const { company, auth } = usePage<SharedProps>().props;
  const scopes = [
    capabilities.exportOwn && {
      value: "own",
      label: "My created business records",
    },
    capabilities.exportUser && {
      value: "user",
      label: "A company user’s created records",
    },
    capabilities.exportCompany && {
      value: "company",
      label: "Full company business data",
    },
  ].filter(Boolean) as { value: "own" | "user" | "company"; label: string }[];
  const exportForm = useForm<{
    scope: "own" | "user" | "company";
    user_id: string;
  }>({ scope: scopes[0]?.value || "own", user_id: "" });
  const inspectionForm = useForm<{ package: File | null }>({ package: null });
  return (
    <AppLayout>
      <Head title="Backup & Data Portability — TSL Business" />
      <Title
        title="Backup & Data Portability"
        sub={`Download a safe copy of your business data or inspect a TSL Business backup for ${company?.name || "this company"}.`}
        actions={
          auth.permissions.includes("settings.manage") && (
            <Link href="/admin/settings" className="btn btn-secondary">
              All settings
            </Link>
          )
        }
      />
      <div className="portability-safety" role="status">
        <ShieldCheck size={24} aria-hidden="true" />
        <div>
          <strong>Your accounts stay protected</strong>
          <p>
            Uploading a backup only inspects it. Nothing changes until you
            separately review all mappings, choose a supported import mode and
            confirm controlled execution.
          </p>
        </div>
        <ContextHelp topic="restore-inspection" />
      </div>
      <div className="portability-workspace">
        {scopes.length > 0 && (
          <Card
            title="Download a copy of your business data"
            subtitle="Create a portable archive of authorised business records. This does not remove, transfer ownership of or repost company records."
            actions={<ContextHelp topic="business-data-export" />}
          >
            <ErrorSummary errors={exportForm.errors} />
            <form
              onSubmit={(event) => {
                event.preventDefault();
                exportForm.transform((values) =>
                  values.scope === "user"
                    ? { scope: values.scope, user_id: Number(values.user_id) }
                    : { scope: values.scope },
                );
                exportForm.post(`${base}/exports`, { preserveScroll: true });
              }}
              className="portability-form"
            >
              <div className="form-group">
                <label htmlFor="portability-scope">
                  Which records do you need?{" "}
                  <ContextHelp topic="user-scoped-export" />
                </label>
                <select
                  id="portability-scope"
                  value={exportForm.data.scope}
                  onChange={(event) =>
                    exportForm.setData(
                      "scope",
                      event.target.value as "own" | "user" | "company",
                    )
                  }
                >
                  {scopes.map((scope) => (
                    <option key={scope.value} value={scope.value}>
                      {scope.label}
                    </option>
                  ))}
                </select>
                <FieldError error={exportForm.errors.scope} />
              </div>
              {exportForm.data.scope === "user" && (
                <div className="form-group">
                  <label htmlFor="portability-user">Company user</label>
                  <select
                    id="portability-user"
                    required
                    value={exportForm.data.user_id}
                    onChange={(event) =>
                      exportForm.setData("user_id", event.target.value)
                    }
                  >
                    <option value="">Choose a company user</option>
                    {users.map((user) => (
                      <option key={user.id} value={user.id}>
                        {user.name}
                      </option>
                    ))}
                  </select>
                  <FieldError error={exportForm.errors.user_id} />
                </div>
              )}
              <p className="portability-caption">
                {exportForm.data.scope === "company"
                  ? "Includes supported company records and their linked data. Server secrets, passwords and unrelated companies are excluded."
                  : "Includes records attributed to this user and the supporting references needed to understand them. Company accounting records remain company-owned."}
              </p>
              <p className="portability-caption">
                Archives are prepared now, within a limit of{" "}
                {limits.max_records.toLocaleString()} records. The server keeps
                the temporary download for {limits.retention_hours} hours. Large
                requests can fail safely with an explanation.
              </p>
              <button
                className="btn btn-primary"
                disabled={
                  exportForm.processing ||
                  (exportForm.data.scope === "user" && !exportForm.data.user_id)
                }
              >
                <Archive size={17} />
                {exportForm.processing
                  ? "Preparing archive…"
                  : "Prepare download"}
              </button>
              <p className="portability-caption" role="status">
                {exportForm.processing
                  ? "Keep this page open while your archive is prepared. No background job is being promised."
                  : "Find the completed archive under Prepared downloads below."}
              </p>
            </form>
          </Card>
        )}
        {capabilities.inspect && (
          <Card
            title="Inspect a backup before importing anything"
            subtitle="Check a TSL Business portability archive, its files and references. Inspection does not import; controlled execution is a separate confirmed workflow below."
            actions={<ContextHelp topic="restore-inspection" />}
          >
            <ErrorSummary errors={inspectionForm.errors} />
            <form
              onSubmit={(event) => {
                event.preventDefault();
                inspectionForm.post(`${base}/inspections`, {
                  forceFormData: true,
                  preserveScroll: true,
                  onSuccess: () => inspectionForm.reset(),
                });
              }}
              className="portability-form"
            >
              <div className="form-group">
                <label htmlFor="portability-package">
                  Choose TSL Business backup
                </label>
                <input
                  id="portability-package"
                  type="file"
                  accept=".zip,application/zip,application/x-zip-compressed"
                  required
                  onChange={(event) =>
                    inspectionForm.setData(
                      "package",
                      event.target.files?.[0] || null,
                    )
                  }
                />
                <p className="portability-caption">
                  ZIP portability package, up to {limits.upload_mb} MiB. Do not
                  upload a database dump or a file containing credentials.
                </p>
                <FieldError error={inspectionForm.errors.package} />
              </div>
              {inspectionForm.progress && (
                <p role="status">
                  Uploading: {inspectionForm.progress.percentage}%
                </p>
              )}
              <button
                className="btn btn-primary"
                disabled={
                  !inspectionForm.data.package ||
                  inspectionForm.processing ||
                  !capabilities.viewReport
                }
              >
                <Upload size={17} />
                {inspectionForm.processing
                  ? "Inspecting package…"
                  : "Inspect backup"}
              </button>
              {!capabilities.viewReport && (
                <p className="portability-caption">
                  Report-view permission is also required to inspect a backup.
                  Ask an authorised administrator to review your access.
                </p>
              )}
              <p className="portability-caption">
                The inspection reports compatibility, duplicate candidates and
                conflicts. It creates no contacts, documents, payments or
                journals.
              </p>
            </form>
          </Card>
        )}
      </div>
      {currentReport && (
        <InspectionReport
          key={currentReport.id}
          report={currentReport}
          canInspect={capabilities.inspect}
          canDownload={capabilities.viewReport}
        />
      )}
      {currentReport?.status === "reviewed" && executionAvailable && (
        <RestoreExecutionPanel
          artifactId={currentReport.id}
          companyName={company?.name || ""}
          initialPlan={currentReport.execution_plan}
        />
      )}
      <div className="portability-stack">
        <Card
          title="Prepared downloads"
          subtitle="Only the archives you are authorised to access appear here."
          actions={<ContextHelp topic="backup-file-safety" />}
        >
          {exports.length ? (
            <div className="portability-record-grid">
              {exports.map((item) => (
                <ExportCard key={item.id} item={item} />
              ))}
            </div>
          ) : (
            <p className="portability-caption">
              No prepared downloads are available. Create an archive above if
              your role permits it.
            </p>
          )}
        </Card>
        {(capabilities.inspect || capabilities.viewReport) && (
          <Card
            title="Backup inspection reports"
            subtitle="Reports explain what was checked. They are not proof that data has been restored."
          >
            {inspections.length ? (
              <div className="portability-record-grid">
                {inspections.map((item) => (
                  <article key={item.id} className="portability-record">
                    <div className="portability-record-title">
                      <FileSearch size={20} />
                      <h3>Backup inspection</h3>
                      <StatusBadge
                        value={
                          ["blocked", "invalid", "rejected"].includes(
                            item.status,
                          )
                            ? "failed"
                            : item.status
                        }
                        label={label(item.status)}
                      />
                    </div>
                    <p>{time(item.created_at)}</p>
                    {safeLink(item.report_url, "inspections") && (
                      <Link
                        className="btn btn-secondary"
                        href={item.report_url}
                      >
                        View inspection report
                      </Link>
                    )}
                  </article>
                ))}
              </div>
            ) : (
              <p className="portability-caption">
                No inspection reports are available.
              </p>
            )}
          </Card>
        )}
        <Card
          title="Keep your business copy safe"
          actions={<ContextHelp topic="backup-basics" />}
        >
          <div className="portability-workspace">
            <div>
              <h3>
                <LockKeyhole size={18} />
                Protect downloaded files
              </h3>
              <p>
                Archives can contain private customer, banking and financial
                information. Keep them in a trusted location and share them only
                with authorised people. Download permission does not encrypt a
                file after it leaves the application.
              </p>
              <Link href="/help/backup-file-safety">
                Learn how to protect a backup
              </Link>
            </div>
            <div>
              <h3>
                <FolderOpen size={18} />
                Save to your normal folder
              </h3>
              <p>
                You can save the downloaded archive into your usual synced
                Google Drive, OneDrive, Dropbox or other folder. TSL Business
                does not directly connect to those providers.
              </p>
              <Link href="/help/synced-folder-backups">
                Download, share and synced folders
              </Link>
            </div>
          </div>
          <p className="portability-caption">
            A company portability archive is different from an operator’s full
            server, database and private-storage disaster-recovery backup.{" "}
            <Link href="/help/operator-vs-company-backup">
              Understand the difference
            </Link>
            .
          </p>
        </Card>
      </div>
    </AppLayout>
  );
}

function ExportCard({ item }: { item: ExportRecord }) {
  const [busy, setBusy] = useState(false),
    [message, setMessage] = useState("");
  const url = safeLink(item.download_url, "exports");
  async function share() {
    if (!url) return;
    setBusy(true);
    setMessage("");
    try {
      const response = await axios.get<Blob>(url, {
        responseType: "blob",
        headers: { Accept: "application/zip" },
      });
      if (
        /text\/html|application\/json/i.test(
          String(response.headers["content-type"] || ""),
        )
      )
        throw new Error("Archive is unavailable.");
      const file = new File(
        [response.data],
        `TSL-Business-${item.scope}-${item.id.replace(/[^a-zA-Z0-9-]/g, "")}.zip`,
        { type: "application/zip" },
      );
      if (
        typeof navigator.share === "function" &&
        navigator.canShare?.({ files: [file] })
      ) {
        await navigator.share({
          files: [file],
          title: "TSL Business data archive",
        });
        setMessage("The archive was passed to your device’s share workflow.");
      } else {
        const objectUrl = URL.createObjectURL(file);
        const link = document.createElement("a");
        link.href = objectUrl;
        link.download = file.name;
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.setTimeout(() => URL.revokeObjectURL(objectUrl), 30000);
        setMessage(
          "File sharing is unavailable here. The archive was downloaded using your browser.",
        );
      }
    } catch (error) {
      if (!(error instanceof DOMException && error.name === "AbortError"))
        setMessage(
          "The archive could not be shared. Use Download backup; if it expired, prepare another archive.",
        );
    } finally {
      setBusy(false);
    }
  }
  return (
    <article className="portability-record">
      <div className="portability-record-title">
        <Archive size={20} />
        <h3>{scopeName(item.scope)}</h3>
        <StatusBadge value={item.status} />
      </div>
      <dl className="portability-facts">
        <div>
          <dt>Prepared</dt>
          <dd>{time(item.created_at)}</dd>
        </div>
        <div>
          <dt>Available until</dt>
          <dd>{time(item.expires_at)}</dd>
        </div>
        <div>
          <dt>Archive size</dt>
          <dd>{bytes(item.bytes)}</dd>
        </div>
      </dl>
      <Counts counts={item.counts} compact />
      {url && item.status === "ready" ? (
        <div className="portability-actions">
          <a className="btn btn-primary" href={url}>
            <Download size={16} />
            Download backup
          </a>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={busy}
            onClick={() => void share()}
          >
            <Share2 size={16} />
            {busy ? "Preparing file…" : "Share / download"}
          </button>
        </div>
      ) : (
        <p className="portability-caption">
          This archive is unavailable. Prepare a fresh copy if needed.
        </p>
      )}
      {message && (
        <p className="portability-caption" role="status">
          {message}
        </p>
      )}
    </article>
  );
}

function Counts({
  counts,
  compact = false,
}: {
  counts: Record<string, number>;
  compact?: boolean;
}) {
  const entries = Object.entries(counts || {}).filter(
    ([, count]) => typeof count === "number",
  );
  if (!entries.length) return null;
  return (
    <details className="portability-counts" open={!compact}>
      <summary>
        Included records ·{" "}
        {entries.reduce((sum, [, count]) => sum + count, 0).toLocaleString()}
      </summary>
      <dl className="portability-count-grid">
        {entries.map(([section, count]) => (
          <div key={section}>
            <dt>{label(section)}</dt>
            <dd>{count.toLocaleString()}</dd>
          </div>
        ))}
      </dl>
    </details>
  );
}

function InspectionReport({
  report,
  canInspect,
  canDownload,
}: {
  report: Report;
  canInspect: boolean;
  canDownload: boolean;
}) {
  const manifest = record(report.manifest),
    source = record(manifest.company || manifest.source_company);
  const dependencies = Array.isArray(report.external_dependencies)
    ? report.external_dependencies
    : Object.entries(report.external_dependencies || {}).map(
        ([section, explanation]) => `${label(section)}: ${explanation}`,
      );
  const planSummary = record(report.plan?.summary);
  const savedChoices = Object.fromEntries(
    Object.entries(record(report.plan?.choices)).filter(
      (entry): entry is [string, string] => typeof entry[1] === "string",
    ),
  );
  const choicesForm = useForm<{
    choices: Record<string, string>;
    acknowledge_foreign: boolean;
  }>({ choices: savedChoices, acknowledge_foreign: false });
  const checkForm = useForm<{ fingerprint: string }>({
    fingerprint: text(report.plan?.fingerprint, ""),
  });
  const mappings = report.candidates
    .map((candidate) => {
      const sourceRef = text(candidate.source_ref, "");
      const allowed = list(
        candidate.allowed_choices || candidate.permitted_choices,
      ).filter((value) => typeof value === "string") as string[];
      const local = list(candidate.local_candidates || candidate.matches).map(
        (value) => record(value),
      );
      return { candidate, sourceRef, allowed, local };
    })
    .filter((item) => item.sourceRef);
  const canPlan =
    canInspect &&
    !report.errors.length &&
    mappings.length > 0 &&
    mappings.every((item) => item.allowed.length > 0);
  const reportUrl = safeLink(report.report_download_url, "inspections");
  return (
    <section
      id="inspection-report"
      aria-label="Current backup inspection"
      className="portability-stack"
    >
      <Card
        title="Backup inspection result"
        subtitle="This report describes a proposed inspection and mapping plan. No business data was imported."
        actions={<ContextHelp topic="restore-inspection" />}
      >
        <div className="portability-actions">
          <StatusBadge
            value={
              report.errors.length
                ? "failed"
                : report.warnings.length
                  ? "warning"
                  : "complete"
            }
            label={label(report.status)}
          />
          {canDownload && reportUrl && (
            <a href={reportUrl} className="btn btn-secondary">
              <Download size={16} />
              Download inspection report
            </a>
          )}
        </div>
        <dl className="portability-facts">
          <div>
            <dt>Package format</dt>
            <dd>{text(manifest.format || manifest.format_identifier)}</dd>
          </div>
          <div>
            <dt>Format version</dt>
            <dd>{text(manifest.schema_version || manifest.version)}</dd>
          </div>
          <div>
            <dt>Source company</dt>
            <dd>
              {text(
                source.name ||
                  manifest.company_name ||
                  manifest.source_company_name,
              )}
            </dd>
          </div>
          <div>
            <dt>Generated</dt>
            <dd>
              {text(manifest.generated_at || manifest.generated_timestamp)}
            </dd>
          </div>
        </dl>
        {report.errors.length > 0 && (
          <div
            className="portability-message portability-message-error"
            role="alert"
          >
            <h3>Blocking problems</h3>
            <p>
              This package cannot proceed as presented. Keep the original file
              and review these issues.
            </p>
            <ul>
              {report.errors.map((error, i) => (
                <li key={i}>{error}</li>
              ))}
            </ul>
          </div>
        )}
        {report.warnings.length > 0 && (
          <div className="portability-message" role="status">
            <h3>Review these warnings</h3>
            <ul>
              {report.warnings.map((warning, i) => (
                <li key={i}>{warning}</li>
              ))}
            </ul>
          </div>
        )}
        {!report.errors.length && (
          <p className="portability-result-note">
            <CheckCircle2 size={18} />
            The inspection found no blocking errors. This does not certify who
            created the archive or authorise an import.
          </p>
        )}
        <Counts counts={report.counts} />
        <div className="portability-no-import">
          <ShieldCheck size={18} />
          <strong>
            This inspection created 0 journals. Uploading and inspection do not
            change business records.
          </strong>
        </div>
      </Card>
      {dependencies.length > 0 && (
        <Card
          title="Excluded sections & external references"
          actions={<ContextHelp topic="business-data-export" />}
        >
          <p>
            These exclusions and references need review before controlled
            execution could be considered. Omitted secrets, permissions and
            unsupported entities are not restored by this archive.
          </p>
          <ul className="portability-wrap">
            {dependencies.map((dependency, index) => (
              <li key={index}>{text(dependency)}</li>
            ))}
          </ul>
        </Card>
      )}
      {report.attachments.length > 0 && (
        <Card
          title="Attachment inspection"
          subtitle="File descriptions and checks from this archive. Files are not opened or executed here."
        >
          <div className="portability-record-grid">
            {report.attachments.map((attachment, index) => (
              <article key={index} className="portability-record">
                <h3>
                  {text(
                    attachment.name ||
                      attachment.original_name ||
                      attachment.path,
                    `Attachment ${index + 1}`,
                  )}
                </h3>
                <dl className="portability-facts">
                  <div>
                    <dt>Type</dt>
                    <dd>{text(attachment.mime || attachment.mime_type)}</dd>
                  </div>
                  <div>
                    <dt>Size</dt>
                    <dd>
                      {typeof attachment.size === "number"
                        ? bytes(attachment.size)
                        : text(attachment.size)}
                    </dd>
                  </div>
                  {attachment.status != null && (
                    <div>
                      <dt>Check</dt>
                      <dd>{text(attachment.status)}</dd>
                    </div>
                  )}
                </dl>
                {attachment.sha256 != null && (
                  <details>
                    <summary>File checksum</summary>
                    <p className="portability-hash">
                      {text(attachment.sha256)}
                    </p>
                  </details>
                )}
              </article>
            ))}
          </div>
        </Card>
      )}
      {(report.entities.length > 0 || mappings.length > 0) && (
        <Card
          title="Duplicates, conflicts & mapping preview"
          subtitle="Source references describe the archive; they are never trusted as local database IDs."
          actions={<ContextHelp topic="duplicate-detection" />}
        >
          <p>
            Exact matches may reuse an existing record. Similar names alone do
            not prove a duplicate. Posted documents, payments and journals
            cannot be overwritten here.{" "}
            <Link href="/help/posted-record-protection">
              Why posted records are protected
            </Link>
            .
          </p>
          {report.entities.length > 0 && (
            <details className="portability-counts">
              <summary>Classification by record type</summary>
              <div className="portability-record-grid">
                {report.entities.map((entity, index) => (
                  <article key={index} className="portability-record">
                    <h3>{label(text(entity.entity, "Records"))}</h3>
                    <dl className="portability-count-grid">
                      {["count", "new", "exact", "likely_duplicate", "conflict"]
                        .filter((key) => typeof entity[key] === "number")
                        .map((key) => (
                          <div key={key}>
                            <dt>
                              {key === "count" ? "Total inspected" : label(key)}
                            </dt>
                            <dd>{text(entity[key])}</dd>
                          </div>
                        ))}
                    </dl>
                  </article>
                ))}
              </div>
            </details>
          )}
          <ErrorSummary errors={choicesForm.errors} />
          <form
            onSubmit={(event) => {
              event.preventDefault();
              choicesForm.post(`${base}/inspections/${report.id}/plan`, {
                preserveScroll: true,
              });
            }}
            className="portability-form"
          >
            {canPlan &&
              mappings.every((item) => item.allowed.includes("skip")) && (
                <button
                  type="button"
                  className="btn btn-secondary"
                  onClick={() =>
                    choicesForm.setData(
                      "choices",
                      Object.fromEntries(
                        mappings.map((item) => [item.sourceRef, "skip"]),
                      ),
                    )
                  }
                >
                  Skip all displayed records in this dry-run plan
                </button>
              )}
            <div className="portability-record-grid">
              {(mappings.length
                ? mappings
                : report.entities.map((candidate) => ({
                    candidate,
                    sourceRef: text(candidate.source_ref, ""),
                    allowed: [] as string[],
                    local: [] as DataObject[],
                  }))
              ).map(({ candidate, sourceRef, allowed, local }, index) => (
                <article
                  className="portability-record"
                  key={sourceRef || index}
                >
                  <h3>
                    {text(
                      candidate.label ||
                        candidate.name ||
                        candidate.type ||
                        candidate.section ||
                        candidate.entity,
                      `Record ${index + 1}`,
                    )}
                  </h3>
                  <p className="portability-caption">
                    {text(
                      candidate.classification || candidate.status,
                      "Needs review",
                    )}
                  </p>
                  {candidate.reason != null && <p>{text(candidate.reason)}</p>}
                  {sourceRef && (
                    <details>
                      <summary>Source reference</summary>
                      <p className="portability-hash">{sourceRef}</p>
                    </details>
                  )}
                  {allowed.length > 0 && canPlan && (
                    <div className="form-group">
                      <label htmlFor={`portability-choice-${index}`}>
                        Dry-run choice{" "}
                        <ContextHelp topic="conflict-resolution" />
                      </label>
                      <select
                        id={`portability-choice-${index}`}
                        value={choicesForm.data.choices[sourceRef] || ""}
                        onChange={(event) =>
                          choicesForm.setData("choices", {
                            ...choicesForm.data.choices,
                            [sourceRef]: event.target.value,
                          })
                        }
                      >
                        <option value="">Choose an allowed mapping</option>
                        {allowed.map((value) => (
                          <option key={value} value={value}>
                            {value === "skip"
                              ? "Skip this record"
                              : value === "new"
                                ? "Plan a new record (no creation now)"
                                : `Use existing: ${text(local.find((item) => item.ref === value || item.local_ref === value)?.label, value)}`}
                          </option>
                        ))}
                      </select>
                    </div>
                  )}
                </article>
              ))}
            </div>
            {canPlan && (
              <>
                <label className="portability-checkbox">
                  <input
                    type="checkbox"
                    checked={choicesForm.data.acknowledge_foreign}
                    onChange={(event) =>
                      choicesForm.setData(
                        "acknowledge_foreign",
                        event.target.checked,
                      )
                    }
                  />
                  I understand source-company references must be mapped within
                  this company. This saves a dry-run plan only.
                </label>
                <button
                  className="btn btn-secondary"
                  disabled={
                    choicesForm.processing ||
                    !choicesForm.data.acknowledge_foreign ||
                    mappings.some(
                      (item) => !choicesForm.data.choices[item.sourceRef],
                    )
                  }
                >
                  Save dry-run mapping plan
                </button>
              </>
            )}
          </form>
        </Card>
      )}
      {report.plan && (
        <Card
          title="Saved dry-run plan"
          subtitle="A fingerprint binds this plan to the inspected archive and the target state checked by the server."
          actions={<ContextHelp topic="conflict-resolution" />}
        >
          <ErrorSummary errors={checkForm.errors} />
          <p>
            {Object.keys(planSummary).length
              ? `${text(planSummary.mapped, "0")} records would use an existing match; ${text(planSummary.skipped, "0")} would be skipped; ${text(planSummary.proposed_new, "0")} are proposed as new records for separate complete review. ${text(planSummary.created, "0")} records were created and ${text(planSummary.journals_posted, "0")} journals were posted. This is a dry-run plan only.`
              : text(
                  report.plan.summary,
                  "The plan records mapping choices for review. It does not create or overwrite business records.",
                )}
          </p>
          <dl className="portability-count-grid">
            {Object.entries(record(report.plan.summary))
              .filter(([, value]) => typeof value === "number")
              .map(([key, value]) => (
                <div key={key}>
                  <dt>
                    {(
                      {
                        created: "Records created now",
                        mapped: "Use existing",
                        skipped: "Skip",
                        proposed_new: "Proposed new (overview only)",
                        journals_posted: "Journals posted",
                      } as Record<string, string>
                    )[key] || label(key)}
                  </dt>
                  <dd>{text(value)}</dd>
                </div>
              ))}
          </dl>
          <dl className="portability-facts">
            {report.plan.expires_at != null && (
              <div>
                <dt>Valid until</dt>
                <dd>{text(report.plan.expires_at)}</dd>
              </div>
            )}
            <div>
              <dt>Plan fingerprint</dt>
              <dd className="portability-hash">
                {text(report.plan.fingerprint)}
              </dd>
            </div>
            {report.plan.status != null && (
              <div>
                <dt>Plan check</dt>
                <dd>{text(report.plan.status)}</dd>
              </div>
            )}
          </dl>
          {canInspect && typeof report.plan.fingerprint === "string" && (
            <form
              onSubmit={(event) => {
                event.preventDefault();
                checkForm.transform(() => ({
                  fingerprint: text(report.plan!.fingerprint, ""),
                }));
                checkForm.post(`${base}/inspections/${report.id}/plan/check`, {
                  preserveScroll: true,
                });
              }}
            >
              <button
                className="btn btn-secondary"
                disabled={checkForm.processing}
              >
                {checkForm.processing
                  ? "Checking plan…"
                  : "Check whether this plan is still current"}
              </button>
            </form>
          )}
        </Card>
      )}
      <div className="portability-execution">
        <p>
          This inspection-only plan does not execute imports. Authorised
          operators can use the separate complete mapping and
          controlled-execution workflow above. Uploads and dry-run plans never
          change business records.
        </p>
      </div>
    </section>
  );
}
