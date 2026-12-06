import React from "react";
import { useForm, usePage } from "@inertiajs/react";
import { Card, ErrorSummary, Money, Pagination } from "@/Components/UI";
import type { PageList, SharedProps } from "@/types";

type Kind = "life_change" | "impairment" | "reversal" | "disposal";
type AccountField = "impairment_account_id" | "impairment_expense_id" | "cash_account_id" | "gain_account_id" | "loss_account_id";
type Account = { id: number; name: string; code: string; type: string; subtype: string; normal_balance: string };
type Action = {
  id: number;
  kind: Kind;
  status: "pending" | "applied" | "declined";
  effective_on: string;
  evidence_reference: string;
  assessment: string;
  review_reference: string | null;
  schedule_ends_on: string;
  carrying_before_minor: number;
  carrying_after_minor: number;
  unimpaired_before_minor: number;
  recoverable_minor: number | null;
  proceeds_minor: number | null;
  remaining_life_months: number | null;
  journal_entry_id: number | null;
};

export type SoftwareLifecycleProps = {
  canPrepareAction: boolean;
  canReviewAction: boolean;
  pendingAction: Action | null;
  actionHistory: PageList<Action> | null;
  actionAccounts: Account[];
  earliestActionOn: string;
  impairmentAccounts: { impairment_account_id: number; impairment_expense_id: number } | null;
};

const labels: Record<Kind, string> = {
  life_change: "Change remaining useful life",
  impairment: "Record impairment",
  reversal: "Reverse impairment",
  disposal: "Record disposal or retirement",
};

