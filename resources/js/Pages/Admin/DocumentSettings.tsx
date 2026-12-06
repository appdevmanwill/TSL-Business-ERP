import React from "react";
import { Head, Link, useForm, usePage } from "@inertiajs/react";
import {
  ArrowDown,
  ArrowUp,
  Building2,
  FileText,
  Globe2,
  Landmark,
  PenLine,
  Plus,
  Save,
  Settings2,
  Trash2,
} from "lucide-react";
import AppLayout from "@/Layouts/AppLayout";
import {
  Card,
  ErrorSummary,
  FieldError,
  StatusBadge,
  Title,
} from "@/Components/UI";
import { SharedProps } from "@/types";
import "../../../css/document-settings.css";

type Layout = {
  schema_version: number;
  title: string;
  theme_color: string;
  logo_visible: boolean;
  letterhead_visible: boolean;
  letterhead_align?: "left" | "center" | "right";
  tax_identity_visible: boolean;
  header_mode: "standard" | "artwork_replace";
  company_name_visible: boolean;
  address_visible: boolean;
  email_visible: boolean;
  phone_visible: boolean;
  tin_visible: boolean;
  vat_visible: boolean;
  amount_words_visible: boolean;
  columns: { key: string; label: string; visible: boolean }[];
  blocks: { key: string; visible: boolean; align: string }[];
  custom_columns: { key: string; label: string }[];
};
type Terms = {
  mode: "text" | "percentage";
  text: string;
  stages: { label: string; percentage: string }[];
};
type Defaults = {
  presentation: Layout;
  template_id: number | null;
  payment_terms: Terms;
  bank_account_ids: number[];
  signatory_ids: number[];
  due_days: number;
  terms: string;
  notes: string;
  default_tax_code_id: number | null;
  currency: string;
};
type Bank = {
  id: number;
  name: string;
  bank_name: string | null;
  account_number: string | null;
  currency: string;
  active: boolean;
  ledger_label?: string | null;
  shared_ledger?: boolean;
};
type SigningUser = { id: number; name: string };
type Signatory = {
  authorized_user_id?: number | null;
  id: number;
  name: string;
  title: string | null;
  active: boolean;
  signature_url: string | null;
};
type Sequence = {
  id: number;
  key: string;
  prefix: string;
  next_number: number;
  padding: number;
};
type Rate = {
  id: number;
  currency: string;
  rate: string;
  effective_date: string;
  description: string | null;
  active: boolean;
};
interface Props {
  defaults: Defaults;
  defaultWarnings?: string[];
  templates: { id: number; name: string; version: number; schema: Layout }[];
  companyRecord: {
    id: number;
    name: string;
    legal_name: string | null;
    email: string | null;
    phone: string | null;
    address: string | null;
    tin: string | null;
    vat_number: string | null;
    base_currency: string;
    logo_url: string | null;
  };
  signingUsers: SigningUser[];
  managedBanks: Bank[];
  managedSignatories: Signatory[];
  ledgerAccounts: { id: number; code: string; name: string }[];
  taxCodes: { id: number; code: string; name: string }[];
  numberSequences: Sequence[];
  currencyRates: Rate[];
  enabledCurrencies: string[];
  supportedCurrencies: string[];
  letterheadUrl: string | null;
}
const base = "/admin/settings/documents";
const sections = [
  { key: "branding", label: "Company & branding", icon: Building2 },
  { key: "defaults", label: "Documents & templates", icon: FileText },
  { key: "currencies", label: "Currencies & exchange rates", icon: Globe2 },
  { key: "banks", label: "Bank accounts", icon: Landmark },
  { key: "signatories", label: "Signatories", icon: PenLine },
  { key: "numbering", label: "Document numbering", icon: Settings2 },
];
const pretty = (key: string) =>
  key.replace(/_/g, " ").replace(/^./, (ch) => ch.toUpperCase());
const shifted = <T,>(items: T[], from: number, to: number): T[] => {
  const next = [...items];
  if (to < 0 || to >= next.length) return next;
  [next[from], next[to]] = [next[to], next[from]];
  return next;
};
const checkedIds = (ids: number[], id: number, checked: boolean) =>
  checked ? [...new Set([...ids, id])] : ids.filter((value) => value !== id);
/** Persist the mandatory acceptance section while keeping its order/alignment editable. */
function requiredSignatureLayout(layout: Layout): Layout {
  const blocks = layout.blocks.map((block) =>
    block.key === "signatories" ? { ...block, visible: true } : block,
  );
  if (!blocks.some((block) => block.key === "signatories")) {
    blocks.push({ key: "signatories", visible: true, align: "left" });
  }
  return { ...layout, blocks };
}

export default function DocumentSettings(props: Props) {
  const { url } = usePage();
  const requested = new URLSearchParams(url.split("?")[1] || "").get("section");
  const active = sections.some((section) => section.key === requested)
    ? requested
    : "branding";

  return (
    <AppLayout>
      <Head title="Document settings — TSL Business" />
      <Title
        title="Document control centre"
        sub="Set up professional documents once, then adjust individual documents when needed."
        actions={
          <Link href="/admin/settings" className="btn btn-secondary">
            All settings
          </Link>
        }
      />
      <nav
        className="document-settings-nav"
        aria-label="Document settings sections"
      >
        {sections.map(({ key, label, icon: Icon }) => (
          <Link
            key={key}
            href={`${base}?section=${key}`}
            className={`document-settings-nav-link ${active === key ? "active" : ""}`}
            aria-current={active === key ? "page" : undefined}
          >
            <Icon size={17} aria-hidden="true" />
            {label}
          </Link>
        ))}
      </nav>
      <div className="document-settings-content">
        {!!props.defaultWarnings?.length && (
          <div className="document-settings-notice" role="status">
            {props.defaultWarnings.map((message) => (
              <p key={message}>{message}</p>
            ))}
          </div>
        )}
        {active === "branding" && <BrandingSettings {...props} />}
        {active === "defaults" && <DefaultSettings {...props} />}
        {active === "currencies" && <CurrencySettings {...props} />}
        {active === "banks" && <BankSettings {...props} />}
        {active === "signatories" && <SignatorySettings {...props} />}
        {active === "numbering" && (
          <Card
            title="Collision-safe document numbers"
            subtitle="Numbers are reserved company-wide. Existing documents are never renumbered."
          >
            <p className="field-hint">
              After the first number is reserved, its prefix and digit format
              are protected. Move the next number forward when importing an
              existing numbering series.
            </p>
            <div className="document-settings-stack">
              {props.numberSequences.map((sequence) => (
                <SequenceEditor
                  key={`${sequence.id}-${sequence.next_number}`}
                  sequence={sequence}
                />
              ))}
            </div>
          </Card>
        )}
      </div>
    </AppLayout>
  );
}

