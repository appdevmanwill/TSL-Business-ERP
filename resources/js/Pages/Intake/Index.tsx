import ContextHelp from "@/Components/ContextHelp";
import React, { useState } from "react";
import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, ErrorSummary, Title, Pagination } from "@/Components/UI";
import { SharedProps, PageList } from "@/types";
import { CurrencyConfiguration, configuredRate } from "@/currency-rates";
import {
  extractFilesInBrowser,
  isOcrCandidateFile,
} from "@/lib/browserOcr";
import "../../../css/business-workflows.css";
type Option = {
  id: number;
  name: string;
  code?: string;
  rate?: string;
  type?: string;
};
type Fields = {
  vendor: string;
  reference: string;
  date: string;
  due_date: string;
  currency: string;
  subtotal: string;
  tax: string;
  total: string;
  description: string;
  exchange_rate: string;
  lines: { description: string; quantity: string; unit_price: string }[];
  category_account_id: number | string | null;
  cash_account_id: number | string | null;
  contact_id: number | string | null;
  project_id: number | string | null;
  tax_code_id: number | string | null;
};
type Item = {
  id: number;
  source_id: number;
  row_number: number;
  mode: string;
  status: string;
  included: boolean;
  fields: Fields;
  warnings: string[];
  duplicates: string[];
  revision: number;
  target_type: string | null;
  target_id: number | null;
  source: {
    original_name: string;
    mime: string;
    method: string;
    sha256: string;
    text_preview: string;
    warnings: string[];
  };
};
type Props = {
  items: PageList<Item>;
  filters: { status?: string; batch?: string };
  accounts: Option[];
  cashAccounts: Option[];
  suppliers: Option[];
  projects: Option[];
  taxCodes: Option[];
  currencyConfiguration: CurrencyConfiguration;
  ocrAvailable: boolean;
  pdfOcrAvailable: boolean;
  browserOcrEnabled?: boolean;
  pdfOcrPageLimit: number;
};
function Candidate({ item: i, p }: { item: Item; p: Props }) {
  const { auth, company } = usePage<SharedProps>().props;
  const form = useForm({
    revision: i.revision,
    included: i.included,
    mode: i.mode,
    fields: i.fields,
  });
  const [confirmed, setConfirmed] = useState(false),
    [duplicateConfirmed, setDuplicateConfirmed] = useState(false),
    [duplicateReason, setDuplicateReason] = useState(""),
    [reason, setReason] = useState(""),
    [busy, setBusy] = useState(false);
  const f = form.data.fields,
    field = <K extends keyof Fields>(key: K, value: Fields[K]) =>
      form.setData("fields", { ...f, [key]: value });
  const action = (kind: string) => {
    setBusy(true);
    router.post(
      `/intake/${i.id}/${kind}`,
      {
        revision: i.revision,
        confirmed,
        duplicate_confirmed: duplicateConfirmed,
        duplicate_reason: duplicateReason,
        reason,
      },
      { onFinish: () => setBusy(false) },
    );
  };
  const select = (key: keyof Fields, label: string, values: Option[]) => (
    <label>
      {label}
      <select
        value={String(f[key] || "")}
        onChange={(e) => field(key, e.target.value)}
      >
        <option value="">Choose / none</option>
        {values.map((row) => (
          <option key={row.id} value={row.id}>
            {row.code ? `${row.code} · ` : ""}
            {row.name}
          </option>
        ))}
      </select>
    </label>
  );
  return (
    <Card title={`${i.source.original_name} · candidate ${i.row_number}`}>
      <div className="workflow-section">
        <p>
          {i.status.replaceAll("_", " ")} · {i.source.method}
        </p>
        <p>Confidence unavailable · Human review required.</p>
        <details>
          <summary>Source evidence & extracted text</summary>
          {i.source.mime.startsWith("image/") && (
            <img
              src={`/intake/sources/${i.source_id}`}
              alt="Private uploaded source for review"
              style={{ maxWidth: "100%", maxHeight: 500, objectFit: "contain" }}
            />
          )}
          <a
            className="btn btn-secondary"
            href={`/intake/sources/${i.source_id}`}
          >
            Open / download private source
          </a>
          <pre style={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>
            {i.source.text_preview ||
              "No readable text. Use the source and enter values manually."}
          </pre>
          <small>SHA-256 {i.source.sha256}</small>
        </details>
        {[...i.source.warnings, ...i.warnings].map((warning, index) => (
          <p key={index}>{warning}</p>
        ))}
        {i.duplicates.length > 0 && (
          <div role="status">
            <strong>Suspected duplicates</strong>
            <ul>
              {i.duplicates.map((w) => (
                <li key={w}>{w}</li>
              ))}
            </ul>
          </div>
        )}
        {i.target_id && (
          <Link
            className="btn btn-primary"
            href={
              i.target_type === "documents"
                ? `/documents/view/${i.target_id}`
                : `/transactions/${i.target_id}`
            }
          >
            Open created draft / its current status
          </Link>
        )}
        {i.status === "review" &&
          auth.permissions.includes("intake.review") && (
            <>
              <form
                className="workflow-form"
                onSubmit={(e) => {
                  e.preventDefault();
                  form.put(`/intake/${i.id}`, { preserveScroll: true });
                }}
              >
                <ErrorSummary errors={form.errors} />
                <label className="workflow-actions">
                  <input
                    type="checkbox"
                    checked={form.data.included}
                    onChange={(e) => form.setData("included", e.target.checked)}
                  />
                  Include this candidate
                </label>
                <div className="workflow-grid">
                  <label>
                    Draft type
                    <select
                      value={form.data.mode}
                      onChange={(e) =>
                        form.setData({
                          ...form.data,
                          mode: e.target.value,
                          fields: {
                            ...f,
                            category_account_id: "",
                            contact_id: "",
                          },
                        })
                      }
                    >
                      <option value="expense">Expense transaction draft</option>
                      <option value="income">Income transaction draft</option>
                      <option value="bill">Vendor bill draft</option>
                    </select>
                  </label>
                  <label>
                    Supplier / vendor name
                    <input
                      maxLength={255}
                      value={f.vendor || ""}
                      onChange={(e) => field("vendor", e.target.value)}
                    />
                  </label>
                  {select(
                    "contact_id",
                    "Existing party (optional)",
                    p.suppliers.filter(
                      (x) =>
                        x.type === "both" ||
                        x.type ===
                          (form.data.mode === "income"
                            ? "customer"
                            : "supplier"),
                    ),
                  )}
                  <label>
                    Supplier invoice / receipt reference
                    <input
                      maxLength={100}
                      value={f.reference || ""}
                      onChange={(e) => field("reference", e.target.value)}
                    />
                  </label>
                  <label>
                    Source date
                    <input
                      type="date"
                      value={f.date || ""}
                      onChange={(e) => field("date", e.target.value)}
                    />
                  </label>
                  <label>
                    Due date · vendor bills
                    <input
                      type="date"
                      value={f.due_date || ""}
                      onChange={(e) => field("due_date", e.target.value)}
                    />
                  </label>
                  <label>
                    Currency
                    <select
                      value={f.currency || ""}
                      onChange={(e) =>
                        form.setData("fields", {
                          ...f,
                          currency: e.target.value,
                          exchange_rate: configuredRate(
                            p.currencyConfiguration,
                            company?.base_currency || "NGN",
                            e.target.value,
                            f.date || "",
                          ),
                        })
                      }
                    >
                      <option value="">Choose source currency</option>
                      {p.currencyConfiguration.enabledCurrencies.map((c) => (
                        <option key={c} value={c}>
                          {c}
                        </option>
                      ))}
                    </select>
                  </label>
                  <label>
                    Exchange rate · base per source currency
                    <input
                      type="number"
                      step="0.00000001"
                      min="0.00000001"
                      value={f.exchange_rate || ""}
                      onChange={(e) => field("exchange_rate", e.target.value)}
                    />
                  </label>
                  {select(
                    "category_account_id",
                    "Reviewed category",
                    p.accounts.filter((x) =>
                      (form.data.mode === "income"
                        ? ["income", "other_income"]
                        : ["expense", "cost_of_sales"]
                      ).includes(x.type || ""),
                    ),
                  )}
                  {select(
                    "cash_account_id",
                    "Cash / bank · transaction drafts",
                    p.cashAccounts,
                  )}
                  {select(
                    "tax_code_id",
                    "TaxCode · leave none only when no VAT",
                    p.taxCodes,
                  )}
                  {select("project_id", "Project (optional)", p.projects)}
                </div>
                <label>
                  Narration
                  <input
                    maxLength={255}
                    value={f.description || ""}
                    onChange={(e) => field("description", e.target.value)}
                  />
                </label>
                <fieldset>
                  <legend>Reviewed lines</legend>
                  {f.lines.map((line, index) => (
                    <div className="workflow-row workflow-grid" key={index}>
                      <label>
                        Line {index + 1} description
                        <input
                          maxLength={255}
                          value={line.description}
                          onChange={(e) =>
                            field(
                              "lines",
                              f.lines.map((row, n) =>
                                n === index
                                  ? { ...row, description: e.target.value }
                                  : row,
                              ),
                            )
                          }
                        />
                      </label>
                      <label>
                        Quantity
                        <input
                          type="number"
                          step="0.0001"
                          min="0.0001"
                          value={line.quantity}
                          onChange={(e) =>
                            field(
                              "lines",
                              f.lines.map((row, n) =>
                                n === index
                                  ? { ...row, quantity: e.target.value }
                                  : row,
                              ),
                            )
                          }
                        />
                      </label>
                      <label>
                        Unit price
                        <input
                          type="number"
                          step="0.01"
                          min="0"
                          value={line.unit_price}
                          onChange={(e) =>
                            field(
                              "lines",
                              f.lines.map((row, n) =>
                                n === index
                                  ? { ...row, unit_price: e.target.value }
                                  : row,
                              ),
                            )
                          }
                        />
                      </label>
                      <button
                        type="button"
                        className="btn btn-secondary"
                        onClick={() =>
                          field(
                            "lines",
                            f.lines.filter((_, n) => n !== index),
                          )
                        }
                      >
                        Remove line {index + 1}
                      </button>
                    </div>
                  ))}
                  <button
                    type="button"
                    className="btn btn-secondary"
                    disabled={f.lines.length >= 100}
                    onClick={() =>
                      field("lines", [
                        ...f.lines,
                        { description: "", quantity: "1", unit_price: "" },
                      ])
                    }
                  >
                    Add reviewed line
                  </button>
                </fieldset>
                <div className="workflow-grid">
                  {(["subtotal", "tax", "total"] as const).map((key) => (
                    <label key={key}>
                      Source {key}
                      <input
                        type="number"
                        step="0.01"
                        min="0"
                        value={f[key] || ""}
                        onChange={(e) => field(key, e.target.value)}
                      />
                    </label>
                  ))}
                </div>
                <p>
                  Lines and the chosen TaxCode must match these source amounts
                  exactly. Tax is never invented to force a match.
                </p>
                <button
                  className="btn btn-secondary"
                  disabled={form.processing}
                >
                  Save reviewed candidate
                </button>
              </form>
              <div className="workflow-form">
                <p>
                  {form.isDirty
                    ? "Save your edited candidate before creating its draft."
                    : "Review saved values and source, then confirm the draft action."}
                </p>
                <label className="workflow-actions">
                  <input
                    type="checkbox"
                    checked={confirmed}
                    onChange={(e) => setConfirmed(e.target.checked)}
                  />
                  I checked the source, amounts, currency, tax, accounts and
                  dates.
                </label>
                <label className="workflow-actions">
                  <input
                    type="checkbox"
                    checked={duplicateConfirmed}
                    onChange={(e) => setDuplicateConfirmed(e.target.checked)}
                  />
                  I compared any suspected duplicates and intentionally proceed.
                </label>
                <label>
                  Duplicate override reason (required when warned)
                  <input
                    minLength={8}
                    maxLength={500}
                    value={duplicateReason}
                    onChange={(e) => setDuplicateReason(e.target.value)}
                  />
                </label>
                <button
                  className="btn btn-primary"
                  disabled={
                    !confirmed || form.isDirty || !form.data.included || busy ||
                    !auth.permissions.includes(i.mode === "bill" ? "documents.create" : "transactions.prepare")
                  }
                  onClick={() => action("approve")}
                >
                  {i.mode === "bill"
                    ? "Create Vendor Bill Draft"
                    : i.mode === "income"
                      ? "Create Income Transaction Draft"
                      : "Create Expense Transaction Draft"}
                </button>
                <p>
                  Creates a draft only. Normal approval and period checks apply
                  when posted.
                </p>
                <details>
                  <summary>Reject this candidate</summary>
                  <label>
                    Rejection reason
                    <textarea
                      minLength={5}
                      maxLength={500}
                      value={reason}
                      onChange={(e) => setReason(e.target.value)}
                    />
                  </label>
                  <button
                    className="btn btn-secondary"
                    disabled={reason.trim().length < 5 || busy}
                    onClick={() => action("reject")}
                  >
                    Reject candidate and retain source
                  </button>
                </details>
              </div>
            </>
          )}
      </div>
    </Card>
  );
}
export default function IntakeInbox(p: Props) {
  const { auth, errors } = usePage<SharedProps>().props;
  const hostOcrMissing = !p.ocrAvailable || !p.pdfOcrAvailable;
  const browserOcrAllowed = p.browserOcrEnabled !== false;
  const upload = useForm<{ mode: string; files: File[] }>({
    mode: "expense",
    files: [],
  });
  const [useBrowserOcr, setUseBrowserOcr] = useState<boolean>(
    browserOcrAllowed && hostOcrMissing,
  );
  const [ocrStatus, setOcrStatus] = useState<string | null>(null);
  const [ocrWarnings, setOcrWarnings] = useState<string[]>([]);
  const [uploadErrors, setUploadErrors] = useState<Record<string, string>>({});
  const [submitting, setSubmitting] = useState<boolean>(false);

  const hasOcrCandidate = upload.data.files.some(
    (file) => isOcrCandidateFile(file) !== null,
  );

  const handleCaptureSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (submitting || upload.processing || !upload.data.files.length) return;

    setUploadErrors({});
    setOcrWarnings([]);

    if (!browserOcrAllowed || !useBrowserOcr || !hasOcrCandidate) {
      upload.post("/intake", {
        forceFormData: true,
        onSuccess: () => upload.reset("files"),
      });
      return;
    }

    setSubmitting(true);
    try {
      setOcrStatus("Preparing browser OCR for scanned PDFs and images…");
      const { results, warnings } = await extractFilesInBrowser(
        upload.data.files,
        p.pdfOcrPageLimit,
        (progress) => {
          const pct =
            typeof progress.percent === "number"
              ? ` (${progress.percent}%)`
              : "";
          setOcrStatus(
            `File ${progress.fileIndex}/${progress.totalFiles} · ${progress.fileName}: ${progress.stage}${pct}`,
          );
        },
      );
      if (warnings.length) {
        setOcrWarnings(warnings);
      }

      setOcrStatus("Uploading files and extracted text to Review Inbox…");
      const formData = new FormData();
      formData.append("mode", upload.data.mode);
      upload.data.files.forEach((file) => {
        formData.append("files[]", file);
      });
      if (Object.keys(results).length > 0) {
        formData.append("client_ocr", JSON.stringify(results));
      }

      router.post("/intake", formData, {
        preserveScroll: true,
        onSuccess: () => {
          upload.reset("files");
          setOcrStatus(null);
        },
        onError: (errs) => {
          setUploadErrors(errs as Record<string, string>);
          setOcrStatus(null);
        },
        onFinish: () => {
          setSubmitting(false);
          setOcrStatus(null);
        },
      });
    } catch (err) {
      setOcrWarnings([
        err instanceof Error
          ? `Browser OCR stopped: ${err.message}. Try uploading again or disable browser OCR for manual review.`
          : "Browser OCR stopped unexpectedly. Try uploading again or disable browser OCR for manual review.",
      ]);
      setSubmitting(false);
      setOcrStatus(null);
    }
  };

  const mergedUploadErrors = { ...upload.errors, ...uploadErrors };
  const isBusy = submitting || upload.processing;

  return (
    <AppLayout>
      <Head title="Review Inbox" />
      <div className="workflow-section">
        <div className="workflow-actions">
          <span>
            Receipt Scanning <ContextHelp topic="receipt-scanning" />
          </span>
          <span>
            Vendor Bill Review <ContextHelp topic="vendor-bill-review" />
          </span>
          <span>
            Import Conflicts <ContextHelp topic="import-conflicts" />
          </span>
        </div>
        <Title
          title="Review Inbox"
          sub="Capture → Extract → Review → Create a draft → Normal approval"
          actions={
            <Link className="btn btn-secondary" href="/transactions">
              Transactions
            </Link>
          }
        />
        <ErrorSummary errors={errors} />
        {auth.permissions.includes("intake.create") && (
          <Card title="Capture receipts or supplier bills">
            <form className="workflow-form" onSubmit={handleCaptureSubmit}>
              <ErrorSummary errors={mergedUploadErrors} />
              <label>
                Intake purpose
                <select
                  value={upload.data.mode}
                  onChange={(e) => upload.setData("mode", e.target.value)}
                >
                  <option value="expense">
                    Expense receipt → transaction draft
                  </option>
                  <option value="income">
                    Income source → income transaction draft
                  </option>
                  <option value="bill">
                    Supplier invoice → vendor bill draft
                  </option>
                </select>
              </label>
              <label>
                Source files · up to 10 files, 10 MiB each, 25 MiB per batch
                <input
                  type="file"
                  multiple
                  accept="image/png,image/jpeg,image/webp,.pdf,.txt,.csv,.xlsx,.xls,.docx"
                  onChange={(e) =>
                    upload.setData("files", Array.from(e.target.files || []))
                  }
                />
              </label>
              <label>
                Take a receipt photo
                <input
                  type="file"
                  accept="image/*"
                  capture="environment"
                  onChange={(e) =>
                    upload.setData(
                      "files",
                      [
                        ...upload.data.files,
                        ...Array.from(e.target.files || []),
                      ].slice(0, 10),
                    )
                  }
                />
              </label>
              <p>{upload.data.files.map((f) => f.name).join(", ")}</p>
              <p>
                Structured workbooks: one candidate per row, up to 500 rows. Use
                vendor, reference, date, due_date, currency, subtotal, tax,
                total, description, quantity and unit_price headers. Formula
                cells are not executed.
              </p>
              {browserOcrAllowed ? (
                <label
                  style={{
                    display: "flex",
                    alignItems: "center",
                    gap: "0.5rem",
                    cursor: "pointer",
                    fontWeight: 500,
                  }}
                >
                  <input
                    type="checkbox"
                    checked={useBrowserOcr}
                    onChange={(e) => setUseBrowserOcr(e.target.checked)}
                    style={{ width: "auto", margin: 0 }}
                  />
                  <span>
                    Read scanned PDFs &amp; receipt photos in your browser (free
                    local pdf.js + Tesseract.js OCR)
                  </span>
                </label>
              ) : (
                <p style={{ margin: 0, fontSize: "0.875rem", color: "var(--tsl-text-muted)" }}>
                  Browser OCR is currently disabled by your administrator (manageable in{" "}
                  <Link href="/admin/settings">Admin Settings → Account &amp; Security</Link>).
                </p>
              )}
              <p>
                {!browserOcrAllowed
                  ? "Uploaded files will be retained for server extraction or manual review."
                  : hostOcrMissing
                    ? `Browser OCR (pdf.js + Tesseract.js) is active for scanned PDFs (up to ${p.pdfOcrPageLimit} pages per file) and receipt photos — runs free inside your browser with no server OCR required. First scan downloads ~4 MB of English OCR data once and caches it locally.`
                    : `Host OCR is available (up to ${p.pdfOcrPageLimit} pages per PDF). You can also enable browser OCR above to extract scanned PDFs and receipt photos locally before uploading.`}{" "}
                Use one PDF per receipt or invoice and verify every extracted
                amount against the retained source before approval.
              </p>
              {ocrStatus && (
                <div
                  role="status"
                  aria-live="polite"
                  style={{
                    padding: "0.75rem 1rem",
                    borderRadius: "8px",
                    background: "rgba(37, 99, 235, 0.08)",
                    border: "1px solid rgba(37, 99, 235, 0.25)",
                    color: "#1e3a8a",
                    fontSize: "0.9rem",
                    fontWeight: 500,
                  }}
                >
                  {ocrStatus}
                </div>
              )}
              {ocrWarnings.length > 0 && (
                <div
                  role="alert"
                  style={{
                    padding: "0.75rem 1rem",
                    borderRadius: "8px",
                    background: "rgba(217, 119, 6, 0.1)",
                    border: "1px solid rgba(217, 119, 6, 0.3)",
                    color: "#92400e",
                    fontSize: "0.875rem",
                  }}
                >
                  {ocrWarnings.map((warning, idx) => (
                    <div key={idx}>{warning}</div>
                  ))}
                </div>
              )}
              <button
                className="btn btn-primary"
                disabled={isBusy || !upload.data.files.length}
              >
                {isBusy
                  ? ocrStatus
                    ? "Running browser OCR…"
                    : "Extracting private source candidates…"
                  : "Capture & extract for review"}
              </button>
            </form>
          </Card>
        )}
        <div className="workflow-actions">
          {[
            ["", "All candidates"],
            ["review", "Needs review"],
            ["draft_created", "Drafts created"],
            ["rejected", "Rejected"],
          ].map(([status, label]) => (
            <button
              className="btn btn-secondary"
              key={status}
              onClick={() =>
                router.get("/intake", { status, batch: p.filters.batch || "" })
              }
            >
              {label}
            </button>
          ))}
          {p.filters.batch && (
            <Link className="btn btn-secondary" href="/intake">
              Show all batches
            </Link>
          )}
        </div>
        {p.items.data.map((item) => (
          <Candidate key={`${item.id}:${item.revision}`} item={item} p={p} />
        ))}
        {!p.items.data.length && (
          <Card title="No candidates in this view">
            <p>Capture a source file or choose another review status.</p>
          </Card>
        )}
        <Pagination p={p.items} />
      </div>
    </AppLayout>
  );
}
