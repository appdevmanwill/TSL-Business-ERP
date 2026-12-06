import ContextHelp from "@/Components/ContextHelp";
import BudgetAcknowledgment, { initialBudgetAcknowledgment } from "@/Components/BudgetAcknowledgment";
import { RecordedClassification, type ClassificationLabels } from "@/Components/FinancialClassification";
import React, { useEffect, useState } from "react";

import { Head, Link, router, usePage } from "@inertiajs/react";

import AppLayout from "@/Layouts/AppLayout";

import {
  Card,
  Money,
  Title,
  AttachmentSection,
  ErrorSummary,
} from "@/Components/UI";

import RecordCollaboration from "@/Components/RecordCollaboration";

import { QuickTransaction, SharedProps } from "@/types";

import "../../../css/business-workflows.css";

export default function TransactionShow({
  transaction: t,
  reversal,
  today,
  revision,
  reviewAccess,
  canUploadEvidence,
  actionReviewRequired,
  classification,
}: {
  classification?: ClassificationLabels;
  transaction: QuickTransaction;
  reversal: { id: number; entry_date: string } | null;
  today: string;
  revision: string;
  reviewAccess: { can_post: boolean; blocker: string | null };
  canUploadEvidence: boolean;
  actionReviewRequired: boolean;
}) {
  const { auth, errors } = usePage<SharedProps>().props;

  const [reason, setReason] = useState(""),
    [date, setDate] = useState(today),
    [confirmed, setConfirmed] = useState(false),
    [busy, setBusy] = useState(false);
  const [budgetAcknowledgment, setBudgetAcknowledgment] = useState(initialBudgetAcknowledgment);

  useEffect(() => setConfirmed(false), [revision]);

  const submit = (action: string) => {
    setBusy(true);
    router.post(
      `/transactions/${t.id}/${action}`,
      {
        reason,
        date,
        confirmed,
        expected_revision: revision,
        idempotency_key: crypto.randomUUID(),
        request_review: action === "reverse" && actionReviewRequired,
        ...(action === "post" ? budgetAcknowledgment : {}),
      },
      { onFinish: () => setBusy(false) },
    );
  };

  return (
    <AppLayout>
      <Head title={t.transaction_no} />
      <div className="workflow-section">
        <div className="workflow-actions">
          <span>
            Pending Approval <ContextHelp topic="pending-approval" />
          </span>
          <span>
            Safe Corrections <ContextHelp topic="safe-corrections" />
          </span>
        </div>
        <Title
          title={t.transaction_no}
          sub={`${t.type} · ${t.status}`}
          actions={
            <>
              <Link className="btn btn-secondary" href="/transactions">All transactions</Link>
              {auth.permissions.includes("transactions.reverse") && (
                <Link className="btn btn-secondary" href="/accounting/action-review">Accounting Action Review</Link>
              )}
            </>
          }
        />
        <ErrorSummary errors={errors} />

        <Card title="Recorded transaction">
          <RecordedClassification labels={classification} />
          <p>{t.description}</p>
          <p>
            {t.transaction_date.slice(0, 10)} · {t.contact?.name || "No party"}{" "}
            · {t.reference || "No external reference"}
          </p>
          <p>Category: {t.category_account?.name} · Cash/bank: {t.cash_account?.name}</p>
          <p>
            Subtotal <Money amount={t.subtotal_minor} currency={t.currency} /> ·
            VAT <Money amount={t.tax_minor} currency={t.currency} /> · Total{" "}
            <Money amount={t.total_minor} currency={t.currency} />
          </p>
          <p>Saved exchange rate: {t.exchange_rate}</p>
          {reversal && (
            <p role="status">
              Reversed by correction journal #{reversal.id} dated{" "}
              {reversal.entry_date.slice(0, 10)}. Original values and evidence
              are retained.
            </p>
          )}
        </Card>

        {t.status === "draft" && (
          <Card title={reviewAccess.can_post ? "Review draft before approval" : "Awaiting review"}>
            <p>This draft has no journal.{reviewAccess.can_post && " Confirm its source, accounts, date, tax and amount before posting."}</p>
            {reviewAccess.blocker && <p>{reviewAccess.blocker}</p>}
            {reviewAccess.can_post && <>
              {errors.budget && <BudgetAcknowledgment action="posting" value={budgetAcknowledgment}
                update={patch => setBudgetAcknowledgment(current => ({ ...current, ...patch }))} />}
              <label className="workflow-actions">
                <input
                  type="checkbox"
                  checked={confirmed}
                  onChange={(e) => setConfirmed(e.target.checked)}
                />
                I reviewed this draft and authorise its ledger posting.
              </label>
              <button
                className="btn btn-primary"
                disabled={!confirmed || busy}
                onClick={() => submit("post")}
              >
                Approve & post reviewed draft
              </button>
            </>}
          </Card>
        )}

        {t.status === "posted" &&
          !reversal &&
          auth.permissions.includes("transactions.reverse") && (
            <Card title="Correct a posted transaction">
              <p>
                {actionReviewRequired
                  ? "An authorised colleague reviews this request before a reversal can post."
                  : "A dated reversing journal offsets the original. Then record the correct replacement. Closed periods stay protected."}
              </p>
              <div className="workflow-form">
                <label>
                  Correction date
                  <input
                    type="date"
                    min={t.transaction_date.slice(0, 10)}
                    max={today}
                    value={date}
                    onChange={(e) => setDate(e.target.value)}
                  />
                </label>
                <label>
                  Reason
                  <textarea
                    required
                    minLength={8}
                    maxLength={500}
                    value={reason}
                    onChange={(e) => setReason(e.target.value)}
                  />
                </label>
                <label className="workflow-actions">
                  <input
                    type="checkbox"
                    checked={confirmed}
                    onChange={(e) => setConfirmed(e.target.checked)}
                  />
                  I confirm this exact reversing entry.
                </label>
                <button
                  className="btn btn-secondary"
                  disabled={!confirmed || reason.trim().length < 8 || busy}
                  onClick={() => submit("reverse")}
                >
                  {actionReviewRequired ? "Request correction reversal" : "Post correction reversal"}
                </button>
              </div>
            </Card>
          )}

        <AttachmentSection
          type="transactions"
          id={t.id}
          attachments={t.attachments}
          canUpload={canUploadEvidence}
        />
        <RecordCollaboration type="transactions" recordId={t.id} />
      </div>
    </AppLayout>
  );
}