function BrandingSettings({ companyRecord: company, letterheadUrl }: Props) {
  const identity = useForm({
    name: company.name,
    legal_name: company.legal_name || "",
    email: company.email || "",
    phone: company.phone || "",
    address: company.address || "",
    tin: company.tin || "",
    vat_number: company.vat_number || "",
  });
  const artwork = useForm<{ letterhead: File | null }>({ letterhead: null });
  const remove = useForm({});
  return (
    <>
      <Card
        title="Company identity & tax details"
        subtitle="These details appear on new documents. Issued documents keep the details saved when they were finalised."
      >
        <ErrorSummary errors={identity.errors} />
        <form
          onSubmit={(event) => {
            event.preventDefault();
            identity.put(`${base}/company`, { preserveScroll: true });
          }}
        >
          <div className="grid grid-cols-2">
            {(
              [
                "name",
                "legal_name",
                "email",
                "phone",
                "tin",
                "vat_number",
              ] as const
            ).map((key) => (
              <div className="form-group" key={key}>
                <label htmlFor={`company-${key}`}>
                  {
                    {
                      name: "Company display name",
                      legal_name: "Registered legal name",
                      email: "Business email",
                      phone: "Business phone",
                      tin: "Tax identification number (TIN)",
                      vat_number: "VAT registration number",
                    }[key]
                  }
                </label>
                <input
                  id={`company-${key}`}
                  type={key === "email" ? "email" : "text"}
                  value={identity.data[key]}
                  onChange={(event) =>
                    identity.setData(key, event.target.value)
                  }
                  required={key === "name"}
                  maxLength={
                    key === "phone"
                      ? 50
                      : ["tin", "vat_number"].includes(key)
                        ? 100
                        : 255
                  }
                />
                <FieldError error={identity.errors[key]} />
              </div>
            ))}
          </div>
          <div className="form-group">
            <label htmlFor="company-address">Business address</label>
            <textarea
              id="company-address"
              value={identity.data.address}
              onChange={(event) =>
                identity.setData("address", event.target.value)
              }
              rows={3}
              maxLength={2000}
            />
          </div>
          <p className="field-hint">
            Your books use {company.base_currency}. Changing document branding
            does not change the functional currency or posted accounts.
          </p>
          <button className="btn btn-primary" disabled={identity.processing}>
            <Save size={16} />
            {identity.processing ? "Saving…" : "Save company identity"}
          </button>
        </form>
      </Card>
      <Card
        title="Logo & header artwork"
        subtitle="Use your existing company logo and optional header artwork. PNG, JPEG or WebP, up to 2 MiB and 2048 × 2048 pixels."
      >
        <div className="document-branding-grid">
          <div>
            <h4>Company logo</h4>
            {company.logo_url ? (
              <img
                className="document-logo-preview"
                src={company.logo_url}
                alt="Current company logo"
              />
            ) : (
              <p className="field-hint">No logo uploaded yet.</p>
            )}
            <Link href="/admin/settings" className="btn btn-secondary">
              Manage existing company logo
            </Link>
          </div>
          <div>
            <h4>Document header artwork</h4>
            {letterheadUrl && (
              <img
                className="document-letterhead-preview"
                src={letterheadUrl}
                alt="Current document letterhead"
              />
            )}
            <ErrorSummary errors={artwork.errors} />
            <form
              onSubmit={(event) => {
                event.preventDefault();
                artwork.post(`${base}/letterhead`, {
                  forceFormData: true,
                  preserveScroll: true,
                  onSuccess: () => artwork.reset(),
                });
              }}
            >
              <div className="form-group">
                <label htmlFor="document-letterhead">
                  Choose header artwork image
                </label>
                <input
                  id="document-letterhead"
                  type="file"
                  accept="image/png,image/jpeg,image/webp"
                  onChange={(event) =>
                    artwork.setData(
                      "letterhead",
                      event.target.files?.[0] || null,
                    )
                  }
                />
              </div>
              <button
                className="btn btn-primary"
                disabled={!artwork.data.letterhead || artwork.processing}
              >
                Save header artwork
              </button>
              {letterheadUrl && (
                <button
                  type="button"
                  className="btn btn-secondary"
                  disabled={remove.processing}
                  onClick={() =>
                    remove.delete(`${base}/letterhead`, {
                      preserveScroll: true,
                    })
                  }
                >
                  Remove from new documents
                </button>
              )}
            </form>
          </div>
        </div>
      </Card>
    </>
  );
}

