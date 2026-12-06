import React from "react";
import { Head, Link, useForm } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, ErrorSummary, Money, Pagination, Title } from "@/Components/UI";
import { PageList } from "@/types";
import "../../../css/business-workflows.css";

type Account = { id: number; code: string; name: string; type: "asset" | "liability" };
type Evidence = {
  id: number; status: "pending" | "confirmed" | "declined"; paid_on: string; reversed_on?: string | null;
  authority: string; receipt_reference: string; amount_minor: number; currency: string;
  review_reference?: string | null; journal_number: string; can_review: boolean;
};
type Schedule = {
  month: string; start: string; through: string; end: string; as_of: string; today: string; currency: string;
  vat: { input_minor: number; output_minor: number; linked_to_month_minor: number; accounts: (Account & {
    opening_minor: number; trade_minor: number; confirmed_remittances_minor: number; other_minor: number;
    other_lines: number; closing_minor: number;
  })[] };
  withholding: {
    deductions: { direction: "payment" | "receipt"; authority: string; currency: string; recorded_minor: number;
      recorded_base_minor: number; remitted_minor: number; remitted_carrying_minor: number; applied_minor: number; open_minor: number }[];
    cash_remittances: { authority: string; currency: string; amount_minor: number; base_amount_minor: number }[];
    cash_returns: { authority: string; currency: string; amount_minor: number; base_amount_minor: number }[];
    reconciliation: (Account & { recorded_minor: number; ledger_minor: number; difference_minor: number })[];
  };
};

function VatReview({ row }: { row: Evidence }) {
  const form = useForm({ decision: "confirm", review_reference: "", confirmed: false });
  return <form className="workflow-form" onSubmit={(event) => {
    event.preventDefault();
    form.post(`/tax/monthly/vat-remittances/${row.id}/review`, { preserveScroll: true });
  }}>
    <ErrorSummary errors={form.errors} />
    <label>VAT evidence decision<select value={form.data.decision} onChange={(event) => form.setData("decision", event.target.value)}>
      <option value="confirm">Confirm posted payment</option><option value="decline">Decline evidence</option>
    </select></label>
    <label>VAT review reference<input required minLength={8} maxLength={500} value={form.data.review_reference}
      onChange={(event) => form.setData("review_reference", event.target.value)} /></label>
    <label><span><input type="checkbox" required checked={form.data.confirmed} onChange={(event) => form.setData("confirmed", event.target.checked)} />
      {" "}I reviewed the authority receipt, accounting month and posted journal.</span></label>
    <div><button className="btn btn-primary" disabled={form.processing}>Record VAT review</button></div>
  </form>;
}

function VatEvidence({ month, currency }: { month: string; currency: string }) {
  const form = useForm({ month, journal_number: "", authority: "", receipt_reference: "", receipt_amount: "", confirmed: false });
  return <Card title="Link a posted VAT payment">
    <form className="workflow-form" onSubmit={(event) => {
      event.preventDefault();
      form.post("/tax/monthly/vat-remittances", { preserveScroll: true, onSuccess: () => form.reset() });
    }}>
      <ErrorSummary errors={form.errors} />
      <p>Use the journal that recorded the actual cash payment and the authority receipt for {month}. A separate reviewer verifies the link.</p>
      <div className="workflow-grid">
        <label>Posted journal number<input required maxLength={60} value={form.data.journal_number} onChange={(event) => form.setData("journal_number", event.target.value)} /></label>
        <label>Tax authority<input required minLength={2} maxLength={100} value={form.data.authority} onChange={(event) => form.setData("authority", event.target.value)} /></label>
        <label>Authority receipt reference<input required minLength={3} maxLength={160} value={form.data.receipt_reference} onChange={(event) => form.setData("receipt_reference", event.target.value)} /></label>
        <label>Receipt amount ({currency})<input required type="number" min="0.01" step="0.01" value={form.data.receipt_amount} onChange={(event) => form.setData("receipt_amount", event.target.value)} /></label>
      </div>
      <label><span><input type="checkbox" required checked={form.data.confirmed} onChange={(event) => form.setData("confirmed", event.target.checked)} />
        {" "}I checked the payment against the authority receipt.</span></label>
      <div><button className="btn btn-primary" disabled={form.processing}>Submit VAT evidence</button></div>
    </form>
  </Card>;
}

