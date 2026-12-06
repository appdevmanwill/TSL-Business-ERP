import { configuredRate, CurrencyConfiguration } from "@/currency-rates";
import { companyToday } from "@/calendar";
import React, { useState, useMemo, useEffect } from "react";
import { Head, useForm, usePage, Link, router } from "@inertiajs/react";
import BudgetAcknowledgment, { initialBudgetAcknowledgment } from "@/Components/BudgetAcknowledgment";
import { FinancialClassification, emptyClassification, type ClassificationOptions } from "@/Components/FinancialClassification";
import AppLayout from "@/Layouts/AppLayout";
import ContextHelp from "@/Components/ContextHelp";
import "../../../css/transaction-exports.css";
import {
  Title,
  Card,
  Money,
  StatusBadge,
  Pagination,
  ErrorSummary,
  FieldError,
  generateUUID,
  EmptyState,
  ConfirmDialog,
} from "@/Components/UI";
import {
  QuickTransaction,
  Account,
  Contact,
  Project,
  TaxCode,
  PageList,
  SharedProps,
  ALLOWED_CURRENCIES,
} from "@/types";
import {
  WalletCards,
  ArrowUpRight,
  ArrowDownLeft,
  FileText,
  Calendar,
  CheckCircle2,
  Paperclip,
} from "lucide-react";

interface TransactionsPageProps {
  classificationDefaults?: Record<string, number>;
  reviewRequired?: boolean;
  transactions: PageList<QuickTransaction>;
  dimensionOptions?: ClassificationOptions;
  currencyConfiguration?: CurrencyConfiguration;
  contacts: Contact[];
  projects: Project[];
  cashAccounts: Account[];
  incomeAccounts: Account[];
  expenseAccounts: Account[];
  taxCodes: TaxCode[];
  filters?: TransactionFilters;
  filterProjects?: { id: number; code: string; name: string }[];
  filterAccounts?: { id: number; code: string; name: string }[];
  exportLimits?: { xlsx: number; pdf: number };
}

type TransactionFilters = {
  range: string;
  from: string | null;
  to: string | null;
  q: string;
  type: string;
  status: string;
  currency: string;
  account_id: number | null;
  contact_id: number | null;
  project_id: number | null;
};
const emptyFilters: TransactionFilters = {
  range: "all",
  from: null,
  to: null,
  q: "",
  type: "",
  status: "",
  currency: "",
  account_id: null,
  contact_id: null,
  project_id: null,
};

