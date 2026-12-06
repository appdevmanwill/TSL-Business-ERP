import ContextHelp from "@/Components/ContextHelp";
import React from "react";
import { Head, Link, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, Money, Title, Pagination } from "@/Components/UI";
import { SharedProps, PageList } from "@/types";
import "../../../css/business-workflows.css";
type Line = {
  id: number;
  journal_id: number;
  entry_no: string;
  entry_date: string;
  description: string;
  memo: string | null;
  debit_minor: number;
  credit_minor: number;
  url: string | null;
};
export default function AccountLedger(p: {
  account: { code: string; name: string; normal_balance: string };
  from: string | null;
  to: string;
  opening: number;
  movement: number;
  closing: number;
  lines: PageList<Line>;
}) {
  const currency = usePage<SharedProps>().props.company?.base_currency || "NGN";
  return (
    <AppLayout>
      <Head title={`${p.account.code} account evidence`} />
      <div className="workflow-section">
        <div className="workflow-actions">
          <span>
            Equity Notes <ContextHelp topic="equity-notes" />
          </span>
        </div>
        <Title
          title={`${p.account.code} · ${p.account.name}`}
          sub={`${p.from || "Inception"} through ${p.to} · posted ledger evidence`}
          actions={
            <Link className="btn btn-secondary" href="/reports/business">
              Business analysis & notes
            </Link>
          }
        />
        <Card title="Account reconciliation">
          <p>
            Normal balance: {p.account.normal_balance}. Totals cover every
            posted line in the scope; detail pages contain 50 lines.
          </p>
          <p>
            Opening <Money amount={p.opening} currency={currency} /> + period
            movement <Money amount={p.movement} currency={currency} /> = closing{" "}
            <Money amount={p.closing} currency={currency} />
          </p>
        </Card>
        <Card title="Posted journal lines">
          {p.lines.data.map((line) => (
            <div className="workflow-row" key={line.id}>
              <strong>
                {line.entry_no} · {line.entry_date.slice(0, 10)}
              </strong>
              <p>
                {line.description} · {line.memo}
              </p>
              <p>
                Debit <Money amount={line.debit_minor} currency={currency} /> ·
                Credit <Money amount={line.credit_minor} currency={currency} />
              </p>
              {line.url && (
                <Link className="btn btn-secondary" href={line.url}>
                  Open originating record
                </Link>
              )}
            </div>
          ))}
          {!p.lines.data.length && (
            <p>No posted lines in this account scope.</p>
          )}
          <Pagination p={p.lines} />
        </Card>
      </div>
    </AppLayout>
  );
}
