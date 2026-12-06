import React, { useEffect, useRef, useState } from "react";
import { FinancialClassification, sourceClassification, type ClassificationSelection } from "@/Components/FinancialClassification";
import { Head, Link, useForm, usePage } from "@inertiajs/react";
import axios from "axios";
import {
  ArrowDown,
  ArrowLeft,
  ArrowUp,
  Eye,
  Plus,
  Save,
  Trash2,
} from "lucide-react";
import AppLayout from "@/Layouts/AppLayout";
import {
  Card,
  ErrorSummary,
  generateUUID,
  minorToDecimal,
  Money,
  Title,
} from "@/Components/UI";
import ContextHelp from "@/Components/ContextHelp";
import GuidedWalkthrough from "@/Components/GuidedWalkthrough";
import { companyToday } from "@/calendar";
import { SharedProps } from "@/types";
import {
  CustomerSnapshot,
  DocumentAccounting,
  defaultLayout,
  Layout,
  PaymentTerms,
  StudioFormProps,
} from "./studio-types";
import "../../../css/document-studio.css";
import { draftCacheKey, recoverDraft, selectRecoveryDraft, useDocumentAutosave } from "./useDocumentAutosave";
import DraftSaveStatus from "./DraftSaveStatus";
import DocumentCatalogPicker from "./DocumentCatalogPicker";

type Line = {
  description: string;
  product_id?: string;
  account_id: string;
  quantity: string;
  unit_price: string;
  tax_code_id: string;
  discount_rate: string;
  uom: string;
  brand: string;
  custom_values: Record<string, string>;
};
type Preview = {
  calculation_hash: string;
  presentation_hash: string;
  html: string;
  subtotal_minor: number;
  tax_minor: number;
  total_minor: number;
  warnings: (string | { message: string })[];
};
type FormData = ClassificationSelection & {
  document_revision: number;
  contact_mode: "existing" | "manual";
  contact_id: string;
  customer: CustomerSnapshot;
  save_customer: boolean;
  project_id: string;
  service_contract_id: string;
  issue_date: string;
  due_date: string;
  currency: string;
  exchange_rate: string;
  reference: string;
  notes: string;
  terms: string;
  template_id: string;
  bank_account_ids: number[];
  signatory_ids: number[];
  payment_terms: PaymentTerms;
  presentation: Layout;
  lines: Line[];
  idempotency_key: string;
  expected_revision: string;
  accounting?: DocumentAccounting;
};
const names: Record<string, string> = {
  invoice: "Sales invoice",
  quote: "Quotation",
  proforma: "Proforma invoice",
  bill: "Bill",
};
/** The acceptance section is a document invariant, never a visibility preference. */
function requiredSignatureLayout(layout: Layout): Layout {
  const blocks = layout.blocks.map((block) =>
    block.key === "signatories" ? { ...block, visible: true } : block,
  );
  if (!blocks.some((block) => block.key === "signatories")) {
    blocks.push({ key: "signatories", visible: true, align: "left" });
  }
  return { ...layout, blocks };
}
const blankCustomer: CustomerSnapshot = {
  name: "",
  address: "",
  contact_person: "",
  email: "",
  phone: "",
  tax_id: "",
};
const day = (value?: string | null) => value?.split("T")[0] || "";
const reorder = <T,>(items: T[], index: number, step: number): T[] => {
  const next = [...items];
  [next[index], next[index + step]] = [next[index + step], next[index]];
  return next;
};
function plusDays(value: string, days: number) {
  const date = new Date(`${value}T12:00:00Z`);
  date.setUTCDate(date.getUTCDate() + days);
  return date.toISOString().slice(0, 10);
}
function Panel({
  title,
  help,
  children,
  open = false,
}: {
  title: string;
  help?: string;
  children: React.ReactNode;
  open?: boolean;
}) {
  return (
    <Card>
      <details open={open}>
        <summary className="studio-panel-toggle">{title}</summary>
        <div className="studio-panel-body">
          {help && <ContextHelp topic={help} />}
          {children}
        </div>
      </details>
    </Card>
  );
}
/** Keep the server's paper layout intact at every screen width. */
export function DocumentPaper({ html }: { html: string }) {
  const container = useRef<HTMLDivElement>(null),
    frame = useRef<HTMLIFrameElement>(null);
  const [scale, setScale] = useState(1),
    [height, setHeight] = useState(1123);
  useEffect(() => {
    if (!container.current) return;
    const observer = new ResizeObserver((entries) =>
      setScale(Math.min(1, entries[0].contentRect.width / 794)),
    );
    observer.observe(container.current);
    return () => observer.disconnect();
  }, []);
  return (
    <div
      ref={container}
      className="studio-preview-canvas"
      style={{ height: height * scale }}
    >
      <iframe
        ref={frame}
        title="Final document preview"
        sandbox="allow-same-origin"
        srcDoc={html}
        style={{ height, transform: `scale(${scale})` }}
        onLoad={() => {
          const doc = frame.current?.contentDocument;
          const measure = () =>
            setHeight(
              Math.max(1123, doc?.documentElement.scrollHeight || 1123),
            );
          measure();
          void doc?.fonts.ready.then(measure);
          doc?.querySelectorAll("img").forEach((img) => {
            if (!img.complete)
              img.addEventListener("load", measure, { once: true });
          });
        }}
      />
    </div>
  );
}