export default function TransactionsIndex({
  classificationDefaults = {},
  reviewRequired = false,
  transactions,
  dimensionOptions,
  contacts = [],
  currencyConfiguration,
  projects = [],
  cashAccounts = [],
  incomeAccounts = [],
  expenseAccounts = [],
  taxCodes = [],
  filters = emptyFilters,
  filterProjects = [],
  filterAccounts = [],
  exportLimits = { xlsx: 5000, pdf: 500 },
}: TransactionsPageProps) {
  const { company, auth, errors } = usePage<SharedProps>().props;
  const canPost = auth.permissions.includes("transactions.post");
  const draftMode = reviewRequired || !canPost;
  const canRecord = draftMode
    ? auth.permissions.includes("transactions.prepare")
    : canPost;
  const canExport =
    auth.permissions.includes("reports.export") &&
    auth.permissions.includes("transactions.view");
  const [reportFilters, setReportFilters] = useState(filters);
  const [filtering, setFiltering] = useState(false);
  useEffect(() => setReportFilters(filters), [filters]);
  const exportQuery = new URLSearchParams(
    Object.entries(filters)
      .filter(([, value]) => value !== "" && value !== null)
      .map(([key, value]) => [key, String(value)]),
  ).toString();
  const applyFilters = (event: React.FormEvent) => {
    event.preventDefault();
    setFiltering(true);
    const query = {
      ...reportFilters,
      from: reportFilters.range === "custom" ? reportFilters.from : null,
      to: reportFilters.range === "custom" ? reportFilters.to : null,
    };
    router.get("/transactions", query, {
      preserveState: true,
      preserveScroll: true,
      onFinish: () => setFiltering(false),
    });
  };
  const [reviewOpen, setReviewOpen] = useState(false);
  const [budgetAcknowledgment, setBudgetAcknowledgment] = useState(initialBudgetAcknowledgment);
  const baseCurrency = company?.base_currency || "NGN";

  // Retain idempotency key per operation
  const [manualRate, setManualRate] = useState(false);
  const [idempotencyKey, setIdempotencyKey] = useState(() => generateUUID());

  const form = useForm({
    type: "income",
    transaction_date: companyToday(company?.timezone),
    currency: baseCurrency,
    exchange_rate: "1.00000000",
    amount: "",
    cash_account_id: "",
    category_account_id: String(classificationDefaults.income || ""),
    tax_code_id: "",
    contact_id: "",
    project_id: "",
    ...emptyClassification,
    description: "",
    reference: "",
    idempotency_key: idempotencyKey,
  });

  const categories =
    form.data.type === "income" ? incomeAccounts : expenseAccounts;

  // Selected tax code calculation for live preview
  const selectedTax = useMemo(() => {
    if (!form.data.tax_code_id) return null;
    return (
      taxCodes.find((t) => String(t.id) === String(form.data.tax_code_id)) ||
      null
    );
  }, [form.data.tax_code_id, taxCodes]);

  const preview = useMemo(() => {
    const rawAmount = parseFloat(form.data.amount) || 0;
    const rate = selectedTax ? parseFloat(String(selectedTax.rate)) || 0 : 0;
    const taxAmount = rawAmount * rate;
    const gross = rawAmount + taxAmount;
    return {
      net: rawAmount,
      tax: taxAmount,
      gross,
    };
  }, [form.data.amount, selectedTax]);

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (canRecord) setReviewOpen(true);
  };
  const postTransaction = () => {
    if (!canRecord || form.processing) return;
    form.transform(data => ({ ...data, ...budgetAcknowledgment }));
    form.post(draftMode ? "/transactions/drafts" : "/transactions", {
      headers: {
        "Idempotency-Key": idempotencyKey,
      },
      onSuccess: () => {
        setReviewOpen(false);
        setBudgetAcknowledgment(initialBudgetAcknowledgment);
        // Reset form and generate fresh idempotency key
        const nextKey = generateUUID();
        setIdempotencyKey(nextKey);
        form.reset("amount", "description", "reference");
        form.setData("idempotency_key", nextKey);
      },
    });
  };

  return (
    <AppLayout>
      <Head title="Quick Income & Expenses — TSL Business" />

      <Title
        title="Quick Income & Expenses"
        sub={reviewRequired ? "Prepare bank and cash transactions for independent review." : "Record and review bank and cash transactions."}
      />

      <ErrorSummary errors={form.errors} />

      <Card
        title="Find & export transactions"
        subtitle="Filter the company transaction register. Exports include every matching transaction within the stated limit, not just this page."
        actions={
          <ContextHelp
            topic="transaction-export"
            title="Transaction reports"
            text="Apply the filters, then download the matching Excel workbook or PDF. Each original currency has its own totals. These are quick income and expense entries; documents and payments have separate registers."
          />
        }
      >
        <form className="transaction-report-filters" onSubmit={applyFilters}>
          <div className="form-group">
            <label htmlFor="report-range">Date range</label>
            <select
              id="report-range"
              value={reportFilters.range}
              onChange={(event) =>
                setReportFilters({
                  ...reportFilters,
                  range: event.target.value,
                })
              }
            >
              <option value="all">All dates</option>
              <option value="today">Today</option>
              <option value="7days">Last 7 days including today</option>
              <option value="month">This month to date</option>
              <option value="quarter">This quarter to date</option>
              <option value="year">This year to date</option>
              <option value="custom">Custom dates</option>
            </select>
          </div>
          {reportFilters.range === "custom" && (
            <>
              <div className="form-group">
                <label htmlFor="report-from">From</label>
                <input
                  id="report-from"
                  type="date"
                  required
                  value={reportFilters.from || ""}
                  onChange={(event) =>
                    setReportFilters({
                      ...reportFilters,
                      from: event.target.value,
                    })
                  }
                />
              </div>
              <div className="form-group">
                <label htmlFor="report-to">To</label>
                <input
                  id="report-to"
                  type="date"
                  required
                  min={reportFilters.from || undefined}
                  value={reportFilters.to || ""}
                  onChange={(event) =>
                    setReportFilters({
                      ...reportFilters,
                      to: event.target.value,
                    })
                  }
                />
              </div>
            </>
          )}
          <div className="form-group">
            <label htmlFor="report-search">
              Number, description or reference
            </label>
            <input
              id="report-search"
              type="search"
              value={reportFilters.q}
              maxLength={120}
              onChange={(event) =>
                setReportFilters({ ...reportFilters, q: event.target.value })
              }
              placeholder="Search transaction text"
            />
          </div>
          <div className="form-group">
            <label htmlFor="report-type">Transaction type</label>
            <select
              id="report-type"
              value={reportFilters.type}
              onChange={(event) =>
                setReportFilters({ ...reportFilters, type: event.target.value })
              }
            >
              <option value="">Income and expense</option>
              <option value="income">Income</option>
              <option value="expense">Expense</option>
            </select>
          </div>
          <div className="form-group">
            <label htmlFor="report-status">Posting status</label>
            <select
              id="report-status"
              value={reportFilters.status}
              onChange={(event) =>
                setReportFilters({ ...reportFilters, status: event.target.value })
              }
            >
              <option value="">All statuses</option>
              <option value="draft">Awaiting review</option>
              <option value="posted">Posted</option>
            </select>
          </div>
          <div className="form-group">
            <label htmlFor="report-currency">Original currency</label>
            <select
              id="report-currency"
              value={reportFilters.currency}
              onChange={(event) =>
                setReportFilters({
                  ...reportFilters,
                  currency: event.target.value,
                })
              }
            >
              <option value="">All currencies, separately</option>
              {ALLOWED_CURRENCIES.map((currency) => (
                <option key={currency}>{currency}</option>
              ))}
            </select>
          </div>
          <div className="form-group">
            <label htmlFor="report-account">
              Category or cash/bank account
            </label>
            <select
              id="report-account"
              value={reportFilters.account_id || ""}
              onChange={(event) =>
                setReportFilters({
                  ...reportFilters,
                  account_id: event.target.value
                    ? Number(event.target.value)
                    : null,
                })
              }
            >
              <option value="">All accounts</option>
              {filterAccounts.map((account) => (
                <option key={account.id} value={account.id}>
                  {account.code} · {account.name}
                </option>
              ))}
            </select>
          </div>
          <div className="form-group">
            <label htmlFor="report-contact">Contact</label>
            <select
              id="report-contact"
              value={reportFilters.contact_id || ""}
              onChange={(event) =>
                setReportFilters({
                  ...reportFilters,
                  contact_id: event.target.value
                    ? Number(event.target.value)
                    : null,
                })
              }
            >
              <option value="">All contacts</option>
              {contacts.map((contact) => (
                <option key={contact.id} value={contact.id}>
                  {contact.name}
                </option>
              ))}
            </select>
          </div>
          <div className="form-group">
            <label htmlFor="report-project">Project</label>
            <select
              id="report-project"
              value={reportFilters.project_id || ""}
              onChange={(event) =>
                setReportFilters({
                  ...reportFilters,
                  project_id: event.target.value
                    ? Number(event.target.value)
                    : null,
                })
              }
            >
              <option value="">All projects</option>
              {filterProjects.map((project) => (
                <option key={project.id} value={project.id}>
                  {project.code} · {project.name}
                </option>
              ))}
            </select>
          </div>
          <div className="transaction-report-actions">
            <button
              type="submit"
              className="btn btn-primary"
              disabled={filtering}
            >
              {filtering ? "Applying…" : "Apply filters"}
            </button>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={filtering}
              onClick={() => {
                setReportFilters(emptyFilters);
                router.get(
                  "/transactions",
                  {},
                  { preserveState: true, preserveScroll: true },
                );
              }}
            >
              Clear filters
            </button>
          </div>
        </form>
        <div className="transaction-report-scope" role="status">
          {transactions.total} matching{" "}
          {transactions.total === 1 ? "transaction" : "transactions"} ·{" "}
          {filters.from ? `${filters.from} to ${filters.to}` : "All dates"} ·{" "}
          {company?.timezone || "Africa/Lagos"} calendar. Apply filter changes
          before exporting.
        </div>
        {canExport ? (
          <div className="transaction-report-downloads">
            <a
              className="btn btn-secondary"
              href={`/transactions/export.xlsx?${exportQuery}`}
            >
              Download Excel (.xlsx)
            </a>
            <a
              className="btn btn-secondary"
              href={`/transactions/export.pdf?${exportQuery}`}
            >
              Download PDF
            </a>
            <span>
              Excel: up to {exportLimits.xlsx.toLocaleString()} rows · PDF: up
              to {exportLimits.pdf.toLocaleString()} rows. Narrow the filters
              for larger registers.
            </span>
          </div>
        ) : (
          <p className="field-hint">
            Report export permission is required to download these transactions.
          </p>
        )}
      </Card>

      <div className="grid grid-cols-2" style={{ alignItems: "flex-start" }}>
        {/* Record Transaction Form */}
        {canRecord && (
          <Card
            title="Record Transaction"
            subtitle={draftMode ? "Save a draft for an authorised colleague to post." : "Direct posting to cash/bank and category accounts"}
          >
            <form
              onSubmit={handleSubmit}
              style={{ display: "flex", flexDirection: "column", gap: 14 }}
            >
              <div className="grid grid-cols-2">
                <div className="form-group">
                  <label htmlFor="type">Type</label>
                  <select
                    id="type"
                    value={form.data.type}
                    onChange={(e) => {
                      form.setData("type", e.target.value);
                      form.setData(
                        "category_account_id",
                        String(classificationDefaults[e.target.value] || ""),
                      );
                    }}
                    className={form.errors.type ? "is-invalid" : ""}
                    required
                  >
                    <option value="income">Income (Money In)</option>
                    <option value="expense">Expense (Money Out)</option>
                  </select>
                  <FieldError error={form.errors.type} />
                </div>

                <div className="form-group">
                  <label htmlFor="transaction_date">Date</label>
                  <input
                    id="transaction_date"
                    type="date"
                    value={form.data.transaction_date}
                    onChange={(e) => {
                      form.setData("transaction_date", e.target.value);
                      if (!manualRate)
                        form.setData(
                          "exchange_rate",
                          configuredRate(
                            currencyConfiguration,
                            baseCurrency,
                            form.data.currency,
                            e.target.value,
                          ),
                        );
                    }}
                    className={form.errors.transaction_date ? "is-invalid" : ""}
                    required
                  />
                  <FieldError error={form.errors.transaction_date} />
                </div>
              </div>

              <div className="grid grid-cols-2">
                <div className="form-group">
                  <label htmlFor="amount">Amount</label>
                  <input
                    id="amount"
                    type="number"
                    step="0.01"
                    min="0.01"
                    value={form.data.amount}
                    onChange={(e) => form.setData("amount", e.target.value)}
                    className={form.errors.amount ? "is-invalid" : ""}
                    placeholder="0.00"
                    required
                  />
                  <FieldError error={form.errors.amount} />
                </div>

                <div className="form-group">
                  <label htmlFor="currency">Currency</label>
                  <select
                    id="currency"
                    value={form.data.currency}
                    onChange={(e) => {
                      const nextCurr = e.target.value;
                      form.setData("currency", nextCurr);
                      setManualRate(false);
                      form.setData(
                        "exchange_rate",
                        configuredRate(
                          currencyConfiguration,
                          baseCurrency,
                          nextCurr,
                          form.data.transaction_date,
                        ),
                      );
                    }}
                    className={form.errors.currency ? "is-invalid" : ""}
                  >
                    {(
                      currencyConfiguration?.enabledCurrencies ||
                      ALLOWED_CURRENCIES
                    ).map((curr) => (
                      <option key={curr} value={curr}>
                        {curr}
                      </option>
                    ))}
                  </select>
                  <FieldError error={form.errors.currency} />
                </div>
              </div>

              {form.data.currency !== baseCurrency && (
                <div className="form-group">
                  <label htmlFor="exchange_rate">
                    Value of 1 {form.data.currency} in {baseCurrency}
                  </label>
                  <input
                    id="exchange_rate"
                    type="number"
                    step="0.00000001"
                    min="0.00000001"
                    value={form.data.exchange_rate}
                    onChange={(e) => {
                      setManualRate(true);
                      form.setData("exchange_rate", e.target.value);
                    }}
                    className={form.errors.exchange_rate ? "is-invalid" : ""}
                    required
                  />
                  <FieldError error={form.errors.exchange_rate} />
                </div>
              )}

              <div className="grid grid-cols-2">
                <div className="form-group">
                  <label htmlFor="cash_account_id">Cash/Bank Account</label>
                  <select
                    id="cash_account_id"
                    value={form.data.cash_account_id}
                    onChange={(e) =>
                      form.setData("cash_account_id", e.target.value)
                    }
                    className={form.errors.cash_account_id ? "is-invalid" : ""}
                    required
                  >
                    <option value="">Select cash/bank account</option>
                    {cashAccounts.map((a) => (
                      <option key={a.id} value={a.id}>
                        {a.code} · {a.name}
                      </option>
                    ))}
                  </select>
                  <FieldError error={form.errors.cash_account_id} />
                </div>

                <div className="form-group">
                  <label htmlFor="category_account_id">Category Account</label>
                  <select
                    id="category_account_id"
                    value={form.data.category_account_id}
                    onChange={(e) =>
                      form.setData("category_account_id", e.target.value)
                    }
                    className={
                      form.errors.category_account_id ? "is-invalid" : ""
                    }
                    required
                  >
                    <option value="">Select category account</option>
                    {categories.map((a) => (
                      <option key={a.id} value={a.id}>
                        {a.code} · {a.name}
                      </option>
                    ))}
                  </select>
                  <FieldError error={form.errors.category_account_id} />
                </div>
              </div>

              <div className="grid grid-cols-2">
                <div className="form-group">
                  <label htmlFor="tax_code_id">Tax Code (VAT)</label>
                  <select
                    id="tax_code_id"
                    value={form.data.tax_code_id}
                    onChange={(e) =>
                      form.setData("tax_code_id", e.target.value)
                    }
                    className={form.errors.tax_code_id ? "is-invalid" : ""}
                  >
                    <option value="">No Tax (0%)</option>
                    {taxCodes.map((t) => (
                      <option key={t.id} value={t.id}>
                        {t.name} (
                        {((parseFloat(String(t.rate)) || 0) * 100).toFixed(1)}%)
                      </option>
                    ))}
                  </select>
                  <FieldError error={form.errors.tax_code_id} />
                </div>

                <div className="form-group">
                  <label htmlFor="contact_id">Contact (Optional)</label>
                  <select
                    id="contact_id"
                    value={form.data.contact_id}
                    onChange={(e) => form.setData("contact_id", e.target.value)}
                    className={form.errors.contact_id ? "is-invalid" : ""}
                  >
                    <option value="">None / Walk-in</option>
                    {contacts.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.name} ({c.type})
                      </option>
                    ))}
                  </select>
                  <FieldError error={form.errors.contact_id} />
                </div>
              </div>

              <div className="form-group">
                <label htmlFor="description">Description</label>
                <input
                  id="description"
                  type="text"
                  value={form.data.description}
                  onChange={(e) => form.setData("description", e.target.value)}
                  className={form.errors.description ? "is-invalid" : ""}
                  placeholder="e.g. Office stationery, Client consulting fee"
                  required
                />
                <FieldError error={form.errors.description} />
              </div>

              <div className="grid grid-cols-2">
                <div className="form-group">
                  <label htmlFor="reference">
                    Reference / Receipt No (Optional)
                  </label>
                  <input
                    id="reference"
                    type="text"
                    value={form.data.reference}
                    onChange={(e) => form.setData("reference", e.target.value)}
                    className={form.errors.reference ? "is-invalid" : ""}
                    placeholder="e.g. REC-2026-001"
                  />
                  <FieldError error={form.errors.reference} />
                </div>

                <div className="form-group">
                  <label htmlFor="project_id">Project (Optional)</label>
                  <select
                    id="project_id"
                    value={form.data.project_id}
                    onChange={(e) => form.setData("project_id", e.target.value)}
                    className={form.errors.project_id ? "is-invalid" : ""}
                  >
                    <option value="">No Project</option>
                    {projects.map((p) => (
                      <option key={p.id} value={p.id}>
                        {p.code} · {p.name}
                      </option>
                    ))}
                  </select>
                  <FieldError error={form.errors.project_id} />
                </div>
              </div>

              {/* Deterministic Posting Preview */}
              <FinancialClassification options={dimensionOptions} value={form.data}
                select={(key, value) => form.setData(key, value)} />
              <div
                style={{
                  background: "var(--tsl-surface-soft)",
                  border: "1px solid var(--tsl-border)",
                  borderRadius: "var(--tsl-radius-card)",
                  padding: "12px 16px",
                  fontSize: 12,
                }}
              >
                <div
                  style={{
                    fontWeight: 600,
                    color: "var(--tsl-text-muted)",
                    marginBottom: 6,
                  }}
                >
                  Client estimate — server amounts are authoritative:
                </div>
                <div
                  style={{
                    display: "flex",
                    justifyContent: "space-between",
                    marginBottom: 4,
                  }}
                >
                  <span>Subtotal (Net):</span>
                  <span className="font-semibold tabular">
                    <Money
                      amount={preview.net}
                      currency={form.data.currency}
                      isMinor={false}
                    />
                  </span>
                </div>
                {selectedTax && (
                  <div
                    style={{
                      display: "flex",
                      justifyContent: "space-between",
                      marginBottom: 4,
                    }}
                  >
                    <span>Tax ({selectedTax.name}):</span>
                    <span className="font-semibold tabular text-muted">
                      <Money
                        amount={preview.tax}
                        currency={form.data.currency}
                        isMinor={false}
                      />
                    </span>
                  </div>
                )}
                <div
                  style={{
                    display: "flex",
                    justifyContent: "space-between",
                    paddingTop: 6,
                    borderTop: "1px dashed var(--tsl-border)",
                    fontSize: 13,
                    fontWeight: 700,
                    color:
                      form.data.type === "income"
                        ? "var(--tsl-success)"
                        : "var(--tsl-danger)",
                  }}
                >
                  <span>{draftMode ? "Draft total" : "Total Posting:"}</span>
                  <span className="tabular">
                    <Money
                      amount={preview.gross}
                      currency={form.data.currency}
                      isMinor={false}
                    />
                  </span>
                </div>
              </div>

              <button
                type="submit"
                className="btn btn-primary btn-lg"
                disabled={form.processing}
                style={{ width: "100%", marginTop: 6 }}
              >
                {draftMode
                  ? form.processing ? "Saving draft..." : "Send for review"
                  : form.processing ? "Posting to Ledger..." : "Record & Post"}
              </button>
            </form>
          </Card>
        )}

        {/* Recent Transactions List */}
        <Card
          title="Matching Transactions"
          subtitle="Quick income and expenses matching the applied filters; newest first"
        >
          {transactions.data.length === 0 ? (
            <EmptyState
              title="No matching transactions"
              description="Try a wider date range or clear the filters. Record new income or expenses using the transaction form."
              icon={WalletCards}
            />
          ) : (
            <>
              <div className="table-wrapper">
                <table>
                  <thead>
                    <tr>
                      <th>Date</th>
                      <th>Ref / No</th>
                      <th>Description</th>
                      <th>Type</th>
                      <th className="text-right">Total</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    {transactions.data.map((tx) => (
                      <tr key={tx.id}>
                        <td>{tx.transaction_date}</td>
                        <td>
                          <div className="font-semibold">
                            <Link href={`/transactions/${tx.id}`}>
                              {tx.transaction_no}
                            </Link>
                          </div>
                          {tx.reference && (
                            <div
                              className="text-muted"
                              style={{ fontSize: 11 }}
                            >
                              {tx.reference}
                            </div>
                          )}
                        </td>
                        <td>
                          <div className="font-medium">{tx.description}</div>
                          {tx.contact && (
                            <div
                              className="text-muted"
                              style={{ fontSize: 11 }}
                            >
                              {tx.contact.name}
                            </div>
                          )}
                        </td>
                        <td>
                          <span
                            className={`badge ${
                              tx.type === "income"
                                ? "badge-success"
                                : "badge-danger"
                            }`}
                          >
                            {tx.type === "income" ? "+ Income" : "- Expense"}
                          </span>
                        </td>
                        <td className="text-right font-semibold">
                          <Money
                            amount={
                              tx.type === "expense"
                                ? -tx.total_minor
                                : tx.total_minor
                            }
                            currency={tx.currency}
                          />
                        </td>
                        <td>
                          <StatusBadge value={tx.status} />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <Pagination p={transactions} />
            </>
          )}
        </Card>
      </div>
      <ConfirmDialog
        isOpen={reviewOpen}
        onClose={() => { setReviewOpen(false); setBudgetAcknowledgment(initialBudgetAcknowledgment); }}
        onConfirm={postTransaction}
        title={draftMode ? "Review transaction details" : "Review transaction before posting"}
        confirmLabel={draftMode ? "Save draft" : "Confirm & Post Transaction"}
        isLoading={form.processing}
        message={
          <div>
            <p>{form.data.description}</p>
            <p>
              {form.data.type === "income" ? "Income" : "Expense"} on{" "}
              {form.data.transaction_date} · {form.data.currency} · exchange
              rate {form.data.exchange_rate}
            </p>
            <p>
              Estimated total:{" "}
              <Money
                amount={preview.gross}
                currency={form.data.currency}
                isMinor={false}
              />
            </p>
            <p>
              Cash/bank:{" "}
              {
                cashAccounts.find(
                  (a) => String(a.id) === form.data.cash_account_id,
                )?.name
              }
              . Category:{" "}
              {
                categories.find(
                  (a) => String(a.id) === form.data.category_account_id,
                )?.name
              }
              .
            </p>
            <p>
              {draftMode
                ? "This saves the draft for review. An authorised colleague can post it to the ledger."
                : "This posts an immutable journal. Review the amount, VAT and selected accounts before confirming."}
            </p>
            {!draftMode && errors.budget && <BudgetAcknowledgment action="posting" value={budgetAcknowledgment}
              update={patch => setBudgetAcknowledgment(current => ({ ...current, ...patch }))} />}
          </div>
        }
      />
    </AppLayout>
  );
}
