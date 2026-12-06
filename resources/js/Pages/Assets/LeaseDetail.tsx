import React from "react";
import { Head, Link, useForm, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, ErrorSummary, Money, Pagination, Title } from "@/Components/UI";
import type { PageList, SharedProps } from "@/types";
import type { Lease } from "./LeaseRegister";
import "../../../css/business-workflows.css";

type Payment = { id: number; paid_on: string; reference: string; status: string; amount_minor: number; cash_interest_minor: number; journal_entry_id: number | null; review_reference: string | null };
type Period = { id: number; due_on: string; opening_minor: number; payment_minor: number; interest_minor: number; closing_minor: number; paid_minor: number };
type Accrual = { id: number; posting_on: string; interest_minor: number; depreciation_minor: number; journal_entry_id: number };
type Props = {
  lease: Lease; supplier: string; periods: PageList<Period>; accruals: PageList<Accrual>; payments: PageList<Payment>;
  pendingPayment: Payment | null; openingCosts: { id: number; source_line_id: number; incurred_on: string; amount_minor: number }[];
  remaining: { due: number; next_year: number; later: number }; cashAccounts: { id: number; code: string; name: string }[];
  canReview: boolean; canAccrue: boolean; canReviewPayment: boolean; canPreparePayment: boolean;
};