function DefaultSettings({
  defaults,
  templates,
  managedBanks,
  managedSignatories,
  taxCodes,
  enabledCurrencies,
}: Props) {
  const form = useForm<{ defaults: Defaults }>({ defaults: { ...defaults, presentation: requiredSignatureLayout(defaults.presentation) } });
  const template = useForm({ name: "" });
  const [editingTemplateId, setEditingTemplateId] = React.useState<number | null>(null);
  const data = form.data.defaults;
  const layout = data.presentation;
  const update = <K extends keyof Defaults>(key: K, value: Defaults[K]) =>
    form.setData("defaults", { ...data, [key]: value });
  const updateLayout = (patch: Partial<Layout>) =>
    update("presentation", requiredSignatureLayout({ ...layout, ...patch }));
  const updateTerms = (patch: Partial<Terms>) =>
    update("payment_terms", { ...data.payment_terms, ...patch });
  const sum = data.payment_terms.stages.reduce(
    (total, stage) => total + Number(stage.percentage || 0),
    0,
  );
  const labels = {
    logo_visible: "Show company logo",
    letterhead_visible: "Show header artwork",
    company_name_visible: "Show company name",
    address_visible: "Show address",
    email_visible: "Show email",
    phone_visible: "Show phone",
    tin_visible: "Show TIN",
    vat_visible: "Show VAT registration",
    amount_words_visible: "Show total amount in words",
  };

  return (
    <>
      <Card title="Saved templates" subtitle="Open a saved revision to edit its layout below. Saving changes preserves earlier documents.">
        {templates.length === 0 ? <p className="field-hint">No saved templates yet. Configure the layout below and save a named template.</p> :
          <div className="document-template-list">{templates.map((item) => <div key={item.id} className="document-template-row">
            <div><strong>{item.name}</strong><span className="field-hint"> · version {item.version}</span></div>
            <button type="button" className="btn btn-secondary" onClick={() => {
              setEditingTemplateId(item.id);
              template.setData("name", item.name);
              update("presentation", requiredSignatureLayout(item.schema));
              document.getElementById("document-template-layout")?.scrollIntoView({ behavior: "smooth", block: "start" });
            }}>Open &amp; edit</button>
            <Link className="btn btn-secondary" href={`/documents/quote/create?template_id=${item.id}&new_draft=1`}>Preview</Link>
          </div>)}</div>}
      </Card>
      <form
        onSubmit={(event) => {
          event.preventDefault();
          form.put(`${base}/defaults`, { preserveScroll: true });
        }}
        className="document-settings-stack"
      >
        <ErrorSummary errors={form.errors} />
        <Card
          title="New document defaults"
          subtitle="Defaults prefill Quote, Proforma and Invoice Studio. Each document keeps its own saved configuration."
        >
          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="default-template">Saved template</label>
              <select
                id="default-template"
                value={data.template_id || ""}
                onChange={(event) => {
                  const selected = templates.find(
                    (item) => item.id === Number(event.target.value),
                  );
                  form.setData("defaults", {
                    ...data,
                    template_id: selected?.id || null,
                    presentation: requiredSignatureLayout(selected?.schema || layout),
                  });
                }}
              >
                <option value="">Custom company layout</option>
                {templates.map((item) => (
                  <option key={item.id} value={item.id}>
                    {item.name} · version {item.version}
                  </option>
                ))}
              </select>
            </div>
            <div className="form-group">
              <label htmlFor="default-currency">Document currency</label>
              <select
                id="default-currency"
                value={data.currency}
                onChange={(event) => update("currency", event.target.value)}
              >
                {enabledCurrencies.map((currency) => (
                  <option key={currency}>{currency}</option>
                ))}
              </select>
            </div>
            <div className="form-group">
              <label htmlFor="default-due-days">Payment due after (days)</label>
              <input
                id="default-due-days"
                type="number"
                min={0}
                max={365}
                value={data.due_days}
                onChange={(event) =>
                  update("due_days", Number(event.target.value))
                }
              />
              <p className="field-hint">
                0 means due on the issue date. You can adjust each document.
              </p>
            </div>
            <div className="form-group">
              <label htmlFor="default-tax">Default VAT / tax code</label>
              <select
                id="default-tax"
                value={data.default_tax_code_id || ""}
                onChange={(event) =>
                  update(
                    "default_tax_code_id",
                    event.target.value ? Number(event.target.value) : null,
                  )
                }
              >
                <option value="">No default tax</option>
                {taxCodes.map((tax) => (
                  <option key={tax.id} value={tax.id}>
                    {tax.name} ({tax.code})
                  </option>
                ))}
              </select>
              <p className="field-hint">
                This selects an existing accounting tax rule. Review whether VAT
                applies to your sale.
              </p>
            </div>
          </div>
        </Card>
        <Card
          title="Payment terms"
          subtitle="Percentage stages calculate their amounts from the final total on each document."
        >
          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="payment-mode">Payment arrangement</label>
              <select
                id="payment-mode"
                value={data.payment_terms.mode}
                onChange={(event) =>
                  updateTerms({
                    mode: event.target.value as Terms["mode"],
                    stages:
                      event.target.value === "percentage" &&
                      !data.payment_terms.stages.length
                        ? [{ label: "Full payment", percentage: "100" }]
                        : data.payment_terms.stages,
                  })
                }
              >
                <option value="text">Written payment terms</option>
                <option value="percentage">Percentage payment stages</option>
              </select>
            </div>
            {data.payment_terms.mode === "percentage" && (
              <div className="form-group">
                <label htmlFor="payment-preset">Use a common arrangement</label>
                <select
                  id="payment-preset"
                  defaultValue="custom"
                  onChange={(event) => {
                    if (event.target.value === "custom") return;
                    const parts = event.target.value.split("/");
                    updateTerms({
                      stages: parts.map((percentage, index) => ({
                        label:
                          parts.length === 1
                            ? "Full payment"
                            : index === 0
                              ? "Advance payment"
                              : "Balance payment",
                        percentage,
                      })),
                    });
                  }}
                >
                  <option value="custom">Custom percentages</option>
                  {["100", "50/50", "60/40", "70/30"].map((preset) => (
                    <option key={preset} value={preset}>
                      {preset === "100" ? "Full payment" : preset}
                    </option>
                  ))}
                </select>
              </div>
            )}
          </div>
          {data.payment_terms.mode === "percentage" && (
            <div className="document-settings-stack">
              {data.payment_terms.stages.map((stage, index) => (
                <div key={index} className="document-payment-stage">
                  <div className="form-group">
                    <label htmlFor={`stage-label-${index}`}>
                      Stage {index + 1}
                    </label>
                    <input
                      id={`stage-label-${index}`}
                      value={stage.label}
                      maxLength={80}
                      onChange={(event) =>
                        updateTerms({
                          stages: data.payment_terms.stages.map((item, i) =>
                            i === index
                              ? { ...item, label: event.target.value }
                              : item,
                          ),
                        })
                      }
                    />
                  </div>
                  <div className="form-group">
                    <label htmlFor={`stage-percent-${index}`}>Percentage</label>
                    <input
                      id={`stage-percent-${index}`}
                      type="number"
                      min="0.01"
                      max="100"
                      step="0.01"
                      value={stage.percentage}
                      onChange={(event) =>
                        updateTerms({
                          stages: data.payment_terms.stages.map((item, i) =>
                            i === index
                              ? { ...item, percentage: event.target.value }
                              : item,
                          ),
                        })
                      }
                    />
                  </div>
                  <button
                    type="button"
                    className="btn btn-secondary"
                    aria-label={`Remove payment stage ${index + 1}`}
                    disabled={data.payment_terms.stages.length <= 1}
                    onClick={() =>
                      updateTerms({
                        stages: data.payment_terms.stages.filter(
                          (_, i) => i !== index,
                        ),
                      })
                    }
                  >
                    <Trash2 size={16} />
                  </button>
                </div>
              ))}
              <div className="document-settings-actions">
                <button
                  type="button"
                  className="btn btn-secondary"
                  disabled={data.payment_terms.stages.length >= 5}
                  onClick={() =>
                    updateTerms({
                      stages: [
                        ...data.payment_terms.stages,
                        { label: "Payment stage", percentage: "0" },
                      ],
                    })
                  }
                >
                  <Plus size={16} />
                  Add stage
                </button>
                <span
                  role="status"
                  className={
                    Math.abs(sum - 100) < 0.00001
                      ? "text-success"
                      : "text-danger"
                  }
                >
                  Total: {Number.isFinite(sum) ? sum.toFixed(2) : "Invalid"}% —
                  must equal 100%
                </span>
              </div>
            </div>
          )}
          <div className="form-group">
            <label htmlFor="payment-terms-text">Payment instructions</label>
            <textarea
              id="payment-terms-text"
              rows={3}
              maxLength={2000}
              value={data.payment_terms.text}
              onChange={(event) => updateTerms({ text: event.target.value })}
              placeholder="For example: advance before work starts; balance on completion."
            />
          </div>
        </Card>
        <Card
          title="Payment bank details"
          subtitle="Selected bank accounts appear on new client documents. Documents remain unsigned until an authorised user signs them separately."
        >
          <div className="grid grid-cols-2">
            <fieldset className="document-settings-fieldset">
              <legend>Default bank accounts</legend>
              {managedBanks.length ? (
                managedBanks.map((bank) => (
                  <label key={bank.id} className="document-settings-check">
                    <input
                      type="checkbox"
                      checked={data.bank_account_ids.includes(bank.id)}
                      disabled={
                        !bank.active && !data.bank_account_ids.includes(bank.id)
                      }
                      onChange={(event) =>
                        update(
                          "bank_account_ids",
                          checkedIds(
                            data.bank_account_ids,
                            bank.id,
                            event.target.checked,
                          ),
                        )
                      }
                    />
                    <span>
                      {bank.name} · {bank.currency}
                      {!bank.active && " (inactive — remove from defaults)"}
                    </span>
                  </label>
                ))
              ) : (
                <p className="field-hint">
                  Add an account under Bank accounts.
                </p>
              )}
            </fieldset>

          </div>
        </Card>
        <Card
          title="Presentation & layout"
          subtitle="Safe ordering, visibility and alignment keep documents professional across preview and PDF."
        >
          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="document-title-default">
                Custom document title (optional)
              </label>
              <input
                id="document-title-default"
                value={layout.title}
                maxLength={100}
                onChange={(event) =>
                  updateLayout({ title: event.target.value })
                }
                placeholder="Optional heading above the items"
              />
            </div>
            <div className="form-group">
              <label htmlFor="document-theme-color">Accent colour</label>
              <input
                id="document-theme-color"
                type="color"
                value={layout.theme_color}
                onChange={(event) =>
                  updateLayout({ theme_color: event.target.value })
                }
              />
            </div>
          </div>
          <div id="document-template-layout" className="form-group">
            <label htmlFor="artwork-align">Header artwork alignment</label>
            <select id="artwork-align" value={layout.letterhead_align || "center"} onChange={event => updateLayout({ letterhead_align: event.target.value as Layout["letterhead_align"] })}>
              <option value="left">Left</option><option value="center">Centre</option><option value="right">Right</option>
            </select>
            <label htmlFor="header-mode">Company header</label>
            <select id="header-mode" value={layout.header_mode || "standard"} onChange={(event) => updateLayout({ header_mode: event.target.value as Layout["header_mode"] })}>
              <option value="standard">Standard company header</option>
              <option value="artwork_replace">Header artwork replaces company name, address &amp; email</option>
            </select>
            <p className="field-hint">Upload header artwork under Company &amp; branding. Replacement mode uses the artwork instead of repeating company name, address and email. Other enabled fields remain independent.</p>
          </div>
          <div className="document-settings-checkboxes">
            {(Object.keys(labels) as (keyof typeof labels)[]).map((key) => (
              <label key={key} className="document-settings-check">
                <input
                  type="checkbox"
                  checked={layout[key]}
                  onChange={(event) =>
                    updateLayout({ [key]: event.target.checked })
                  }
                />
                {labels[key]}
              </label>
            ))}
          </div>
          <h4>Item columns</h4>
          <p className="field-hint">
            Keep essential description, quantity, price and amount columns.
            Optional columns can be hidden or moved.
          </p>
          <div className="document-layout-list">
            {layout.columns.map((column, index) => (
              <div className="document-layout-row" key={column.key}>
                <label className="document-settings-check">
                  <input
                    type="checkbox"
                    checked={column.visible}
                    disabled={[
                      "description",
                      "quantity",
                      "unit_price",
                      "amount",
                    ].includes(column.key)}
                    onChange={(event) =>
                      updateLayout({
                        columns: layout.columns.map((item, i) =>
                          i === index
                            ? { ...item, visible: event.target.checked }
                            : item,
                        ),
                      })
                    }
                  />
                  {column.label}
                </label>
                <OrderButtons
                  label={column.label}
                  index={index}
                  length={layout.columns.length}
                  move={(to) =>
                    updateLayout({
                      columns: shifted(layout.columns, index, to),
                    })
                  }
                />
              </div>
            ))}
          </div>
          <h4>Custom item columns</h4>
          <p className="field-hint">
            Up to three short text columns, for details such as model or
            delivery location.
          </p>
          {layout.custom_columns.map((column, index) => (
            <div className="document-layout-row" key={column.key}>
              <div className="form-group">
                <label htmlFor={`custom-label-${column.key}`}>
                  Column {index + 1} heading
                </label>
                <input
                  id={`custom-label-${column.key}`}
                  maxLength={30}
                  value={column.label}
                  onChange={(event) =>
                    updateLayout({
                      custom_columns: layout.custom_columns.map((item, i) =>
                        i === index
                          ? { ...item, label: event.target.value }
                          : item,
                      ),
                      columns: layout.columns.map((item) =>
                        item.key === `custom:${column.key}`
                          ? { ...item, label: event.target.value }
                          : item,
                      ),
                    })
                  }
                />
              </div>
              <button
                type="button"
                className="btn btn-secondary"
                aria-label={`Remove ${column.label} column`}
                onClick={() =>
                  updateLayout({
                    custom_columns: layout.custom_columns.filter(
                      (_, i) => i !== index,
                    ),
                    columns: layout.columns.filter(
                      (item) => item.key !== `custom:${column.key}`,
                    ),
                  })
                }
              >
                <Trash2 size={16} />
              </button>
            </div>
          ))}
          <button
            type="button"
            className="btn btn-secondary"
            disabled={layout.custom_columns.length >= 3}
            onClick={() => {
              const key = ["extra1", "extra2", "extra3"].find(
                (candidate) =>
                  !layout.custom_columns.some((item) => item.key === candidate),
              )!;
              const column = { key, label: "Extra detail" };
              updateLayout({
                custom_columns: [...layout.custom_columns, column],
                columns: [
                  ...layout.columns,
                  { key: `custom:${key}`, label: column.label, visible: true },
                ],
              });
            }}
          >
            <Plus size={16} />
            Add custom column
          </button>
          <h4>Document sections</h4>
          <p className="field-hint">Acceptance / authorised signature is required on every document. Its position and alignment can be adjusted.</p>
          <div className="document-layout-list">
            {layout.blocks.map((block, index) => (
              <div className="document-layout-row" key={block.key}>
                {block.key === "signatories" ? (
                  <span className="field-hint" data-required-signature-section>Acceptance / authorised signature · Required</span>
                ) : <label className="document-settings-check">
                  <input
                    type="checkbox"
                    checked={block.visible}
                    onChange={(event) =>
                      updateLayout({
                        blocks: layout.blocks.map((item, i) =>
                          i === index
                            ? { ...item, visible: event.target.checked }
                            : item,
                        ),
                      })
                    }
                  />
                  {pretty(block.key)}
                </label>}
                <select
                  aria-label={`${block.key === "signatories" ? "Acceptance / signature area" : pretty(block.key)} alignment`}
                  value={block.align}
                  onChange={(event) =>
                    updateLayout({
                      blocks: layout.blocks.map((item, i) =>
                        i === index
                          ? { ...item, align: event.target.value }
                          : item,
                      ),
                    })
                  }
                >
                  {["left", "center", "right"].map((align) => (
                    <option key={align}>{align}</option>
                  ))}
                </select>
                <OrderButtons
                  label={block.key === "signatories" ? "Acceptance / signature area" : pretty(block.key)}
                  index={index}
                  length={layout.blocks.length}
                  move={(to) =>
                    updateLayout({ blocks: shifted(layout.blocks, index, to) })
                  }
                />
              </div>
            ))}
          </div>
        </Card>
        <Card
          title="Notes, terms & print defaults"
          subtitle="PDF and print use the same saved presentation. Documents use A4 with a consistent readable layout."
        >
          <div className="form-group">
            <label htmlFor="default-notes">Notes for the customer</label>
            <textarea
              id="default-notes"
              rows={3}
              value={data.notes}
              maxLength={5000}
              onChange={(event) => update("notes", event.target.value)}
            />
          </div>
          <div className="form-group">
            <label htmlFor="default-terms">Terms & conditions</label>
            <textarea
              id="default-terms"
              rows={5}
              value={data.terms}
              maxLength={10000}
              onChange={(event) => update("terms", event.target.value)}
            />
          </div>
        </Card>
        <div className="document-settings-save">
          <button className="btn btn-primary" disabled={form.processing}>
            <Save size={16} />
            {form.processing ? "Saving…" : "Save document defaults"}
          </button>
          <span className="field-hint">
            Changes apply to new documents. Issued snapshots stay unchanged.
          </span>
        </div>
      </form>
      <Card
        title={editingTemplateId ? "Save template changes" : "Save a reusable template"}
        subtitle="Save the layout above as a named revision. Previous versions and issued documents keep their original presentation."
      >
        <form
          onSubmit={(event) => {
            event.preventDefault();
            template.transform((values) => ({ ...values, schema: layout }));
            const options = { preserveScroll: true, onSuccess: () => { template.reset(); setEditingTemplateId(null); } };
            if (editingTemplateId) template.put(`${base}/templates/${editingTemplateId}`, options);
            else template.post(`${base}/templates`, options);
          }}
        >
          <ErrorSummary errors={template.errors} />
          <div className="form-group">
            <label htmlFor="template-name">Template name</label>
            <input
              id="template-name"
              value={template.data.name}
              onChange={(event) => template.setData("name", event.target.value)}
              required
              maxLength={100}
              placeholder="For example: Standard quotation"
            />
            <FieldError error={template.errors.name} />
          </div>
          <button className="btn btn-secondary" disabled={template.processing}>
            {editingTemplateId ? "Save template changes" : "Save current layout as template"}
          </button>
          {editingTemplateId && <button type="button" className="btn btn-secondary" onClick={() => { setEditingTemplateId(null); template.reset(); }}>Save as a new template instead</button>}
        </form>
      </Card>
    </>
  );
}

