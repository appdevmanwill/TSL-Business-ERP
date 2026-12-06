import React, { useState } from "react";
import { router } from "@inertiajs/react";
import { Card, generateUUID } from "@/Components/UI";
import { StudioDocument } from "./studio-types";

export type RevisionAccess = { can_edit: boolean; can_revise: boolean; reason?: string | null };
export type ArchivedRevision = { revision_number: number; prior_status: string; reason: string; actor_name: string; created_at: string };

export default function RevisionActions({ document, access, revisions }: {
  document: StudioDocument; access: RevisionAccess; revisions: ArchivedRevision[];
}) {
  const [open, setOpen] = useState(false), [reason, setReason] = useState(""), [confirmed, setConfirmed] = useState(false);
  const [busy, setBusy] = useState(false), [error, setError] = useState("");
  const [key] = useState(generateUUID);
  if (!access.can_revise && revisions.length === 0) return null;
  return <Card title="Document revisions">
    {access.can_revise && <button type="button" className="btn btn-secondary" onClick={() => setOpen(!open)} aria-expanded={open}>Revise document</button>}
    {open && <form onSubmit={event => {
      event.preventDefault(); setBusy(true); setError("");
      router.post(`/documents/view/${document.id}/revise`, { expected_revision: document.draft_revision || "", reason, confirmed, idempotency_key: key }, {
        preserveScroll: true, onError: errors => setError(Object.values(errors).join(" ")), onFinish: () => setBusy(false),
      });
    }}>
      <p>The previous version and its signature will remain in history. A new unsigned draft will open for editing and will need fresh approval. Signing remains a separate action.</p>
      <div className="form-group"><label htmlFor="revision-reason">Reason for revision</label>
        <textarea id="revision-reason" value={reason} onChange={event => setReason(event.target.value)} minLength={5} maxLength={1000} required rows={3} /></div>
      <label style={{ display: "flex", alignItems: "start", gap: 8, marginBottom: 12 }}><input type="checkbox" checked={confirmed} onChange={event => setConfirmed(event.target.checked)} required />I understand the new revision needs approval and does not retain the previous signature.</label>
      {error && <p role="alert">{error}</p>}
      <button type="submit" className="btn btn-primary" disabled={busy || !confirmed || reason.trim().length < 5}>{busy ? "Preserving previous version…" : "Create revision"}</button>
      <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => setOpen(false)} style={{ marginLeft: 8 }}>Cancel</button>
    </form>}
    {revisions.length > 0 && <details style={{ marginTop: 12 }}><summary>Previous versions ({revisions.length})</summary>
      <p>These copies were reconstructed and archived when revision began. They retain the previous document content and any recorded signature.</p>
      <ul>{revisions.map(revision => <li key={revision.revision_number} style={{ marginBottom: 12 }}>
        <a href={`/documents/view/${document.id}/revisions/${revision.revision_number}/pdf`}>Download revision {revision.revision_number}</a>
        <div>{revision.prior_status} · Archived by {revision.actor_name} · {new Date(revision.created_at).toLocaleString()}</div>
        <div style={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>{revision.reason}</div>
      </li>)}</ul>
    </details>}
  </Card>;
}