function Decision({ url, subject, approval }: { url: string; subject: "Lease" | "Payment"; approval: string }) {
  const form = useForm({ decision: "approve", review_reference: "", confirmed: false });
  const id = subject.toLowerCase() + "-review-decision";
  return (
    <form className="workflow-form" onSubmit={(event) => {
      event.preventDefault();
      form.post(url, { preserveScroll: true });
    }}>
      <ErrorSummary errors={form.errors} />
      <div>
        <label htmlFor={id}>{subject} decision</label>
        <select id={id} value={form.data.decision} onChange={(event) => form.setData("decision", event.target.value)}>
          <option value="approve">{approval}</option><option value="decline">Decline</option>
        </select>
      </div>
      <label>{subject} review reference<textarea required minLength={8} maxLength={500} value={form.data.review_reference}
        onChange={(event) => form.setData("review_reference", event.target.value)} /></label>
      <label><input type="checkbox" required checked={form.data.confirmed}
        onChange={(event) => form.setData("confirmed", event.target.checked)} />I independently reviewed the terms, evidence and posting effect.</label>
      <div><button className="btn btn-primary" disabled={form.processing}>Record {subject.toLowerCase()} review</button></div>
    </form>
  );
}
function PaymentFacts({ payment, currency }: { payment: Payment; currency: string }) {
  return <div className="workflow-row">
    <strong>{payment.reference} · {payment.status}</strong>
    <dl className="workflow-facts">
      <dt>Payment date</dt><dd>{payment.paid_on.slice(0, 10)}</dd>
      <dt>Amount</dt><dd><Money amount={payment.amount_minor} currency={currency} /></dd>
      <dt>Interest paid</dt><dd><Money amount={payment.cash_interest_minor} currency={currency} /></dd>
      <dt>Principal paid</dt><dd><Money amount={payment.amount_minor - payment.cash_interest_minor} currency={currency} /></dd>
      {payment.review_reference && <><dt>Review reference</dt><dd>{payment.review_reference}</dd></>}
      {payment.journal_entry_id && <><dt>Journal</dt><dd>#{payment.journal_entry_id}</dd></>}
    </dl>
  </div>;
}

export default function LeaseDetail({ lease, supplier, periods, accruals, payments, pendingPayment, openingCosts, remaining, cashAccounts,
  canReview, canAccrue, canReviewPayment, canPreparePayment }: Props) {
  const { company } = usePage<SharedProps>().props;
  const today = company?.today || new Date().toISOString().slice(0, 10);
  const url = "/assets/leases/" + lease.id;
  const accrual = useForm({ posting_on: today, confirmed: false });
  const payment = useForm({ paid_on: today, cash_account_id: "", amount: "", reference: "", confirmed: false });
  return (
    <AppLayout>
      <Head title={lease.name} />
      <div className="workflow-section">
        <Title title={lease.name} sub={supplier + " · " + lease.category + " · " + lease.currency}
          actions={<Link className="btn btn-secondary" href="/assets/leases">Lease register</Link>} />
        <Card title="Lease measurement">
          <dl className="workflow-facts">
            <dt>Status</dt><dd>{lease.status}</dd><dt>Contract reference</dt><dd>{lease.reference}</dd>
            <dt>Recognition assessment</dt><dd>{lease.assessment}</dd>
            <dt>Commencement</dt><dd>{lease.commences_on.slice(0, 10)}</dd>
            <dt>Expiry</dt><dd>{lease.expires_on.slice(0, 10)}</dd>
            <dt>Annual discount rate and basis</dt><dd>{Number(lease.discount_percent)}% · {lease.discount_basis}</dd>
            <dt>Opening lease liability</dt><dd><Money amount={lease.initial_liability_minor} currency={lease.currency} /></dd>
            <dt>Initial adjustments</dt><dd><Money amount={lease.initial_adjustment_minor} currency={lease.currency} /></dd>
            <dt>Initial right-of-use cost</dt><dd><Money amount={lease.rou_cost_minor} currency={lease.currency} /></dd>
            <dt>Cash-flow classification of interest</dt><dd>{lease.interest_cash_class}</dd>
            {lease.review_reference && <><dt>Review reference</dt><dd>{lease.review_reference}</dd></>}
            {lease.recognition_journal_id && <><dt>Recognition journal</dt><dd>#{lease.recognition_journal_id}</dd></>}
          </dl>
          {openingCosts.length > 0 && <ul>{openingCosts.map((item) => (
            <li key={item.id}>Journal line #{item.source_line_id} · {item.incurred_on.slice(0, 10)} · <Money amount={item.amount_minor} currency={lease.currency} /></li>
          ))}</ul>}
          {canReview && <Decision url={url + "/review"} subject="Lease" approval="Approve and recognise lease" />}
        </Card>
        {lease.status === "active" && (
          <Card title="Posted balances and future commitments">
            <dl className="workflow-facts">
              <dt>Posted lease liability</dt><dd><Money amount={lease.initial_liability_minor + lease.accrued_interest_minor - lease.paid_minor} currency={lease.currency} /></dd>
              <dt>Right-of-use carrying amount</dt><dd><Money amount={lease.rou_cost_minor - lease.depreciation_minor} currency={lease.currency} /></dd>
              <dt>Accrued interest</dt><dd><Money amount={lease.accrued_interest_minor} currency={lease.currency} /></dd>
              <dt>Accumulated depreciation</dt><dd><Money amount={lease.depreciation_minor} currency={lease.currency} /></dd>
              <dt>Unpaid due instalments</dt><dd><Money amount={remaining.due} currency={lease.currency} /></dd>
              <dt>Instalments due in the next year</dt><dd><Money amount={remaining.next_year} currency={lease.currency} /></dd>
              <dt>Instalments due later</dt><dd><Money amount={remaining.later} currency={lease.currency} /></dd>
            </dl>
            {canAccrue && <form className="workflow-form" onSubmit={(event) => {
              event.preventDefault();
              accrual.post(url + "/accrue", { preserveScroll: true, onSuccess: () => accrual.reset("confirmed") });
            }}>
              <ErrorSummary errors={accrual.errors} />
              <label>Accrue interest and depreciation through<input type="date" required min={lease.accrued_through?.slice(0, 10) ?? lease.commences_on.slice(0, 10)}
                max={today} value={accrual.data.posting_on} onChange={(event) => accrual.setData("posting_on", event.target.value)} /></label>
              <label><input type="checkbox" required checked={accrual.data.confirmed} onChange={(event) => accrual.setData("confirmed", event.target.checked)} />
                I reviewed the date and approve the accrual.</label>
              <div><button className="btn btn-primary" disabled={accrual.processing}>Post lease accrual</button></div>
            </form>}
          </Card>
        )}
        {pendingPayment && (
          <Card title="Payment awaiting review">
            <PaymentFacts payment={pendingPayment} currency={lease.currency} />
            {canReviewPayment && <Decision url={url + "/payments/" + pendingPayment.id + "/review"} subject="Payment" approval="Approve and post recorded payment" />}
          </Card>
        )}
        {canPreparePayment && (
          <Card title="Record a confirmed lease payment">
            <form className="workflow-form" onSubmit={(event) => {
              event.preventDefault();
              payment.post(url + "/payments", { preserveScroll: true, onSuccess: () => payment.reset() });
            }}>
              <ErrorSummary errors={payment.errors} />
              <p>Record the actual payment date and bank evidence. Payments apply to the oldest due instalments first.</p>
              <label>Payment date<input type="date" required min={lease.commences_on.slice(0, 10)} max={today} value={payment.data.paid_on}
                onChange={(event) => payment.setData("paid_on", event.target.value)} /></label>
              <div>
                <label htmlFor="lease-cash">Cash or functional-currency bank ledger</label>
                <select id="lease-cash" required value={payment.data.cash_account_id} onChange={(event) => payment.setData("cash_account_id", event.target.value)}>
                  <option value="">Choose ledger</option>
                  {cashAccounts.map((account) => <option key={account.id} value={account.id}>{account.code} · {account.name}</option>)}
                </select>
              </div>
              <label>Recorded amount ({lease.currency})<input type="number" min="0.01" step="0.01" required value={payment.data.amount}
                onChange={(event) => payment.setData("amount", event.target.value)} /></label>
              <label>Bank or receipt reference<input required minLength={3} maxLength={160} value={payment.data.reference}
                onChange={(event) => payment.setData("reference", event.target.value)} /></label>
              <label><input type="checkbox" required checked={payment.data.confirmed}
                onChange={(event) => payment.setData("confirmed", event.target.checked)} />I verified the actual payment and its supporting evidence.</label>
              <div><button className="btn btn-primary" disabled={payment.processing}>Submit recorded payment</button></div>
            </form>
          </Card>
        )}
        <Card title="Contractual lease schedule">
          {periods.data.map((row) => <div className="workflow-row" key={row.id}>
            <strong>{row.due_on.slice(0, 10)}</strong>
            <dl className="workflow-facts">
              <dt>Scheduled opening liability</dt><dd><Money amount={row.opening_minor} currency={lease.currency} /></dd>
              <dt>Scheduled interest</dt><dd><Money amount={row.interest_minor} currency={lease.currency} /></dd>
              <dt>Instalment</dt><dd><Money amount={row.payment_minor} currency={lease.currency} /></dd>
              <dt>Scheduled closing liability</dt><dd><Money amount={row.closing_minor} currency={lease.currency} /></dd>
              <dt>Confirmed settlement</dt><dd><Money amount={row.paid_minor} currency={lease.currency} /></dd>
            </dl>
          </div>)}
          <Pagination p={periods} />
        </Card>
        {accruals.data.length > 0 && <Card title="Posted lease accruals">
          {accruals.data.map((row) => <p key={row.id}>{row.posting_on.slice(0, 10)} · Journal #{row.journal_entry_id} · Interest <Money amount={row.interest_minor}
            currency={lease.currency} /> · Depreciation <Money amount={row.depreciation_minor} currency={lease.currency} /></p>)}
          <Pagination p={accruals} />
        </Card>}
        {payments.data.length > 0 && <Card title="Reviewed payments">
          {payments.data.map((row) => <PaymentFacts key={row.id} payment={row} currency={lease.currency} />)}
          <Pagination p={payments} />
        </Card>}
      </div>
    </AppLayout>
  );
}