function ActionFacts({ action, currency }: { action: Action; currency: string }) {
  return (
    <div className="workflow-row">
      <strong>{labels[action.kind]} · {action.status}</strong>
      <dl className="workflow-facts">
        <dt>Effective date</dt><dd>{action.effective_on.slice(0, 10)}</dd>
        <dt>Evidence reference</dt><dd>{action.evidence_reference}</dd>
        <dt>Assessment</dt><dd>{action.assessment}</dd>
        <dt>Carrying amount before</dt><dd><Money amount={action.carrying_before_minor} currency={currency} /></dd>
        <dt>Carrying amount after</dt><dd><Money amount={action.carrying_after_minor} currency={currency} /></dd>
        {action.recoverable_minor !== null && <>
          <dt>Assessed recoverable amount</dt><dd><Money amount={action.recoverable_minor} currency={currency} /></dd>
        </>}
        {action.kind === "reversal" && <>
          <dt>Carrying amount without prior impairment</dt><dd><Money amount={action.unimpaired_before_minor} currency={currency} /></dd>
        </>}
        {action.remaining_life_months !== null && <>
          <dt>Revised remaining life</dt><dd>{action.remaining_life_months} months</dd>
        </>}
        {action.proceeds_minor !== null && <>
          <dt>Recorded proceeds</dt><dd><Money amount={action.proceeds_minor} currency={currency} /></dd>
        </>}
        {action.review_reference && <><dt>Review reference</dt><dd>{action.review_reference}</dd></>}
        {action.journal_entry_id && <><dt>Posted journal</dt><dd>#{action.journal_entry_id}</dd></>}
      </dl>
    </div>
  );
}

export default function SoftwareLifecycle({
  canPrepareAction, canReviewAction, pendingAction, actionHistory, actionAccounts,
  earliestActionOn, impairmentAccounts, url, carrying,
}: SoftwareLifecycleProps & { url: string; carrying: number }) {
  const { company } = usePage<SharedProps>().props;
  const currency = company?.base_currency || "NGN";
  const today = company?.today || new Date().toISOString().slice(0, 10);
  const proposal = useForm({
    kind: "life_change" as Kind, effective_on: today, evidence_reference: "", assessment: "",
    remaining_life_months: "", recoverable: "", proceeds: "0.00", confirmed: false,
    impairment_account_id: "", impairment_expense_id: "", cash_account_id: "", gain_account_id: "", loss_account_id: "",
  });
  const review = useForm({ decision: "approve", review_reference: "", confirmed: false });
  const pick = (key: AccountField, label: string, accounts: Account[]) => (
    <div>
      <label htmlFor={key}>{label}</label>
      <select id={key} required value={proposal.data[key]} onChange={(event) => proposal.setData(key, event.target.value)}>
        <option value="">Choose account</option>
        {accounts.map((account) => <option value={account.id} key={account.id}>{account.code} · {account.name}</option>)}
      </select>
    </div>
  );
  const kind = proposal.data.kind;
  const [whole, fraction = ""] = proposal.data.proceeds.split(".");
  const proceeds = /^\d+(?:\.\d{1,2})?$/.test(proposal.data.proceeds)
    ? BigInt(whole) * 100n + BigInt(fraction.padEnd(2, "0"))
    : 0n;
  const carryingMinor = BigInt(carrying);
  const postProposal = () => {
    proposal.transform((data) => ({
      ...data,
      remaining_life_months: kind === "life_change" ? data.remaining_life_months : null,
      recoverable: kind === "impairment" || kind === "reversal" ? data.recoverable : null,
      proceeds: kind === "disposal" ? data.proceeds : null,
      impairment_account_id: kind === "impairment" && !impairmentAccounts ? data.impairment_account_id : null,
      impairment_expense_id: kind === "impairment" && !impairmentAccounts ? data.impairment_expense_id : null,
      cash_account_id: kind === "disposal" && proceeds > 0n ? data.cash_account_id : null,
      gain_account_id: kind === "disposal" && proceeds > carryingMinor ? data.gain_account_id : null,
      loss_account_id: kind === "disposal" && proceeds < carryingMinor ? data.loss_account_id : null,
    }));
    proposal.post(url + "/actions", { preserveScroll: true, onSuccess: () => proposal.reset() });
  };

  return (
    <>
      {canPrepareAction && (
        <Card title="Software asset actions">
          <details>
            <summary>Prepare a change, impairment or disposal</summary>
            <form className="workflow-form" onSubmit={(event) => { event.preventDefault(); postProposal(); }}>
              <ErrorSummary errors={proposal.errors} />
              <p>Post amortisation through the day before the action takes effect. A different user reviews the proposal and any journal before it is applied.</p>
              <div className="workflow-grid">
                <div>
                  <label htmlFor="software-action-kind">Action</label>
                  <select id="software-action-kind" value={kind} onChange={(event) => proposal.setData("kind", event.target.value as Kind)}>
                    {Object.entries(labels).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                  </select>
                </div>
                <label>Effective date<input type="date" required min={earliestActionOn} max={today} value={proposal.data.effective_on}
                  onChange={(event) => proposal.setData("effective_on", event.target.value)} /></label>
              </div>
              {kind === "life_change" && <label>Revised remaining life in months
                <input type="number" required min={1} max={1200} value={proposal.data.remaining_life_months}
                  onChange={(event) => proposal.setData("remaining_life_months", event.target.value)} />
              </label>}
              {(kind === "impairment" || kind === "reversal") && (
                <label>Assessed recoverable amount ({currency})
                  <input type="number" required min="0" step="0.01" value={proposal.data.recoverable}
                    onChange={(event) => proposal.setData("recoverable", event.target.value)} />
                </label>
              )}
              {kind === "impairment" && !impairmentAccounts && (
                <div className="workflow-grid">
                  {pick("impairment_account_id", "Accumulated software impairment", actionAccounts.filter((a) => a.subtype === "software_accum_impairment"))}
                  {pick("impairment_expense_id", "Software impairment expense", actionAccounts.filter((a) => a.subtype === "software_impairment"))}
                  <small>Use Chart of Accounts subtypes <code>software_accum_impairment</code> for the credit-balance asset account and <code>software_impairment</code> for the debit-balance expense account.</small>
                </div>
              )}
              {kind === "disposal" && <>
                <label>Recorded proceeds ({currency})<input type="number" required min="0" step="0.01" value={proposal.data.proceeds}
                  onChange={(event) => proposal.setData("proceeds", event.target.value)} /></label>
                <div className="workflow-grid">
                  {proceeds > 0n && pick("cash_account_id", "Cash or functional-currency bank ledger", actionAccounts.filter((a) => ["cash", "bank"].includes(a.subtype)))}
                  {proceeds > carryingMinor && pick("gain_account_id", "Disposal gain account", actionAccounts.filter((a) => a.type === "other_income" && a.normal_balance === "credit"))}
                  {proceeds < carryingMinor && pick("loss_account_id", "Disposal loss account", actionAccounts.filter((a) => a.type === "expense" && a.subtype !== "depreciation" && !a.subtype?.startsWith("software_") && a.normal_balance === "debit"))}
                </div>
              </>}
              <label>Evidence reference<input required minLength={3} maxLength={160} value={proposal.data.evidence_reference}
                onChange={(event) => proposal.setData("evidence_reference", event.target.value)} /></label>
              <label>Finance assessment<textarea required minLength={16} maxLength={2000} value={proposal.data.assessment}
                onChange={(event) => proposal.setData("assessment", event.target.value)} /></label>
              <label><input type="checkbox" required checked={proposal.data.confirmed}
                onChange={(event) => proposal.setData("confirmed", event.target.checked)} />I verified the effective date and supporting evidence.</label>
              <div><button className="btn btn-primary" disabled={proposal.processing}>Submit asset action</button></div>
            </form>
          </details>
        </Card>
      )}
      {pendingAction && (
        <Card title="Asset action awaiting review">
          <ActionFacts action={pendingAction} currency={currency} />
          {canReviewAction && (
            <form className="workflow-form" onSubmit={(event) => {
              event.preventDefault();
              review.post(url + "/actions/" + pendingAction.id + "/review", { preserveScroll: true });
            }}>
              <ErrorSummary errors={review.errors} />
              <div>
                <label htmlFor="software-action-decision">Decision</label>
                <select id="software-action-decision" value={review.data.decision} onChange={(event) => review.setData("decision", event.target.value)}>
                  <option value="approve">Approve and apply</option>
                  <option value="decline">Decline</option>
                </select>
              </div>
              <label>Asset action review reference<textarea required minLength={8} maxLength={500} value={review.data.review_reference}
                onChange={(event) => review.setData("review_reference", event.target.value)} /></label>
              <label><input type="checkbox" required checked={review.data.confirmed}
                onChange={(event) => review.setData("confirmed", event.target.checked)} />I independently reviewed this asset action and its journal effect.</label>
              <div><button className="btn btn-primary" disabled={review.processing}>Record asset action review</button></div>
            </form>
          )}
        </Card>
      )}
      {actionHistory && actionHistory.data.length > 0 && (
        <Card title="Reviewed software asset history">
          {actionHistory.data.map((action) => <ActionFacts key={action.id} action={action} currency={currency} />)}
          <Pagination p={actionHistory} />
        </Card>
      )}
    </>
  );
}
