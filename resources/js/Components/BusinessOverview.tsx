import React from "react";
import { Link, router, usePage } from "@inertiajs/react";
import { Card, Money } from "./UI";
import { SharedProps } from "@/types";
import "../../css/business-workflows.css";
type Aging = { currencies: { currency: string; total_minor: number }[] };
export type BusinessOverviewData = {
  cashCurrencies: {
    currency: string;
    direction: string;
    amount_minor: number;
  }[];
  topExpenses: {
    account_id: number;
    code: string;
    name: string;
    balance_minor: number;
  }[];
  receivables: Aging | null;
  payables: Aging | null;
  pipeline: {
    totals: Record<string, number>;
    conversion_percent: number;
  } | null;
  recentPage: { current_page: number; last_page: number; total: number };
  activity: {
    data: {
      id: number;
      event: string;
      actor: string;
      at: string;
      label: string | null;
      url: string | null;
    }[];
    current_page: number;
    last_page: number;
  };
};
export default function BusinessOverview({
  data: d,
  from,
  to,
}: {
  data: BusinessOverviewData;
  from: string;
  to: string;
}) {
  const { company, auth } = usePage<SharedProps>().props,
    base = company?.base_currency || "NGN";
  const grouped: Record<string, { received: number; paid: number }> = {};
  d.cashCurrencies.forEach((r) => {
    grouped[r.currency] ??= { received: 0, paid: 0 };
    grouped[r.currency][r.direction === "receipt" ? "received" : "paid"] +=
      r.amount_minor;
  });
  const page = (key: string, value: number) => {
    const q = new URLSearchParams(window.location.search);
    q.set(key, String(value));
    router.get(`/dashboard?${q.toString()}`, {}, { preserveScroll: true });
  };
  return (
    <div className="workflow-section">
      <Card title="Recent transaction pages">
        <p>
          Recent posted transactions above follow the selected dates. Full
          history includes reviewed drafts and correction links.
        </p>
        <div className="workflow-actions">
          <button
            className="btn btn-secondary"
            disabled={d.recentPage.current_page <= 1}
            onClick={() => page("recent_page", d.recentPage.current_page - 1)}
          >
            Previous recent transactions
          </button>
          <span>
            Page {d.recentPage.current_page} of {d.recentPage.last_page} ·{" "}
            {d.recentPage.total} posted records
          </span>
          <button
            className="btn btn-secondary"
            disabled={d.recentPage.current_page >= d.recentPage.last_page}
            onClick={() => page("recent_page", d.recentPage.current_page + 1)}
          >
            Next recent transactions
          </button>
          {auth.permissions.includes("intake.view") && (
            <Link className="btn btn-primary" href="/intake">
              Open receipt / bill Review Inbox
            </Link>
          )}
        </div>
      </Card>
      <div className="workflow-grid">
        <Card title="Original-currency cash activity">
          <p>
            Recorded receipts and payments, including VAT, deposits and dated
            corrections. These cash totals are separate from earned revenue and
            accrual profit above. Currencies are never added together.
          </p>
          {Object.entries(grouped).map(([currency, row]) => (
            <div className="workflow-row" key={currency}>
              <strong>{currency}</strong>
              <p>
                Received <Money amount={row.received} currency={currency} /> ·
                Paid <Money amount={row.paid} currency={currency} /> · Net cash
                movement{" "}
                <Money amount={row.received - row.paid} currency={currency} />
              </p>
            </div>
          ))}
          {!Object.keys(grouped).length && (
            <p>No recorded cash-source activity in this period.</p>
          )}
        </Card>
        <Card title={`Top posted expense categories · ${base}`}>
          <p>
            Ledger-derived costs, including non-cash depreciation where
            recorded.
          </p>
          {d.topExpenses.map((row) => (
            <div className="workflow-row" key={row.account_id}>
              <Link
                href={`/reports/accounts/${row.account_id}?from=${from}&to=${to}`}
              >
                {row.code} · {row.name}
              </Link>
              <p>
                <Money amount={row.balance_minor} currency={base} />
              </p>
            </div>
          ))}
        </Card>
      </div>
      {d.receivables && d.payables && d.pipeline && (
        <Card title="Receivables, payables and prospective sales">
          <div className="workflow-grid">
            <div>
              <h4>Customer receivables · posted only</h4>
              {d.receivables.currencies.map((r) => (
                <p key={r.currency}>
                  <Money amount={r.total_minor} currency={r.currency} />
                </p>
              ))}
            </div>
            <div>
              <h4>Supplier payables · posted only</h4>
              {d.payables.currencies.map((r) => (
                <p key={r.currency}>
                  <Money amount={r.total_minor} currency={r.currency} />
                </p>
              ))}
            </div>
            <div>
              <h4>Quotes / proformas · prospective</h4>
              {Object.entries(d.pipeline.totals).map(([currency, amount]) => (
                <p key={currency}>
                  <Money amount={amount} currency={currency} />
                </p>
              ))}
              <p>
                {d.pipeline.conversion_percent}% of sources converted.
                Prospective sales create no receivable or revenue.
              </p>
            </div>
          </div>
          {auth.permissions.includes("reports.view") && (
            <Link
              className="btn btn-secondary"
              href={`/reports/business?period=custom&from=${from}&to=${to}&as_of=${to}`}
            >
              Open dated aging, pipeline & reconciliation
            </Link>
          )}
        </Card>
      )}
      <Card title="Company activity">
        <p>
          Recorded activity for modules you may view. Earlier actions without an
          audit event are not reconstructed.
        </p>
        {d.activity.data.map((row) => (
          <article className="workflow-row" key={row.id}>
            <strong>{row.event}</strong>
            <p>
              {row.actor} · {new Date(row.at).toLocaleString()}
            </p>
            {row.url && (
              <Link href={row.url}>{row.label || "Open record"}</Link>
            )}
          </article>
        ))}
        {!d.activity.data.length && (
          <p>No recorded company activity in your accessible modules.</p>
        )}
        <div className="workflow-actions">
          <button
            className="btn btn-secondary"
            disabled={d.activity.current_page <= 1}
            onClick={() => page("activity_page", d.activity.current_page - 1)}
          >
            Previous activity
          </button>
          <span>
            Page {d.activity.current_page} of {d.activity.last_page}
          </span>
          <button
            className="btn btn-secondary"
            disabled={d.activity.current_page >= d.activity.last_page}
            onClick={() => page("activity_page", d.activity.current_page + 1)}
          >
            Next activity
          </button>
        </div>
      </Card>
    </div>
  );
}
