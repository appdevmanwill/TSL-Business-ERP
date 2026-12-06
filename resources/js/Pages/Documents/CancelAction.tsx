import ContextHelp from "@/Components/ContextHelp";
import React, { useState } from "react";
import { router, usePage } from "@inertiajs/react";
import { SharedProps } from "@/types";
import { Card, ErrorSummary } from "@/Components/UI";
import { StudioDocument } from "./studio-types";

export default function CancelAction({
  document,
}: {
  document: StudioDocument;
}) {
  const { auth, errors } = usePage<SharedProps>().props;
  const [open, setOpen] = useState(false),
    [reason, setReason] = useState(""),
    [ack, setAck] = useState(false),
    [busy, setBusy] = useState(false);
  if (
    !auth.permissions.includes("documents.cancel") ||
    !(
      document.status === "draft" ||
      (document.status === "approved" &&
        ["quote", "proforma"].includes(document.type))
    )
  )
    return null;
  return (
    <Card title="Cancel an unposted document">
      <span>
        Draft cancellation <ContextHelp topic="delete-draft" />
      </span>
      <p>
        Remove this draft from active work while retaining its number, items and
        evidence for audit. Posted financial documents require a credit or
        controlled reversal.
      </p>
      <button className="btn btn-secondary" onClick={() => setOpen(!open)}>
        {document.status === "draft"
          ? "Delete Draft / Archive"
          : "Cancel prospective document"}
      </button>
      {open && (
        <form
          className="daily-action-form"
          onSubmit={(e) => {
            e.preventDefault();
            setBusy(true);
            router.post(
              `/documents/view/${document.id}/cancel`,
              { reason, confirmed: ack },
              {
                onFinish: () => setBusy(false),
                onSuccess: () => setOpen(false),
              },
            );
          }}
        >
          <ErrorSummary errors={errors} />
          <label htmlFor="cancel-document-reason">Reason</label>
          <textarea
            id="cancel-document-reason"
            required
            minLength={5}
            maxLength={1000}
            value={reason}
            onChange={(e) => setReason(e.target.value)}
          />
          <label className="document-settings-check">
            <input
              type="checkbox"
              checked={ack}
              onChange={(e) => setAck(e.target.checked)}
            />
            I understand the document is cancelled and retained for audit. A
            cancelled converted invoice releases its source for another valid
            conversion.
          </label>
          <button
            className="btn btn-primary"
            disabled={busy || !ack || reason.trim().length < 5}
          >
            {busy ? "Cancelling…" : "Confirm cancellation"}
          </button>
        </form>
      )}
    </Card>
  );
}