function OrderButtons({
  label,
  index,
  length,
  move,
}: {
  label: string;
  index: number;
  length: number;
  move: (to: number) => void;
}) {
  return (
    <div className="document-order-buttons">
      <button
        type="button"
        className="btn btn-secondary"
        disabled={index === 0}
        aria-label={`Move ${label} up`}
        onClick={() => move(index - 1)}
      >
        <ArrowUp size={16} />
      </button>
      <button
        type="button"
        className="btn btn-secondary"
        disabled={index === length - 1}
        aria-label={`Move ${label} down`}
        onClick={() => move(index + 1)}
      >
        <ArrowDown size={16} />
      </button>
    </div>
  );
}

function CurrencySettings({
  enabledCurrencies,
  supportedCurrencies,
  companyRecord: company,
  currencyRates,
}: Props) {
  const { company: activeCompany } = usePage<SharedProps>().props;
  const enabled = useForm({ currencies: enabledCurrencies });
  const rate = useForm({
    currency:
      enabledCurrencies.find((value) => value !== company.base_currency) || "",
    rate: "",
    effective_date: activeCompany?.today || "",
    description: "",
    active: true,
  });
  return (
    <>
      <Card
        title="Supported document currencies"
        subtitle={`Your functional base currency is ${company.base_currency}. Its exchange rate is always 1.`}
      >
        <ErrorSummary errors={enabled.errors} />
        <form
          onSubmit={(event) => {
            event.preventDefault();
            enabled.put(`${base}/currencies`, { preserveScroll: true });
          }}
        >
          <div className="document-settings-checkboxes">
            {supportedCurrencies.map((currency) => (
              <label className="document-settings-check" key={currency}>
                <input
                  type="checkbox"
                  checked={enabled.data.currencies.includes(currency)}
                  disabled={currency === company.base_currency}
                  onChange={(event) =>
                    enabled.setData(
                      "currencies",
                      event.target.checked
                        ? [...enabled.data.currencies, currency]
                        : enabled.data.currencies.filter(
                            (value) => value !== currency,
                          ),
                    )
                  }
                />
                {currency}
                {currency === company.base_currency ? " (base)" : ""}
              </label>
            ))}
          </div>
          <button className="btn btn-primary" disabled={enabled.processing}>
            Save enabled currencies
          </button>
        </form>
      </Card>
      <Card
        title="Manual exchange rate"
        subtitle="Enter how much one unit of the foreign currency is worth in your functional currency. No external service or subscription is required."
      >
        <p className="document-settings-notice">
          For example: if 1 {rate.data.currency || "foreign unit"} = 1,600{" "}
          {company.base_currency}, enter 1600. Changes only prefill new
          documents. Posted documents keep their exact original rate.
        </p>
        <ErrorSummary errors={rate.errors} />
        <form
          onSubmit={(event) => {
            event.preventDefault();
            rate.post(`${base}/rates`, {
              preserveScroll: true,
              onSuccess: () => rate.reset("rate", "description"),
            });
          }}
        >
          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="rate-currency">Foreign currency</label>
              <select
                id="rate-currency"
                value={rate.data.currency}
                onChange={(event) =>
                  rate.setData("currency", event.target.value)
                }
                required
              >
                <option value="">Choose foreign currency</option>
                {enabledCurrencies
                  .filter((value) => value !== company.base_currency)
                  .map((currency) => (
                    <option key={currency}>{currency}</option>
                  ))}
              </select>
            </div>
            <div className="form-group">
              <label htmlFor="manual-rate">
                {company.base_currency} for 1{" "}
                {rate.data.currency || "foreign unit"}
              </label>
              <input
                id="manual-rate"
                inputMode="decimal"
                value={rate.data.rate}
                onChange={(event) => rate.setData("rate", event.target.value)}
                required
                maxLength={19}
                placeholder="1600.00000000"
              />
              <p className="field-hint">
                Positive number, up to 8 decimal places.
              </p>
            </div>
            <div className="form-group">
              <label htmlFor="rate-effective-date">Applies from</label>
              <input
                id="rate-effective-date"
                type="date"
                value={rate.data.effective_date}
                onChange={(event) =>
                  rate.setData("effective_date", event.target.value)
                }
                required
              />
            </div>
            <div className="form-group">
              <label htmlFor="rate-description">
                Source or explanation (optional)
              </label>
              <input
                id="rate-description"
                value={rate.data.description}
                onChange={(event) =>
                  rate.setData("description", event.target.value)
                }
                maxLength={255}
                placeholder="For example: agreed customer rate"
              />
            </div>
          </div>
          <label className="document-settings-check">
            <input
              type="checkbox"
              checked={rate.data.active}
              onChange={(event) => rate.setData("active", event.target.checked)}
            />
            Use this rate as an active default
          </label>
          <button className="btn btn-primary" disabled={rate.processing}>
            Add rate to history
          </button>
        </form>
      </Card>
      <Card
        title="Manual rate history"
        subtitle="To revise a rate, add another entry. For the same currency and effective date, the newest active entry wins."
      >
        {!currencyRates.length && (
          <p className="field-hint">No manual rates configured yet.</p>
        )}
        <div className="document-rate-history">
          {currencyRates.map((entry) => (
            <article key={entry.id} className="document-rate-card">
              <strong>
                1 {entry.currency} = {entry.rate} {company.base_currency}
              </strong>
              <span>From {entry.effective_date.slice(0, 10)}</span>
              {entry.description && <p>{entry.description}</p>}
              <StatusBadge value={entry.active ? "active" : "inactive"} />
              <button
                type="button"
                className="btn btn-secondary"
                disabled={!enabledCurrencies.includes(entry.currency)}
                onClick={() => {
                  rate.setData({
                    currency: entry.currency,
                    rate: entry.rate,
                    effective_date:
                      activeCompany?.today || entry.effective_date.slice(0, 10),
                    description: entry.description || "",
                    active: true,
                  });
                  requestAnimationFrame(() =>
                    document.getElementById("manual-rate")?.focus(),
                  );
                }}
              >
                Revise with a new history entry
              </button>
            </article>
          ))}
        </div>
      </Card>
    </>
  );
}