export default function MonthlySchedule({ schedule, evidence, canPrepare }: { schedule: Schedule; evidence: PageList<Evidence>; canPrepare: boolean }) {
  const filters = useForm({ month: schedule.month, as_of: schedule.as_of });
  const currency = schedule.currency;
  const fileQuery = new URLSearchParams({ month: schedule.month, as_of: schedule.as_of });
  return <AppLayout>
    <Head title="Monthly tax schedules" />
    <div className="workflow-section">
      <Title title="Monthly tax schedules" sub={`Posted activity from ${schedule.start} through ${schedule.through}`}
        actions={<div className="workflow-actions">
          <Link className="btn btn-secondary" href="/tax">Tax workspace</Link>
          <a className="btn btn-secondary" href={`/tax/monthly/download?${fileQuery}`}>Download schedule</a>
        </div>} />
      <Card title="Choose period">
        <form className="workflow-form" onSubmit={(event) => { event.preventDefault(); filters.get("/tax/monthly"); }}>
          <ErrorSummary errors={filters.errors} />
          <div className="workflow-grid">
            <label>Tax month<input required type="month" max={schedule.today.slice(0, 7)} value={filters.data.month}
              onChange={(event) => filters.setData({ month: event.target.value, as_of: filters.data.as_of < event.target.value + "-01" ? schedule.today : filters.data.as_of })} /></label>
            <label>Reconcile through<input required type="date" min={filters.data.month + "-01"} max={schedule.today} value={filters.data.as_of}
              onChange={(event) => filters.setData("as_of", event.target.value)} /></label>
          </div>
          <div><button className="btn btn-primary" disabled={filters.processing}>Show schedule</button></div>
        </form>
      </Card>
      <Card title="VAT control accounts">
        <dl className="workflow-facts">
          <dt>Output VAT from trade</dt><dd><Money amount={schedule.vat.output_minor} currency={currency} /></dd>
          <dt>Input VAT recorded from trade</dt><dd><Money amount={schedule.vat.input_minor} currency={currency} /></dd>
          <dt>Payments linked to this month through {schedule.as_of}</dt><dd><Money amount={schedule.vat.linked_to_month_minor} currency={currency} /></dd>
        </dl>
        <p>Review recoverable input VAT, adjustments and filing with Finance.</p>
        <div className="workflow-grid">
          {schedule.vat.accounts.map((account) => <div key={account.id} className="workflow-row">
            <h3>{account.code} · {account.name}</h3>
            <dl className="workflow-facts">
              <dt>Opening balance</dt><dd><Money amount={account.opening_minor} currency={currency} /></dd>
              <dt>Trade including credits</dt><dd><Money amount={account.trade_minor} currency={currency} /></dd>
              <dt>Confirmed payments in this month</dt><dd><Money amount={account.confirmed_remittances_minor} currency={currency} /></dd>
              <dt>Other journal activity</dt><dd><Money amount={account.other_minor} currency={currency} /></dd>
              <dt>Closing ledger balance</dt><dd><Money amount={account.closing_minor} currency={currency} /></dd>
            </dl>
            {account.other_lines > 0 && <p>{account.other_lines} journal lines to review for adjustments or unlinked payments.</p>}
          </div>)}
        </div>
      </Card>
      <Card title="Withholding deductions and customer credits">
        <p>Amounts are grouped by the recorded authority and currency. The remaining amounts reflect linked remittances through {schedule.as_of}.</p>
        <Link className="btn btn-secondary" href={`/tax/withholding?status=all&month=${schedule.month}`}>Open this month’s deductions</Link>
        {!schedule.withholding.deductions.length && <p>No deductions or customer credits recorded for this month.</p>}
        <div className="workflow-grid">
          {schedule.withholding.deductions.map((row) => <div key={JSON.stringify([row.direction, row.authority, row.currency])} className="workflow-row">
            <h3>{row.authority} · {row.currency}</h3>
            <p>{row.direction === "receipt" ? "Customer withholding credit" : "Supplier withholding payable"}</p>
            <dl className="workflow-facts">
              <dt>Recorded this month</dt><dd><Money amount={row.recorded_minor} currency={row.currency} /></dd>
              <dt>Functional carrying value</dt><dd><Money amount={row.recorded_base_minor} currency={currency} /></dd>
              {row.direction === "payment" && <>
                <dt>Linked remittances</dt><dd><Money amount={row.remitted_minor} currency={row.currency} /></dd>
                <dt>Remaining this cohort</dt><dd><Money amount={row.open_minor} currency={row.currency} /></dd>
              </>}
              {row.direction === "receipt" && <>
                <dt>Applied to company income tax</dt><dd><Money amount={row.applied_minor} currency={row.currency} /></dd>
                <dt>Unapplied credits</dt><dd><Money amount={row.open_minor} currency={row.currency} /></dd>
              </>}
            </dl>
          </div>)}
        </div>
        {schedule.withholding.cash_remittances.length > 0 && <div>
          <h3>Withholding cash remitted during this month</h3>
          <ul>{schedule.withholding.cash_remittances.map((row) => <li key={JSON.stringify([row.authority, row.currency])}>
            {row.authority} · <Money amount={row.amount_minor} currency={row.currency} /> · Functional cash <Money amount={row.base_amount_minor} currency={currency} />
          </li>)}</ul>
        </div>}
        {schedule.withholding.cash_returns.length > 0 && <div>
          <h3>Withholding remittances returned during this month</h3>
          <ul>{schedule.withholding.cash_returns.map(row => <li key={JSON.stringify([row.authority, row.currency])}>
            {row.authority} · Original remittance amount <Money amount={row.amount_minor} currency={row.currency} />
          </li>)}</ul>
        </div>}
        {schedule.withholding.reconciliation.length > 0 && <div>
          <h3>Withholding controls at {schedule.through}</h3>
          <ul>{schedule.withholding.reconciliation.map((account) => <li key={account.id}>
            <strong>{account.code} · {account.name}</strong> · Register <Money amount={account.recorded_minor} currency={currency} /> · Ledger <Money amount={account.ledger_minor} currency={currency} /> · Difference <Money amount={account.difference_minor} currency={currency} />
          </li>)}</ul>
        </div>}
      </Card>
      {canPrepare && <VatEvidence key={schedule.month} month={schedule.month} currency={currency} />}
      <Card title="VAT payment evidence history">
        {!evidence.data.length && <p>No VAT payment evidence linked to this tax month.</p>}
        {evidence.data.map((row) => <div key={row.id} className="workflow-row">
          <h3>{row.authority} · {row.receipt_reference}</h3>
          <p>{row.journal_number} · {row.paid_on} · <Money amount={row.amount_minor} currency={row.currency} /> · {row.status}</p>
          {row.reversed_on && <p>Source journal reversed on {row.reversed_on.slice(0, 10)}.</p>}
          {row.review_reference && <p>{row.review_reference}</p>}
          {row.can_review && <VatReview row={row} />}
        </div>)}
        <Pagination p={evidence} />
      </Card>
    </div>
  </AppLayout>;
}