export default function DocumentStudio({
  dimensionOptions,
  type,
  contacts = [],
  projects = [],
  accounts = [],
  taxCodes = [],
  document: saved,
  studioSettings,
  studioWarnings = [],
  preselectedContactId,
  preselectedProjectId,
  preselectedContractId,
  serviceContracts = [],
  preselectedTemplateId,
  draft,
  drafts = [],
}: StudioFormProps) {
  const { auth, company } = usePage<SharedProps>().props;
  const defaults = studioSettings?.defaults || {},
    config = saved?.presentation || {};
  const base = company?.base_currency || "NGN",
    today = companyToday(company?.timezone);
  const newLine = (): Line => ({
    description: "",
    product_id: "",
    account_id: "",
    quantity: "1",
    unit_price: "0.00",
    tax_code_id: "",
    discount_rate: "0",
    uom: "",
    brand: "",
    custom_values: {},
  });
  const resolveRate = (currency: string, date: string) =>
    currency === base
      ? "1.00000000"
      : (studioSettings?.currencyRates || [])
          .filter(
            (rate) =>
              rate.currency === currency &&
              rate.active &&
              day(rate.effective_date) <= date,
          )
          .sort((a, b) =>
            day(b.effective_date).localeCompare(day(a.effective_date)),
          )[0]?.rate || "";
  const initialContact = contacts.find(
    (contact) => contact.id === preselectedContactId,
  );
  const initialDueDays =
    initialContact?.payment_terms_days ?? defaults.due_days;
  const initialCurrency =
    saved?.currency || initialContact?.currency || defaults.currency || base;
  const initialTemplate = studioSettings?.templates.find(template => template.id === preselectedTemplateId);
  const initialForm: FormData = {
    contact_mode: saved?.contact_id || initialContact ? "existing" : "manual",
    contact_id: String(saved?.contact_id || initialContact?.id || ""),
    customer: Object.fromEntries(
      Object.keys(blankCustomer).map((key) => [
        key,
        saved?.customer_snapshot?.[key as keyof CustomerSnapshot] || "",
      ]),
    ) as CustomerSnapshot,
    save_customer: false,
    ...sourceClassification(saved),
    project_id: String(saved?.project_id || preselectedProjectId || ""),
    service_contract_id: String(saved?.service_contract_id || preselectedContractId || ""),
    issue_date: day(saved?.issue_date) || today,
    due_date: saved
      ? day(saved.due_date)
      : initialDueDays !== undefined && initialDueDays !== null
        ? plusDays(today, initialDueDays)
        : "",
    currency: initialCurrency,
    exchange_rate: saved
      ? String(saved.exchange_rate)
      : resolveRate(initialCurrency, today),
    reference: saved?.reference || "",
    notes: saved?.notes ?? defaults.notes ?? "",
    terms: saved?.terms ?? defaults.terms ?? "",
    template_id: String(config.template_id || initialTemplate?.id || defaults.template_id || ""),
    bank_account_ids:
      config.bank_account_ids ?? defaults.bank_account_ids ?? [],
    signatory_ids: [],
    payment_terms: config.payment_terms ||
      defaults.payment_terms || {
        mode: "text",
        text: "",
        stages: [
          { label: "Advance on order confirmation", percentage: "70" },
          { label: "Balance on completion", percentage: "30" },
        ],
      },
    presentation: requiredSignatureLayout(structuredClone(
      config.layout || initialTemplate?.schema || defaults.presentation || defaultLayout,
    )),
    lines: saved?.lines?.map((line) => ({
      description: line.description,
      product_id: String(line.product_id || ""),
      account_id: String(line.account_id || ""),
      quantity: String(line.quantity),
      unit_price: minorToDecimal(line.unit_price_minor),
      tax_code_id: String(line.tax_code_id || ""),
      discount_rate: String(line.discount_rate),
      uom: line.uom || "",
      brand: line.brand || "",
      custom_values: line.metadata?.custom_values || {},
    })) || [newLine()],
    idempotency_key: generateUUID(),
    expected_revision: saved?.draft_revision || "",
    document_revision: saved?.revision_number || 1,
    accounting: saved?.accounting || (saved ? undefined : {
      account_id: "", sales_category: "", discount_type: "none", discount_value: "0",
      tax_code_id: String(defaults.default_tax_code_id || ""),
    }),
  };
  const [recoveryDraft] = useState(() => selectRecoveryDraft(draft, auth.user?.id, company?.id, type, saved?.id, saved?.revision_number || 1));
  const cacheKey = draftCacheKey(auth.user?.id, company?.id, recoveryDraft?.uuid || "new");
  const recoveredForm = recoverDraft(initialForm, recoveryDraft, cacheKey);
  const form = useForm<FormData>({ ...recoveredForm, presentation: requiredSignatureLayout(recoveredForm.presentation) });
  const invoiceContracts = type === "invoice" ? serviceContracts.filter(
    contract => String(contract.project_id) === form.data.project_id && day(contract.agreed_on) <= form.data.issue_date,
  ) : [];
  const [catalogLabels, setCatalogLabels] = useState<Record<string, string>>(() =>
    Object.fromEntries((saved?.lines || []).filter((line) => line.product_id && line.sku_snapshot)
      .map((line) => [String(line.product_id), line.sku_snapshot || ""])));
  const autosave = useDocumentAutosave({ draft: recoveryDraft, type, documentId: saved?.id, documentRevision: saved?.revision_number || 1, userId: auth.user?.id, companyId: company?.id,
    data: form.data, onRecover: (payload) => form.setData({ ...initialForm, ...payload, presentation: requiredSignatureLayout(payload.presentation || initialForm.presentation) }) });
  const setAccounting = (changes: Partial<DocumentAccounting>) => form.setData("accounting", {
    account_id: "", sales_category: "", discount_type: "none", discount_value: "0", tax_code_id: "",
    ...form.data.accounting, ...changes,
  });
  const perLineVat = form.data.accounting?.tax_mode === "line";
  const applicableTaxCodes = taxCodes.filter((tax) =>
    (!tax.usage || tax.usage === "both" || tax.usage === (type === "bill" ? "purchase" : "sales"))
    && (!tax.effective_from || day(tax.effective_from) <= form.data.issue_date)
    && (!tax.effective_to || day(tax.effective_to) >= form.data.issue_date));
  function changeVatMode(perLine: boolean) {
    form.setData((data) => {
      if (!data.accounting) return data;
      const prior = data.accounting.tax_code_id;
      return {
        ...data,
        accounting: { ...data.accounting, tax_mode: perLine ? "line" : undefined, tax_code_id: perLine ? "" : prior },
        lines: perLine ? data.lines.map((line) => ({ ...line, tax_code_id: prior || line.tax_code_id })) : data.lines,
        presentation: perLine && data.presentation.columns.filter((column) => column.visible).length < 8 ? {
          ...data.presentation,
          columns: data.presentation.columns.map((column) => column.key === "tax" ? { ...column, visible: true } : column),
        } : data.presentation,
      };
    });
  }
  const [preview, setPreview] = useState<Preview | null>(null),
    [previewRequested, setPreviewRequested] = useState(false),
    [previewBusy, setPreviewBusy] = useState(false),
    [previewError, setPreviewError] = useState(""),
    [previewKey, setPreviewKey] = useState("");
  const [previewGeneration, setPreviewGeneration] = useState(0);
  const [pdfBusy, setPdfBusy] = useState(false),
    [pdfProof, setPdfProof] = useState<{ url: string; key: string } | null>(
      null,
    );
  useEffect(
    () => () => {
      if (pdfProof) URL.revokeObjectURL(pdfProof.url);
    },
    [pdfProof],
  );
  const [customLabel, setCustomLabel] = useState(""),
    [rateManual, setRateManual] = useState(Boolean(saved));
  const previewPanel = useRef<HTMLElement>(null),
    currentKey = JSON.stringify(form.data);
  const previewCurrent = Boolean(
      preview && previewKey === currentKey && !previewBusy,
    ),
    canCreate = auth.permissions.includes("documents.create");
  useEffect(() => {
    if (!previewRequested) return;
    const controller = new AbortController();
    setPreviewBusy(true);
    setPreviewError("");
    const timer = window.setTimeout(() => {
      axios
        .post<Preview>(
          saved
            ? `/documents/view/${saved.id}/preview`
            : `/documents/${type}/preview`,
          form.data,
          {
            signal: controller.signal,
            headers: { Accept: "application/json" },
          },
        )
        .then((response) => {
          if (!controller.signal.aborted) {
            setPreview(response.data);
            setPreviewKey(currentKey);
          }
        })
        .catch((error) => {
          if (controller.signal.aborted) return;
          const errors = error.response?.data?.errors;
          setPreviewError(
            errors
              ? Object.values(errors).flat().join(" ")
              : error.response?.data?.message ||
                  "Preview could not be generated. Check your connection and try again.",
          );
        })
        .finally(() => {
          if (!controller.signal.aborted) setPreviewBusy(false);
        });
    }, 650);
    return () => {
      window.clearTimeout(timer);
      controller.abort();
    };
  }, [currentKey, previewRequested, previewGeneration, type, saved?.id]);
  const requestPreview = () => {
    setPreviewGeneration((value) => value + 1);
    setPreviewRequested(true);
    previewPanel.current?.scrollIntoView({
      behavior: "smooth",
      block: "start",
    });
  };
  const updateLine = (
    index: number,
    key: keyof Line,
    value: string | Record<string, string>,
  ) =>
    form.setData(
      "lines",
      form.data.lines.map((line, i) =>
        i === index ? { ...line, [key]: value } : line,
      ),
    );
  const setLayout = (changes: Partial<Layout>) =>
    form.setData("presentation", requiredSignatureLayout({ ...form.data.presentation, ...changes }));
  const toggle = (key: "bank_account_ids", id: number) =>
    form.setData(
      key,
      form.data[key].includes(id)
        ? form.data[key].filter((value) => value !== id)
        : [...form.data[key], id],
    );
  const setPreset = (advance: number) =>
    form.setData("payment_terms", {
      ...form.data.payment_terms,
      mode: "percentage",
      stages:
        advance === 100
          ? [{ label: "Full payment on order confirmation", percentage: "100" }]
          : [
              {
                label: "Advance on order confirmation",
                percentage: String(advance),
              },
              {
                label: "Balance on successful completion",
                percentage: String(100 - advance),
              },
            ],
    });
  const requestPdfProof = async () => {
    setPdfBusy(true);
    setPreviewError("");
    try {
      const response = await axios.post<Blob>(
        saved
          ? `/documents/view/${saved.id}/preview.pdf`
          : `/documents/${type}/preview.pdf`,
        form.data,
        { responseType: "blob" },
      );
      setPdfProof({ url: URL.createObjectURL(response.data), key: currentKey });
    } catch {
      setPreviewError(
        "The PDF proof could not be generated. Refresh the preview and try again.",
      );
    } finally {
      setPdfBusy(false);
    }
  };
  const submit = (event: React.FormEvent) => {
    event.preventDefault();
    if (!previewCurrent) {
      requestPreview();
      return;
    }
    form.transform((data) => ({
      ...data,
      draft_id: autosave.uuid,
      expected_calculation_hash: preview?.calculation_hash,
      expected_presentation_hash: preview?.presentation_hash,
    }));
    if (saved)
      form.put(`/documents/view/${saved.id}`, {
        preserveScroll: true,
        onError: () => setPreviewKey(""),
        onSuccess: () => autosave.consumed(),
      });
    else
      form.post(`/documents/${type}`, {
        headers: { "Idempotency-Key": form.data.idempotency_key },
        onError: () => setPreviewKey(""),
        onSuccess: () => autosave.consumed(),
      });
  };
  const allowedAccounts = accounts.filter(
    (account) =>
      (type === "bill" ? ["expense", "cost_of_sales", "asset"] : ["income", "other_income"]).includes(account.type) &&
      !["cash", "bank", "receivable", "payable", "tax"].includes(
        account.subtype || "",
      ),
  );
  const currencies = [
    ...new Set([
      base,
      ...(studioSettings?.enabledCurrencies || []),
      form.data.currency,
    ]),
  ];
  const field = (
    label: string,
    id: string,
    value: string,
    onChange: (value: string) => void,
    inputType = "text",
    required = false,
  ) => (
    <div className="form-group">
      <label htmlFor={id}>{label}</label>
      <input
        id={id}
        type={inputType}
        value={value}
        onChange={(event) => onChange(event.target.value)}
        required={required}
        maxLength={255}
      />
    </div>
  );
  const check = (
    label: string,
    checked: boolean,
    action: () => void,
    disabled = false,
  ) => (
    <label className="studio-check">
      <input
        type="checkbox"
        checked={checked}
        onChange={action}
        disabled={disabled}
      />
      {label}
    </label>
  );
  return (
    <AppLayout>
      <Head
        title={`${saved ? "Edit" : "Create"} ${names[type]} · Document Studio`}
      />
      <Title
        title="Document Studio"
        sub={`${saved ? `Editing ${saved.number}` : `New ${names[type]}`} · Create, review the final output, then save a draft.`}
        actions={
          <Link
            href={saved ? `/documents/view/${saved.id}` : `/documents/${type}`}
            className="btn btn-secondary"
          >
            <ArrowLeft size={15} /> Back
          </Link>
        }
      />
      <div className="studio-steps" aria-label="Document workflow">
        <span className="current">1 · Create & adjust</span>
        <span>2 · Preview & validate</span>
        <span>3 · Save draft</span>
        <span>4 · Approve & export</span>
        <GuidedWalkthrough />
      </div>
      <DraftSaveStatus status={autosave.status} savedAt={autosave.savedAt} type={type} uuid={autosave.uuid} drafts={drafts} documentId={saved?.id}
        onRetry={() => { void autosave.flush(); }} onLatest={() => { void autosave.loadLatest(); }} onSeparate={autosave.saveSeparately} />
      <ErrorSummary errors={form.errors} />
      {[...studioWarnings, ...(studioSettings?.defaultWarnings || [])].map(
        (warning, index) => (
          <p className="studio-editor-warning" key={index}>
            {warning}
          </p>
        ),
      )}
      <form onSubmit={submit} className="studio-grid">
        <div className="studio-compose">
          <section data-tour="studio-customer">
            <Card
              title={type === "bill" ? "Who supplied this bill?" : "Who is this document for?"}
              actions={<ContextHelp topic="customers" />}
            >
              <div className="studio-choice">
                <label>
                  <input
                    type="radio"
                    name="customer_mode"
                    checked={form.data.contact_mode === "existing"}
                    onChange={() =>
                      form.setData((data) => ({
                        ...data,
                        contact_mode: "existing",
                        save_customer: false,
                      }))
                    }
                  />{" "}
                  Choose a saved {type === "bill" ? "supplier" : "customer"}
                </label>
                <label>
                  <input
                    type="radio"
                    name="customer_mode"
                    checked={form.data.contact_mode === "manual"}
                    onChange={() =>
                      form.setData((data) => ({
                        ...data,
                        contact_mode: "manual",
                        contact_id: "",
                      }))
                    }
                  />{" "}
                  Enter {type === "bill" ? "supplier" : "customer"} details
                </label>
              </div>
              {form.data.contact_mode === "existing" ? (
                <div className="form-group">
                  <label htmlFor="contact_id">{type === "bill" ? "Supplier" : "Customer"}</label>
                  <select
                    id="contact_id"
                    value={form.data.contact_id}
                    onChange={(event) =>
                      form.setData("contact_id", event.target.value)
                    }
                    required
                  >
                    <option value="">Choose a {type === "bill" ? "supplier" : "customer"}</option>
                    {contacts.map((contact) => (
                      <option key={contact.id} value={contact.id}>
                        {contact.name}
                      </option>
                    ))}
                  </select>
                  <p className="studio-caption">
                    A copy of these details is kept with the document. If no
                    {type === "bill" ? "supplier" : "customer"} is saved yet, choose “Enter {type === "bill" ? "supplier" : "customer"} details”.
                  </p>
                </div>
              ) : (
                <div className="studio-fields">
                  {field(
                    type === "bill" ? "Supplier or business name" : "Customer or business name",
                    "customer_name",
                    form.data.customer.name,
                    (name) =>
                      form.setData("customer", { ...form.data.customer, name }),
                    "text",
                    true,
                  )}
                  {field(
                    "Contact person",
                    "customer_contact",
                    form.data.customer.contact_person,
                    (contact_person) =>
                      form.setData("customer", {
                        ...form.data.customer,
                        contact_person,
                      }),
                  )}
                  <div className="form-group wide">
                    <label htmlFor="customer_address">Address</label>
                    <textarea
                      id="customer_address"
                      rows={2}
                      maxLength={2000}
                      value={form.data.customer.address}
                      onChange={(event) =>
                        form.setData("customer", {
                          ...form.data.customer,
                          address: event.target.value,
                        })
                      }
                    />
                  </div>
                  {field(
                    "Email",
                    "customer_email",
                    form.data.customer.email,
                    (email) =>
                      form.setData("customer", {
                        ...form.data.customer,
                        email,
                      }),
                    "email",
                  )}
                  {field(
                    "Phone",
                    "customer_phone",
                    form.data.customer.phone,
                    (phone) =>
                      form.setData("customer", {
                        ...form.data.customer,
                        phone,
                      }),
                    "tel",
                  )}
                  {field(
                    type === "bill" ? "Supplier tax ID (optional)" : "Customer tax ID (optional)",
                    "customer_tax_id",
                    form.data.customer.tax_id,
                    (tax_id) =>
                      form.setData("customer", {
                        ...form.data.customer,
                        tax_id,
                      }),
                  )}
                  {auth.permissions.includes("contacts.manage") &&
                    check(
                      type === "bill" ? "Also save as a supplier for future documents" : "Also save as a customer for future documents",
                      form.data.save_customer,
                      () =>
                        form.setData("save_customer", !form.data.save_customer),
                    )}
                </div>
              )}
            </Card>
          </section>
          <Card
            title="Document details"
            actions={<ContextHelp topic="studio" />}
          >
            <div className="studio-fields">
              {field(
                "Issue date",
                "issue_date",
                form.data.issue_date,
                (issue_date) =>
                  form.setData((data) => ({
                    ...data,
                    issue_date,
                    exchange_rate: rateManual
                      ? data.exchange_rate
                      : resolveRate(data.currency, issue_date),
                  })),
                "date",
                true,
              )}
              {field(
                "Due date (optional)",
                "due_date",
                form.data.due_date,
                (value) => form.setData("due_date", value),
                "date",
              )}
              <div className="form-group">
                <label htmlFor="currency">Document currency</label>
                <select
                  id="currency"
                  value={form.data.currency}
                  onChange={(event) => {
                    const currency = event.target.value;
                    setRateManual(false);
                    form.setData((data) => ({
                      ...data,
                      currency,
                      exchange_rate: resolveRate(currency, data.issue_date),
                      lines: data.lines.map((line) => line.product_id ? { ...line, unit_price: "" } : line),
                    }));
                  }}
                >
                  {currencies.map((currency) => (
                    <option key={currency}>{currency}</option>
                  ))}
                </select>
              </div>
              <div className="form-group">
                <label htmlFor="exchange_rate">
                  1 {form.data.currency} equals how many {base}?{" "}
                  <ContextHelp topic="exchange-rates" />
                </label>
                <input
                  id="exchange_rate"
                  type="number"
                  step="0.00000001"
                  min="0.00000001"
                  value={form.data.exchange_rate}
                  readOnly={form.data.currency === base}
                  required
                  onChange={(event) => {
                    setRateManual(true);
                    form.setData("exchange_rate", event.target.value);
                  }}
                />
                <p className="studio-caption">
                  {rateManual
                    ? "Document override. Saved with this draft."
                    : "Uses the latest configured rate on or before the issue date."}
                </p>
                {!form.data.exchange_rate && (
                  <p className="studio-editor-warning">
                    No rate is configured for this date. Enter a manual rate.
                  </p>
                )}
              </div>
              <div className="form-group">
                <label htmlFor="project_id">Project (optional)</label>
                <select
                  id="project_id"
                  value={form.data.project_id}
                  onChange={(event) => form.setData(data => ({
                    ...data, project_id: event.target.value, service_contract_id: "",
                  }))}
                >
                  <option value="">No project</option>
                  {projects.map((project) => (
                    <option key={project.id} value={project.id}>
                      {project.name}
                    </option>
                  ))}
                </select>
              </div>
              {invoiceContracts.length > 0 && <div className="form-group">
                <label htmlFor="service_contract_id">Service contract</label>
                <select id="service_contract_id" value={form.data.service_contract_id}
                  onChange={event => form.setData("service_contract_id", event.target.value)}>
                  <option value="">{invoiceContracts.length > 1 ? "Choose the agreement for this invoice" : "Use the project agreement"}</option>
                  {invoiceContracts.map(contract => <option key={contract.id} value={contract.id}>{contract.reference}</option>)}
                </select>
              </div>}
              {["invoice", "bill"].includes(type) && <FinancialClassification
                options={dimensionOptions} value={form.data} select={(key, value) => form.setData(key, value)}
              />}
              {field(
                "Purchase order / reference",
                "reference",
                form.data.reference,
                (value) => form.setData("reference", value),
              )}
              {check(
                "Show client PO/reference on this document",
                form.data.presentation.reference_visible !== false,
                () =>
                  setLayout({
                    reference_visible:
                      form.data.presentation.reference_visible === false,
                  }),
              )}
            </div>
          </Card>
          <section data-tour="studio-items">
            <Card
              title="Items & services"
              actions={<ContextHelp topic="line-items" />}
            >
              <p className="studio-caption">
                Enter the goods or services. Preview calculates exact tax and
                totals on the server.
              </p>
              {form.data.lines.map((line, index) => (
                <article
                  className="studio-item"
                  key={index}
                  aria-label={`Item ${index + 1}`}
                >
                  <div className="studio-item-heading">
                    <strong>Item {index + 1}</strong>
                    <div className="studio-item-actions">
                      <button
                        type="button"
                        className="btn btn-secondary"
                        aria-label={`Move item ${index + 1} up`}
                        disabled={index === 0}
                        onClick={() =>
                          form.setData(
                            "lines",
                            reorder(form.data.lines, index, -1),
                          )
                        }
                      >
                        <ArrowUp size={16} />
                      </button>
                      <button
                        type="button"
                        className="btn btn-secondary"
                        aria-label={`Move item ${index + 1} down`}
                        disabled={index === form.data.lines.length - 1}
                        onClick={() =>
                          form.setData(
                            "lines",
                            reorder(form.data.lines, index, 1),
                          )
                        }
                      >
                        <ArrowDown size={16} />
                      </button>
                      <button
                        type="button"
                        className="btn btn-secondary"
                        aria-label={`Remove item ${index + 1}`}
                        disabled={form.data.lines.length === 1}
                        onClick={() =>
                          form.setData(
                            "lines",
                            form.data.lines.filter((_, i) => i !== index),
                          )
                        }
                      >
                        <Trash2 size={16} />
                      </button>
                    </div>
                  </div>
                  <DocumentCatalogPicker
                    type={type}
                    selected={line.product_id ? (catalogLabels[line.product_id] || "Catalog item linked") : ""}
                    onClear={() => updateLine(index, "product_id", "")}
                    onSelect={(item) => {
                      setCatalogLabels((labels) => ({ ...labels, [item.id]: item.sku }));
                      form.setData("lines", form.data.lines.map((entry, i) => i === index ? {
                        ...entry,
                        product_id: String(item.id),
                        description: item.name,
                        unit_price: form.data.currency === base && item.price_minor != null
                          ? minorToDecimal(item.price_minor)
                          : "",
                      } : entry));
                    }}
                  />
                  <div className="studio-item-core">
                    <div className="form-group description">
                      <label htmlFor={`description-${index}`}>
                        Description
                      </label>
                      <textarea
                        rows={2}
                        id={`description-${index}`}
                        value={line.description}
                        required
                        maxLength={4000}
                        placeholder="Item or service supplied; Enter adds a new line"
                        onChange={(event) =>
                          updateLine(index, "description", event.target.value)
                        }
                      />
                    </div>
                    <div className="form-group">
                      <label htmlFor={`quantity-${index}`}>Quantity</label>
                      <input
                        id={`quantity-${index}`}
                        type="number"
                        inputMode="decimal"
                        min="0.0001"
                        step="0.0001"
                        required
                        value={line.quantity}
                        onChange={(event) =>
                          updateLine(index, "quantity", event.target.value)
                        }
                      />
                    </div>
                    <div className="form-group">
                      <label htmlFor={`price-${index}`}>
                        Unit price · {form.data.currency}
                      </label>
                      <input
                        id={`price-${index}`}
                        type="number"
                        inputMode="decimal"
                        min="0"
                        step="0.01"
                        required
                        value={line.unit_price}
                        onChange={(event) =>
                          updateLine(index, "unit_price", event.target.value)
                        }
                      />
                    </div>
                  </div>
                  {perLineVat && <div className="form-group">
                    <label htmlFor={`line-vat-${index}`}>VAT for item {index + 1}</label>
                    <select id={`line-vat-${index}`} value={line.tax_code_id} onChange={(event) => updateLine(index, "tax_code_id", event.target.value)}>
                      <option value="">No VAT</option>
                      {line.tax_code_id && !applicableTaxCodes.some((tax) => String(tax.id) === line.tax_code_id) &&
                        <option value={line.tax_code_id} disabled>Review unavailable tax code</option>}
                      {applicableTaxCodes.map((tax) => <option key={tax.id} value={tax.id}>{tax.name} ({Number(tax.rate) * 100}%)</option>)}
                    </select>
                  </div>}
                  <details>
                    <summary>Brand, unit & custom details</summary>
                    <div className="studio-fields">
                      {field("Brand", `brand-${index}`, line.brand, (value) =>
                        updateLine(index, "brand", value),
                      )}
                      {field(
                        "Unit of measure (UOM)",
                        `uom-${index}`,
                        line.uom,
                        (value) => updateLine(index, "uom", value),
                      )}
                      {form.data.presentation.custom_columns.map((column) => (
                        <React.Fragment key={column.key}>
                          {field(
                            column.label,
                            `custom-${column.key}-${index}`,
                            line.custom_values[column.key] || "",
                            (value) =>
                              updateLine(index, "custom_values", {
                                ...line.custom_values,
                                [column.key]: value,
                              }),
                          )}
                        </React.Fragment>
                      ))}
                    </div>
                  </details>
                </article>
              ))}
              <button
                type="button"
                className="btn btn-secondary"
                onClick={() =>
                  form.setData("lines", [...form.data.lines, newLine()])
                }
                disabled={form.data.lines.length >= 500}
              >
                <Plus size={16} /> Add item
              </button>
            </Card>
          </section>
          <section data-tour="studio-accounting">
            <Panel title="Document totals & accounting" help="vat" open>
              {!form.data.accounting ? <div className="studio-editor-warning">
                <p>This historical draft keeps its saved line-level tax, discounts and account categories. These values remain intact until you explicitly replace them with document-level settings.</p>
                <button type="button" className="btn btn-secondary" onClick={() => setAccounting({})}>Use document-level settings</button>
              </div> : <>
                <p className="studio-caption">Discount applies once to the subtotal, then VAT applies to the discounted amount. The server calculates exact amounts in the preview.</p>
                <div className="studio-fields">
                  <div className="form-group">
                    <label htmlFor="document-discount-type">Document discount</label>
                    <select id="document-discount-type" value={form.data.accounting.discount_type} onChange={event => setAccounting({ discount_type: event.target.value as DocumentAccounting["discount_type"] })}>
                      <option value="none">No discount</option><option value="percentage">Percentage</option><option value="fixed">Fixed amount</option>
                    </select>
                  </div>
                  {form.data.accounting.discount_type !== "none" && <div className="form-group">
                    <label htmlFor="document-discount-value">{form.data.accounting.discount_type === "percentage" ? "Discount (%)" : `Discount amount · ${form.data.currency}`}</label>
                    <input id="document-discount-value" type="number" inputMode="decimal" min="0" max={form.data.accounting.discount_type === "percentage" ? "100" : undefined} step="0.01" value={form.data.accounting.discount_value} onChange={event => setAccounting({ discount_value: event.target.value })} />
                  </div>}
                  <div className="form-group">
                    <label htmlFor="vat-mode">VAT calculation</label>
                    <select id="vat-mode" value={perLineVat ? "line" : "document"} onChange={(event) => changeVatMode(event.target.value === "line")}>
                      <option value="document">One code for the document</option>
                      <option value="line">Choose VAT per line</option>
                    </select>
                    {perLineVat && <p className="studio-caption">Choose the applicable VAT code on each item above.</p>}
                  </div>
                  {!perLineVat && <div className="form-group">
                    <label htmlFor="document-tax-code">Document VAT / tax</label>
                    <select id="document-tax-code" value={form.data.accounting.tax_code_id} onChange={event => setAccounting({ tax_code_id: event.target.value })}>
                      <option value="">No tax</option>{taxCodes.map(tax => <option key={tax.id} value={tax.id}>{tax.name} ({Number(tax.rate) * 100}%)</option>)}
                    </select>
                  </div>}
                  <div className="form-group">
                    <label htmlFor="document-account">Accounting account (optional)</label>
                    <select id="document-account" value={form.data.accounting.account_id} onChange={event => setAccounting({ account_id: event.target.value })}>
                      <option value="">Use default {type === "bill" ? "purchase" : "sales"} account</option>{allowedAccounts.map(account => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}
                    </select>
                    <p className="studio-caption">Applies to this document’s line items. Keep the default unless your accountant requests a specific account.</p>
                  </div>
                  <div className="form-group">
                    <label htmlFor="document-sales-category">Sales category (optional)</label>
                    <input id="document-sales-category" maxLength={100} value={form.data.accounting.sales_category} onChange={event => setAccounting({ sales_category: event.target.value })} placeholder="Optional reporting category" />
                  </div>
                </div>
              </>}
            </Panel>
          </section>
          <section data-tour="studio-payment">
            <Panel title="Payment terms" help="payment-terms" open>
              <div className="form-group">
                <label htmlFor="payment-mode">
                  How should the customer pay?
                </label>
                <select
                  id="payment-mode"
                  value={form.data.payment_terms.mode}
                  onChange={(event) =>
                    form.setData("payment_terms", {
                      ...form.data.payment_terms,
                      mode: event.target.value as PaymentTerms["mode"],
                    })
                  }
                >
                  <option value="text">Write payment instructions</option>
                  <option value="percentage">Percentage installments</option>
                </select>
              </div>
              {form.data.payment_terms.mode === "percentage" && (
                <>
                  <div className="studio-preset">
                    {[100, 50, 60, 70].map((value) => (
                      <button
                        className="btn btn-secondary btn-sm"
                        type="button"
                        key={value}
                        onClick={() => setPreset(value)}
                      >
                        {value === 100
                          ? "Full payment"
                          : `${value}/${100 - value}`}
                      </button>
                    ))}
                  </div>
                  {form.data.payment_terms.stages.map((stage, index) => (
                    <div className="studio-stage" key={index}>
                      <input
                        aria-label={`Payment stage ${index + 1} label`}
                        maxLength={80}
                        value={stage.label}
                        onChange={(event) =>
                          form.setData("payment_terms", {
                            ...form.data.payment_terms,
                            stages: form.data.payment_terms.stages.map(
                              (s, i) =>
                                i === index
                                  ? { ...s, label: event.target.value }
                                  : s,
                            ),
                          })
                        }
                      />
                      <input
                        aria-label={`Payment stage ${index + 1} percentage`}
                        type="number"
                        min="0.01"
                        max="100"
                        step="0.01"
                        value={stage.percentage}
                        onChange={(event) =>
                          form.setData("payment_terms", {
                            ...form.data.payment_terms,
                            stages: form.data.payment_terms.stages.map(
                              (s, i) =>
                                i === index
                                  ? { ...s, percentage: event.target.value }
                                  : s,
                            ),
                          })
                        }
                      />
                      <button
                        type="button"
                        className="btn btn-secondary"
                        aria-label={`Remove payment stage ${index + 1}`}
                        disabled={form.data.payment_terms.stages.length === 1}
                        onClick={() =>
                          form.setData("payment_terms", {
                            ...form.data.payment_terms,
                            stages: form.data.payment_terms.stages.filter(
                              (_, i) => i !== index,
                            ),
                          })
                        }
                      >
                        <Trash2 size={15} />
                      </button>
                    </div>
                  ))}
                  <button
                    type="button"
                    className="btn btn-secondary btn-sm"
                    disabled={form.data.payment_terms.stages.length >= 5}
                    onClick={() =>
                      form.setData("payment_terms", {
                        ...form.data.payment_terms,
                        stages: [
                          ...form.data.payment_terms.stages,
                          { label: "", percentage: "" },
                        ],
                      })
                    }
                  >
                    Add installment
                  </button>
                  <p className="studio-caption">
                    Percentages must total 100%. The preview shows exact amounts
                    including rounding.
                  </p>
                </>
              )}
              <div className="form-group">
                <label htmlFor="payment-text">Payment instructions</label>
                <textarea
                  id="payment-text"
                  rows={3}
                  maxLength={2000}
                  value={form.data.payment_terms.text}
                  onChange={(event) =>
                    form.setData("payment_terms", {
                      ...form.data.payment_terms,
                      text: event.target.value,
                    })
                  }
                />
              </div>
            </Panel>
          </section>
          <Panel title="Bank accounts" help="banks">
            <p className="studio-caption">
              Selected bank accounts appear on the output. Documents are initially unsigned.
            </p>
            <div className="studio-selection">
              {studioSettings?.bankAccounts.map((bank) => (
                <React.Fragment key={bank.id}>
                  {check(
                    `${bank.name} · ${bank.bank_name || ""} · ${bank.account_number || ""} · ${bank.currency}`,
                    form.data.bank_account_ids.includes(bank.id),
                    () => toggle("bank_account_ids", bank.id),
                  )}
                </React.Fragment>
              ))}
              {!studioSettings?.bankAccounts.length && (
                <p>
                  No bank accounts configured.{" "}
                  {auth.permissions.includes("settings.manage") && (
                    <Link href="/admin/settings/documents?section=banks">
                      Configure bank accounts
                    </Link>
                  )}
                </p>
              )}
            </div>
            <p className="studio-caption">Signature status: Pending Signature. After saving, an authorised user can sign with their configured signature.</p>
          </Panel>
          <Panel title="Design & document layout" help="templates">
            <div className="studio-fields">
              <div className="form-group">
                <label htmlFor="template_id">Company template</label>
                <select
                  id="template_id"
                  value={form.data.template_id}
                  onChange={(event) => {
                    const template = studioSettings?.templates.find(
                      (item) => item.id === Number(event.target.value),
                    );
                    form.setData((data) => ({
                      ...data,
                      template_id: event.target.value,
                      presentation: requiredSignatureLayout(structuredClone(
                        template?.schema || defaultLayout,
                      )),
                    }));
                  }}
                >
                  <option value="">Standard layout</option>
                  {studioSettings?.templates.map((template) => (
                    <option key={template.id} value={template.id}>
                      {template.name} · v{template.version}
                    </option>
                  ))}
                </select>
              </div>
              {field(
                "Document title (optional)",
                "document_title",
                form.data.presentation.title,
                (title) => setLayout({ title }),
              )}
              <div className="form-group">
                <label htmlFor="theme_color">Accent colour</label>
                <input
                  id="theme_color"
                  type="color"
                  value={form.data.presentation.theme_color}
                  onChange={(event) =>
                    setLayout({ theme_color: event.target.value })
                  }
                />
              </div>
            </div>
            <div className="form-group">
              <label htmlFor="artwork-align">Header artwork alignment</label>
              <select id="artwork-align" value={form.data.presentation.letterhead_align || "center"} onChange={event => setLayout({ letterhead_align: event.target.value as Layout["letterhead_align"] })}>
                <option value="left">Left</option><option value="center">Centre</option><option value="right">Right</option>
              </select>
              <label htmlFor="header-mode">Company header</label>
              <select id="header-mode" value={form.data.presentation.header_mode || "standard"} onChange={event => setLayout({ header_mode: event.target.value as Layout["header_mode"] })}>
                <option value="standard">Standard company header</option>
                <option value="artwork_replace">Header artwork replaces company header</option>
              </select>
              <p className="studio-caption">Replacement mode uses the uploaded header artwork in place of the company name, address and email.</p>
            </div>
            <div className="studio-selection">
              {([
                ["logo_visible", "Show company logo"], ["letterhead_visible", "Show header artwork"],
                ["company_name_visible", "Show company name"], ["address_visible", "Show address"],
                ["email_visible", "Show email"], ["phone_visible", "Show phone"],
                ["tin_visible", "Show TIN"], ["vat_visible", "Show VAT registration"],
                ["amount_words_visible", "Show amount in words"],
              ] as const).map(([key, label]) => <React.Fragment key={key}>
                {check(label, form.data.presentation[key] ?? (key === "tin_visible" || key === "vat_visible" ? form.data.presentation.tax_identity_visible : true),
                  () => setLayout({ [key]: !(form.data.presentation[key] ?? (key === "tin_visible" || key === "vat_visible" ? form.data.presentation.tax_identity_visible : true)) }))}
              </React.Fragment>)}
            </div>
            <h3>Item table columns</h3>
            <p className="studio-caption">
              Arrows change output order. Description and amount remain visible.
            </p>
            {form.data.presentation.columns.map((column, index) => (
              <div className="studio-layout-row" key={column.key}>
                {check(
                  column.label,
                  column.visible,
                  () =>
                    setLayout({
                      columns: form.data.presentation.columns.map((c, i) =>
                        i === index ? { ...c, visible: !c.visible } : c,
                      ),
                    }),
                  ["description", "amount"].includes(column.key),
                )}
                <button
                  type="button"
                  className="btn btn-secondary"
                  disabled={!index}
                  aria-label={`Move ${column.label} column up`}
                  onClick={() =>
                    setLayout({
                      columns: reorder(
                        form.data.presentation.columns,
                        index,
                        -1,
                      ),
                    })
                  }
                >
                  <ArrowUp size={15} />
                </button>
                <button
                  type="button"
                  className="btn btn-secondary"
                  disabled={index === form.data.presentation.columns.length - 1}
                  aria-label={`Move ${column.label} column down`}
                  onClick={() =>
                    setLayout({
                      columns: reorder(
                        form.data.presentation.columns,
                        index,
                        1,
                      ),
                    })
                  }
                >
                  <ArrowDown size={15} />
                </button>
              </div>
            ))}
            <div className="studio-fields" style={{ marginTop: 14 }}>
              <div className="form-group">
                <label htmlFor="custom-column-label">
                  Custom column label (up to 3)
                </label>
                <input
                  id="custom-column-label"
                  value={customLabel}
                  maxLength={30}
                  onChange={(event) => setCustomLabel(event.target.value)}
                />
              </div>
              <button
                type="button"
                className="btn btn-secondary"
                style={{ alignSelf: "end" }}
                disabled={
                  !customLabel.trim() ||
                  form.data.presentation.custom_columns.length >= 3
                }
                onClick={() => {
                  const key = `field_${Date.now()}`;
                  setLayout({
                    custom_columns: [
                      ...form.data.presentation.custom_columns,
                      { key, label: customLabel.trim() },
                    ],
                    columns: [
                      ...form.data.presentation.columns,
                      {
                        key: `custom:${key}`,
                        label: customLabel.trim(),
                        visible: true,
                      },
                    ],
                  });
                  setCustomLabel("");
                }}
              >
                Add custom column
              </button>
            </div>
            <h3>Sections after totals</h3>
            <p className="studio-caption">Acceptance / authorised signature is required on every document. Its position and alignment can be adjusted.</p>
            {form.data.presentation.blocks.map((block, index) => (
              <div className="studio-layout-row" key={block.key}>
                {block.key === "signatories" ? (
                  <span className="studio-caption" data-required-signature-section>Acceptance / authorised signature · Required</span>
                ) : check(block.key.replaceAll("_", " "), block.visible, () =>
                  setLayout({
                    blocks: form.data.presentation.blocks.map((b, i) =>
                      i === index ? { ...b, visible: !b.visible } : b,
                    ),
                  }),
                )}
                <select
                  aria-label={`${block.key} alignment`}
                  value={block.align}
                  onChange={(event) =>
                    setLayout({
                      blocks: form.data.presentation.blocks.map((b, i) =>
                        i === index
                          ? {
                              ...b,
                              align: event.target.value as
                                "left" | "center" | "right",
                            }
                          : b,
                      ),
                    })
                  }
                >
                  <option>left</option>
                  <option>center</option>
                  <option>right</option>
                </select>
                <button
                  type="button"
                  className="btn btn-secondary"
                  disabled={!index}
                  aria-label={`Move ${block.key} section up`}
                  onClick={() =>
                    setLayout({
                      blocks: reorder(form.data.presentation.blocks, index, -1),
                    })
                  }
                >
                  <ArrowUp size={15} />
                </button>
                <button
                  type="button"
                  className="btn btn-secondary"
                  disabled={index === form.data.presentation.blocks.length - 1}
                  aria-label={`Move ${block.key} section down`}
                  onClick={() =>
                    setLayout({
                      blocks: reorder(form.data.presentation.blocks, index, 1),
                    })
                  }
                >
                  <ArrowDown size={15} />
                </button>
              </div>
            ))}
          </Panel>
          <Panel title="Notes & terms and conditions">
            <div className="studio-fields">
              <div className="form-group">
                <label htmlFor="notes">Customer notes</label>
                <textarea
                  id="notes"
                  rows={4}
                  maxLength={5000}
                  value={form.data.notes}
                  onChange={(event) =>
                    form.setData("notes", event.target.value)
                  }
                />
              </div>
              <div className="form-group">
                <label htmlFor="terms">Terms & conditions</label>
                <textarea
                  id="terms"
                  rows={4}
                  maxLength={5000}
                  value={form.data.terms}
                  onChange={(event) =>
                    form.setData("terms", event.target.value)
                  }
                />
              </div>
            </div>
          </Panel>
          <div className="studio-submit">
            <div>
              <div className="studio-caption">
                {previewCurrent
                  ? "Validated document total"
                  : "Preview to calculate exact totals"}
              </div>
              <div className="studio-amount">
                {previewCurrent && preview ? (
                  <Money
                    amount={preview.total_minor}
                    currency={form.data.currency}
                  />
                ) : (
                  "—"
                )}
              </div>
            </div>
            <div className="buttons">
              <button
                type="button"
                className="btn btn-secondary"
                onClick={requestPreview}
                disabled={previewBusy}
              >
                <Eye size={16} /> Preview
              </button>
              <button
                type="submit"
                className="btn btn-primary"
                disabled={!canCreate || form.processing || previewBusy || ["conflict", "consumed"].includes(autosave.status)}
              >
                <Save size={16} />
                {form.processing
                  ? "Saving…"
                  : previewCurrent
                    ? "Save draft"
                    : "Review & save"}
              </button>
            </div>
            <p className="studio-caption" style={{ width: "100%", margin: 0 }}>
              Saving creates a draft.{" "}
              {type === "quote" || type === "proforma"
                ? "Approval does not post revenue."
                : "Ledger posting requires a separate confirmation."}
            </p>
          </div>
        </div>
        <aside
          className="studio-preview-panel"
          data-tour="studio-preview"
          ref={previewPanel}
          aria-label="Document preview"
        >
          <div className="studio-preview-heading">
            <h2>
              Final document preview <ContextHelp topic="preview-export" />
            </h2>
            <p>
              Shared A4 layout and fonts. Check the PDF proof to review exact
              page breaks before saving.
            </p>
            <button
              type="button"
              className="btn btn-secondary btn-sm"
              disabled={!previewCurrent || pdfBusy}
              onClick={() => void requestPdfProof()}
            >
              {pdfBusy ? "Generating PDF…" : "Check PDF pagination"}
            </button>
            {pdfProof?.key === currentKey && (
              <a
                className="btn btn-primary btn-sm"
                href={pdfProof.url}
                target="_blank"
                rel="noopener noreferrer"
              >
                Open PDF proof
              </a>
            )}
          </div>
          <div
            className="studio-preview-state"
            role="status"
            aria-live="polite"
          >
            {previewBusy
              ? "Updating preview…"
              : previewCurrent
                ? "Up to date · server validated"
                : preview
                  ? "Out of date. Review your changes before saving."
                  : "Complete customer and items, then select Preview."}
          </div>
          {previewError && (
            <div className="studio-checks studio-editor-warning" role="alert">
              {previewError}
            </div>
          )}
          {preview ? (
            <div className="studio-preview-paper" aria-busy={previewBusy}>
              <DocumentPaper html={preview.html} />
            </div>
          ) : (
            <div className="studio-preview-empty">
              <Eye size={30} />
              <p>Your finished document will appear here.</p>
              <button
                type="button"
                className="btn btn-secondary"
                onClick={requestPreview}
              >
                Generate preview
              </button>
            </div>
          )}
          {previewCurrent && preview && (
            <div className="studio-checks">
              <div>
                Subtotal{" "}
                <Money
                  amount={preview.subtotal_minor}
                  currency={form.data.currency}
                />
              </div>
              <div>
                VAT / tax{" "}
                <Money
                  amount={preview.tax_minor}
                  currency={form.data.currency}
                />
              </div>
              <strong>
                Total{" "}
                <Money
                  amount={preview.total_minor}
                  currency={form.data.currency}
                />
              </strong>
              {preview.warnings?.length > 0 && (
                <>
                  <h3>Review before issuing</h3>
                  <ul className="studio-warnings">
                    {preview.warnings.map((warning, index) => (
                      <li key={index}>
                        {typeof warning === "string"
                          ? warning
                          : warning.message}
                      </li>
                    ))}
                  </ul>
                </>
              )}
            </div>
          )}
        </aside>
      </form>
    </AppLayout>
  );
}