function BankSettings(props: Props) {
  return (
    <>
      <Card
        title="Company bank accounts"
        subtitle="Client documents show only selected account names, institution names, account numbers and currencies."
      >
        <p className="field-hint">
          Accounts use the existing banking ledger and{" "}
          {props.companyRecord.base_currency} reconciliation. Add the account,
          then select it under Documents & templates.
        </p>
        <div className="document-settings-stack">
          {props.managedBanks.map((bank) => (
            <BankEditor
              key={`${bank.id}-${bank.active}`}
              bank={bank}
              ledgerAccounts={props.ledgerAccounts}
            />
          ))}
        </div>
      </Card>
      <Card title="Add bank account">
        <BankEditor ledgerAccounts={props.ledgerAccounts} />
      </Card>
    </>
  );
}
function BankEditor({
  bank,
  ledgerAccounts,
}: {
  bank?: Bank;
  ledgerAccounts: Props["ledgerAccounts"];
}) {
  const form = useForm({
    name: bank?.name || "",
    bank_name: bank?.bank_name || "",
    account_number: bank?.account_number || "",
    active: bank?.active ?? true,
    ...(!bank ? { ledger_account_id: "" } : {}),
  });
  return (
    <form
      className="document-settings-editor"
      onSubmit={(event) => {
        event.preventDefault();
        if (bank)
          form.put(`${base}/banks/${bank.id}`, { preserveScroll: true });
        else
          form.post(`${base}/banks`, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
          });
      }}
    >
      <ErrorSummary errors={form.errors} />
      {bank && <p className="field-hint">
        {bank.ledger_label || "Ledger unavailable"}
        {bank.shared_ledger && " · Shared ledger. Banking reconciliation requires a dedicated mapping and an agreed opening balance."}
      </p>}
      <div className="grid grid-cols-2">
        <div className="form-group">
          <label htmlFor={`bank-name-${bank?.id || "new"}`}>
            Account holder / display name
          </label>
          <input
            id={`bank-name-${bank?.id || "new"}`}
            value={form.data.name}
            onChange={(event) => form.setData("name", event.target.value)}
            required
            maxLength={255}
          />
        </div>
        <div className="form-group">
          <label htmlFor={`bank-institution-${bank?.id || "new"}`}>
            Bank / institution
          </label>
          <input
            id={`bank-institution-${bank?.id || "new"}`}
            value={form.data.bank_name}
            onChange={(event) => form.setData("bank_name", event.target.value)}
            maxLength={255}
          />
        </div>
        <div className="form-group">
          <label htmlFor={`bank-number-${bank?.id || "new"}`}>
            Account number
          </label>
          <input
            id={`bank-number-${bank?.id || "new"}`}
            value={form.data.account_number}
            onChange={(event) =>
              form.setData("account_number", event.target.value)
            }
            maxLength={100}
          />
        </div>
        {!bank && (
          <div className="form-group">
            <label htmlFor="new-bank-ledger">
              Link to cash / bank ledger account
            </label>
            <select
              id="new-bank-ledger"
              required
              value={form.data.ledger_account_id || ""}
              onChange={(event) =>
                form.setData("ledger_account_id", event.target.value)
              }
            >
              <option value="">Choose ledger account</option>
              {ledgerAccounts.map((account) => (
                <option key={account.id} value={account.id}>
                  {account.code} · {account.name}
                </option>
              ))}
            </select>
            <p className="field-hint">
              {ledgerAccounts.length
                ? "Choose an unused cash or bank ledger for this profile."
                : "Set up a dedicated cash or bank ledger in Accounting first."}
            </p>
          </div>
        )}
      </div>
      <label className="document-settings-check">
        <input
          type="checkbox"
          checked={form.data.active}
          disabled={Boolean(bank?.shared_ledger && !bank.active)}
          onChange={(event) => form.setData("active", event.target.checked)}
        />
        Active and available for new documents
      </label>
      <button className="btn btn-secondary" disabled={form.processing}>
        {bank ? "Save bank account" : "Add bank account"}
      </button>
    </form>
  );
}

