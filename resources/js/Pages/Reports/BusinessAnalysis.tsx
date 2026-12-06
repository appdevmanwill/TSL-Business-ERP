import ContextHelp from "@/Components/ContextHelp";
import React, { useState } from "react";
import { Head, Link, router, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, Money, Title } from "@/Components/UI";
import { SharedProps } from "@/types";
import "../../../css/business-workflows.css";
type Aging = {
  row_count: number;
  current_page: number;
  last_page: number;
  as_of: string;
  type: string;
  currencies: {
    currency: string;
    buckets: Record<string, number>;
    total_minor: number;
  }[];
  rows: {
    id: number;
    number: string;
    customer: string;
    currency: string;
    balance_minor: number;
    bucket: string;
    days_overdue: number;
  }[];
  policy: string;
};
type AccountRow = {
  account_id: number;
  code: string;
  name: string;
  balance_minor: number;
};
type Props = {
  from: string;
  to: string;
  asOf: string;
  receivables: Aging;
  payables: Aging;
  pipeline: {
    row_count: number;
    current_page: number;
    last_page: number;
    totals: Record<string, number>;
    converted_count: number;
    eligible_count: number;
    conversion_percent: number;
    rows: {
      id: number;
      number: string;
      customer: string;
      currency: string;
      total_minor: number;
      age_days: number;
      status: string;
      next_action: string;
    }[];
    policy: string;
  };
  analysis: {
    equity: {
      opening_minor: number;
      profit_minor: number;
      movement_minor: number;
      closing_minor: number;
      reconciles: boolean;
      movements: AccountRow[];
    };
    notes: {
      name: string;
      total_minor: number;
      unclosed_earnings_minor: number;
      rows: AccountRow[];
    }[];
    cash_comparison: {
      operating_result: {
        income_minor: number;
        expense_minor: number;
        result_minor: number;
        policy: string;
        coverage_complete: boolean;
      };
      revenue_earned_minor: number;
      accrual_profit_minor: number;
      operating_cash_movement_minor: number;
      policy: string;
      payment_currencies: {
        currency: string;
        direction: string;
        amount_minor: number;
      }[];
    };
    legacy_reconciliation: {
      missing_source_journals: Record<string, number>;
      policy: string;
    };
  };
};
const labels: Record<string, string> = {
  current: "Current",
  "1_30": "1–30 days",
  "31_60": "31–60 days",
  "61_90": "61–90 days",
  "91_120": "91–120 days",
  over_120: "Over 120 days",
};
function PageButtons({
  current,
  last,
  count,
  query,
}: {
  current: number;
  last: number;
  count: number;
  query: string;
}) {
  const p = new URLSearchParams(window.location.search);
  const go = (page: number) => {
    p.set(query, String(page));
    router.get(`/reports/business?${p.toString()}`);
  };
  return (
    <div className="workflow-actions">
      <button
        className="btn btn-secondary"
        disabled={current <= 1}
        onClick={() => go(current - 1)}
      >
        Previous page
      </button>
      <span>
        Page {current} of {last} · {count} records
      </span>
      <button
        className="btn btn-secondary"
        disabled={current >= last}
        onClick={() => go(current + 1)}
      >
        Next page
      </button>
    </div>
  );
}
function AgingCard({ data, title }: { data: Aging; title: string }) {
  return (
    <Card title={title}>
      <p>{data.policy}</p>
      <div className="workflow-grid">
        {data.currencies.map((row) => (
          <div key={row.currency}>
            <h4>{row.currency}</h4>
            <dl className="workflow-facts">
              {Object.entries(row.buckets).map(([key, value]) => (
                <React.Fragment key={key}>
                  <dt>{labels[key]}</dt>
                  <dd>
                    <Money amount={value} currency={row.currency} />
                  </dd>
                </React.Fragment>
              ))}
              <dt>Total outstanding</dt>
              <dd>
                <Money amount={row.total_minor} currency={row.currency} />
              </dd>
            </dl>
          </div>
        ))}
      </div>
      {!data.currencies.length && (
        <p>No outstanding posted documents at this date.</p>
      )}
      <details>
        <summary>Outstanding document details</summary>
        {data.rows.map((row) => (
          <div className="workflow-row" key={row.id}>
            <Link href={`/documents/view/${row.id}`}>{row.number}</Link>
            <p>
              {row.customer} · {labels[row.bucket]} ·{" "}
              <Money amount={row.balance_minor} currency={row.currency} />
            </p>
          </div>
        ))}
        <PageButtons
          current={data.current_page}
          last={data.last_page}
          count={data.row_count}
          query={data.type === "invoice" ? "receivables_page" : "payables_page"}
        />
      </details>
    </Card>
  );
}
export default function BusinessAnalysis(p: Props) {
  const { company, auth } = usePage<SharedProps>().props,
    currency = company?.base_currency || "NGN";
  const [from, setFrom] = useState(p.from),
    [to, setTo] = useState(p.to),
    [asOf, setAsOf] = useState(p.asOf);
  const equity = p.analysis.equity,
    cash = p.analysis.cash_comparison;
  return (
    <AppLayout>
      <Head title="Business analysis" />
      <div className="workflow-section">
        <div className="workflow-actions">
          <span>
            Aging <ContextHelp topic="aging" />
          </span>
          <span>
            Sales Pipeline <ContextHelp topic="sales-pipeline" />
          </span>
          <span>
            Cash Accrual <ContextHelp topic="cash-accrual" />
          </span>
          <span>
            Equity Notes <ContextHelp topic="equity-notes" />
          </span>
        </div>
        <Title
          title="Business analysis"
          sub="Aging, prospective sales, money received, earned revenue, equity and supporting notes."
          actions={
            <Link className="btn btn-secondary" href="/reports">
              Management statements & exports
            </Link>
          }
        />
        <Card title="Choose the reporting period">
          <div className="workflow-actions">
            {[
              ["month", "This month"],
              ["previous_month", "Previous month"],
              ["quarter", "This quarter"],
              ["year", "This year"],
            ].map(([period, text]) => (
              <button
                className="btn btn-secondary"
                key={period}
                onClick={() => router.get("/reports/business", { period })}
              >
                {text}
              </button>
            ))}
          </div>
          <form
            className="workflow-form workflow-grid"
            onSubmit={(e) => {
              e.preventDefault();
              router.get("/reports/business", {
                period: "custom",
                from,
                to,
                as_of: asOf,
              });
            }}
          >
            <label>
              From
              <input
                type="date"
                required
                value={from}
                onChange={(e) => setFrom(e.target.value)}
              />
            </label>
            <label>
              To
              <input
                type="date"
                required
                value={to}
                onChange={(e) => setTo(e.target.value)}
              />
            </label>
            <label>
              Aging / pipeline cutoff
              <input
                type="date"
                required
                value={asOf}
                onChange={(e) => setAsOf(e.target.value)}
              />
            </label>
            <button className="btn btn-primary">Apply custom period</button>
          </form>
        </Card>
        <div className="workflow-grid">
          <Card title="Accrual view — earned and incurred">
            <p>
              Revenue earned{" "}
              <Money amount={cash.revenue_earned_minor} currency={currency} />
            </p>
            <p>
              Accrual profit / loss{" "}
              <Money amount={cash.accrual_profit_minor} currency={currency} />
            </p>
            <p>
              Invoice approval records earned revenue once. Cash collection
              settles its receivable.
            </p>
          </Card>
          <Card title="Cash view — money moved">
            <p>
              Operating cash movement{" "}
              <Money
                amount={cash.operating_cash_movement_minor}
                currency={currency}
              />
            </p>
            {cash.payment_currencies.map((row, i) => (
              <p key={i}>
                {row.direction === "receipt" ? "Money received" : "Money paid"}{" "}
                · <Money amount={row.amount_minor} currency={row.currency} />
              </p>
            ))}
            <p>{cash.policy}</p>
            <p>
              Cash operating income{" "}
              <Money
                amount={cash.operating_result.income_minor}
                currency={currency}
              />{" "}
              · Cash operating expenses{" "}
              <Money
                amount={cash.operating_result.expense_minor}
                currency={currency}
              />{" "}
              · Cash operating result{" "}
              <Money
                amount={cash.operating_result.result_minor}
                currency={currency}
              />
            </p>
            <p>{cash.operating_result.policy}</p>
            {!cash.operating_result.coverage_complete && (
              <p role="alert">
                Mixed direct cash entries need classification review; this cash
                operating result has incomplete coverage.
              </p>
            )}
          </Card>
        </div>
        <AgingCard
          data={p.receivables}
          title="Receivables aging — money customers owe"
        />
        <AgingCard
          data={p.payables}
          title="Payables aging — money owed to suppliers"
        />
        <Card title="Sales pipeline — prospective only">
          <p>{p.pipeline.policy}</p>
          {Object.entries(p.pipeline.totals).map(([ccy, amount]) => (
            <p key={ccy}>
              Open pipeline <Money amount={amount} currency={ccy} />
            </p>
          ))}
          <p>
            {p.pipeline.converted_count} of {p.pipeline.eligible_count} sources
            converted · {p.pipeline.conversion_percent}%
          </p>
          <p>
            Current lifecycle state for prospective documents issued by the
            cutoff date.
          </p>
          {p.pipeline.rows.map((row) => (
            <div className="workflow-row" key={row.id}>
              <Link href={`/documents/view/${row.id}`}>{row.number}</Link>
              <p>
                {row.customer} · {row.age_days} days old · {row.status} ·{" "}
                <Money amount={row.total_minor} currency={row.currency} />
              </p>
              <p>{row.next_action}</p>
            </div>
          ))}
          <PageButtons
            current={p.pipeline.current_page}
            last={p.pipeline.last_page}
            count={p.pipeline.row_count}
            query="pipeline_page"
          />
        </Card>
        <Card title={`Statement of changes in equity · ${currency}`}>
          <dl className="workflow-facts">
            <dt>Opening equity</dt>
            <dd>
              <Money amount={equity.opening_minor} currency={currency} />
            </dd>
            <dt>Profit / loss for period</dt>
            <dd>
              <Money amount={equity.profit_minor} currency={currency} />
            </dd>
            <dt>Contributions, drawings and adjustments</dt>
            <dd>
              <Money amount={equity.movement_minor} currency={currency} />
            </dd>
            <dt>Closing equity</dt>
            <dd>
              <Money amount={equity.closing_minor} currency={currency} />
            </dd>
          </dl>
          <p>
            {equity.reconciles
              ? "Opening + movements + profit reconciles to closing equity."
              : "Equity does not reconcile. Review source classifications before relying on this statement."}
          </p>
          {equity.movements.map((row) => (
            <p key={row.account_id}>
              {row.code} · {row.name}:{" "}
              <Money amount={row.balance_minor} currency={currency} />
            </p>
          ))}
        </Card>
        <Card title="Notes to accounts — traceable account detail">
          <p>
            Direct costs follow cost-of-sales accounts. Staff costs use expense
            subtypes staff, payroll, salaries, wages or employee_benefits; other
            expenses remain operating costs. PPE includes fixed-asset cost less
            its accumulated-depreciation accounts. No expense is counted twice.
          </p>
          {p.analysis.notes.map((note) => (
            <details key={note.name}>
              <summary>
                {note.name.replaceAll("_", " ")} ·{" "}
                <Money amount={note.total_minor} currency={currency} />
              </summary>
              {note.name === "equity" && (
                <p>
                  Accumulated unclosed profit / loss ·{" "}
                  <Money
                    amount={note.unclosed_earnings_minor}
                    currency={currency}
                  />
                  . This is derived from posted income and expense accounts; it
                  is added once to the equity account balances above.
                </p>
              )}
              {note.rows.map((row) => (
                <div className="workflow-row" key={row.account_id}>
                  <p>
                    {row.code} · {row.name}{" "}
                    <Money amount={row.balance_minor} currency={currency} />
                  </p>
                  <Link
                    className="btn btn-secondary"
                    href={`/reports/accounts/${row.account_id}?to=${p.to}${["revenue", "direct_costs", "staff_costs", "operating_costs"].includes(note.name) ? `&from=${p.from}` : ""}`}
                  >
                    Review account {row.code} posted lines
                  </Link>
                </div>
              ))}
            </details>
          ))}
          <Link
            className="btn btn-secondary"
            href={`/reports?from=${p.from}&to=${p.to}`}
          >
            Open management statement and ledger explanations
          </Link>
        </Card>
        <Card title="Historical-record reconciliation">
          <p>{p.analysis.legacy_reconciliation.policy}</p>
          {Object.entries(
            p.analysis.legacy_reconciliation.missing_source_journals,
          ).map(([entity, count]) => (
            <p key={entity}>
              {entity.replaceAll("_", " ")}: {count} source records needing
              journal review
            </p>
          ))}
          {auth.permissions.includes("migration.view") && (
            <Link className="btn btn-secondary" href="/migration">
              Open controlled Migration Studio
            </Link>
          )}
        </Card>
      </div>
    </AppLayout>
  );
}
