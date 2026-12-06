import React, { useState } from "react";
import { Head, Link, router, usePage } from "@inertiajs/react";
import BusinessOverview, {
  BusinessOverviewData,
} from "@/Components/BusinessOverview";
import AppLayout from "@/Layouts/AppLayout";
import {
  Title,
  Card,
  StatCard,
  Money,
  StatusBadge,
  ExplainModal,
  EmptyState,
} from "@/Components/UI";
import {
  Income,
  Balance,
  Health,
  BusinessDocument,
  QuickTransaction,
  Project,
  SharedProps,
  FinancialMetric,
} from "@/types";
import {
  Calendar,
  AlertCircle,
  CheckCircle2,
  ReceiptText,
  WalletCards,
  FolderKanban,
  Sparkles,
  TrendingUp,
  ShieldCheck,
  FileText,
  Upload,
} from "lucide-react";

interface DashboardProps {
  businessOverview: BusinessOverviewData;
  from: string;
  to: string;
  income: Income;
  balance: Balance;
  health: Health;
  overdue: BusinessDocument[];
  recentTransactions: QuickTransaction[];
  projects: Project[];
}

export default function Dashboard({
  businessOverview,
  from,
  to,
  income,
  balance,
  health,
  overdue = [],
  recentTransactions = [],
  projects = [],
}: DashboardProps) {
  const { auth, company } = usePage<SharedProps>().props;
  const can = (permission: string) => auth.permissions.includes(permission);
  const baseCurrency = company?.base_currency || "NGN";
  const experienceMode =
    auth.user?.preferences?.experience_mode || "professional";

  // Date filter state
  const [fromDate, setFromDate] = useState(from || "");
  const [toDate, setToDate] = useState(to || "");
  const filtersChanged = fromDate !== from || toDate !== to;

  // Explain This Number modal state
  const [explainMetric, setExplainMetric] = useState<FinancialMetric | null>(null);

  const handleDateFilter = (e: React.FormEvent) => {
    e.preventDefault();
    router.get(
      "/dashboard",
      { from: fromDate, to: toDate },
      { preserveState: true, preserveScroll: true },
    );
  };

  const handlePreset = (preset: "ytd" | "mtd" | "all") => {
    // The server supplies today's company date; browser timezone cannot change its year/month.
    const toStr = company?.today;
    if (!toStr) return;
    const year = toStr.slice(0, 4);
    let fromStr = "";

    if (preset === "ytd") {
      fromStr = `${year}-01-01`;
    } else if (preset === "mtd") {
      fromStr = `${toStr.slice(0, 7)}-01`;
    } else {
      fromStr = `${Number(year) - 1}-01-01`;
    }

    setFromDate(fromStr);
    setToDate(toStr);
    router.get(
      "/dashboard",
      { from: fromStr, to: toStr },
      { preserveState: true, preserveScroll: true },
    );
  };

  return (
    <AppLayout>
      <Head title="Financial Dashboard — TSL Business" />

      {/* Page Title & Actions */}
      <Title
        title={
          experienceMode === "simple"
            ? "Simple Business Dashboard"
            : "Financial Management Dashboard"
        }
        sub={
          experienceMode === "simple"
            ? "Your income, expenses and money status in clear language."
            : `Ledger-derived KPIs for ${company?.name || "Company"} (${baseCurrency})`
        }
        actions={
          <div
            style={{
              display: "flex",
              gap: 8,
              alignItems: "center",
              flexWrap: "wrap",
            }}
          >
            {can("documents.create") && (
              <Link
                className="btn btn-primary"
                href="/documents/invoice/create"
              >
                <ReceiptText size={15} />
                New Invoice
              </Link>
            )}
            {can("transactions.view") && can("transactions.post") && (
              <Link className="btn btn-secondary" href="/transactions">
                <WalletCards size={15} />
                Quick Income / Expense
              </Link>
            )}
            {experienceMode === "professional" && can("migration.view") && (
              <Link className="btn btn-outline" href="/migration">
                <Upload size={14} />
                Migration
              </Link>
            )}
          </div>
        }
      />

      {/* Date Filter Bar */}
      <div
        className="card"
        style={{
          padding: "12px 18px",
          marginBottom: 20,
          display: "flex",
          alignItems: "center",
          justifyContent: "space-between",
          flexWrap: "wrap",
          gap: 12,
        }}
      >
        <form
          onSubmit={handleDateFilter}
          style={{
            display: "flex",
            alignItems: "center",
            gap: 10,
            flexWrap: "wrap",
          }}
        >
          <span
            className="text-muted font-medium"
            style={{
              fontSize: 13,
              display: "flex",
              alignItems: "center",
              gap: 6,
            }}
          >
            <Calendar size={15} /> Period:
          </span>
          <input
            type="date"
            value={fromDate}
            onChange={(e) => setFromDate(e.target.value)}
            style={{
              width: 140,
              minHeight: 34,
              padding: "4px 8px",
              fontSize: 12,
            }}
            aria-label="Filter from date"
          />
          <span className="text-muted">to</span>
          <input
            type="date"
            value={toDate}
            onChange={(e) => setToDate(e.target.value)}
            style={{
              width: 140,
              minHeight: 34,
              padding: "4px 8px",
              fontSize: 12,
            }}
            aria-label="Filter to date"
          />
          <button type="submit" className="btn btn-secondary btn-sm">
            Apply Filter
          </button>
        </form>

        <div style={{ display: "flex", gap: 6 }}>
          <button
            type="button"
            className="btn btn-ghost btn-sm"
            onClick={() => handlePreset("mtd")}
          >
            This Month
          </button>
          <button
            type="button"
            className="btn btn-ghost btn-sm"
            onClick={() => handlePreset("ytd")}
          >
            Year to Date
          </button>
        </div>
      </div>

      <p className="field-hint" role="status">
        Applied reporting period: {from} to {to}.
        {filtersChanged &&
          " Date edits are not applied yet. Figures and explanations still use this period."}
      </p>

      {/* Primary KPI Cards */}
      <div className="grid grid-cols-3" style={{ marginBottom: 20 }}>
        <StatCard
          label="Total revenue and other income"
          value={income.revenue}
          currency={baseCurrency}
          onExplain={
            can("reports.view") ? () => setExplainMetric("revenue") : undefined
          }
          meta={
            <span className="text-muted">
              {income.sections.sales.label} <Money amount={income.sections.sales.total_minor} currency={baseCurrency} />
            </span>
          }
        />

        <StatCard
          label={income.sections.cost_of_sales.label}
          value={income.sections.cost_of_sales.total_minor}
          currency={baseCurrency}
          onExplain={can("reports.view") ? () => setExplainMetric("cost_of_sales") : undefined}
        />
        <StatCard
          label={income.sections.gross_profit.label}
          value={income.sections.gross_profit.total_minor}
          currency={baseCurrency}
          onExplain={can("reports.view") ? () => setExplainMetric("gross_profit") : undefined}
          meta={
            <span className="text-muted">
              {income.gross_margin_percent === null
                ? "Gross margin unavailable without positive sales revenue"
                : `Gross margin ${income.gross_margin_percent.toFixed(1)}%`}
            </span>
          }
        />
        <StatCard
          label={income.sections.operating_expenses.label}
          value={income.sections.operating_expenses.total_minor}
          currency={baseCurrency}
          onExplain={can("reports.view") ? () => setExplainMetric("operating_expenses") : undefined}
        />

        <StatCard
          label={
            experienceMode === "simple"
              ? "Net Profit (What You Kept)"
              : "Net Profit (Loss)"
          }
          value={income.profit_minor}
          currency={baseCurrency}
          onExplain={
            can("reports.view") ? () => setExplainMetric("profit") : undefined
          }
          meta={
            <span
              style={{
                color:
                  income.profit_minor >= 0
                    ? "var(--tsl-success)"
                    : "var(--tsl-danger)",
                fontWeight: 600,
              }}
            >
              {income.profit_minor >= 0
                ? "✓ Profitable period"
                : "⚠ Operating deficit"}
            </span>
          }
        />

        <StatCard
          label={
            experienceMode === "simple"
              ? "Total Business Assets"
              : "Total Assets"
          }
          value={balance.assets_minor}
          currency={baseCurrency}
          onExplain={
            can("reports.view") ? () => setExplainMetric("assets") : undefined
          }
          meta={
            <span className="text-muted">
              {balance.balanced
                ? "✓ Ledger in balance"
                : "⚠ Balance check required"}
            </span>
          }
        />
      </div>

      {/* Middle Section: Financial Health & Overdue Documents */}
      <div className="grid grid-cols-2" style={{ marginBottom: 20 }}>
        {/* Financial Health / Integrity Card */}
        <Card
          title="Ledger Balance & Profit Check"
          subtitle={`Balance sheet at ${to}; operating result from ${from} to ${to}`}
          actions={
            <span
              className={`badge ${health.balanced ? "badge-success" : "badge-danger"}`}
            >
              {health.balanced ? "Balance Sheet: Balanced" : "Out of Balance"}
            </span>
          }
        >
          <div
            style={{
              display: "flex",
              alignItems: "center",
              gap: 20,
              marginBottom: 16,
            }}
          >
            <div
              style={{
                width: 72,
                height: 72,
                borderRadius: "50%",
                background:
                  health.score >= 80
                    ? "var(--tsl-success-soft)"
                    : "var(--tsl-warning-soft)",
                border: `3px solid ${health.score >= 80 ? "var(--tsl-success)" : "var(--tsl-warning)"}`,
                display: "flex",
                alignItems: "center",
                justifyContent: "center",
                flexDirection: "column",
              }}
            >
              <span style={{ fontSize: 22, fontWeight: 800 }}>
                {health.score}
              </span>
              <span style={{ fontSize: 9, color: "var(--tsl-text-muted)" }}>
                / 100
              </span>
            </div>

            <div style={{ flex: 1 }}>
              <h4 style={{ margin: 0, fontSize: 15, fontWeight: 700 }}>
                {health.score >= 80
                  ? "No balance or loss alerts"
                  : "Review balance and profit alerts"}
              </h4>
              <p
                className="text-muted"
                style={{ margin: "4px 0 0", fontSize: 13 }}
              >
                Profit margin:{" "}
                <strong>{(health.profit_margin * 100).toFixed(1)}%</strong>
              </p>
            </div>
          </div>

          {health.issues && health.issues.length > 0 ? (
            <div style={{ display: "flex", flexDirection: "column", gap: 8 }}>
              {health.issues.map((iss, i) => (
                <div
                  key={i}
                  style={{
                    display: "flex",
                    alignItems: "center",
                    gap: 8,
                    padding: "8px 12px",
                    borderRadius: "var(--tsl-radius-input)",
                    background:
                      iss.severity === "critical"
                        ? "var(--tsl-danger-soft)"
                        : "var(--tsl-warning-soft)",
                    color:
                      iss.severity === "critical"
                        ? "var(--tsl-danger-dark)"
                        : "var(--tsl-warning-dark)",
                    fontSize: 12,
                  }}
                >
                  <AlertCircle size={15} />
                  <span>{iss.message}</span>
                </div>
              ))}
            </div>
          ) : (
            <div
              style={{
                display: "flex",
                alignItems: "center",
                gap: 8,
                padding: "8px 12px",
                borderRadius: "var(--tsl-radius-input)",
                background: "var(--tsl-success-soft)",
                color: "var(--tsl-success-dark)",
                fontSize: 12,
              }}
            >
              <CheckCircle2 size={15} />
              <span>
                The ledger balance-sheet check passes for this date. Review
                source records and close evidence separately.
              </span>
            </div>
          )}
        </Card>

        {/* Overdue Documents Card */}
        <Card
          title="Overdue Receivables"
          subtitle="Invoices past their payment due date"
          actions={
            can("documents.view") && (
              <Link
                href="/documents/invoice"
                className="btn btn-secondary btn-sm"
              >
                View All Invoices
              </Link>
            )
          }
        >
          {overdue.length === 0 ? (
            <EmptyState
              title="No Overdue Invoices"
              description="Great news! All customer accounts are up to date."
              icon={CheckCircle2}
            />
          ) : (
            <div className="table-wrapper">
              <table>
                <thead>
                  <tr>
                    <th>Invoice No</th>
                    <th>Customer</th>
                    <th className="text-right">Balance</th>
                    <th>Status</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  {overdue.map((doc) => (
                    <tr key={doc.id}>
                      <td className="font-semibold">
                        {can("documents.view") ? (
                          <Link
                            href={`/documents/view/${doc.id}`}
                            className="text-primary"
                          >
                            {doc.number}
                          </Link>
                        ) : (
                          doc.number
                        )}
                      </td>
                      <td>{doc.contact?.name || "Walk-in Customer"}</td>
                      <td className="text-right font-medium">
                        <Money
                          amount={doc.balance_minor}
                          currency={doc.currency}
                        />
                      </td>
                      <td>
                        <StatusBadge value={doc.status} />
                      </td>
                      <td>
                        {can("documents.view") && (
                          <Link
                            href={`/documents/view/${doc.id}`}
                            className="btn btn-outline btn-sm"
                          >
                            View
                          </Link>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Card>
      </div>

      {/* Bottom Section: Recent Quick Transactions & Active Projects */}
      <div className="grid grid-cols-2">
        {/* Recent Quick Transactions */}
        <Card
          title="Recent Quick Transactions"
          subtitle="Cash & bank postings"
          actions={
            can("transactions.view") && (
              <Link href="/transactions" className="btn btn-secondary btn-sm">
                All Transactions
              </Link>
            )
          }
        >
          {recentTransactions.length === 0 ? (
            <EmptyState
              title="No Recent Transactions"
              description="Record a quick sale or expense to see immediate ledger impact."
              action={
                can("transactions.view") &&
                can("transactions.post") && (
                  <Link href="/transactions" className="btn btn-primary btn-sm">
                    Record Transaction
                  </Link>
                )
              }
            />
          ) : (
            <div className="table-wrapper">
              <table>
                <thead>
                  <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Description</th>
                    <th className="text-right">Total</th>
                    <th>Status</th>
                  </tr>
                </thead>
                <tbody>
                  {recentTransactions.map((tx) => (
                    <tr key={tx.id}>
                      <td>{tx.transaction_date}</td>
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
                      <td>
                        <div className="font-medium">
                          <Link href={`/transactions/${tx.id}`}>
                            {tx.description}
                          </Link>
                        </div>
                        {tx.reference && (
                          <div className="text-muted" style={{ fontSize: 11 }}>
                            Ref: {tx.reference}
                          </div>
                        )}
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
          )}
        </Card>

        {/* Active Projects */}
        <Card
          title="Active Projects"
          subtitle="Project budgets and contract values"
          actions={
            can("projects.view") && (
              <Link href="/projects" className="btn btn-secondary btn-sm">
                Projects Center
              </Link>
            )
          }
        >
          {projects.length === 0 ? (
            <EmptyState
              title="No Active Projects"
              description="Register customer links, budgets and contract values. Project profitability reports are unavailable."
              action={
                can("projects.view") &&
                can("projects.manage") && (
                  <Link href="/projects" className="btn btn-secondary btn-sm">
                    Create Project
                  </Link>
                )
              }
              icon={FolderKanban}
            />
          ) : (
            <div className="table-wrapper">
              <table>
                <thead>
                  <tr>
                    <th>Project</th>
                    <th>Customer</th>
                    <th className="text-right">Budget</th>
                    <th className="text-right">Contract</th>
                    <th>Status</th>
                  </tr>
                </thead>
                <tbody>
                  {projects.map((proj) => (
                    <tr key={proj.id}>
                      <td>
                        <Link
                          className="font-semibold"
                          href={`/projects/${proj.id}`}
                        >
                          {proj.name}
                        </Link>
                        <div className="text-muted" style={{ fontSize: 11 }}>
                          Code: {proj.code}
                        </div>
                      </td>
                      <td>{proj.contact?.name || "Internal"}</td>
                      <td className="text-right font-medium">
                        <Money
                          amount={proj.budget_minor}
                          currency={proj.currency}
                        />
                      </td>
                      <td className="text-right font-medium">
                        <Money
                          amount={proj.contract_value_minor}
                          currency={proj.currency}
                        />
                      </td>
                      <td>
                        <StatusBadge value={proj.status} />
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Card>
      </div>

      {/* Deterministic Explain This Number Modal */}
      <ExplainModal
        metric={explainMetric}
        from={from}
        to={to}
        isOpen={explainMetric !== null}
        onClose={() => setExplainMetric(null)}
      />
      <BusinessOverview data={businessOverview} from={from} to={to} />
    </AppLayout>
  );
}