function SignatorySettings({ managedSignatories, signingUsers }: Props) {
  return (
    <>
      <Card
        title="Authorised signatories"
        subtitle="Configure authorised signers. Their saved image and name appear only after they explicitly sign a document."
      >
        <p className="document-settings-notice">
          A saved signature image is a visual reproduction. It is not a digital
          signing service, proof of consent or a substitute for your approval
          process. Upload only images you are authorised to use.
        </p>
        <div className="document-settings-stack">
          {managedSignatories.map((signatory) => (
            <SignatoryEditor
              key={`${signatory.id}-${signatory.active}-${signatory.signature_url}`}
              signatory={signatory}
              signingUsers={signingUsers}
            />
          ))}
        </div>
        {!managedSignatories.length && (
          <p className="field-hint">No signatories configured yet.</p>
        )}
      </Card>
      <Card title="Add signatory">
        <SignatoryEditor signingUsers={signingUsers} />
      </Card>
    </>
  );
}
function SignatoryEditor({
  signatory,
  signingUsers,
}: {
  signatory?: Signatory;
  signingUsers: SigningUser[];
}) {
  const form = useForm<{
    authorized_user_id: string;
    name: string;
    title: string;
    active: boolean;
    signature: File | null;
    signature_authorized: boolean;
    remove_signature: boolean;
  }>({
    authorized_user_id: String(signatory?.authorized_user_id || ""),
    name: signatory?.name || "",
    title: signatory?.title || "",
    active: signatory?.active ?? true,
    signature: null,
    signature_authorized: false,
    remove_signature: false,
  });
  const suffix = signatory?.id || "new";
  return (
    <form
      className="document-settings-editor"
      onSubmit={(event) => {
        event.preventDefault();
        form.transform((values) =>
          signatory ? { ...values, _method: "put" } : values,
        );
        form.post(
          signatory
            ? `${base}/signatories/${signatory.id}`
            : `${base}/signatories`,
          {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
              if (!signatory) form.reset();
              else
                form.reset(
                  "signature",
                  "signature_authorized",
                  "remove_signature",
                );
            },
          },
        );
      }}
    >
      <ErrorSummary errors={form.errors} />
      <div className="grid grid-cols-2">
        <div className="form-group">
          <label htmlFor={`signatory-name-${suffix}`}>Full name</label>
          <input
            id={`signatory-name-${suffix}`}
            required
            maxLength={255}
            value={form.data.name}
            onChange={(event) => form.setData("name", event.target.value)}
          />
        </div>
        <div className="form-group">
          <label htmlFor={`signatory-title-${suffix}`}>
            Office / job title
          </label>
          <input
            id={`signatory-title-${suffix}`}
            maxLength={255}
            value={form.data.title}
            onChange={(event) => form.setData("title", event.target.value)}
          />
        </div>
      </div>
      <div className="form-group">
        <label htmlFor={`signatory-user-${suffix}`}>
          User authorised to sign
        </label>
        <select
          id={`signatory-user-${suffix}`}
          value={form.data.authorized_user_id}
          onChange={(event) =>
            form.setData("authorized_user_id", event.target.value)
          }
        >
          <option value="">No user authorised yet</option>
          {signingUsers.map((user) => (
            <option key={user.id} value={user.id}>
              {user.name}
            </option>
          ))}
        </select>
        <p className="field-hint">
          Only this active company member with document signing permission can
          confirm this signature. Changing authority does not rewrite issued
          documents.
        </p>
      </div>
      {signatory?.signature_url && (
        <>
          <img
            className="document-signature-preview"
            src={signatory.signature_url}
            alt={`Saved signature reproduction for ${signatory.name}`}
          />
          <label className="document-settings-check">
            <input
              type="checkbox"
              checked={form.data.remove_signature}
              onChange={(event) =>
                form.setData("remove_signature", event.target.checked)
              }
            />
            Remove saved image from future documents
          </label>
        </>
      )}
      <div className="form-group">
        <label htmlFor={`signatory-image-${suffix}`}>
          Signature image (optional)
        </label>
        <input
          id={`signatory-image-${suffix}`}
          type="file"
          accept="image/png,image/jpeg,image/webp"
          onChange={(event) =>
            form.setData("signature", event.target.files?.[0] || null)
          }
        />
        <p className="field-hint">
          PNG, JPEG or WebP. Up to 2 MiB and 2048 × 2048 pixels.
        </p>
      </div>
      {form.data.signature && (
        <label className="document-settings-check">
          <input
            type="checkbox"
            checked={form.data.signature_authorized}
            onChange={(event) =>
              form.setData("signature_authorized", event.target.checked)
            }
            required
          />
          I am authorised to display this signature image.
        </label>
      )}
      <label className="document-settings-check">
        <input
          type="checkbox"
          checked={form.data.active}
          onChange={(event) => form.setData("active", event.target.checked)}
        />
        Active and available for new documents
      </label>
      <button className="btn btn-secondary" disabled={form.processing}>
        {signatory ? "Save signatory" : "Add signatory"}
      </button>
    </form>
  );
}

