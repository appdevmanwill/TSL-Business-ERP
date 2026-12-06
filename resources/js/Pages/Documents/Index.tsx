import React, { useEffect, useState } from "react";
import { Head, Link, router, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import {
  Title,
  Card,
  Money,
  Pagination,
  EmptyState,
  ErrorSummary,
} from "@/Components/UI";
import ContextHelp from "@/Components/ContextHelp";
import { BusinessDocument, PageList, DocType, SharedProps } from "@/types";
import DocumentStatus, { DocumentDisplayStatus } from "./DocumentStatus";
import {
  ReceiptText,
  ShoppingCart,
  FileCheck,
  FileText,
  Plus,
  Search,
  RotateCcw,
  SlidersHorizontal,
} from "lucide-react";

type SearchDocument = BusinessDocument & {
  title: string;
  customer_snapshot?: {
    name?: string | null;
    email?: string | null;
    contact_person?: string | null;
  };
  display_status: DocumentDisplayStatus;
  converted_invoice_id?: number | null;
};
type Filters = {
  q: string;
  number: string;
  customer: string;
  title: string;
  reference: string;
  issue_from: string;
  issue_to: string;
  due_from: string;
  due_to: string;
  document_type: string;
  status: string;
  currency: string;
  total_min: string;
  total_max: string;
};
interface DocumentsIndexProps {
  type: DocType;
  documents: PageList<SearchDocument>;
  filters: Filters;
  statusOptions: Record<string, string>;
  typeOptions: Record<DocType, string>;
  currencyOptions: string[];
  today: string;
}
const DOC_TYPES: {
  key: DocType;
  label: string;
  icon: React.ComponentType<{ size?: number }>;
}[] = [
  { key: "invoice", label: "Invoices", icon: ReceiptText },
  { key: "bill", label: "Bills", icon: ShoppingCart },
  { key: "quote", label: "Quotes", icon: FileCheck },
  { key: "proforma", label: "Proformas", icon: FileText },
  { key: "sales_credit", label: "Sales Credits", icon: ReceiptText },
  { key: "purchase_credit", label: "Purchase Credits", icon: ShoppingCart },
];

export default function DocumentsIndex({
  type,
  documents,
  filters,
  statusOptions,
  typeOptions,
  currencyOptions,
  today,
}: DocumentsIndexProps) {
  const { auth, errors } = usePage<SharedProps>().props;
  const [draft, setDraft] = useState(filters);
  const [loading, setLoading] = useState(false);
  const advancedKeys: (keyof Filters)[] = [
    "number",
    "customer",
    "title",
    "reference",
    "issue_from",
    "issue_to",
    "due_from",
    "due_to",
    "total_min",
    "total_max",
  ];
  const [advanced, setAdvanced] = useState(
    advancedKeys.some((key) => Boolean(filters[key])),
  );
  useEffect(() => {
    setDraft(filters);
  }, [filters]);
  const meta = DOC_TYPES.find((item) => item.key === type) || DOC_TYPES[0];
  const canCreate = auth.permissions.includes("documents.create");
  const activeCount = Object.entries(filters).filter(
    ([key, value]) => value && !(key === "document_type" && value === type),
  ).length;
  const set = (key: keyof Filters, value: string) =>
    setDraft((previous) => ({ ...previous, [key]: value }));
  const submit = (event: React.FormEvent) => {
    event.preventDefault();
    const query = Object.fromEntries(
      Object.entries(draft).filter(([, value]) => value !== ""),
    );
    router.get(`/documents/${type}`, query, {
      preserveState: true,
      preserveScroll: true,
      replace: true,
      onStart: () => setLoading(true),
      onFinish: () => setLoading(false),
    });
  };
  const reset = () =>
    router.get(
      `/documents/${type}`,
      {},
      { preserveState: false, preserveScroll: true, replace: true },
    );
  const customer = (document: SearchDocument) =>
    document.customer_snapshot?.name ||
    document.contact?.name ||
    "Walk-in / Unassigned";
  const email = (document: SearchDocument) =>
    document.customer_snapshot?.name
      ? document.customer_snapshot.email
      : document.contact?.email;
  const field = (key: keyof Filters, label: string, inputType = "text") => (
    <div className="form-group" key={key}>
      <label htmlFor={`search-${key}`}>{label}</label>
      <input
        id={`search-${key}`}
        type={inputType}
        value={draft[key]}
        onChange={(event) => set(key, event.target.value)}
        maxLength={inputType === "text" ? 120 : undefined}
        min={inputType === "number" ? "0" : undefined}
        step={inputType === "number" ? "0.01" : undefined}
      />
    </div>
  );

  return (
    <AppLayout>
      <Head title={`${meta.label} — TSL Business`} />
      <Title
        title={meta.label}
        sub="Find saved documents and see their payment, approval and conversion progress."
        actions={
          canCreate ? (
            <Link
              className="btn btn-primary"
              href={`/documents/${type}/create`}
            >
              <Plus size={15} />
              New {typeOptions[type]}
            </Link>
          ) : undefined
        }
      />
      <style>{`
      .document-search-tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px}.document-search-tabs a{min-height:44px;display:inline-flex;align-items:center;padding:8px 12px;border-radius:8px;border:1px solid var(--tsl-border);color:var(--tsl-text);text-decoration:none}.document-search-tabs a[aria-current=page]{background:var(--tsl-blue);color:white;border-color:var(--tsl-blue)}
      .document-search-main{display:grid;grid-template-columns:minmax(220px,2fr) repeat(3,minmax(120px,1fr));gap:14px;align-items:end}.document-search-advanced{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-top:18px}.document-search-main .form-group,.document-search-advanced .form-group{margin:0}.document-search-main input,.document-search-main select,.document-search-advanced input{width:100%;min-height:44px;min-width:0}.document-search-actions{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-top:16px}.document-search-actions .btn{min-height:44px}.document-search-results{font-size:13px;color:var(--tsl-text-muted);margin:16px 0 0}.document-mobile-results{display:none}.document-list-card{border:1px solid var(--tsl-border);border-radius:12px;padding:16px;background:var(--tsl-bg-secondary);overflow-wrap:anywhere}.document-list-card+.document-list-card{margin-top:12px}.document-list-card-title{display:flex;justify-content:space-between;gap:12px;align-items:flex-start}.document-list-card dl{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:14px 0}.document-list-card dt{font-size:11px;color:var(--tsl-text-muted);margin-bottom:3px}.document-list-card dd{margin:0;font-size:13px}.document-list-card a.btn{min-height:44px}.document-search-table th,.document-search-table td{white-space:normal}.document-search-table td{vertical-align:top}
      @media(max-width:1100px){.document-search-main{grid-template-columns:repeat(2,minmax(0,1fr))}.document-search-advanced{grid-template-columns:repeat(2,minmax(0,1fr))}}
      @media(max-width:767px){.document-search-main{grid-template-columns:1fr}.document-search-advanced{grid-template-columns:1fr}.document-desktop-results{display:none}.document-mobile-results{display:block}.document-search-tabs{gap:6px}.document-search-tabs a{font-size:12px;flex:1 1 auto;justify-content:center}.document-search-actions .btn{flex:1 1 auto;justify-content:center}}
    `}</style>
      <nav className="document-search-tabs" aria-label="Document categories">
        {DOC_TYPES.map((item) => (
          <Link
            key={item.key}
            href={`/documents/${item.key}`}
            aria-current={type === item.key ? "page" : undefined}
          >
            {item.label}
          </Link>
        ))}
      </nav>
      <Card
        title="Search documents"
        actions={
          <ContextHelp
            topic="document-search"
            label="Help with document search"
          />
        }
      >
        <ErrorSummary errors={errors} />
        <form
          onSubmit={submit}
          role="search"
          aria-label="Search business documents"
        >
          <div className="document-search-main">
            <div className="form-group">
              <label htmlFor="document-search-query">
                Search number, customer, title or reference
              </label>
              <input
                id="document-search-query"
                type="search"
                value={draft.q}
                maxLength={120}
                placeholder="Example: QT-0001 or customer name"
                onChange={(event) => set("q", event.target.value)}
              />
            </div>
            <div className="form-group">
              <label htmlFor="document-search-type">Document type</label>
              <select
                id="document-search-type"
                value={draft.document_type}
                onChange={(event) => set("document_type", event.target.value)}
              >
                <option value="all">All document types</option>
                {Object.entries(typeOptions).map(([key, label]) => (
                  <option key={key} value={key}>
                    {label}
                  </option>
                ))}
              </select>
            </div>
            <div className="form-group">
              <label htmlFor="document-search-status">
                Status{" "}
                <ContextHelp
                  topic="document-status"
                  label="Help with status filters"
                />
              </label>
              <select
                id="document-search-status"
                value={draft.status}
                onChange={(event) => set("status", event.target.value)}
              >
                <option value="">Any status</option>
                {Object.entries(statusOptions).map(([key, label]) => (
                  <option key={key} value={key}>
                    {label}
                  </option>
                ))}
              </select>
            </div>
            <div className="form-group">
              <label htmlFor="document-search-currency">Currency</label>
              <select
                id="document-search-currency"
                value={draft.currency}
                onChange={(event) => set("currency", event.target.value)}
              >
                <option value="">Any currency</option>
                {currencyOptions.map((currency) => (
                  <option key={currency} value={currency}>
                    {currency}
                  </option>
                ))}
              </select>
            </div>
          </div>
          <div className="document-search-actions">
            <button
              className="btn btn-primary"
              type="submit"
              disabled={loading}
            >
              <Search size={15} />
              {loading ? "Searching…" : "Search"}
            </button>
            <button
              className="btn btn-secondary"
              type="button"
              onClick={() => setAdvanced((value) => !value)}
              aria-expanded={advanced}
              aria-controls="document-search-advanced"
            >
              <SlidersHorizontal size={15} />
              {advanced ? "Hide advanced filters" : "Advanced filters"}
            </button>
            <button
              className="btn btn-outline"
              type="button"
              onClick={reset}
              disabled={loading}
            >
              <RotateCcw size={15} />
              Reset filters{activeCount ? ` (${activeCount})` : ""}
            </button>
          </div>
          {advanced && (
            <div
              className="document-search-advanced"
              id="document-search-advanced"
            >
              {field("number", "Document number")}
              {field("customer", "Customer details")}
              {field("title", "Document title")}
              {field("reference", "PO / Reference")}
              {field("issue_from", "Issued on or after", "date")}
              {field("issue_to", "Issued on or before", "date")}
              {field("due_from", "Due on or after", "date")}
              {field("due_to", "Due on or before", "date")}
              {field("total_min", "Minimum total", "number")}
              {field("total_max", "Maximum total", "number")}
              <p
                className="field-hint"
                style={{ gridColumn: "1 / -1", margin: 0 }}
              >
                Amounts use each document’s currency. Select a currency to
                compare amounts consistently. Date filters include both boundary
                days.
              </p>
            </div>
          )}
        </form>
        <p className="document-search-results" role="status" aria-live="polite">
          {documents.total === 0
            ? "No documents match these filters."
            : `${documents.total} document${documents.total === 1 ? "" : "s"} found · Showing ${documents.from}–${documents.to}`}{" "}
          · Status as of {today}
        </p>
      </Card>
      <div style={{ marginTop: 18 }}>
        <Card>
          {documents.data.length === 0 ? (
            <EmptyState
              title="No matching documents"
              description="Try fewer filters, check the date range, or search all document types."
              action={
                <button
                  type="button"
                  className="btn btn-secondary"
                  onClick={reset}
                >
                  Reset filters
                </button>
              }
              icon={Search}
            />
          ) : (
            <>
              <div className="document-desktop-results table-wrapper">
                <table className="document-search-table">
                  <thead>
                    <tr>
                      <th>Document</th>
                      <th>Customer</th>
                      <th>Issued / Due</th>
                      <th className="text-right">Total / Balance</th>
                      <th>Status</th>
                      <th>Action</th>
                    </tr>
                  </thead>
                  <tbody>
                    {documents.data.map((document) => (
                      <tr key={document.id}>
                        <td>
                          <Link
                            href={`/documents/view/${document.id}`}
                            className="text-primary font-bold"
                          >
                            {document.number}
                          </Link>
                          <div className="text-muted" style={{ fontSize: 11 }}>
                            {document.title}
                          </div>
                          {document.reference && (
                            <div style={{ fontSize: 11 }}>
                              Ref: {document.reference}
                            </div>
                          )}
                        </td>
                        <td>
                          <div className="font-medium">
                            {customer(document)}
                          </div>
                          {email(document) && (
                            <div
                              className="text-muted"
                              style={{ fontSize: 11 }}
                            >
                              {email(document)}
                            </div>
                          )}
                        </td>
                        <td>
                          <div>{document.issue_date}</div>
                          <div className="text-muted" style={{ fontSize: 11 }}>
                            Due: {document.due_date || "Not set"}
                          </div>
                        </td>
                        <td className="text-right">
                          <strong>
                            <Money
                              amount={document.total_minor}
                              currency={document.currency}
                            />
                          </strong>
                          <div className="text-muted" style={{ fontSize: 11 }}>
                            Balance:{" "}
                            <Money
                              amount={document.balance_minor}
                              currency={document.currency}
                            />
                          </div>
                        </td>
                        <td>
                          <DocumentStatus status={document.display_status} />
                          {document.converted_invoice_id && (
                            <Link
                              href={`/documents/view/${document.converted_invoice_id}`}
                              style={{
                                display: "inline-block",
                                marginTop: 5,
                                fontSize: 11,
                              }}
                            >
                              Open invoice
                            </Link>
                          )}
                        </td>
                        <td>
                          <Link
                            href={`/documents/view/${document.id}`}
                            className="btn btn-outline btn-sm"
                            aria-label={`View ${document.number}`}
                          >
                            View
                          </Link>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <div className="document-mobile-results">
                {documents.data.map((document) => (
                  <article
                    className="document-list-card"
                    key={document.id}
                    aria-label={document.number}
                  >
                    <div className="document-list-card-title">
                      <div>
                        <Link
                          href={`/documents/view/${document.id}`}
                          className="text-primary font-bold"
                        >
                          {document.number}
                        </Link>
                        <div className="text-muted" style={{ fontSize: 11 }}>
                          {document.title}
                        </div>
                      </div>
                      <DocumentStatus status={document.display_status} />
                    </div>
                    <div style={{ marginTop: 12, fontWeight: 600 }}>
                      {customer(document)}
                    </div>
                    {document.reference && (
                      <div className="text-muted" style={{ fontSize: 12 }}>
                        Ref: {document.reference}
                      </div>
                    )}
                    <dl>
                      <div>
                        <dt>Issued</dt>
                        <dd>{document.issue_date}</dd>
                      </div>
                      <div>
                        <dt>Payment due</dt>
                        <dd>{document.due_date || "Not set"}</dd>
                      </div>
                      <div>
                        <dt>Total · {document.currency}</dt>
                        <dd>
                          <strong>
                            <Money
                              amount={document.total_minor}
                              currency={document.currency}
                            />
                          </strong>
                        </dd>
                      </div>
                      <div>
                        <dt>Remaining balance</dt>
                        <dd>
                          <Money
                            amount={document.balance_minor}
                            currency={document.currency}
                          />
                        </dd>
                      </div>
                    </dl>
                    <div style={{ display: "flex", flexWrap: "wrap", gap: 8 }}>
                      <Link
                        href={`/documents/view/${document.id}`}
                        className="btn btn-outline btn-sm"
                        aria-label={`View ${document.number}`}
                      >
                        View document
                      </Link>
                      {document.converted_invoice_id && (
                        <Link
                          href={`/documents/view/${document.converted_invoice_id}`}
                          className="btn btn-secondary btn-sm"
                        >
                          Open invoice
                        </Link>
                      )}
                    </div>
                  </article>
                ))}
              </div>
              <Pagination p={documents} />
            </>
          )}
        </Card>
      </div>
    </AppLayout>
  );
}
