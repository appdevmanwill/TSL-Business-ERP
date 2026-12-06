import React, { useState } from "react";
import { Head, Link, router, usePage } from "@inertiajs/react";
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
  Cashflow,
  TrialBalanceRow,
  Health,
  SharedProps,
} from "@/types";
import {
  BarChart3,
  Download,
  Calendar,
  Sparkles,
  FileSpreadsheet,
  FileText,
  CheckCircle2,
  AlertTriangle,
  AlertCircle,
  Scale,
  ShieldCheck,
} from "lucide-react";

interface ReportsPageProps {
  from: string;
  to: string;
  income: Income;
  balance: Balance;
  cashflow: Cashflow;
  trialBalance: TrialBalanceRow[];
  health: Health;
}

export default function ReportsIndex({
  from,
  to,
  income,
  balance,
  cashflow,
  trialBalance = [],
  health,
}: ReportsPageProps) {
  const { company, auth } = usePage<SharedProps>().props;
  const canExport = auth.permissions.includes("reports.export");
  const baseCurrency = company?.base_currency || "NGN";

  const [activeTab, setActiveTab] = useState<
    "pack" | "income" | "balance" | "cashflow" | "trial" | "health"
  >("pack");

  const [fromDate, setFromDate] = useState(from || "");
  const [toDate, setToDate] = useState(to || "");
  const [explainMetric, setExplainMetric] = useState<
    "revenue" | "expenses" | "profit" | "assets" | "cash" | null
  >(null);

  const queryParams = `?${new URLSearchParams({ from, to }).toString()}`;
  const filtersChanged = fromDate !== from || toDate !== to;

  const handleDateFilter = (e: React.FormEvent) => {
    e.preventDefault();
    router.get(
      "/reports",
      { from: fromDate, to: toDate },
      { preserveState: true, preserveScroll: true },
    );
  };

  return (
    <AppLayout>
      <Head title="Financial Statements & Management Reports — TSL Business" />

      <Link className="btn btn-secondary" href="/reports/business">
        Aging, pipeline, cash/accrual, equity & notes
      </Link>
      {auth.permissions.includes("documents.view") && (
        <Link className="btn btn-secondary" href="/reports/cash-forecast">13-week cash forecast</Link>
      )}
      {auth.permissions.includes("projects.view") && auth.permissions.includes("contacts.view") && (
        <Link className="btn btn-secondary" href={`/reports/project-profitability${queryParams}`}>
          Project and client margin
        </Link>
      )}
      {(auth.permissions.includes("billing.view") || auth.permissions.includes("contracts.view")) && (
        <Link className="btn btn-secondary" href="/reports/contract-revenue">
          Recurring and deferred revenue
        </Link>
      )}
      <Title
        title="Financial Statements & Reports"
        sub="Management financial reports calculated from posted general ledger entries."
        actions={
          <div
            style={{
              display: "flex",
              gap: 8,
              alignItems: "center",
              flexWrap: "wrap",
            }}
          >
            {canExport && (
              <a
                href={`/reports/management.pdf${queryParams}`}
                className="btn btn-secondary"
                download
              >
                <FileText size={14} /> Download PDF
              </a>
            )}
            {canExport && (
              <a
                href={`/reports/management.xlsx${queryParams}`}
                className="btn btn-secondary"
                download
              >
                <FileSpreadsheet size={14} /> Download Excel (XLSX)
              </a>
            )}
            {canExport && (
              <a
                href={`/reports/management.csv${queryParams}`}
                className="btn btn-outline"
                download
              >
                <Download size={14} /> Trial Balance (CSV)
              </a>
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
            <Calendar size={15} /> Reporting Period:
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
            aria-label="Report from date"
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
            aria-label="Report to date"
          />
          <button type="submit" className="btn btn-secondary btn-sm">
            Update Period
          </button>
        </form>

        <div style={{ fontSize: 12, color: "var(--tsl-text-muted)" }}>
          Company: <strong>{company?.name}</strong> · Base Currency:{" "}
          <strong>{baseCurrency}</strong>
        </div>
      </div>

      {filtersChanged && (
        <p role="status" className="field-hint">
          Date edits are not applied yet. Tables, downloads and explanations
          still use {from} to {to}; select Update Period to apply your changes.
        </p>
      )}
      <p className="field-hint">
        Applied reporting period: {from} to {to}.
      </p>

      {/* Primary KPIs */}
      <div className="grid grid-cols-4" style={{ marginBottom: 20 }}>
        <StatCard
          label="Total Revenue"
          value={income.revenue}
          currency={baseCurrency}
          onExplain={() => setExplainMetric("revenue")}
        />
        <StatCard
          label="Total Expenses"
          value={income.expenses}
          currency={baseCurrency}
          onExplain={() => setExplainMetric("expenses")}
        />
        <StatCard
          label="Net Profit (Loss)"
          value={income.profit_minor}
          currency={baseCurrency}
          onExplain={() => setExplainMetric("profit")}
        />
        <StatCard
          label="Closing Cash Position"
          value={cashflow.closing_cash_minor}
          currency={baseCurrency}
          onExplain={() => setExplainMetric("cash")}
        />
      </div>

      {/* Report Tabs */}
      <div className="tabs-header">
        <button
          type="button"
          className={`tab-btn ${activeTab === "pack" ? "active" : ""}`}
          onClick={() => setActiveTab("pack")}
        >
          Management Report Pack
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === "income" ? "active" : ""}`}
          onClick={() => setActiveTab("income")}
        >
          Statement of Comprehensive Income
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === "balance" ? "active" : ""}`}
          onClick={() => setActiveTab("balance")}
        >
          Statement of Financial Position
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === "cashflow" ? "active" : ""}`}
          onClick={() => setActiveTab("cashflow")}
        >
          Statement of Cash Flows
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === "trial" ? "active" : ""}`}
          onClick={() => setActiveTab("trial")}
        >
          Trial Balance
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === "health" ? "active" : ""}`}
          onClick={() => setActiveTab("health")}
        >
          Integrity & Health Check
        </button>
      </div>

      {/* 1. Management Report Pack */}
      {activeTab === "pack" && (
        <div className="grid grid-cols-2">
          {/* Income Summary */}
          <Card
            title="Income Summary (P&L)"
            subtitle={`Period: ${from} to ${to}`}
            actions={
              <button
                type="button"
                className="btn btn-ghost report-explain-btn"
                onClick={() => setExplainMetric("profit")}
              >
                <Sparkles size={12} /> Explain Net Profit
              </button>
            }
          >
            <div className="table-wrapper">
              <table>
                <tbody>
                  {Object.entries(income.sections).map(([key, section]) => (
                    <React.Fragment key={key}>
                      <tr className={key === "gross_profit" || key === "net_profit" ? "font-bold" : undefined}>
                        <td>{section.label}</td>
                        <td className="text-right tabular">
                          <Money amount={section.total_minor} currency={baseCurrency} />
                        </td>
                      </tr>
                      {key === "gross_profit" && (
                        <tr>
                          <td>Gross margin</td>
                          <td className="text-right tabular">{income.gross_margin_percent === null ? "Unavailable" : `${income.gross_margin_percent.toFixed(1)}%`}</td>
                        </tr>
                      )}
                    </React.Fragment>
                  ))}
                </tbody>
              </table>
            </div>
          </Card>

          {/* Balance Sheet Summary */}
          <Card
            title="Balance Sheet Summary"
            subtitle={`As at ${to}`}
            actions={
              <span
                className={`badge ${balance.balanced ? "badge-success" : "badge-danger"}`}
              >
                {balance.balanced ? "✓ Balanced" : "⚠ Out of Balance"}
              </span>
            }
          >
            <div className="table-wrapper">
              <table>
                <tbody>
                  <tr>
                    <td className="font-semibold">Total Assets</td>
                    <td className="text-right font-bold tabular">
                      <Money
                        amount={balance.assets_minor}
                        currency={baseCurrency}
                      />
                    </td>
                  </tr>
                  <tr>
                    <td>Total Liabilities</td>
                    <td className="text-right font-medium tabular">
                      <Money
                        amount={balance.liabilities_minor}
                        currency={baseCurrency}
                      />
                    </td>
                  </tr>
                  <tr>
                    <td>Total Equity & Reserves</td>
                    <td className="text-right font-medium tabular">
                      <Money
                        amount={balance.equity_minor}
                        currency={baseCurrency}
                      />
                    </td>
                  </tr>
                  <tr
                    style={{
                      background: "var(--tsl-surface-soft)",
                      fontSize: 15,
                      fontWeight: 700,
                    }}
                  >
                    <td>Total Liabilities & Equity</td>
                    <td className="text-right font-bold tabular">
                      <Money
                        amount={
                          balance.liabilities_minor + balance.equity_minor
                        }
                        currency={baseCurrency}
                      />
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </Card>
        </div>
      )}

      {/* 2. Statement of Comprehensive Income */}
      {activeTab === "income" && (
        <Card
          title="Statement of Comprehensive Income"
          subtitle={`For the period ${from} to ${to}`}
        >
          <div className="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th>Code</th>
                  <th>Account Category / Line Item</th>
                  <th className="text-right">Debit</th>
                  <th className="text-right">Credit</th>
                  <th className="text-right">Amount ({baseCurrency})</th>
                </tr>
              </thead>
              {Object.entries(income.sections).map(([key, section]) => (
                <tbody key={key}>
                  {section.rows.map((row) => (
                    <tr key={row.account_id}>
                      <td className="font-semibold">{row.code}</td>
                      <td>{row.name}</td>
                      <td className="text-right tabular text-muted">
                        {row.debit_minor > 0 ? <Money amount={row.debit_minor} currency={baseCurrency} /> : "—"}
                      </td>
                      <td className="text-right tabular text-muted">
                        {row.credit_minor > 0 ? <Money amount={row.credit_minor} currency={baseCurrency} /> : "—"}
                      </td>
                      <td className="text-right font-semibold tabular">
                        <Money amount={row.balance_minor} currency={baseCurrency} />
                      </td>
                    </tr>
                  ))}
                  <tr className="font-bold" style={{ background: "var(--tsl-surface-soft)" }}>
                    <td colSpan={4}>{section.label}</td>
                    <td className="text-right tabular"><Money amount={section.total_minor} currency={baseCurrency} /></td>
                  </tr>
                  {key === "gross_profit" && (
                    <tr>
                      <td colSpan={4}>Gross margin</td>
                      <td className="text-right tabular">{income.gross_margin_percent === null ? "Unavailable" : `${income.gross_margin_percent.toFixed(1)}%`}</td>
                    </tr>
                  )}
                </tbody>
              ))}
            </table>
          </div>
        </Card>
      )}

      {/* 3. Statement of Financial Position */}
      {activeTab === "balance" && (
        <Card
          title="Statement of Financial Position (Balance Sheet)"
          subtitle={`As at ${to}`}
          actions={
            <span
              className={`badge ${balance.balanced ? "badge-success" : "badge-danger"}`}
            >
              {balance.balanced
                ? "✓ Verified in Balance"
                : "⚠ Imbalance Detected"}
            </span>
          }
        >
          <div className="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th>Code</th>
                  <th>Category / Account</th>
                  <th className="text-right">Debit</th>
                  <th className="text-right">Credit</th>
                  <th className="text-right">Balance ({baseCurrency})</th>
                </tr>
              </thead>
              <tbody>
                {/* Assets */}
                <tr
                  style={{
                    background: "var(--tsl-surface-soft)",
                    fontWeight: 700,
                  }}
                >
                  <td colSpan={5}>Assets</td>
                </tr>
                {balance.asset.map((row) => (
                  <tr key={row.account_id}>
                    <td className="font-semibold">{row.code}</td>
                    <td>{row.name}</td>
                    <td className="text-right tabular text-muted">
                      {row.debit_minor > 0 ? (
                        <Money
                          amount={row.debit_minor}
                          currency={baseCurrency}
                        />
                      ) : (
                        "—"
                      )}
                    </td>
                    <td className="text-right tabular text-muted">
                      {row.credit_minor > 0 ? (
                        <Money
                          amount={row.credit_minor}
                          currency={baseCurrency}
                        />
                      ) : (
                        "—"
                      )}
                    </td>
                    <td className="text-right font-semibold tabular">
                      <Money
                        amount={row.balance_minor}
                        currency={baseCurrency}
                      />
                    </td>
                  </tr>
                ))}
                <tr style={{ fontWeight: 700 }}>
                  <td colSpan={4} style={{ textAlign: "right" }}>
                    Total Assets:
                  </td>
                  <td className="text-right font-bold">
                    <Money
                      amount={balance.assets_minor}
                      currency={baseCurrency}
                    />
                  </td>
                </tr>

                {/* Liabilities */}
                <tr
                  style={{
                    background: "var(--tsl-surface-soft)",
                    fontWeight: 700,
                  }}
                >
                  <td colSpan={5}>Liabilities</td>
                </tr>
                {balance.liability.map((row) => (
                  <tr key={row.account_id}>
                    <td className="font-semibold">{row.code}</td>
                    <td>{row.name}</td>
                    <td className="text-right tabular text-muted">
                      {row.debit_minor > 0 ? (
                        <Money
                          amount={row.debit_minor}
                          currency={baseCurrency}
                        />
                      ) : (
                        "—"
                      )}
                    </td>
                    <td className="text-right tabular text-muted">
                      {row.credit_minor > 0 ? (
                        <Money
                          amount={row.credit_minor}
                          currency={baseCurrency}
                        />
                      ) : (
                        "—"
                      )}
                    </td>
                    <td className="text-right font-semibold tabular">
                      <Money
                        amount={row.balance_minor}
                        currency={baseCurrency}
                      />
                    </td>
                  </tr>
                ))}
                <tr style={{ fontWeight: 700 }}>
                  <td colSpan={4} style={{ textAlign: "right" }}>
                    Total Liabilities:
                  </td>
                  <td className="text-right font-bold">
                    <Money
                      amount={balance.liabilities_minor}
                      currency={baseCurrency}
                    />
                  </td>
                </tr>

                {/* Equity */}
                <tr
                  style={{
                    background: "var(--tsl-surface-soft)",
                    fontWeight: 700,
                  }}
                >
                  <td colSpan={5}>Equity & Reserves</td>
                </tr>
                {balance.equity.map((row) => (
                  <tr key={row.account_id}>
                    <td className="font-semibold">{row.code}</td>
                    <td>{row.name}</td>
                    <td className="text-right tabular text-muted">
                      {row.debit_minor > 0 ? (
                        <Money
                          amount={row.debit_minor}
                          currency={baseCurrency}
                        />
                      ) : (
                        "—"
                      )}
                    </td>
                    <td className="text-right tabular text-muted">
                      {row.credit_minor > 0 ? (
                        <Money
                          amount={row.credit_minor}
                          currency={baseCurrency}
                        />
                      ) : (
                        "—"
                      )}
                    </td>
                    <td className="text-right font-semibold tabular">
                      <Money
                        amount={row.balance_minor}
                        currency={baseCurrency}
                      />
                    </td>
                  </tr>
                ))}
                <tr>
                  <td>—</td>
                  <td className="font-medium">Current Fiscal Year Earnings</td>
                  <td colSpan={2}></td>
                  <td className="text-right font-semibold tabular">
                    <Money
                      amount={balance.current_earnings_minor}
                      currency={baseCurrency}
                    />
                  </td>
                </tr>
                <tr>
                  <td>—</td>
                  <td className="font-medium">
                    Unclosed Prior Fiscal Year Earnings
                  </td>
                  <td colSpan={2}></td>
                  <td className="text-right font-semibold tabular">
                    <Money
                      amount={balance.prior_earnings_minor}
                      currency={baseCurrency}
                    />
                  </td>
                </tr>
                <tr style={{ fontWeight: 700 }}>
                  <td colSpan={4} style={{ textAlign: "right" }}>
                    Total Equity:
                  </td>
                  <td className="text-right font-bold">
                    <Money
                      amount={balance.equity_minor}
                      currency={baseCurrency}
                    />
                  </td>
                </tr>
              </tbody>
              <tfoot>
                <tr style={{ fontSize: 15, fontWeight: 800 }}>
                  <td colSpan={4} style={{ textAlign: "right" }}>
                    Total Liabilities & Equity:
                  </td>
                  <td className="text-right font-bold">
                    <Money
                      amount={balance.liabilities_minor + balance.equity_minor}
                      currency={baseCurrency}
                    />
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>
        </Card>
      )}

      {/* 4. Statement of Cash Flows */}
      {activeTab === "cashflow" && (
        <Card
          title="Statement of Cash Flows"
          subtitle={`For the period ${from} to ${to}`}
        >
          {/* Honest Unclassified Disclosure Banner */}
          {!cashflow.classification_complete && (
            <div
              style={{
                background: "var(--tsl-warning-soft)",
                color: "var(--tsl-warning-dark)",
                padding: 14,
                borderRadius: "var(--tsl-radius-card)",
                marginBottom: 16,
                fontSize: 13,
                display: "flex",
                alignItems: "flex-start",
                gap: 12,
              }}
            >
              <AlertTriangle
                size={20}
                style={{ flexShrink: 0, marginTop: 2 }}
              />
              <div>
                <div className="font-bold">
                  Partial Classification Disclosed
                </div>
                <div>
                  This statement contains{" "}
                  <strong>
                    {cashflow.unclassified_entries} unclassified cash movements
                  </strong>{" "}
                  totaling{" "}
                  <strong>
                    <Money
                      amount={cashflow.unclassified}
                      currency={baseCurrency}
                    />
                  </strong>
                  . These movements remain separately disclosed until every
                  contributing entry is classified.
                </div>
              </div>
            </div>
          )}

          <div className="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th>Cash Flow Activity</th>
                  <th className="text-right">Net Movement ({baseCurrency})</th>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <td className="font-medium">
                    Opening Cash & Cash Equivalents
                  </td>
                  <td className="text-right font-bold tabular">
                    <Money
                      amount={cashflow.opening_cash_minor}
                      currency={baseCurrency}
                    />
                  </td>
                </tr>
                <tr>
                  <td>Cash flows from Operating Activities</td>
                  <td className="text-right font-medium tabular">
                    <Money
                      amount={cashflow.operating}
                      currency={baseCurrency}
                    />
                  </td>
                </tr>
                <tr>
                  <td>Cash flows from Investing Activities</td>
                  <td className="text-right font-medium tabular">
                    <Money
                      amount={cashflow.investing}
                      currency={baseCurrency}
                    />
                  </td>
                </tr>
                <tr>
                  <td>Cash flows from Financing Activities</td>
                  <td className="text-right font-medium tabular">
                    <Money
                      amount={cashflow.financing}
                      currency={baseCurrency}
                    />
                  </td>
                </tr>
                <tr>
                  <td className="text-muted">
                    Unclassified Cash Movements (Requires Investigation)
                  </td>
                  <td className="text-right font-medium tabular text-warning">
                    <Money
                      amount={cashflow.unclassified}
                      currency={baseCurrency}
                    />
                  </td>
                </tr>
                <tr>
                  <td>Net cash flows</td>
                  <td className="text-right font-medium tabular">
                    <Money amount={cashflow.net_cash_flows_minor} currency={baseCurrency} />
                  </td>
                </tr>
                <tr>
                  <td>Effect of exchange rates on cash</td>
                  <td className="text-right font-medium tabular">
                    <Money amount={cashflow.exchange_effect_minor} currency={baseCurrency} />
                  </td>
                </tr>
                <tr
                  style={{
                    background: "var(--tsl-surface-soft)",
                    fontWeight: 700,
                  }}
                >
                  <td>Net Increase / (Decrease) in Cash</td>
                  <td className="text-right font-bold tabular">
                    <Money
                      amount={cashflow.net_change_minor}
                      currency={baseCurrency}
                    />
                  </td>
                </tr>
              </tbody>
              <tfoot>
                <tr
                  style={{
                    fontSize: 15,
                    fontWeight: 800,
                    color: "var(--tsl-blue)",
                  }}
                >
                  <td>Closing Cash & Cash Equivalents:</td>
                  <td className="text-right font-bold">
                    <Money
                      amount={cashflow.closing_cash_minor}
                      currency={baseCurrency}
                    />
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>
        </Card>
      )}

      {/* 5. Trial Balance */}
      {activeTab === "trial" && (
        <Card title="Detailed Trial Balance" subtitle={`As at ${to}`}>
          <div className="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th>Code</th>
                  <th>Account</th>
                  <th>Type</th>
                  <th className="text-right">Debit</th>
                  <th className="text-right">Credit</th>
                  <th className="text-right">Net Balance</th>
                </tr>
              </thead>
              <tbody>
                {trialBalance.map((row) => (
                  <tr key={row.account_id}>
                    <td className="font-semibold">{row.code}</td>
                    <td>{row.name}</td>
                    <td>
                      <span className="badge badge-neutral uppercase">
                        {row.type}
                      </span>
                    </td>
                    <td className="text-right tabular font-medium">
                      {row.debit_minor > 0 ? (
                        <Money
                          amount={row.debit_minor}
                          currency={baseCurrency}
                        />
                      ) : (
                        "—"
                      )}
                    </td>
                    <td className="text-right tabular font-medium">
                      {row.credit_minor > 0 ? (
                        <Money
                          amount={row.credit_minor}
                          currency={baseCurrency}
                        />
                      ) : (
                        "—"
                      )}
                    </td>
                    <td className="text-right tabular font-bold">
                      <Money
                        amount={row.balance_minor}
                        currency={baseCurrency}
                      />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      {/* 6. Bounded balance-sheet and operating-result checks */}
      {activeTab === "health" && (
        <Card
          title="Ledger Balance & Profit Check"
          subtitle={`Balance sheet at ${to}; operating result from ${from} to ${to}`}
        >
          <div
            style={{
              display: "flex",
              alignItems: "center",
              gap: 20,
              marginBottom: 20,
            }}
          >
            <div
              style={{
                width: 80,
                height: 80,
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
              <span style={{ fontSize: 26, fontWeight: 800 }}>
                {health.score}
              </span>
              <span style={{ fontSize: 10, color: "var(--tsl-text-muted)" }}>
                / 100
              </span>
            </div>
            <div>
              <h3 style={{ margin: 0, fontSize: 18 }}>
                {health.score >= 80
                  ? "No balance or loss alerts"
                  : "Review balance and profit alerts"}
              </h3>
              <p
                className="text-muted"
                style={{ margin: "4px 0 0", fontSize: 13 }}
              >
                Balance sheet is {health.balanced ? "balanced" : "unbalanced"}.
                Operating profit margin is{" "}
                {(health.profit_margin * 100).toFixed(1)}%.
              </p>
            </div>
          </div>

          <div style={{ display: "flex", flexDirection: "column", gap: 10 }}>
            {health.issues && health.issues.length > 0 ? (
              health.issues.map((iss, i) => (
                <div
                  key={i}
                  style={{
                    padding: 12,
                    borderRadius: "var(--tsl-radius-input)",
                    background:
                      iss.severity === "critical"
                        ? "var(--tsl-danger-soft)"
                        : "var(--tsl-warning-soft)",
                    color:
                      iss.severity === "critical"
                        ? "var(--tsl-danger-dark)"
                        : "var(--tsl-warning-dark)",
                    display: "flex",
                    alignItems: "center",
                    gap: 10,
                    fontSize: 13,
                  }}
                >
                  <AlertCircle size={18} />
                  <span>{iss.message}</span>
                </div>
              ))
            ) : (
              <div
                style={{
                  padding: 14,
                  borderRadius: "var(--tsl-radius-input)",
                  background: "var(--tsl-success-soft)",
                  color: "var(--tsl-success-dark)",
                  display: "flex",
                  alignItems: "center",
                  gap: 10,
                  fontSize: 13,
                }}
              >
                <CheckCircle2 size={18} />
                <span>
                  The balance-sheet equation balances and the selected period
                  has no operating loss.
                </span>
              </div>
            )}
          </div>
          <p className="field-hint" style={{ marginTop: 16 }}>
            This indicator checks the balance-sheet equation and whether the
            period is loss-making. It does not certify source records, tax
            compliance or professional audit completion.
          </p>
        </Card>
      )}

      {/* Deterministic Explain This Number Modal */}
      <ExplainModal
        metric={explainMetric}
        from={from}
        to={to}
        isOpen={explainMetric !== null}
        onClose={() => setExplainMetric(null)}
      />
    </AppLayout>
  );
}