function SequenceEditor({ sequence }: { sequence: Sequence }) {
  const form = useForm({
    prefix: sequence.prefix,
    next_number: Number(sequence.next_number),
    padding: Number(sequence.padding),
  });
  const locked = Number(sequence.next_number) > 1;
  return (
    <form
      className="document-settings-editor"
      onSubmit={(event) => {
        event.preventDefault();
        form.put(`${base}/numbering/${sequence.id}`, { preserveScroll: true });
      }}
    >
      <h4>{pretty(sequence.key.replace("document:", ""))}</h4>
      <ErrorSummary errors={form.errors} />
      <div className="grid grid-cols-3">
        <div className="form-group">
          <label htmlFor={`prefix-${sequence.id}`}>Prefix</label>
          <input
            id={`prefix-${sequence.id}`}
            readOnly={locked}
            required
            maxLength={25}
            value={form.data.prefix}
            onChange={(event) => form.setData("prefix", event.target.value)}
          />
        </div>
        <div className="form-group">
          <label htmlFor={`padding-${sequence.id}`}>Minimum digits</label>
          <input
            id={`padding-${sequence.id}`}
            type="number"
            min={1}
            max={12}
            readOnly={locked}
            value={form.data.padding}
            onChange={(event) =>
              form.setData("padding", Number(event.target.value))
            }
          />
        </div>
        <div className="form-group">
          <label htmlFor={`next-${sequence.id}`}>Next number</label>
          <input
            id={`next-${sequence.id}`}
            type="number"
            min={Number(sequence.next_number)}
            max={999999999999}
            required
            value={form.data.next_number}
            onChange={(event) =>
              form.setData("next_number", Number(event.target.value))
            }
          />
        </div>
      </div>
      <p className="field-hint">
        Next example: {form.data.prefix}
        {String(form.data.next_number).padStart(form.data.padding, "0")}
      </p>
      <button className="btn btn-secondary" disabled={form.processing}>
        Save future numbering
      </button>
    </form>
  );
}
